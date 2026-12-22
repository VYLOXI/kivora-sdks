# kivora (TypeScript / JavaScript)

SDK for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway with a prepaid wallet.
Zero runtime dependencies (uses `fetch`), ESM and CommonJS, full types. Node 18+, Deno, Bun and browsers
(browsers need `dangerouslyAllowBrowser: true`; keep keys on your server).

```bash
npm install kivora
export KIVORA_API_KEY="kiv_live_..."   # optional: KIVORA_BASE_URL (default https://kivoraai.io/v1)
```

## Quickstart

```ts
import { Kivora } from "kivora";

const client = new Kivora(); // reads KIVORA_API_KEY
const reply = await client.chat.create({
  model: "kivora:free",
  messages: [{ role: "user", content: "Say hello in three languages." }],
});
console.log(reply.text, reply.costUsd, reply.requestId);
```

CommonJS: `const { Kivora } = require("kivora");`

Request fields use the API's own names (`max_tokens`, `response_format`, ...). Responses keep the wire fields and add
`text`, `toolCalls`, `costUsd`, `requestId` and `meta` (status, rate limit headers, attempts).

## Streaming

```ts
const stream = await client.chat.stream({ model: "kivora:fast", messages });
for await (const text of stream.textStream()) process.stdout.write(text);
const final = await stream.finalCompletion(); // usage and exact charge
```

The parser accepts the final chunk with an empty `choices` list and deltas sent as `[]`. `stream.abort()` stops it.

## Tool calling

```ts
import { tool } from "kivora";

const getWeather = tool({
  name: "get_weather",
  description: "Weather for a city",
  parameters: { type: "object", properties: { city: { type: "string" } }, required: ["city"] },
  run: ({ city }: { city: string }) => ({ city, temp_c: 29 }),
});
const run = await client.chat.runTools({ model: "kivora:auto", messages, tools: [getWeather] });
console.log(run.text, run.totalCostUsd);
```

By hand: read `completion.toolCalls`, push the assistant message and `{ role: "tool", tool_call_id, content }`.

## Structured output

```ts
const data = await client.chat.json<{ city: string }>({ model: "kivora:auto", messages });          // JSON mode
const typed = await client.chat.json({ model: "kivora:auto", messages, schema: { type: "object" } }); // JSON schema
```

## Routing, idempotency, project

```ts
await client.chat.create(
  { model: "deepseek-v3", messages, routing: { strategy: "cheapest", fallback: true, max_price: { input: 1, output: 2 } } },
  { idempotencyKey: "order-1042-summary", timeout: 30_000, maxRetries: 3 },
);
```

## Other endpoints

```ts
await client.embeddings.create({ model: "EMBEDDING_MODEL_ID", input: ["a", "b"] }); // .vectors
await client.images.generate({ model: "IMAGE_MODEL_ID", prompt: "A lighthouse at dawn", n: 1 });
await client.models.list(); // id, capabilities, pricing.input / pricing.output (USD per 1M tokens), isFree
await client.usage.get(30); // .balanceUsd, .charged_usd, .by_model
await client.account.me();
```

## Retries, timeouts, errors

Defaults: `maxRetries: 2`, `timeout: 60000`. Retries use exponential backoff with jitter, wait for `Retry-After`
on 429, and cover 5xx and network failures. Billing errors, `free_limit_reached` and idempotency conflicts are never
retried. Send an `idempotencyKey` when you retry after a timeout.

```ts
import { InsufficientBalanceError, RateLimitError, ApiError } from "kivora";
try {
  await client.chat.create({ model: "deepseek-v3", messages });
} catch (e) {
  if (e instanceof InsufficientBalanceError) console.log("add credit", e.requestId);
  else if (e instanceof RateLimitError) console.log("retry in", e.retryAfter);
  else if (e instanceof ApiError) console.log(e.status, e.code, e.message, e.retryable);
  else throw e;
}
```

Classes: `AuthenticationError`, `InsufficientBalanceError`, `BudgetExceededError`, `PermissionDeniedError`,
`NotFoundError`, `BadRequestError`, `ConflictError`, `RateLimitError`, `ServerError`, `ConnectionError`,
`TimeoutError`, `StreamError`.

## Development

```bash
npm install && npm test && npm run lint && npm run build
```

Tests replay `../fixtures` through a local HTTP server. MIT licensed.
