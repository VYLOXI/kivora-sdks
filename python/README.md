# kivora (Python)

Python SDK for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway with a prepaid wallet.
One small dependency (`httpx`), fully typed, sync and async.

```bash
pip install kivora
export KIVORA_API_KEY="kiv_live_..."   # optional: KIVORA_BASE_URL (default https://kivoraai.io/v1)
```

## Quickstart

```python
from kivora import Kivora

client = Kivora()  # reads KIVORA_API_KEY
reply = client.chat.create(
    model="kivora:free",
    messages=[{"role": "user", "content": "Say hello in three languages."}],
)
print(reply.text)
print("cost:", reply.cost_usd, "request:", reply.request_id)
```

Async works the same way: `AsyncKivora`, then `await client.chat.create(...)`.

## Streaming

```python
with client.chat.stream(model="kivora:fast", messages=msgs) as stream:
    for text in stream.text_stream:
        print(text, end="", flush=True)
    final = stream.get_final_completion()  # usage and exact charge
```

The parser accepts the final chunk that has an empty `choices` list and deltas encoded as `[]`.

## Tool calling

```python
import kivora


@kivora.tool(
    description="Weather for a city",
    parameters={"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]},
)
def get_weather(city: str):
    return {"city": city, "temp_c": 29}


run = client.chat.run_tools(model="kivora:auto", messages=msgs, tools=[get_weather])
print(run.text, run.total_cost_usd)
```

Or do it by hand: `completion.tool_calls[0].parse_arguments()` and append
`completion.choices[0].message.to_message()` plus a `{"role": "tool", ...}` message.

## Structured output

```python
data = client.chat.json(model="kivora:auto", messages=msgs)  # JSON mode
data = client.chat.json(model="kivora:auto", messages=msgs, schema={...})  # JSON schema
```

## Routing, idempotency, project

```python
from kivora import Routing

client.chat.create(
    model="deepseek-v3",
    messages=msgs,
    routing=Routing(strategy="cheapest", fallback=True, max_price={"input": 1.0, "output": 2.0}),
    idempotency_key="order-1042-summary",
)
```

## Other endpoints

```python
client.embeddings.create(model="EMBEDDING_MODEL_ID", input=["a", "b"]).vectors
client.images.generate(model="IMAGE_MODEL_ID", prompt="A lighthouse at dawn", n=1).data[0].url
for m in client.models.list():
    print(m.id, m.pricing.input, m.pricing.output)  # USD per 1M tokens
report = client.usage.get(days=30)
print(report.balance_usd, report.charged_usd)
client.account.me()
```

## Retries, timeouts, errors

`max_retries=2` and `timeout=60` by default (override per client or per call). Retries use exponential backoff with
jitter, wait for `Retry-After` on 429, and cover 5xx and connection failures. Billing errors, `free_limit_reached`
and idempotency conflicts are never retried. Pass an `idempotency_key` when you retry after a timeout.

```python
from kivora import InsufficientBalanceError, RateLimitError, APIStatusError

try:
    client.chat.create(model="deepseek-v3", messages=msgs)
except InsufficientBalanceError as e:
    print("add credit", e.request_id)
except RateLimitError as e:
    print("slow down", e.retry_after)
except APIStatusError as e:
    print(e.status, e.code, e.message, e.request_id, e.retryable)
```

Classes: `AuthenticationError`, `InsufficientBalanceError`, `BudgetExceededError`, `PermissionDeniedError`,
`NotFoundError`, `BadRequestError`, `ConflictError`, `RateLimitError`, `ServerError`, `APIConnectionError`,
`APITimeoutError`, `StreamError`. Every response has `.meta` (request id, rate limit headers, attempts).

## Development

```bash
pip install -e ".[dev]"
pytest && ruff check . && ruff format --check . && mypy
```

Tests replay `../fixtures` through a local HTTP server. MIT licensed.
