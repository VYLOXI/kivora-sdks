import { afterAll, beforeAll, beforeEach, describe, expect, it } from "vitest";
import {
  AuthenticationError,
  BadRequestError,
  ConflictError,
  ConnectionError,
  InsufficientBalanceError,
  Kivora,
  MissingApiKeyError,
  RateLimitError,
  ServerError,
  StreamError,
  parseChunk,
  tool,
} from "../src";
import { Mock } from "./mock";

const mock = new Mock();
const MSGS = [{ role: "user" as const, content: "Say hello in three languages." }];
let client: Kivora;

beforeAll(() => mock.start());
afterAll(() => mock.stop());
beforeEach(() => {
  mock.script = [];
  mock.requests = [];
  client = new Kivora({ apiKey: "kiv_live_test", baseURL: mock.baseURL, maxRetries: 2 });
});

describe("chat", () => {
  it("returns text, cost, request id and rate limit headers", async () => {
    const r = await client.chat.create({ model: "kivora:free", messages: MSGS, max_tokens: 50 });
    expect(r.text).toBe("Hello, Bonjour, Hola.");
    expect(r.costUsd).toBeCloseTo(0.000041);
    expect(r.requestId).toBe("req_8f2c");
    expect(r.meta.rateLimit).toMatchObject({ limit: 60, remaining: 59 });
    expect(r.usage?.total_tokens).toBe(23);
    const req = mock.requests[0]!;
    expect(req.headers.authorization).toBe("Bearer kiv_live_test");
    expect(req.body.max_tokens).toBe(50);
    expect(String(req.headers["user-agent"])).toMatch(/^kivora-js\//);
  });

  it("sends routing, idempotency key and project", async () => {
    await client.chat.create(
      {
        model: "deepseek-v3",
        messages: MSGS,
        routing: { strategy: "cheapest", fallback: true, max_price: { input: 1, output: 2 } },
      },
      { idempotencyKey: "order-1", project: "proj_1" },
    );
    const r = mock.requests[0]!;
    expect(r.body.routing).toEqual({
      strategy: "cheapest",
      fallback: true,
      max_price: { input: 1, output: 2 },
    });
    expect(r.headers["idempotency-key"]).toBe("order-1");
    expect(r.headers["x-kivora-project"]).toBe("proj_1");
  });

  it("streams text and survives empty delta and empty choices", async () => {
    mock.queue(200, "chat_stream.sse");
    const s = await client.chat.stream({ model: "kivora:fast", messages: MSGS });
    const parts: string[] = [];
    for await (const t of s.textStream()) parts.push(t);
    expect(parts.join("")).toBe("Hello");
    const final = await s.finalCompletion();
    expect(final.text).toBe("Hello");
    expect(final.choices[0]?.finish_reason).toBe("stop");
    expect(final.usage?.total_tokens).toBe(7);
    expect(final.costUsd).toBeCloseTo(0.000012);
    expect(mock.requests[0]!.body.stream).toBe(true);
  });

  it("finalCompletion alone reads the stream", async () => {
    mock.queue(200, "chat_stream.sse");
    const s = await client.chat.stream({ model: "m", messages: MSGS });
    expect((await s.finalCompletion()).text).toBe("Hello");
  });

  it("assembles a streamed tool call", async () => {
    mock.queue(200, "chat_stream_tool.sse");
    const s = await client.chat.stream({ model: "deepseek-v3", messages: MSGS });
    const f = await s.finalCompletion();
    expect(f.toolCalls[0]?.function).toEqual({ name: "get_weather", arguments: '{"city":"Douala"}' });
    expect(f.choices[0]?.finish_reason).toBe("tool_calls");
  });

  it("runs the tool loop", async () => {
    mock.queue(200, "chat_tool_call.json");
    mock.queue(200, "chat_tool_final.json");
    const getWeather = tool({
      name: "get_weather",
      description: "Weather for a city",
      parameters: { type: "object", properties: { city: { type: "string" } }, required: ["city"] },
      run: ({ city }: { city: string }) => ({ city, temp_c: 29 }),
    });
    const run = await client.chat.runTools({ model: "kivora:auto", messages: MSGS, tools: [getWeather] });
    expect(run.text).toBe("It is 29 C and cloudy in Douala.");
    expect(run.rounds).toBe(2);
    expect(run.totalCostUsd).toBeCloseTo(0.00008);
    expect(mock.requests[0]!.body.tools[0].function.name).toBe("get_weather");
    const last = mock.requests[1]!.body.messages.at(-1);
    expect(last).toMatchObject({ role: "tool", tool_call_id: "call_1" });
    expect(last.content).toContain("29");
  });

  it("parses JSON mode", async () => {
    mock.queue(200, "chat_json.json");
    const data = await client.chat.json<{ city: string }>({ model: "kivora:auto", messages: MSGS });
    expect(data.city).toBe("Paris");
    expect(mock.requests[0]!.body.response_format).toEqual({ type: "json_object" });
  });

  it("exposes the cached flag", async () => {
    mock.queue(200, "chat_json.json");
    expect((await client.chat.create({ model: "m", messages: MSGS })).kivora?.cached).toBe(true);
  });
});

describe("retries and errors", () => {
  const fast = () => new Kivora({ apiKey: "k", baseURL: mock.baseURL, maxRetries: 2 });

  it("retries 429 honouring Retry-After", async () => {
    mock.queue(429, "error_429.json", { "Retry-After": "0" });
    const r = await fast().chat.create({ model: "m", messages: MSGS });
    expect(r.meta.attempts).toBe(2);
  });

  it("retries 503 twice then succeeds", async () => {
    mock.queue(503, "error_503.json", { "Retry-After": "0" });
    mock.queue(503, "error_503.json", { "Retry-After": "0" });
    expect((await fast().chat.create({ model: "m", messages: MSGS })).meta.attempts).toBe(3);
  });

  it("raises ServerError when retries run out", async () => {
    for (let i = 0; i < 3; i++) mock.queue(503, "error_503.json", { "Retry-After": "0" });
    const e = await fast()
      .chat.create({ model: "m", messages: MSGS })
      .catch((x) => x);
    expect(e).toBeInstanceOf(ServerError);
    expect(e.retryable).toBe(true);
    expect(e.requestId).toBe("req_e503");
    expect(mock.requests).toHaveLength(3);
  });

  it("RateLimitError exposes retryAfter", async () => {
    for (let i = 0; i < 3; i++) mock.queue(429, "error_429.json", { "Retry-After": "0" });
    const e = await fast()
      .chat.create({ model: "m", messages: MSGS })
      .catch((x) => x);
    expect(e).toBeInstanceOf(RateLimitError);
    expect(e.retryAfter).toBe(0);
  });

  it.each([
    [401, "error_401.json", AuthenticationError, "invalid_api_key"],
    [400, "error_400.json", BadRequestError, "invalid_request"],
    [402, "error_402.json", InsufficientBalanceError, "insufficient_balance"],
    [409, "error_409.json", ConflictError, "idempotency_conflict"],
  ])("maps %i to a typed error without retrying", async (status, fx, cls, code) => {
    mock.queue(status, fx);
    const e = await client.chat.create({ model: "m", messages: MSGS }).catch((x) => x);
    expect(e).toBeInstanceOf(cls);
    expect(e.code).toBe(code);
    expect(e.status).toBe(status);
    expect(e.requestId).toBeTruthy();
    expect(mock.requests).toHaveLength(1);
  });

  it("insufficient balance carries the plain message", async () => {
    mock.queue(402, "error_402.json");
    await expect(client.chat.create({ model: "m", messages: MSGS })).rejects.toThrow(
      /wallet balance is too low/,
    );
  });

  it("raises ConnectionError when nothing listens", async () => {
    const c = new Kivora({ apiKey: "k", baseURL: "http://127.0.0.1:1/v1", maxRetries: 0 });
    await expect(c.models.list()).rejects.toBeInstanceOf(ConnectionError);
  });

  it("stream error event becomes StreamError", () => {
    expect(() => parseChunk('{"error":{"message":"boom","code":"upstream_error"}}')).toThrow(StreamError);
    expect(parseChunk("[DONE]")).toBeNull();
  });

  it("fails fast without an api key", () => {
    const saved = process.env.KIVORA_API_KEY;
    delete process.env.KIVORA_API_KEY;
    expect(() => new Kivora()).toThrow(MissingApiKeyError);
    if (saved) process.env.KIVORA_API_KEY = saved;
  });
});

describe("other endpoints", () => {
  it("lists models with prices", async () => {
    const models = await client.models.list({ category: "language" });
    expect(models.map((m) => m.id)).toEqual(["deepseek-v3", "free-model"]);
    expect(models[0]!.pricing.input).toBe(0.4);
    expect(models[0]!.capabilities.tools).toBe(true);
    expect(models[1]!.isFree).toBe(true);
    expect(mock.requests[0]!.path).toBe("/v1/models");
  });

  it("reads usage and balance", async () => {
    const u = await client.usage.get(7);
    expect(u.balanceUsd).toBe(18.5);
    expect(u.requests).toBe(1840);
    expect(await client.usage.balance()).toBe(18.5);
  });

  it("embeddings, images, account", async () => {
    const e = await client.embeddings.create({ model: "embed-1", input: ["a", "b"] });
    expect(e.vectors[1]).toEqual([1, 0, -1]);
    expect(e.costUsd).toBeCloseTo(1e-6);
    const i = await client.images.generate({ model: "img-1", prompt: "a lighthouse", n: 1 });
    expect(i.data[0]?.url).toMatch(/img1\.png$/);
    expect(i.costUsd).toBeCloseTo(0.04);
    expect((await client.account.me()).organization).toBe("Acme");
  });

  it("reads KIVORA_BASE_URL from the environment", async () => {
    process.env.KIVORA_API_KEY = "kiv_live_env";
    process.env.KIVORA_BASE_URL = mock.baseURL + "/";
    const c = new Kivora();
    await c.chat.create({ model: "m", messages: MSGS });
    expect(mock.requests[0]!.headers.authorization).toBe("Bearer kiv_live_env");
    delete process.env.KIVORA_API_KEY;
    delete process.env.KIVORA_BASE_URL;
  });
});
