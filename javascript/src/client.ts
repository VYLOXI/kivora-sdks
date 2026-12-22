import {
  ApiError,
  ConnectionError,
  KivoraError,
  MissingApiKeyError,
  TimeoutError,
  errorFromResponse,
  retryDelayMs,
  shouldRetry,
} from "./errors";
import {
  buildAccount,
  buildCompletion,
  buildEmbeddings,
  buildImages,
  buildModel,
  buildUsage,
  isTool,
  makeMeta,
  toToolSpec,
} from "./convert";
import { ChatStream } from "./stream";
import type {
  Account,
  ChatCompletion,
  ChatParams,
  EmbeddingResponse,
  ImageResponse,
  JsonObject,
  Message,
  Model,
  RequestOptions,
  ResponseFormat,
  ResponseMeta,
  Tool,
  UsageReport,
} from "./types";

export const VERSION = "0.1.0";
export const DEFAULT_BASE_URL = "https://kivoraai.io/v1";

export interface ClientOptions {
  /** Defaults to the KIVORA_API_KEY environment variable. */
  apiKey?: string;
  /** Defaults to KIVORA_BASE_URL, then https://kivoraai.io/v1. */
  baseURL?: string;
  /** Milliseconds. Default 60000. */
  timeout?: number;
  /** Default 2. */
  maxRetries?: number;
  project?: string;
  defaultHeaders?: Record<string, string>;
  fetch?: typeof fetch;
  /** Browsers hide the key from nobody: set true only if you know what you are doing. */
  dangerouslyAllowBrowser?: boolean;
}

const env = (k: string): string | undefined =>
  typeof process !== "undefined" ? process.env?.[k] : undefined;

export const jsonObject = (): ResponseFormat => ({ type: "json_object" });
export const jsonSchema = (name: string, schema: JsonObject, strict = true): ResponseFormat => ({
  type: "json_schema",
  json_schema: { name, schema, strict },
});

/** Define a tool the SDK can run for you. */
export function tool<A = any>(t: Tool<A>): Tool<A> {
  return t;
}

const sleep = (ms: number, signal?: AbortSignal) =>
  new Promise<void>((resolve, reject) => {
    const id = setTimeout(resolve, ms);
    signal?.addEventListener("abort", () => {
      clearTimeout(id);
      reject(signal.reason);
    });
  });

export class Kivora {
  readonly baseURL: string;
  readonly chat: Chat;
  readonly embeddings: Embeddings;
  readonly images: Images;
  readonly models: Models;
  readonly usage: UsageApi;
  readonly account: AccountApi;

  /** @internal */ readonly apiKey: string;
  /** @internal */ readonly timeout: number;
  /** @internal */ readonly maxRetries: number;
  /** @internal */ readonly project: string | undefined;
  /** @internal */ readonly defaultHeaders: Record<string, string>;
  /** @internal */ readonly fetchFn: typeof fetch;

  constructor(opts: ClientOptions = {}) {
    const key = opts.apiKey ?? env("KIVORA_API_KEY");
    if (!key)
      throw new MissingApiKeyError(
        "No API key. Pass { apiKey } or set the KIVORA_API_KEY environment variable.",
      );
    if (typeof window !== "undefined" && !opts.dangerouslyAllowBrowser) {
      throw new KivoraError(
        "Do not ship an API key to a browser. Call Kivora from your server, or pass dangerouslyAllowBrowser: true.",
      );
    }
    this.apiKey = key;
    this.baseURL = (opts.baseURL ?? env("KIVORA_BASE_URL") ?? DEFAULT_BASE_URL).replace(/\/+$/, "");
    this.timeout = opts.timeout ?? 60_000;
    this.maxRetries = opts.maxRetries ?? 2;
    this.project = opts.project;
    this.defaultHeaders = opts.defaultHeaders ?? {};
    this.fetchFn = opts.fetch ?? ((...a) => globalThis.fetch(...a));
    this.chat = new Chat(this);
    this.embeddings = new Embeddings(this);
    this.images = new Images(this);
    this.models = new Models(this);
    this.usage = new UsageApi(this);
    this.account = new AccountApi(this);
  }

  /** @internal Send a request with retries. The caller owns the returned response body. */
  async send(
    method: string,
    path: string,
    body: unknown,
    o: RequestOptions = {},
    stream = false,
  ): Promise<{ res: Response; meta: ResponseMeta; controller: AbortController }> {
    const retries = o.maxRetries ?? this.maxRetries;
    const headers: Record<string, string> = {
      Authorization: `Bearer ${this.apiKey}`,
      "Content-Type": "application/json",
      Accept: stream ? "text/event-stream" : "application/json",
      ...this.defaultHeaders,
    };
    if (typeof process !== "undefined" && !headers["User-Agent"])
      headers["User-Agent"] = `kivora-js/${VERSION}`;
    const project = o.project ?? this.project;
    if (project) headers["X-Kivora-Project"] = project;
    if (o.idempotencyKey) headers["Idempotency-Key"] = o.idempotencyKey;
    Object.assign(headers, o.headers);

    for (let attempt = 0; ; attempt++) {
      const controller = new AbortController();
      const timeoutMs = o.timeout ?? this.timeout;
      let timedOut = false;
      const timer = setTimeout(() => {
        timedOut = true;
        controller.abort();
      }, timeoutMs);
      const onAbort = () => controller.abort();
      o.signal?.addEventListener("abort", onAbort);
      let res: Response;
      try {
        res = await this.fetchFn(this.baseURL + path, {
          method,
          headers,
          ...(body === undefined ? {} : { body: JSON.stringify(body) }),
          signal: controller.signal,
        });
      } catch (e) {
        clearTimeout(timer);
        o.signal?.removeEventListener("abort", onAbort);
        if (o.signal?.aborted) throw e;
        if (attempt < retries) {
          await sleep(retryDelayMs(attempt), o.signal);
          continue;
        }
        throw timedOut
          ? new TimeoutError("Request timed out.")
          : new ConnectionError(`Connection error: ${(e as Error).message}`);
      }
      const h: Record<string, string> = {};
      res.headers.forEach((v, k) => (h[k.toLowerCase()] = v));
      if (res.ok) {
        // A stream keeps the timer only until headers arrive.
        clearTimeout(timer);
        o.signal?.removeEventListener("abort", onAbort);
        return { res, meta: makeMeta(res.status, h, attempt + 1), controller };
      }
      clearTimeout(timer);
      o.signal?.removeEventListener("abort", onAbort);
      const text = await res.text();
      let parsed: unknown = text;
      try {
        parsed = JSON.parse(text);
      } catch {
        /* keep text */
      }
      const err = errorFromResponse(res.status, parsed, h);
      if (attempt < retries && shouldRetry(err)) {
        await sleep(retryDelayMs(attempt, h), o.signal);
        continue;
      }
      throw err;
    }
  }

  /** @internal */
  async json(
    method: string,
    path: string,
    body?: unknown,
    o?: RequestOptions,
  ): Promise<{ raw: any; meta: ResponseMeta }> {
    const { res, meta } = await this.send(method, path, body, o);
    return { raw: await res.json(), meta };
  }
}

function chatBody(p: ChatParams, stream: boolean): Record<string, unknown> {
  const body: Record<string, unknown> = { ...p };
  if (p.tools) body.tools = p.tools.map(toToolSpec);
  if (stream) {
    body.stream = true;
    body.stream_options ??= { include_usage: true };
  }
  return body;
}

export class Chat {
  constructor(private readonly c: Kivora) {}

  async create(params: ChatParams, o?: RequestOptions): Promise<ChatCompletion> {
    const { raw, meta } = await this.c.json("POST", "/chat/completions", chatBody(params, false), o);
    return buildCompletion(raw, meta);
  }

  /** Stream a chat completion. Iterate the result, or use `.textStream()` / `.finalCompletion()`. */
  async stream(params: ChatParams, o?: RequestOptions): Promise<ChatStream> {
    const { res, meta, controller } = await this.c.send(
      "POST",
      "/chat/completions",
      chatBody(params, true),
      o,
      true,
    );
    if (!res.body) throw new KivoraError("The server sent an empty stream.");
    return new ChatStream(res.body, meta, controller);
  }

  /** Ask for JSON and return the parsed value. Pass `schema` to request a JSON schema. */
  async json<T = unknown>(
    params: ChatParams & { schema?: JsonObject; schemaName?: string },
    o?: RequestOptions,
  ): Promise<T> {
    const { schema, schemaName, ...rest } = params;
    const c = await this.create(
      { ...rest, response_format: schema ? jsonSchema(schemaName ?? "result", schema) : jsonObject() },
      o,
    );
    return JSON.parse(c.text) as T;
  }

  /** Execute the tools the model asks for, until it answers. */
  async runTools(
    params: ChatParams & { tools: Tool[]; maxRounds?: number },
    o?: RequestOptions,
  ): Promise<{
    completion: ChatCompletion;
    messages: Message[];
    rounds: number;
    totalCostUsd: number;
    text: string;
  }> {
    const { maxRounds = 8, tools, ...rest } = params;
    const history: Message[] = [...rest.messages];
    const byName = new Map(tools.filter(isTool).map((t) => [t.name, t]));
    let total = 0;
    for (let round = 1; round <= maxRounds; round++) {
      const c = await this.create({ ...rest, messages: history, tools }, o);
      total += c.costUsd ?? 0;
      if (c.toolCalls.length === 0)
        return { completion: c, messages: history, rounds: round, totalCostUsd: total, text: c.text };
      history.push({
        role: "assistant",
        content: c.choices[0]?.message.content ?? null,
        tool_calls: c.toolCalls,
      });
      for (const call of c.toolCalls) {
        let out: unknown;
        const t = byName.get(call.function.name);
        try {
          if (!t) throw new Error(`unknown tool ${call.function.name}`);
          const args = call.function.arguments.trim() ? JSON.parse(call.function.arguments) : {};
          out = await t.run(args);
        } catch (e) {
          out = { error: (e as Error).message };
        }
        history.push({
          role: "tool",
          tool_call_id: call.id,
          content: typeof out === "string" ? out : JSON.stringify(out),
        });
      }
    }
    throw new KivoraError(`Tool loop did not finish within ${maxRounds} rounds.`);
  }
}

export class Embeddings {
  constructor(private readonly c: Kivora) {}
  async create(
    p: { model: string; input: string | string[]; [k: string]: unknown },
    o?: RequestOptions,
  ): Promise<EmbeddingResponse> {
    const { raw, meta } = await this.c.json("POST", "/embeddings", p, o);
    return buildEmbeddings(raw, meta);
  }
}

export class Images {
  constructor(private readonly c: Kivora) {}
  async generate(
    p: { model: string; prompt: string; n?: number; [k: string]: unknown },
    o?: RequestOptions,
  ): Promise<ImageResponse> {
    const { raw, meta } = await this.c.json("POST", "/images/generations", p, o);
    return buildImages(raw, meta);
  }
}

export class Models {
  constructor(private readonly c: Kivora) {}
  /** Models with context length, capabilities and USD per million token prices. */
  async list(opts: { category?: string } = {}, o?: RequestOptions): Promise<Model[]> {
    const q = opts.category ? `?category=${encodeURIComponent(opts.category)}` : "";
    const { raw } = await this.c.json("GET", `/models${q}`, undefined, o);
    return (raw.data ?? []).map(buildModel);
  }
  async get(id: string, o?: RequestOptions): Promise<Model> {
    const { raw } = await this.c.json("GET", `/models/${id}`, undefined, o);
    return buildModel(raw);
  }
}

export class UsageApi {
  constructor(private readonly c: Kivora) {}
  async get(days = 30, o?: RequestOptions): Promise<UsageReport> {
    const { raw, meta } = await this.c.json("GET", `/usage?days=${days}`, undefined, o);
    return buildUsage(raw, meta);
  }
  /** Spendable wallet balance in USD. */
  async balance(o?: RequestOptions): Promise<number> {
    return (await this.get(1, o)).balanceUsd;
  }
}

export class AccountApi {
  constructor(private readonly c: Kivora) {}
  async me(o?: RequestOptions): Promise<Account> {
    const { raw, meta } = await this.c.json("GET", "/me", undefined, o);
    return buildAccount(raw, meta);
  }
}

export { ApiError };
