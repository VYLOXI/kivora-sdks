export type JsonObject = Record<string, unknown>;

export interface ToolCall {
  id: string;
  type: "function";
  function: { name: string; arguments: string };
}

export type ContentPart =
  | { type: "text"; text: string }
  | { type: "image_url"; image_url: { url: string; detail?: "low" | "high" | "auto" } };

export type Message =
  | { role: "system" | "user"; content: string | ContentPart[]; name?: string }
  | { role: "assistant"; content: string | null; tool_calls?: ToolCall[] }
  | { role: "tool"; tool_call_id: string; content: string };

export interface ToolSpec {
  type: "function";
  function: { name: string; description?: string; parameters?: JsonObject };
}

export interface Routing {
  strategy?: "auto" | "cheapest" | "fastest" | "balanced" | "quality";
  fallback?: boolean;
  /** USD per million tokens. */
  max_price?: { input?: number; output?: number };
  require?: string[];
  region?: string;
}

export type ResponseFormat =
  | { type: "json_object" }
  | { type: "json_schema"; json_schema: { name: string; schema: JsonObject; strict?: boolean } };

export interface ChatParams {
  model: string;
  messages: Message[];
  temperature?: number;
  top_p?: number;
  max_tokens?: number;
  stop?: string | string[];
  n?: number;
  seed?: number;
  frequency_penalty?: number;
  presence_penalty?: number;
  tools?: Array<ToolSpec | Tool>;
  tool_choice?: "auto" | "none" | "required" | { type: "function"; function: { name: string } };
  response_format?: ResponseFormat;
  routing?: Routing;
  /** Any other field the API accepts. */
  [extra: string]: unknown;
}

export interface RequestOptions {
  /** A repeated key is never executed or charged twice. */
  idempotencyKey?: string;
  project?: string;
  timeout?: number;
  maxRetries?: number;
  signal?: AbortSignal;
  headers?: Record<string, string>;
}

export interface RateLimit {
  limit?: number;
  remaining?: number;
  resetSeconds?: number;
  retryAfter?: number;
}

export interface ResponseMeta {
  status: number;
  requestId?: string;
  rateLimit: RateLimit;
  attempts: number;
  headers: Record<string, string>;
}

export interface KivoraBlock {
  request_id?: string;
  charge_usd?: string | number;
  cached?: boolean;
  latency_ms?: number;
  routing_mode?: string;
  cached_tokens?: number;
  prompt_cache_saved_usd?: string | number;
  [k: string]: unknown;
}

export interface Usage {
  prompt_tokens: number;
  completion_tokens: number;
  total_tokens: number;
  prompt_tokens_details?: { cached_tokens?: number };
}

export interface ChatCompletion {
  id: string;
  object: string;
  created: number;
  model: string;
  choices: Array<{
    index: number;
    message: { role: "assistant"; content: string | null; tool_calls?: ToolCall[] };
    finish_reason: string | null;
  }>;
  usage?: Usage;
  kivora?: KivoraBlock;
  /** First choice content, "" when empty. */
  text: string;
  /** Tool calls of the first choice. */
  toolCalls: ToolCall[];
  requestId: string | undefined;
  /** Exact charge in USD, when reported. */
  costUsd: number | undefined;
  meta: ResponseMeta;
}

export interface ChatChunk {
  id: string;
  model: string;
  choices: Array<{
    index: number;
    delta: { role?: string; content?: string | null; tool_calls?: ToolCallDelta[] };
    finish_reason: string | null;
  }>;
  usage?: Usage;
  kivora?: KivoraBlock;
  /** Text carried by this chunk ("" when none). */
  text: string;
}

export interface ToolCallDelta {
  index?: number;
  id?: string;
  function?: { name?: string; arguments?: string };
}

export interface Tool<A = any> {
  name: string;
  description?: string;
  parameters?: JsonObject;
  run: (args: A) => unknown | Promise<unknown>;
}

export interface Model {
  id: string;
  object: string;
  owned_by?: string;
  name?: string;
  category?: string;
  context_length?: number;
  max_output_tokens?: number;
  capabilities: {
    streaming: boolean;
    tools: boolean;
    json_mode: boolean;
    reasoning: boolean;
    vision: boolean;
  };
  pricing: { currency: string; unit: string; input: number; output: number };
  description?: string;
  available?: boolean;
  /** True when both prices are zero. */
  isFree: boolean;
}

export interface UsageReport {
  period_days: number;
  requests: number;
  input_tokens: number;
  output_tokens: number;
  charged_usd: number;
  wallet: { available_usd: number; reserved_usd: number };
  by_model: Array<{ model: string; requests: number; charge_micro: number }>;
  /** Spendable wallet balance in USD. */
  balanceUsd: number;
  meta: ResponseMeta;
}

export interface EmbeddingResponse {
  object: string;
  data: Array<{ object: string; index: number; embedding: number[] }>;
  model: string;
  usage?: Usage;
  kivora?: KivoraBlock;
  vectors: number[][];
  costUsd: number | undefined;
  meta: ResponseMeta;
}

export interface ImageResponse {
  created: number;
  data: Array<{ url?: string; b64_json?: string; revised_prompt?: string }>;
  kivora?: KivoraBlock;
  costUsd: number | undefined;
  meta: ResponseMeta;
}

export interface Account {
  organization?: string;
  user: { name: string; email: string } | null;
  features: Record<string, unknown>;
  meta: ResponseMeta;
}
