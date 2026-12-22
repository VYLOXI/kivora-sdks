use std::collections::HashMap;
use std::time::Duration;

/// What kind of API failure this is. Match on this in programs.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum ErrorKind {
    BadRequest,
    Authentication,
    InsufficientBalance,
    BudgetExceeded,
    PermissionDenied,
    NotFound,
    Conflict,
    RateLimit,
    Server,
    Other,
}

/// An error answer from the API.
#[derive(Debug, Clone)]
pub struct ApiError {
    pub kind: ErrorKind,
    pub status: u16,
    pub code: Option<String>,
    pub error_type: Option<String>,
    pub message: String,
    pub request_id: Option<String>,
    /// The API's own hint whether sending the same request again may succeed.
    pub retryable: Option<bool>,
    /// Lowercased response headers.
    pub headers: HashMap<String, String>,
    pub body: serde_json::Value,
}

impl ApiError {
    pub(crate) fn from_response(status: u16, body: serde_json::Value, text: &str, headers: HashMap<String, String>) -> Self {
        let e = body.get("error");
        let s = |k: &str| e.and_then(|e| e.get(k)).and_then(|v| v.as_str()).map(str::to_owned);
        let code = s("code");
        let kind = match status {
            400 => ErrorKind::BadRequest,
            401 => ErrorKind::Authentication,
            402 if code.as_deref() == Some("insufficient_balance") => ErrorKind::InsufficientBalance,
            402 => ErrorKind::BudgetExceeded,
            403 => ErrorKind::PermissionDenied,
            404 => ErrorKind::NotFound,
            409 => ErrorKind::Conflict,
            429 => ErrorKind::RateLimit,
            500..=599 => ErrorKind::Server,
            _ => ErrorKind::Other,
        };
        let message = s("message").unwrap_or_else(|| if text.is_empty() { format!("HTTP {status}") } else { text.to_owned() });
        ApiError {
            kind,
            status,
            code,
            error_type: s("type"),
            message,
            request_id: s("request_id").or_else(|| headers.get("x-kivora-request-id").cloned()),
            retryable: e.and_then(|e| e.get("retryable")).and_then(|v| v.as_bool()),
            headers,
            body,
        }
    }

    /// Value of the `Retry-After` header.
    pub fn retry_after(&self) -> Option<Duration> {
        self.headers.get("retry-after").and_then(|v| v.parse::<f64>().ok()).map(|s| Duration::from_secs_f64(s.max(0.0)))
    }

    pub(crate) fn should_retry(&self) -> bool {
        if let Some(c) = &self.code {
            if matches!(c.as_str(), "free_limit_reached" | "insufficient_balance" | "budget_exceeded" | "idempotency_conflict") {
                return false;
            }
        }
        if let Some(r) = self.retryable {
            return r;
        }
        matches!(self.status, 408 | 429 | 500 | 502 | 503 | 504)
    }
}

impl std::fmt::Display for ApiError {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        write!(f, "{} {}: {}", self.status, self.code.as_deref().unwrap_or("error"), self.message)?;
        if let Some(id) = &self.request_id {
            write!(f, " (request {id})")?;
        }
        Ok(())
    }
}

/// Every failure of this crate.
#[derive(Debug)]
pub enum Error {
    /// No API key was given and KIVORA_API_KEY is not set.
    MissingApiKey,
    /// The API answered with an error status.
    Api(ApiError),
    /// The request never got an answer.
    Connection(String),
    Timeout,
    /// The server sent an error event, or garbage, inside a stream.
    Stream { message: String, code: Option<String>, request_id: Option<String> },
    /// The answer could not be decoded.
    Decode(String),
    /// A tool loop ran out of rounds.
    ToolLoop(usize),
}

impl Error {
    pub fn api(&self) -> Option<&ApiError> {
        if let Error::Api(a) = self { Some(a) } else { None }
    }
    pub fn kind(&self) -> Option<ErrorKind> {
        self.api().map(|a| a.kind)
    }
    pub fn request_id(&self) -> Option<&str> {
        match self {
            Error::Api(a) => a.request_id.as_deref(),
            Error::Stream { request_id, .. } => request_id.as_deref(),
            _ => None,
        }
    }
    pub fn is_insufficient_balance(&self) -> bool {
        self.kind() == Some(ErrorKind::InsufficientBalance)
    }
    pub fn is_rate_limit(&self) -> bool {
        self.kind() == Some(ErrorKind::RateLimit)
    }
}

impl std::fmt::Display for Error {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        match self {
            Error::MissingApiKey => write!(f, "no API key: set KIVORA_API_KEY or call api_key()"),
            Error::Api(a) => write!(f, "{a}"),
            Error::Connection(m) => write!(f, "connection error: {m}"),
            Error::Timeout => write!(f, "request timed out"),
            Error::Stream { message, .. } => write!(f, "stream error: {message}"),
            Error::Decode(m) => write!(f, "could not decode response: {m}"),
            Error::ToolLoop(n) => write!(f, "tool loop did not finish within {n} rounds"),
        }
    }
}

impl std::error::Error for Error {}

pub type Result<T> = std::result::Result<T, Error>;

pub(crate) fn backoff(attempt: u32, retry_after: Option<Duration>) -> Duration {
    if let Some(d) = retry_after {
        return d.min(Duration::from_secs(30));
    }
    let base = (0.5 * 2f64.powi(attempt as i32)).min(8.0);
    Duration::from_secs_f64(base * (0.75 + rand::random::<f64>() * 0.5))
}
