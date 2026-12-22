# kivora (Rust)

Async Rust SDK for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway with a prepaid wallet.
Built on `reqwest` (rustls) and `serde`.

```toml
[dependencies]
kivora = "0.1"
tokio = { version = "1", features = ["macros", "rt-multi-thread"] }
```

```bash
export KIVORA_API_KEY="kiv_live_..."   # optional: KIVORA_BASE_URL (default https://kivoraai.io/v1)
```

## Quickstart

```rust
use kivora::{ChatRequest, Client, Message};

#[tokio::main]
async fn main() -> kivora::Result<()> {
    let client = Client::from_env()?;
    let reply = client
        .chat()
        .create(ChatRequest::new("kivora:free").message(Message::user("Say hello in three languages.")))
        .await?;
    println!("{} (cost {:?} USD, request {:?})", reply.text(), reply.cost_usd(), reply.request_id());
    Ok(())
}
```

## Streaming

```rust
let mut stream = client.chat().stream(ChatRequest::new("kivora:fast").message(Message::user("Haiku?"))).await?;
while let Some(chunk) = stream.next().await {
    print!("{}", chunk?.text());
}
let done = stream.into_completion().await?; // usage and exact charge
```

The parser accepts the final chunk with an empty `choices` list and deltas sent as `[]`.

## Tool calling

```rust
let tools = ToolSet::new().tool(
    "get_weather", "Weather for a city",
    json!({"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]}),
    |args| async move { Ok(json!({"city": args["city"], "temp_c": 29})) },
);
let run = client.chat().run_tools(req, &tools, 5).await?;
println!("{}", run.completion.text());
```

By hand: `completion.tool_calls()`, `call.arguments::<T>()`, push `completion.message()` and `Message::tool_result(id, content)`.

## Structured output

```rust
let place: Place = client.chat().json(req).await?;            // JSON mode
let req = req.json_schema("place", schema);                    // JSON schema
```

## Routing, idempotency, project, timeouts

```rust
let req = ChatRequest::new("deepseek-v3")
    .message(Message::user("Hello"))
    .routing(Routing::strategy("cheapest").fallback(true).max_price(1.0, 2.0))
    .idempotency_key("order-1042-summary")
    .timeout(std::time::Duration::from_secs(30))
    .max_retries(3);
```

## Other endpoints

```rust
client.embeddings().create("EMBEDDING_MODEL_ID", &["a", "b"]).await?;   // .vectors()
client.images().generate("IMAGE_MODEL_ID", "A lighthouse at dawn", Some(1)).await?;
client.models().list(None).await?;                                       // pricing.input / output, capabilities()
client.usage().get(30).await?;                                           // .balance_usd()
client.account().await?;
```

## Retries and errors

Defaults: 2 retries, 60 s timeout. Exponential backoff with jitter, `Retry-After` honoured on 429, 5xx and network
errors retried. Billing errors, `free_limit_reached` and idempotency conflicts are never retried.

```rust
match client.chat().create(req).await {
    Ok(r) => println!("{}", r.text()),
    Err(e) if e.is_insufficient_balance() => eprintln!("add credit (request {:?})", e.request_id()),
    Err(e) => match e.kind() {
        Some(ErrorKind::RateLimit) => eprintln!("slow down: {}", e.api().unwrap().retry_after().is_some()),
        _ => eprintln!("{e}"),
    },
}
```

`ErrorKind`: `BadRequest`, `Authentication`, `InsufficientBalance`, `BudgetExceeded`, `PermissionDenied`, `NotFound`,
`Conflict`, `RateLimit`, `Server`. `Error` also has `Connection`, `Timeout`, `Stream`, `Decode`, `MissingApiKey`.

## Development

```bash
cargo test && cargo clippy --all-targets -- -D warnings && cargo fmt --check
```

Tests replay `../fixtures` through a local HTTP server. MIT licensed.
