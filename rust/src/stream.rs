use futures_util::stream::{BoxStream, StreamExt};
use serde_json::Value;
use std::collections::BTreeMap;

use crate::error::{Error, Result};
use crate::types::*;

/// One streamed chunk. `choices` may be empty (the final usage chunk); that is normal.
#[derive(Debug, Clone, Default)]
pub struct ChatChunk {
    pub id: String,
    pub model: String,
    pub choices: Vec<ChunkChoice>,
    pub usage: Option<Usage>,
    pub kivora: Option<KivoraMeta>,
}

#[derive(Debug, Clone, Default)]
pub struct ChunkChoice {
    pub index: u32,
    pub role: Option<String>,
    pub content: Option<String>,
    pub tool_call_deltas: Vec<Value>,
    pub finish_reason: Option<String>,
}

impl ChatChunk {
    /// Text carried by this chunk ("" when none).
    pub fn text(&self) -> String {
        self.choices.iter().filter_map(|c| c.content.as_deref()).collect()
    }

    pub(crate) fn parse(payload: &str, request_id: Option<&str>) -> Result<Option<ChatChunk>> {
        let p = payload.trim();
        if p == "[DONE]" {
            return Ok(None);
        }
        let raw: Value = serde_json::from_str(p).map_err(|e| Error::Stream {
            message: format!("malformed stream event: {e}"),
            code: None,
            request_id: request_id.map(str::to_owned),
        })?;
        if let Some(err) = raw.get("error").filter(|e| e.is_object()) {
            return Err(Error::Stream {
                message: err.get("message").and_then(Value::as_str).unwrap_or("stream error").into(),
                code: err.get("code").and_then(Value::as_str).map(str::to_owned),
                request_id: err.get("request_id").and_then(Value::as_str).or(request_id).map(str::to_owned),
            });
        }
        let choices = raw
            .get("choices")
            .and_then(Value::as_array)
            .map(|a| {
                a.iter()
                    .map(|c| {
                        // PHP encodes an empty object as []: any non object delta is empty.
                        let delta = c.get("delta").filter(|d| d.is_object());
                        ChunkChoice {
                            index: c.get("index").and_then(Value::as_u64).unwrap_or(0) as u32,
                            role: delta.and_then(|d| d.get("role")).and_then(Value::as_str).map(str::to_owned),
                            content: delta.and_then(|d| d.get("content")).and_then(Value::as_str).map(str::to_owned),
                            tool_call_deltas: delta.and_then(|d| d.get("tool_calls")).and_then(Value::as_array).cloned().unwrap_or_default(),
                            finish_reason: c.get("finish_reason").and_then(Value::as_str).map(str::to_owned),
                        }
                    })
                    .collect()
            })
            .unwrap_or_default();
        Ok(Some(ChatChunk {
            id: raw.get("id").and_then(Value::as_str).unwrap_or("").into(),
            model: raw.get("model").and_then(Value::as_str).unwrap_or("").into(),
            choices,
            usage: raw.get("usage").and_then(|u| serde_json::from_value(u.clone()).ok()),
            kivora: raw.get("kivora").and_then(|k| serde_json::from_value(k.clone()).ok()),
        }))
    }
}

/// Incremental server sent events decoder: feed lines, get event payloads.
#[derive(Default)]
pub(crate) struct SseDecoder {
    data: Vec<String>,
}

impl SseDecoder {
    pub(crate) fn feed(&mut self, line: &str) -> Option<String> {
        let line = line.trim_end_matches('\r');
        if line.is_empty() {
            if self.data.is_empty() {
                return None;
            }
            let out = self.data.join("\n");
            self.data.clear();
            return Some(out);
        }
        if line.starts_with(':') {
            return None;
        }
        let (name, value) = line.split_once(':').unwrap_or((line, ""));
        if name == "data" {
            self.data.push(value.strip_prefix(' ').unwrap_or(value).to_owned());
        }
        None
    }
    pub(crate) fn flush(&mut self) -> Option<String> {
        if self.data.is_empty() {
            None
        } else {
            let out = self.data.join("\n");
            self.data.clear();
            Some(out)
        }
    }
}

/// A streamed chat completion. Call [`ChatStream::next`] until it returns `None`.
pub struct ChatStream {
    body: BoxStream<'static, std::result::Result<Vec<u8>, reqwest::Error>>,
    buf: Vec<u8>,
    dec: SseDecoder,
    pub meta: ResponseMeta,
    done: bool,
    id: String,
    model: String,
    content: String,
    finish: Option<String>,
    tools: BTreeMap<i64, (String, String, String)>,
    usage: Option<Usage>,
    kivora: Option<KivoraMeta>,
}

impl ChatStream {
    pub(crate) fn new(resp: reqwest::Response, meta: ResponseMeta) -> Self {
        ChatStream {
            body: resp.bytes_stream().map(|r| r.map(|b| b.to_vec())).boxed(),
            buf: Vec::new(),
            dec: SseDecoder::default(),
            meta,
            done: false,
            id: String::new(),
            model: String::new(),
            content: String::new(),
            finish: None,
            tools: BTreeMap::new(),
            usage: None,
            kivora: None,
        }
    }

    /// The next chunk, or `None` at the end.
    pub async fn next(&mut self) -> Option<Result<ChatChunk>> {
        loop {
            if self.done {
                return None;
            }
            // Complete lines already buffered.
            while let Some(pos) = self.buf.iter().position(|b| *b == b'\n') {
                let line: Vec<u8> = self.buf.drain(..=pos).collect();
                let line = String::from_utf8_lossy(&line[..line.len() - 1]).into_owned();
                if let Some(payload) = self.dec.feed(&line) {
                    return self.handle(&payload);
                }
            }
            match self.body.next().await {
                Some(Ok(bytes)) => self.buf.extend_from_slice(&bytes),
                Some(Err(e)) => {
                    self.done = true;
                    return Some(Err(Error::Connection(e.to_string())));
                }
                None => {
                    self.done = true;
                    if !self.buf.is_empty() {
                        let line = String::from_utf8_lossy(&std::mem::take(&mut self.buf)).into_owned();
                        if let Some(p) = self.dec.feed(&line) {
                            return self.handle(&p);
                        }
                    }
                    return self.dec.flush().and_then(|p| self.handle(&p));
                }
            }
        }
    }

    fn handle(&mut self, payload: &str) -> Option<Result<ChatChunk>> {
        match ChatChunk::parse(payload, self.meta.request_id.as_deref()) {
            Ok(None) => {
                self.done = true;
                None
            }
            Ok(Some(c)) => {
                self.absorb(&c);
                Some(Ok(c))
            }
            Err(e) => {
                self.done = true;
                Some(Err(e))
            }
        }
    }

    fn absorb(&mut self, c: &ChatChunk) {
        if !c.id.is_empty() {
            self.id = c.id.clone();
        }
        if !c.model.is_empty() {
            self.model = c.model.clone();
        }
        if c.usage.is_some() {
            self.usage = c.usage.clone();
        }
        if c.kivora.is_some() {
            self.kivora = c.kivora.clone();
        }
        for ch in c.choices.iter().filter(|c| c.index == 0) {
            if let Some(t) = &ch.content {
                self.content.push_str(t);
            }
            if ch.finish_reason.is_some() {
                self.finish = ch.finish_reason.clone();
            }
            for td in &ch.tool_call_deltas {
                let i = td.get("index").and_then(Value::as_i64).unwrap_or(self.tools.len() as i64);
                let slot = self.tools.entry(i).or_default();
                if let Some(id) = td.get("id").and_then(Value::as_str) {
                    slot.0 = id.into();
                }
                if let Some(f) = td.get("function") {
                    if let Some(n) = f.get("name").and_then(Value::as_str) {
                        slot.1.push_str(n);
                    }
                    if let Some(a) = f.get("arguments").and_then(Value::as_str) {
                        slot.2.push_str(a);
                    }
                }
            }
        }
    }

    /// Read to the end (if needed) and return the assembled completion with usage and charge.
    pub async fn into_completion(mut self) -> Result<ChatCompletion> {
        while let Some(c) = self.next().await {
            c?;
        }
        let tool_calls: Vec<ToolCall> = self
            .tools
            .into_values()
            .map(|(id, name, arguments)| ToolCall { id, kind: "function".into(), function: FunctionCall { name, arguments } })
            .collect();
        let content = if self.content.is_empty() && !tool_calls.is_empty() { Value::Null } else { Value::String(self.content) };
        Ok(ChatCompletion {
            id: self.id,
            model: self.model,
            created: 0,
            choices: vec![Choice {
                index: 0,
                message: Message { role: "assistant".into(), content, tool_calls, tool_call_id: None },
                finish_reason: self.finish,
            }],
            usage: self.usage,
            kivora: self.kivora,
            meta: self.meta,
        })
    }
}
