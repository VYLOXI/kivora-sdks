use reqwest::Method;
use serde::Serialize;
use serde_json::{json, Map, Value};
use std::collections::HashMap;
use std::sync::Arc;
use std::time::Duration;

use crate::error::{backoff, ApiError, Error, Result};
use crate::stream::ChatStream;
use crate::tools::ToolSet;
use crate::types::*;
use crate::{DEFAULT_BASE_URL, VERSION};

/// Per request overrides.
#[derive(Debug, Clone, Default)]
pub struct RequestOptions {
    /// A repeated key is never executed or charged twice.
    pub idempotency_key: Option<String>,
    pub project: Option<String>,
    pub timeout: Option<Duration>,
    pub max_retries: Option<u32>,
    pub headers: Vec<(String, String)>,
}

/// Builder for a chat completion request.
#[derive(Debug, Clone, Default, Serialize)]
pub struct ChatRequest {
    pub model: String,
    pub messages: Vec<Message>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub temperature: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub top_p: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub max_tokens: Option<u32>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub stop: Option<Value>,
    #[serde(skip_serializing_if = "Vec::is_empty")]
    pub tools: Vec<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub tool_choice: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub response_format: Option<Value>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub routing: Option<Routing>,
    #[serde(skip_serializing_if = "std::ops::Not::not")]
    stream: bool,
    #[serde(skip_serializing_if = "Option::is_none")]
    stream_options: Option<Value>,
    #[serde(flatten)]
    pub extra: Map<String, Value>,
    #[serde(skip)]
    pub options: RequestOptions,
}

impl ChatRequest {
    pub fn new(model: impl Into<String>) -> Self {
        ChatRequest { model: model.into(), ..Default::default() }
    }
    pub fn message(mut self, m: Message) -> Self {
        self.messages.push(m);
        self
    }
    pub fn messages(mut self, ms: impl IntoIterator<Item = Message>) -> Self {
        self.messages.extend(ms);
        self
    }
    pub fn temperature(mut self, t: f64) -> Self {
        self.temperature = Some(t);
        self
    }
    pub fn top_p(mut self, t: f64) -> Self {
        self.top_p = Some(t);
        self
    }
    pub fn max_tokens(mut self, n: u32) -> Self {
        self.max_tokens = Some(n);
        self
    }
    pub fn stop(mut self, s: impl IntoIterator<Item = impl Into<String>>) -> Self {
        self.stop = Some(Value::Array(s.into_iter().map(|x| Value::String(x.into())).collect()));
        self
    }
    /// Raw tool specs (see [`ToolSet::specs`]).
    pub fn tools(mut self, t: Vec<Value>) -> Self {
        self.tools = t;
        self
    }
    pub fn tool_choice(mut self, c: Value) -> Self {
        self.tool_choice = Some(c);
        self
    }
    /// JSON mode.
    pub fn json_mode(mut self) -> Self {
        self.response_format = Some(json!({"type": "json_object"}));
        self
    }
    /// Ask for output matching a JSON schema (the model must support it).
    pub fn json_schema(mut self, name: &str, schema: Value) -> Self {
        self.response_format = Some(json!({"type": "json_schema", "json_schema": {"name": name, "schema": schema, "strict": true}}));
        self
    }
    pub fn routing(mut self, r: Routing) -> Self {
        self.routing = Some(r);
        self
    }
    /// Any other body field.
    pub fn extra(mut self, key: &str, value: Value) -> Self {
        self.extra.insert(key.into(), value);
        self
    }
    pub fn idempotency_key(mut self, k: impl Into<String>) -> Self {
        self.options.idempotency_key = Some(k.into());
        self
    }
    pub fn project(mut self, p: impl Into<String>) -> Self {
        self.options.project = Some(p.into());
        self
    }
    pub fn timeout(mut self, d: Duration) -> Self {
        self.options.timeout = Some(d);
        self
    }
    pub fn max_retries(mut self, n: u32) -> Self {
        self.options.max_retries = Some(n);
        self
    }
}

/// Builds a [`Client`].
#[derive(Debug, Clone)]
pub struct ClientBuilder {
    api_key: Option<String>,
    base_url: Option<String>,
    timeout: Duration,
    max_retries: u32,
    project: Option<String>,
}

impl ClientBuilder {
    pub fn api_key(mut self, k: impl Into<String>) -> Self {
        self.api_key = Some(k.into());
        self
    }
    pub fn base_url(mut self, u: impl Into<String>) -> Self {
        self.base_url = Some(u.into());
        self
    }
    pub fn timeout(mut self, d: Duration) -> Self {
        self.timeout = d;
        self
    }
    pub fn max_retries(mut self, n: u32) -> Self {
        self.max_retries = n;
        self
    }
    pub fn project(mut self, p: impl Into<String>) -> Self {
        self.project = Some(p.into());
        self
    }
    pub fn build(self) -> Result<Client> {
        let key = self.api_key.or_else(|| std::env::var("KIVORA_API_KEY").ok()).filter(|k| !k.is_empty()).ok_or(Error::MissingApiKey)?;
        let base = self
            .base_url
            .or_else(|| std::env::var("KIVORA_BASE_URL").ok())
            .filter(|u| !u.is_empty())
            .unwrap_or_else(|| DEFAULT_BASE_URL.to_owned());
        let http = reqwest::Client::builder().user_agent(format!("kivora-rust/{VERSION}")).build().map_err(|e| Error::Connection(e.to_string()))?;
        Ok(Client {
            inner: Arc::new(Inner {
                http,
                api_key: key,
                base_url: base.trim_end_matches('/').to_owned(),
                timeout: self.timeout,
                max_retries: self.max_retries,
                project: self.project,
            }),
        })
    }
}

struct Inner {
    http: reqwest::Client,
    api_key: String,
    base_url: String,
    timeout: Duration,
    max_retries: u32,
    project: Option<String>,
}

/// The Kivora client. Cheap to clone.
#[derive(Clone)]
pub struct Client {
    inner: Arc<Inner>,
}

impl Client {
    pub fn builder() -> ClientBuilder {
        ClientBuilder { api_key: None, base_url: None, timeout: Duration::from_secs(60), max_retries: 2, project: None }
    }
    /// Reads `KIVORA_API_KEY` and optionally `KIVORA_BASE_URL`.
    pub fn from_env() -> Result<Client> {
        Self::builder().build()
    }
    pub fn new(api_key: impl Into<String>) -> Result<Client> {
        Self::builder().api_key(api_key).build()
    }
    pub fn base_url(&self) -> &str {
        &self.inner.base_url
    }
    pub fn chat(&self) -> Chat<'_> {
        Chat { c: self }
    }
    pub fn embeddings(&self) -> Embeddings<'_> {
        Embeddings { c: self }
    }
    pub fn images(&self) -> Images<'_> {
        Images { c: self }
    }
    pub fn models(&self) -> Models<'_> {
        Models { c: self }
    }
    pub fn usage(&self) -> UsageApi<'_> {
        UsageApi { c: self }
    }
    pub async fn account(&self) -> Result<Account> {
        let (v, _) = self.json(Method::GET, "/me", None, &RequestOptions::default()).await?;
        serde_json::from_value(v).map_err(|e| Error::Decode(e.to_string()))
    }

    async fn send(&self, method: Method, path: &str, body: Option<&Value>, o: &RequestOptions) -> Result<(reqwest::Response, ResponseMeta)> {
        let i = &*self.inner;
        let retries = o.max_retries.unwrap_or(i.max_retries);
        let timeout = o.timeout.unwrap_or(i.timeout);
        for attempt in 0..=retries {
            let mut rb = i.http.request(method.clone(), format!("{}{}", i.base_url, path)).bearer_auth(&i.api_key);
            if let Some(p) = o.project.as_ref().or(i.project.as_ref()) {
                rb = rb.header("X-Kivora-Project", p);
            }
            if let Some(k) = &o.idempotency_key {
                rb = rb.header("Idempotency-Key", k);
            }
            for (k, v) in &o.headers {
                rb = rb.header(k, v);
            }
            if let Some(b) = body {
                rb = rb.json(b);
            }
            let res = match tokio::time::timeout(timeout, rb.send()).await {
                Err(_) => {
                    if attempt < retries {
                        tokio::time::sleep(backoff(attempt, None)).await;
                        continue;
                    }
                    return Err(Error::Timeout);
                }
                Ok(Err(e)) => {
                    if attempt < retries {
                        tokio::time::sleep(backoff(attempt, None)).await;
                        continue;
                    }
                    return Err(if e.is_timeout() { Error::Timeout } else { Error::Connection(e.to_string()) });
                }
                Ok(Ok(r)) => r,
            };
            let status = res.status().as_u16();
            let headers: HashMap<String, String> =
                res.headers().iter().filter_map(|(k, v)| v.to_str().ok().map(|v| (k.as_str().to_lowercase(), v.to_owned()))).collect();
            if res.status().is_success() {
                let meta = ResponseMeta {
                    status,
                    request_id: headers.get("x-kivora-request-id").cloned(),
                    rate_limit: RateLimit::from_headers(&headers),
                    attempts: attempt + 1,
                    headers,
                };
                return Ok((res, meta));
            }
            let text = res.text().await.unwrap_or_default();
            let parsed = serde_json::from_str::<Value>(&text).unwrap_or(Value::Null);
            let err = ApiError::from_response(status, parsed, &text, headers);
            if attempt < retries && err.should_retry() {
                tokio::time::sleep(backoff(attempt, err.retry_after())).await;
                continue;
            }
            return Err(Error::Api(err));
        }
        unreachable!("loop returns on the last attempt")
    }

    async fn json(&self, method: Method, path: &str, body: Option<&Value>, o: &RequestOptions) -> Result<(Value, ResponseMeta)> {
        let (res, meta) = self.send(method, path, body, o).await?;
        let timeout = o.timeout.unwrap_or(self.inner.timeout);
        let text = tokio::time::timeout(timeout, res.text())
            .await
            .map_err(|_| Error::Timeout)?
            .map_err(|e| Error::Connection(e.to_string()))?;
        let v = serde_json::from_str(&text).map_err(|e| Error::Decode(e.to_string()))?;
        Ok((v, meta))
    }
}

fn decode<T: serde::de::DeserializeOwned>(v: Value) -> Result<T> {
    serde_json::from_value(v).map_err(|e| Error::Decode(e.to_string()))
}

pub struct Chat<'a> {
    c: &'a Client,
}

/// Result of [`Chat::run_tools`].
#[derive(Debug)]
pub struct ToolRun {
    pub completion: ChatCompletion,
    pub messages: Vec<Message>,
    pub rounds: usize,
    pub total_cost_usd: f64,
}

impl Chat<'_> {
    pub async fn create(&self, req: ChatRequest) -> Result<ChatCompletion> {
        let body = serde_json::to_value(&req).map_err(|e| Error::Decode(e.to_string()))?;
        let (v, meta) = self.c.json(Method::POST, "/chat/completions", Some(&body), &req.options).await?;
        let mut out: ChatCompletion = decode(v)?;
        out.meta = meta;
        Ok(out)
    }

    /// Stream a completion. Loop on [`ChatStream::next`], then call `into_completion` for usage and charge.
    pub async fn stream(&self, mut req: ChatRequest) -> Result<ChatStream> {
        req.stream = true;
        req.stream_options.get_or_insert(json!({"include_usage": true}));
        let body = serde_json::to_value(&req).map_err(|e| Error::Decode(e.to_string()))?;
        let (res, meta) = self.c.send(Method::POST, "/chat/completions", Some(&body), &req.options).await?;
        Ok(ChatStream::new(res, meta))
    }

    /// JSON mode, parsed into `T`.
    pub async fn json<T: serde::de::DeserializeOwned>(&self, req: ChatRequest) -> Result<T> {
        self.create(req.json_mode()).await?.parse_json()
    }

    /// Run the call/answer loop: execute the tools the model asks for until it answers.
    pub async fn run_tools(&self, req: ChatRequest, tools: &ToolSet, max_rounds: usize) -> Result<ToolRun> {
        let mut req = req.tools(tools.specs());
        let mut total = 0.0;
        for round in 1..=max_rounds {
            let c = self.create(req.clone()).await?;
            total += c.cost_usd().unwrap_or(0.0);
            if c.tool_calls().is_empty() {
                return Ok(ToolRun { completion: c, messages: req.messages, rounds: round, total_cost_usd: total });
            }
            req.messages.push(c.message());
            for call in c.tool_calls() {
                let out = match call.arguments::<Value>() {
                    Ok(args) => tools.call(&call.function.name, args).await,
                    Err(e) => json!({"error": format!("invalid arguments: {e}")}),
                };
                let content = if let Value::String(s) = out { s } else { out.to_string() };
                req.messages.push(Message::tool_result(call.id.clone(), content));
            }
        }
        Err(Error::ToolLoop(max_rounds))
    }
}

pub struct Embeddings<'a> {
    c: &'a Client,
}

impl Embeddings<'_> {
    pub async fn create(&self, model: &str, input: &[&str]) -> Result<EmbeddingResponse> {
        self.create_with(model, input, &RequestOptions::default()).await
    }
    pub async fn create_with(&self, model: &str, input: &[&str], o: &RequestOptions) -> Result<EmbeddingResponse> {
        let body = json!({"model": model, "input": input});
        let (v, meta) = self.c.json(Method::POST, "/embeddings", Some(&body), o).await?;
        let mut out: EmbeddingResponse = decode(v)?;
        out.meta = meta;
        Ok(out)
    }
}

pub struct Images<'a> {
    c: &'a Client,
}

impl Images<'_> {
    pub async fn generate(&self, model: &str, prompt: &str, n: Option<u32>) -> Result<ImageResponse> {
        let mut body = json!({"model": model, "prompt": prompt});
        if let Some(n) = n {
            body["n"] = json!(n);
        }
        let (v, meta) = self.c.json(Method::POST, "/images/generations", Some(&body), &RequestOptions::default()).await?;
        let mut out: ImageResponse = decode(v)?;
        out.meta = meta;
        Ok(out)
    }
}

pub struct Models<'a> {
    c: &'a Client,
}

impl Models<'_> {
    /// Models with context length, capabilities and USD per million token prices.
    pub async fn list(&self, category: Option<&str>) -> Result<Vec<Model>> {
        let path = category.map_or("/models".to_owned(), |c| format!("/models?category={c}"));
        let (v, _) = self.c.json(Method::GET, &path, None, &RequestOptions::default()).await?;
        decode(v.get("data").cloned().unwrap_or(Value::Array(vec![])))
    }
    pub async fn get(&self, id: &str) -> Result<Model> {
        let (v, _) = self.c.json(Method::GET, &format!("/models/{id}"), None, &RequestOptions::default()).await?;
        decode(v)
    }
}

pub struct UsageApi<'a> {
    c: &'a Client,
}

impl UsageApi<'_> {
    pub async fn get(&self, days: u32) -> Result<UsageReport> {
        let (v, meta) = self.c.json(Method::GET, &format!("/usage?days={days}"), None, &RequestOptions::default()).await?;
        let mut out: UsageReport = decode(v)?;
        out.meta = meta;
        Ok(out)
    }
    /// Spendable wallet balance in USD.
    pub async fn balance(&self) -> Result<f64> {
        Ok(self.get(1).await?.balance_usd())
    }
}
