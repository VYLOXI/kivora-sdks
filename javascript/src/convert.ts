import type {
  Account,
  ChatCompletion,
  EmbeddingResponse,
  ImageResponse,
  KivoraBlock,
  Model,
  RateLimit,
  ResponseMeta,
  Tool,
  ToolSpec,
  UsageReport,
} from "./types";

export function num(v: unknown): number | undefined {
  if (v === undefined || v === null || v === "") return undefined;
  const n = Number(v);
  return Number.isFinite(n) ? n : undefined;
}

export function rateLimit(h: Record<string, string>): RateLimit {
  const out: RateLimit = {};
  const limit = num(h["x-ratelimit-limit"] ?? h["x-ratelimit-limit-requests"]);
  const remaining = num(h["x-ratelimit-remaining"] ?? h["x-ratelimit-remaining-requests"]);
  const reset = num(h["x-ratelimit-reset"] ?? h["x-ratelimit-reset-requests"]);
  const retry = num(h["retry-after"]);
  if (limit !== undefined) out.limit = limit;
  if (remaining !== undefined) out.remaining = remaining;
  if (reset !== undefined) out.resetSeconds = reset;
  if (retry !== undefined) out.retryAfter = retry;
  return out;
}

export function makeMeta(status: number, headers: Record<string, string>, attempts: number): ResponseMeta {
  const meta: ResponseMeta = { status, rateLimit: rateLimit(headers), attempts, headers };
  const id = headers["x-kivora-request-id"];
  if (id) meta.requestId = id;
  return meta;
}

const cost = (k?: KivoraBlock) => num(k?.charge_usd);

export function buildCompletion(raw: any, meta: ResponseMeta): ChatCompletion {
  const first = raw.choices?.[0];
  return {
    ...raw,
    text: first?.message?.content ?? "",
    toolCalls: first?.message?.tool_calls ?? [],
    requestId: raw.kivora?.request_id ?? meta.requestId,
    costUsd: cost(raw.kivora),
    meta,
  };
}

export function buildModel(m: any): Model {
  return { ...m, isFree: (m.pricing?.input ?? 0) === 0 && (m.pricing?.output ?? 0) === 0 };
}

export function buildUsage(raw: any, meta: ResponseMeta): UsageReport {
  return { ...raw, balanceUsd: raw.wallet?.available_usd ?? 0, meta };
}

export function buildEmbeddings(raw: any, meta: ResponseMeta): EmbeddingResponse {
  return { ...raw, vectors: (raw.data ?? []).map((d: any) => d.embedding), costUsd: cost(raw.kivora), meta };
}

export function buildImages(raw: any, meta: ResponseMeta): ImageResponse {
  return { ...raw, costUsd: cost(raw.kivora), meta };
}

export function buildAccount(raw: any, meta: ResponseMeta): Account {
  return { organization: raw.organization, user: raw.user ?? null, features: raw.features ?? {}, meta };
}

/** Does an item look like an SDK Tool (has a run function) rather than a raw tool spec? */
export function isTool(t: ToolSpec | Tool): t is Tool {
  return typeof (t as Tool).run === "function";
}

export function toToolSpec(t: ToolSpec | Tool): ToolSpec {
  if (!isTool(t)) return t;
  return {
    type: "function",
    function: {
      name: t.name,
      ...(t.description ? { description: t.description } : {}),
      parameters: t.parameters ?? { type: "object", properties: {} },
    },
  };
}
