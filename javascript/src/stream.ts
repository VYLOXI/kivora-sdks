import { KivoraError, StreamError } from "./errors";
import type { ChatChunk, ChatCompletion, KivoraBlock, ResponseMeta, ToolCall, Usage } from "./types";
import { buildCompletion } from "./convert";

/** Decode `data:` events from a byte stream. Comments and `[DONE]` are handled. */
export async function* sseData(body: ReadableStream<Uint8Array>): AsyncGenerator<string> {
  const reader = body.getReader();
  const decoder = new TextDecoder();
  let buf = "";
  let data: string[] = [];
  const feed = (line: string): string | undefined => {
    line = line.replace(/\r$/, "");
    if (line === "") {
      if (!data.length) return undefined;
      const out = data.join("\n");
      data = [];
      return out;
    }
    if (line.startsWith(":")) return undefined;
    const i = line.indexOf(":");
    const name = i < 0 ? line : line.slice(0, i);
    if (name === "data") {
      let v = i < 0 ? "" : line.slice(i + 1);
      if (v.startsWith(" ")) v = v.slice(1);
      data.push(v);
    }
    return undefined;
  };
  try {
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      buf += decoder.decode(value, { stream: true });
      let nl: number;
      while ((nl = buf.indexOf("\n")) >= 0) {
        const line = buf.slice(0, nl);
        buf = buf.slice(nl + 1);
        const ev = feed(line);
        if (ev !== undefined) yield ev;
      }
    }
    buf += decoder.decode();
    if (buf) {
      const ev = feed(buf);
      if (ev !== undefined) yield ev;
    }
    if (data.length) yield data.join("\n");
  } finally {
    reader.releaseLock();
  }
}

export function parseChunk(payload: string, requestId?: string): ChatChunk | null {
  const p = payload.trim();
  if (p === "[DONE]") return null;
  let raw: any;
  try {
    raw = JSON.parse(p);
  } catch (e) {
    throw new StreamError(`Malformed stream event: ${(e as Error).message}`, undefined, requestId);
  }
  if (raw && typeof raw === "object" && raw.error && typeof raw.error === "object") {
    throw new StreamError(
      String(raw.error.message ?? "Stream error"),
      raw.error.code,
      raw.error.request_id ?? requestId,
    );
  }
  // The API may send `"delta": []` (an empty PHP array) and a final chunk with `choices: []`.
  const choices = (Array.isArray(raw?.choices) ? raw.choices : []).map((c: any) => ({
    index: c.index ?? 0,
    delta: c.delta && typeof c.delta === "object" && !Array.isArray(c.delta) ? c.delta : {},
    finish_reason: c.finish_reason ?? null,
  }));
  const text = choices.map((c: { delta: { content?: string | null } }) => c.delta.content ?? "").join("");
  return {
    id: raw?.id ?? "",
    model: raw?.model ?? "",
    choices,
    usage: raw?.usage,
    kivora: raw?.kivora,
    text,
  };
}

/** An async iterable of chunks with helpers for text and the final assembled completion. */
export class ChatStream implements AsyncIterable<ChatChunk> {
  private content: string[] = [];
  private tools = new Map<number, { id: string; name: string; args: string }>();
  private finish: string | null = null;
  private usage: Usage | undefined;
  private kivora: KivoraBlock | undefined;
  private id = "";
  private model = "";
  private started = false;

  constructor(
    private readonly body: ReadableStream<Uint8Array>,
    readonly meta: ResponseMeta,
    private readonly controller: AbortController,
  ) {}

  async *[Symbol.asyncIterator](): AsyncIterator<ChatChunk> {
    if (this.started) throw new KivoraError("The stream was already consumed.");
    this.started = true;
    try {
      for await (const payload of sseData(this.body)) {
        const chunk = parseChunk(payload, this.meta.requestId);
        if (chunk === null) return;
        this.absorb(chunk);
        yield chunk;
      }
    } finally {
      this.controller.abort();
    }
  }

  /** Only the text pieces. */
  async *textStream(): AsyncGenerator<string> {
    for await (const c of this) if (c.text) yield c.text;
  }

  /** Read to the end (if not read yet) and return the assembled completion, with usage and charge. */
  async finalCompletion(): Promise<ChatCompletion> {
    if (!this.started) for await (const _ of this);
    const toolCalls: ToolCall[] = [...this.tools.entries()]
      .sort((a, b) => a[0] - b[0])
      .map(([, t]) => ({
        id: t.id,
        type: "function" as const,
        function: { name: t.name, arguments: t.args },
      }));
    const text = this.content.join("");
    return buildCompletion(
      {
        id: this.id,
        object: "chat.completion",
        created: 0,
        model: this.model,
        choices: [
          {
            index: 0,
            message: {
              role: "assistant",
              content: text || toolCalls.length === 0 ? text : null,
              ...(toolCalls.length ? { tool_calls: toolCalls } : {}),
            },
            finish_reason: this.finish,
          },
        ],
        usage: this.usage,
        kivora: this.kivora,
      },
      this.meta,
    );
  }

  /** Stop reading. You are billed only for what was produced. */
  abort(): void {
    this.controller.abort();
  }

  private absorb(c: ChatChunk): void {
    this.id = c.id || this.id;
    this.model = c.model || this.model;
    if (c.usage) this.usage = c.usage;
    if (c.kivora) this.kivora = c.kivora;
    for (const ch of c.choices) {
      if (ch.index !== 0) continue;
      if (ch.delta.content) this.content.push(ch.delta.content);
      if (ch.finish_reason) this.finish = ch.finish_reason;
      for (const td of ch.delta.tool_calls ?? []) {
        const i = td.index ?? this.tools.size;
        const slot = this.tools.get(i) ?? { id: "", name: "", args: "" };
        if (td.id) slot.id = td.id;
        if (td.function?.name) slot.name += td.function.name;
        if (td.function?.arguments) slot.args += td.function.arguments;
        this.tools.set(i, slot);
      }
    }
  }
}
