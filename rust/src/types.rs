use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::collections::HashMap;

use crate::error::{Error, Result};

/// HTTP level facts about a response.
#[derive(Debug, Clone, Default)]
pub struct ResponseMeta {
    pub status: u16,
    pub request_id: Option<String>,
    pub rate_limit: RateLimit,
    pub attempts: u32,
    pub headers: HashMap<String, String>,
}

#[derive(Debug, Clone, Default, PartialEq)]
pub struct RateLimit {
    pub limit: Option<u64>,
    pub remaining: Option<u64>,
    pub reset_seconds: Option<f64>,
    pub retry_after: Option<f64>,
}

impl RateLimit {
    pub(crate) fn from_headers(h: &HashMap<String, String>) -> Self {
        let f = |a: &str, b: &str| h.get(a).or_else(|| h.get(b)).and_then(|v| v.parse::<f64>().ok());
        RateLimit {
            limit: f("x-ratelimit-limit", "x-ratelimit-limit-requests").map(|v| v as u64),
            remaining: f("x-ratelimit-remaining", "x-ratelimit-remaining-requests").map(|v| v as u64),
            reset_seconds: f("x-ratelimit-reset", "x-ratelimit-reset-requests"),
            retry_after: h.get("retry-after").and_then(|v| v.parse().ok()),
        }
    }
}

/// A chat message. Build with [`Message::user`] and friends.
#[derive(Debug, Clone, Serialize, Deserialize, Default, PartialEq)]
pub struct Message {
    pub role: String,
    /// A string, or a list of content parts for images.
    #[serde(default)]
    pub content: Value,
    #[serde(default, skip_serializing_if = "Vec::is_empty")]
    pub tool_calls: Vec<ToolCall>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub tool_call_id: Option<String>,
}

impl Message {
    pub fn system(text: impl Into<String>) -> Self {
        Self::text("system", text)
    }
    pub fn user(text: impl Into<String>) -> Self {
        Self::text("user", text)
    }
    pub fn assistant(text: impl Into<String>) -> Self {
        Self::text("assistant", text)
    }
    /// A user message with text and image URLs (http URLs or base64 data URLs).
    pub fn user_with_images(text: impl Into<String>, urls: &[&str]) -> Self {
        let mut parts = vec![json!({"type": "text", "text": text.into()})];
        parts.extend(urls.iter().map(|u| json!({"type": "image_url", "image_url": {"url": u}})));
        Message { role: "user".into(), content: Value::Array(parts), ..Default::default() }
    }
    /// The result of a tool call, to send back to the model.
    pub fn tool_result(tool_call_id: impl Into<String>, content: impl Into<String>) -> Self {
        Message { role: "tool".into(), content: Value::String(content.into()), tool_call_id: Some(tool_call_id.into()), ..Default::default() }
    }
    fn text(role: &str, text: impl Into<String>) -> Self {
        Message { role: role.into(), content: Value::String(text.into()), ..Default::default() }
    }
    pub fn content_text(&self) -> &str {
        self.content.as_str().unwrap_or("")
    }
}

#[derive(Debug, Clone, Serialize, Deserialize, Default, PartialEq)]
pub struct ToolCall {
    #[serde(default)]
    pub id: String,
    #[serde(rename = "type", default = "function_type")]
    pub kind: String,
    pub function: FunctionCall,
}

fn function_type() -> String {
    "function".into()
}

#[derive(Debug, Clone, Serialize, Deserialize, Default, PartialEq)]
pub struct FunctionCall {
    #[serde(default)]
    pub name: String,
    #[serde(default)]
    pub arguments: String,
}

impl ToolCall {
    /// Decode the JSON arguments.
    pub fn arguments<T: serde::de::DeserializeOwned>(&self) -> Result<T> {
        let s = if self.function.arguments.trim().is_empty() { "{}" } else { &self.function.arguments };
        serde_json::from_str(s).map_err(|e| Error::Decode(e.to_string()))
    }
}

/// The `routing` object.
#[derive(Debug, Clone, Default, Serialize)]
pub struct Routing {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub strategy: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub fallback: Option<bool>,
    /// USD per million tokens.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub max_price: Option<MaxPrice>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub require: Option<Vec<String>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub region: Option<String>,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct MaxPrice {
    #[serde(skip_serializing_if = "Option::is_none")]
    pub input: Option<f64>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub output: Option<f64>,
}

impl Routing {
    /// `auto`, `cheapest`, `fastest`, `balanced` or `quality`.
    pub fn strategy(s: &str) -> Self {
        Routing { strategy: Some(s.into()), ..Default::default() }
    }
    pub fn fallback(mut self, on: bool) -> Self {
        self.fallback = Some(on);
        self
    }
    pub fn max_price(mut self, input: f64, output: f64) -> Self {
        self.max_price = Some(MaxPrice { input: Some(input), output: Some(output) });
        self
    }
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
pub struct Usage {
    #[serde(default)]
    pub prompt_tokens: u64,
    #[serde(default)]
    pub completion_tokens: u64,
    #[serde(default)]
    pub total_tokens: u64,
}

/// The `kivora` block Kivora adds to responses.
#[derive(Debug, Clone, Default, Deserialize)]
pub struct KivoraMeta {
    pub request_id: Option<String>,
    /// Decimal string such as "0.000041".
    pub charge_usd: Option<Value>,
    #[serde(default)]
    pub cached: bool,
    pub latency_ms: Option<u64>,
    pub routing_mode: Option<String>,
}

impl KivoraMeta {
    /// Exact charge in USD.
    pub fn charge(&self) -> Option<f64> {
        match self.charge_usd.as_ref()? {
            Value::String(s) => s.parse().ok(),
            Value::Number(n) => n.as_f64(),
            _ => None,
        }
    }
}

#[derive(Debug, Clone, Deserialize)]
pub struct Choice {
    #[serde(default)]
    pub index: u32,
    pub message: Message,
    pub finish_reason: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct ChatCompletion {
    #[serde(default)]
    pub id: String,
    #[serde(default)]
    pub model: String,
    #[serde(default)]
    pub created: u64,
    #[serde(default)]
    pub choices: Vec<Choice>,
    pub usage: Option<Usage>,
    pub kivora: Option<KivoraMeta>,
    #[serde(skip)]
    pub meta: ResponseMeta,
}

impl ChatCompletion {
    /// Content of the first choice ("" when none).
    pub fn text(&self) -> &str {
        self.choices.first().map(|c| c.message.content_text()).unwrap_or("")
    }
    pub fn tool_calls(&self) -> &[ToolCall] {
        self.choices.first().map(|c| c.message.tool_calls.as_slice()).unwrap_or(&[])
    }
    pub fn finish_reason(&self) -> Option<&str> {
        self.choices.first().and_then(|c| c.finish_reason.as_deref())
    }
    pub fn request_id(&self) -> Option<&str> {
        self.kivora.as_ref().and_then(|k| k.request_id.as_deref()).or(self.meta.request_id.as_deref())
    }
    /// Exact charge in USD, when the API reports it.
    pub fn cost_usd(&self) -> Option<f64> {
        self.kivora.as_ref().and_then(|k| k.charge())
    }
    /// The assistant message, ready to append to the history.
    pub fn message(&self) -> Message {
        self.choices.first().map(|c| c.message.clone()).unwrap_or_default()
    }
    /// Parse the answer as JSON (JSON mode).
    pub fn parse_json<T: serde::de::DeserializeOwned>(&self) -> Result<T> {
        serde_json::from_str(self.text()).map_err(|e| Error::Decode(e.to_string()))
    }
}

#[derive(Debug, Clone, Default)]
pub struct Capabilities {
    pub streaming: bool,
    pub tools: bool,
    pub json_mode: bool,
    pub reasoning: bool,
    pub vision: bool,
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct Pricing {
    #[serde(default)]
    pub input: f64,
    #[serde(default)]
    pub output: f64,
}

#[derive(Debug, Clone, Deserialize)]
pub struct Model {
    pub id: String,
    pub owned_by: Option<String>,
    pub name: Option<String>,
    pub category: Option<String>,
    pub context_length: Option<u64>,
    pub max_output_tokens: Option<u64>,
    #[serde(default)]
    pub pricing: Pricing,
    pub description: Option<String>,
    pub available: Option<bool>,
    #[serde(default)]
    capabilities: Value,
}

impl Model {
    pub fn capabilities(&self) -> Capabilities {
        let b = |k: &str| self.capabilities.get(k).and_then(|v| v.as_bool()).unwrap_or(false);
        Capabilities { streaming: b("streaming"), tools: b("tools"), json_mode: b("json_mode"), reasoning: b("reasoning"), vision: b("vision") }
    }
    pub fn is_free(&self) -> bool {
        self.pricing.input == 0.0 && self.pricing.output == 0.0
    }
    /// USD cost at the listed price.
    pub fn estimate_cost(&self, input_tokens: u64, output_tokens: u64) -> f64 {
        (input_tokens as f64 * self.pricing.input + output_tokens as f64 * self.pricing.output) / 1_000_000.0
    }
}

#[derive(Debug, Clone, Default, Deserialize)]
pub struct Wallet {
    #[serde(default)]
    pub available_usd: f64,
    #[serde(default)]
    pub reserved_usd: f64,
}

#[derive(Debug, Clone, Deserialize)]
pub struct ModelUsage {
    pub model: String,
    #[serde(default)]
    pub requests: u64,
    #[serde(default)]
    pub charge_micro: u64,
}

#[derive(Debug, Clone, Deserialize)]
pub struct UsageReport {
    #[serde(default)]
    pub period_days: u32,
    #[serde(default)]
    pub requests: u64,
    #[serde(default)]
    pub input_tokens: u64,
    #[serde(default)]
    pub output_tokens: u64,
    #[serde(default)]
    pub charged_usd: f64,
    #[serde(default)]
    pub wallet: Wallet,
    #[serde(default)]
    pub by_model: Vec<ModelUsage>,
    #[serde(skip)]
    pub meta: ResponseMeta,
}

impl UsageReport {
    /// Spendable wallet balance in USD.
    pub fn balance_usd(&self) -> f64 {
        self.wallet.available_usd
    }
}

#[derive(Debug, Clone, Deserialize)]
pub struct Embedding {
    #[serde(default)]
    pub index: u32,
    pub embedding: Vec<f32>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct EmbeddingResponse {
    pub data: Vec<Embedding>,
    #[serde(default)]
    pub model: String,
    pub usage: Option<Usage>,
    pub kivora: Option<KivoraMeta>,
    #[serde(skip)]
    pub meta: ResponseMeta,
}

impl EmbeddingResponse {
    pub fn vectors(&self) -> Vec<&[f32]> {
        self.data.iter().map(|d| d.embedding.as_slice()).collect()
    }
    pub fn cost_usd(&self) -> Option<f64> {
        self.kivora.as_ref().and_then(|k| k.charge())
    }
}

#[derive(Debug, Clone, Deserialize)]
pub struct Image {
    pub url: Option<String>,
    pub b64_json: Option<String>,
    pub revised_prompt: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct ImageResponse {
    #[serde(default)]
    pub created: u64,
    pub data: Vec<Image>,
    pub kivora: Option<KivoraMeta>,
    #[serde(skip)]
    pub meta: ResponseMeta,
}

impl ImageResponse {
    pub fn cost_usd(&self) -> Option<f64> {
        self.kivora.as_ref().and_then(|k| k.charge())
    }
}

#[derive(Debug, Clone, Deserialize)]
pub struct AccountUser {
    pub name: Option<String>,
    pub email: Option<String>,
}

#[derive(Debug, Clone, Deserialize)]
pub struct Account {
    pub organization: Option<String>,
    pub user: Option<AccountUser>,
    #[serde(default)]
    pub features: Value,
}
