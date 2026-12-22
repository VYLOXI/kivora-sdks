mod mock;
use kivora::{ChatRequest, Client, ErrorKind, Message, Routing, ToolSet};
use mock::Mock;
use serde_json::{json, Value};

async fn setup() -> (Mock, Client) {
    let m = Mock::start().await;
    let c = Client::builder().api_key("kiv_live_test").base_url(&m.base_url).max_retries(2).build().unwrap();
    (m, c)
}

fn req() -> ChatRequest {
    ChatRequest::new("kivora:free").message(Message::user("Say hello in three languages."))
}

#[tokio::test]
async fn success_with_metadata() {
    let (m, c) = setup().await;
    let r = c.chat().create(req().max_tokens(50)).await.unwrap();
    assert_eq!(r.text(), "Hello, Bonjour, Hola.");
    assert!((r.cost_usd().unwrap() - 0.000041).abs() < 1e-12);
    assert_eq!(r.request_id(), Some("req_8f2c"));
    assert_eq!(r.meta.rate_limit.limit, Some(60));
    assert_eq!(r.meta.rate_limit.remaining, Some(59));
    assert_eq!(r.usage.as_ref().unwrap().total_tokens, 23);
    let rq = &m.requests()[0];
    assert_eq!(rq.header("authorization"), Some("Bearer kiv_live_test"));
    assert_eq!(rq.body["max_tokens"], 50);
    assert!(rq.body.get("temperature").is_none());
    assert!(rq.header("user-agent").unwrap().starts_with("kivora-rust/"));
}

#[tokio::test]
async fn routing_idempotency_project() {
    let (m, c) = setup().await;
    c.chat()
        .create(
            req()
                .routing(Routing::strategy("cheapest").fallback(true).max_price(1.0, 2.0))
                .idempotency_key("order-1")
                .project("proj_1"),
        )
        .await
        .unwrap();
    let rq = &m.requests()[0];
    assert_eq!(rq.body["routing"], json!({"strategy": "cheapest", "fallback": true, "max_price": {"input": 1.0, "output": 2.0}}));
    assert_eq!(rq.header("idempotency-key"), Some("order-1"));
    assert_eq!(rq.header("x-kivora-project"), Some("proj_1"));
}

#[tokio::test]
async fn streaming_with_empty_delta_and_empty_choices() {
    let (m, c) = setup().await;
    m.queue(200, "chat_stream.sse", &[]);
    let mut s = c.chat().stream(req()).await.unwrap();
    let mut text = String::new();
    while let Some(chunk) = s.next().await {
        text.push_str(&chunk.unwrap().text());
    }
    assert_eq!(text, "Hello");
    let f = s.into_completion().await.unwrap();
    assert_eq!(f.text(), "Hello");
    assert_eq!(f.finish_reason(), Some("stop"));
    assert_eq!(f.usage.unwrap().total_tokens, 7);
    assert!((f.kivora.unwrap().charge().unwrap() - 0.000012).abs() < 1e-12);
    assert_eq!(m.requests()[0].body["stream"], true);
}

#[tokio::test]
async fn streamed_tool_call_is_assembled() {
    let (m, c) = setup().await;
    m.queue(200, "chat_stream_tool.sse", &[]);
    let f = c.chat().stream(req()).await.unwrap().into_completion().await.unwrap();
    let call = &f.tool_calls()[0];
    assert_eq!(call.function.name, "get_weather");
    assert_eq!(call.arguments::<Value>().unwrap(), json!({"city": "Douala"}));
    assert_eq!(f.finish_reason(), Some("tool_calls"));
}

#[tokio::test]
async fn tool_loop() {
    let (m, c) = setup().await;
    m.queue(200, "chat_tool_call.json", &[]);
    m.queue(200, "chat_tool_final.json", &[]);
    let tools = ToolSet::new().tool(
        "get_weather",
        "Weather for a city",
        json!({"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]}),
        |args| async move { Ok(json!({"city": args["city"], "temp_c": 29})) },
    );
    let run = c.chat().run_tools(req(), &tools, 5).await.unwrap();
    assert_eq!(run.completion.text(), "It is 29 C and cloudy in Douala.");
    assert_eq!(run.rounds, 2);
    assert!((run.total_cost_usd - 0.00008).abs() < 1e-12);
    let rs = m.requests();
    assert_eq!(rs[0].body["tools"][0]["function"]["name"], "get_weather");
    let last = rs[1].body["messages"].as_array().unwrap().last().unwrap().clone();
    assert_eq!(last["role"], "tool");
    assert_eq!(last["tool_call_id"], "call_1");
    assert!(last["content"].as_str().unwrap().contains("29"));
}

#[tokio::test]
async fn json_mode_and_cached_flag() {
    #[derive(serde::Deserialize)]
    struct Place {
        city: String,
    }
    let (m, c) = setup().await;
    m.queue(200, "chat_json.json", &[]);
    let p: Place = c.chat().json(req()).await.unwrap();
    assert_eq!(p.city, "Paris");
    assert_eq!(m.requests()[0].body["response_format"], json!({"type": "json_object"}));
    m.queue(200, "chat_json.json", &[]);
    assert!(c.chat().create(req()).await.unwrap().kivora.unwrap().cached);
}

#[tokio::test]
async fn retries_429_with_retry_after_then_succeeds() {
    let (m, c) = setup().await;
    m.queue(429, "error_429.json", &[("Retry-After", "0")]);
    let r = c.chat().create(req()).await.unwrap();
    assert_eq!(r.meta.attempts, 2);
    assert_eq!(m.requests().len(), 2);
}

#[tokio::test]
async fn retries_503_twice() {
    let (m, c) = setup().await;
    m.queue(503, "error_503.json", &[("Retry-After", "0")]);
    m.queue(503, "error_503.json", &[("Retry-After", "0")]);
    assert_eq!(c.chat().create(req()).await.unwrap().meta.attempts, 3);
}

#[tokio::test]
async fn retries_exhausted() {
    let (m, c) = setup().await;
    for _ in 0..3 {
        m.queue(503, "error_503.json", &[("Retry-After", "0")]);
    }
    let e = c.chat().create(req()).await.unwrap_err();
    assert_eq!(e.kind(), Some(ErrorKind::Server));
    assert_eq!(e.request_id(), Some("req_e503"));
    assert_eq!(m.requests().len(), 3);
}

#[tokio::test]
async fn typed_errors_are_not_retried() {
    for (status, fx, kind, code) in [
        (401, "error_401.json", ErrorKind::Authentication, "invalid_api_key"),
        (400, "error_400.json", ErrorKind::BadRequest, "invalid_request"),
        (402, "error_402.json", ErrorKind::InsufficientBalance, "insufficient_balance"),
        (409, "error_409.json", ErrorKind::Conflict, "idempotency_conflict"),
    ] {
        let (m, c) = setup().await;
        m.queue(status, fx, &[]);
        let e = c.chat().create(req()).await.unwrap_err();
        let api = e.api().unwrap();
        assert_eq!(api.kind, kind);
        assert_eq!(api.code.as_deref(), Some(code));
        assert_eq!(api.status, status);
        assert!(api.request_id.is_some());
        assert_eq!(m.requests().len(), 1);
    }
}

#[tokio::test]
async fn insufficient_balance_helpers() {
    let (m, c) = setup().await;
    m.queue(402, "error_402.json", &[]);
    let e = c.chat().create(req()).await.unwrap_err();
    assert!(e.is_insufficient_balance());
    assert!(e.to_string().contains("wallet balance is too low"));
}

#[tokio::test]
async fn models_usage_embeddings_images_account() {
    let (_m, c) = setup().await;
    let models = c.models().list(Some("language")).await.unwrap();
    assert_eq!(models.iter().map(|m| m.id.as_str()).collect::<Vec<_>>(), ["deepseek-v3", "free-model"]);
    assert!(models[0].capabilities().tools);
    assert!((models[0].estimate_cost(1_000_000, 1_000_000) - 1.5).abs() < 1e-9);
    assert!(models[1].is_free());
    let u = c.usage().get(7).await.unwrap();
    assert_eq!(u.balance_usd(), 18.5);
    assert_eq!(u.requests, 1840);
    assert_eq!(c.usage().balance().await.unwrap(), 18.5);
    let e = c.embeddings().create("embed-1", &["a", "b"]).await.unwrap();
    assert_eq!(e.vectors()[1], &[1.0, 0.0, -1.0]);
    assert!((e.cost_usd().unwrap() - 1e-6).abs() < 1e-12);
    let i = c.images().generate("img-1", "a lighthouse", Some(1)).await.unwrap();
    assert!(i.data[0].url.as_deref().unwrap().ends_with("img1.png"));
    assert_eq!(c.account().await.unwrap().organization.as_deref(), Some("Acme"));
}

#[tokio::test]
async fn connection_error_and_missing_key() {
    let c = Client::builder().api_key("k").base_url("http://127.0.0.1:1/v1").max_retries(0).build().unwrap();
    assert!(matches!(c.models().list(None).await.unwrap_err(), kivora::Error::Connection(_)));
    std::env::remove_var("KIVORA_API_KEY");
    assert!(matches!(Client::from_env().err().unwrap(), kivora::Error::MissingApiKey));
}
