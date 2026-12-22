export class KivoraError extends Error {
  constructor(message: string) {
    super(message);
    this.name = new.target.name;
  }
}

export class MissingApiKeyError extends KivoraError {}
export class ConnectionError extends KivoraError {}
export class TimeoutError extends ConnectionError {}

export class StreamError extends KivoraError {
  constructor(
    message: string,
    readonly code?: string,
    readonly requestId?: string,
  ) {
    super(message);
  }
}

export interface ApiErrorInit {
  status: number;
  code?: string | undefined;
  type?: string | undefined;
  requestId?: string | undefined;
  retryable?: boolean | undefined;
  body?: unknown;
  headers: Record<string, string>;
}

/** Any non 2xx answer. Use `code` in programs, show `message` to people, quote `requestId` to support. */
export class ApiError extends KivoraError {
  readonly status: number;
  readonly code: string | undefined;
  readonly type: string | undefined;
  readonly requestId: string | undefined;
  readonly retryable: boolean | undefined;
  readonly body: unknown;
  readonly headers: Record<string, string>;

  constructor(message: string, init: ApiErrorInit) {
    super(message);
    this.status = init.status;
    this.code = init.code;
    this.type = init.type;
    this.requestId = init.requestId;
    this.retryable = init.retryable;
    this.body = init.body;
    this.headers = init.headers;
  }
}

export class BadRequestError extends ApiError {}
export class AuthenticationError extends ApiError {}
export class InsufficientBalanceError extends ApiError {}
export class BudgetExceededError extends ApiError {}
export class PermissionDeniedError extends ApiError {}
export class NotFoundError extends ApiError {}
export class ConflictError extends ApiError {}
export class ServerError extends ApiError {}
export class RateLimitError extends ApiError {
  /** Seconds from the Retry-After header. */
  get retryAfter(): number | undefined {
    return parseRetryAfter(this.headers["retry-after"]);
  }
}

export function parseRetryAfter(raw: string | undefined): number | undefined {
  if (raw === undefined) return undefined;
  const n = Number(raw);
  if (Number.isFinite(n)) return Math.max(0, n);
  const t = Date.parse(raw);
  return Number.isNaN(t) ? undefined : Math.max(0, (t - Date.now()) / 1000);
}

export function errorFromResponse(status: number, body: unknown, headers: Record<string, string>): ApiError {
  const err = (body as { error?: Record<string, unknown> } | null)?.error;
  const e = err && typeof err === "object" ? err : {};
  const message =
    typeof e.message === "string" ? e.message : typeof body === "string" && body ? body : `HTTP ${status}`;
  const init: ApiErrorInit = {
    status,
    code: typeof e.code === "string" ? e.code : undefined,
    type: typeof e.type === "string" ? e.type : undefined,
    requestId:
      (typeof e.request_id === "string" ? e.request_id : undefined) ?? headers["x-kivora-request-id"],
    retryable: typeof e.retryable === "boolean" ? e.retryable : undefined,
    body,
    headers,
  };
  if (status === 400) return new BadRequestError(message, init);
  if (status === 401) return new AuthenticationError(message, init);
  if (status === 402)
    return e.code === "insufficient_balance"
      ? new InsufficientBalanceError(message, init)
      : new BudgetExceededError(message, init);
  if (status === 403) return new PermissionDeniedError(message, init);
  if (status === 404) return new NotFoundError(message, init);
  if (status === 409) return new ConflictError(message, init);
  if (status === 429) return new RateLimitError(message, init);
  if (status >= 500) return new ServerError(message, init);
  return new ApiError(message, init);
}

const NEVER_RETRY = new Set([
  "free_limit_reached",
  "insufficient_balance",
  "budget_exceeded",
  "idempotency_conflict",
]);

export function shouldRetry(err: ApiError): boolean {
  if (err.code && NEVER_RETRY.has(err.code)) return false;
  if (err.retryable !== undefined && err.status !== 408) return err.retryable;
  return [408, 429, 500, 502, 503, 504].includes(err.status);
}

export function retryDelayMs(attempt: number, headers?: Record<string, string>): number {
  const ra = parseRetryAfter(headers?.["retry-after"]);
  if (ra !== undefined) return Math.min(ra, 30) * 1000;
  return Math.min(500 * 2 ** attempt, 8000) * (0.75 + Math.random() * 0.5);
}
