use serde_json::{json, Value};
use std::collections::HashMap;
use std::future::Future;
use std::pin::Pin;

type Handler = Box<dyn Fn(Value) -> Pin<Box<dyn Future<Output = std::result::Result<Value, String>> + Send>> + Send + Sync>;

/// Functions the model may call, with the code that runs them.
#[derive(Default)]
pub struct ToolSet {
    specs: Vec<Value>,
    handlers: HashMap<String, Handler>,
}

impl ToolSet {
    pub fn new() -> Self {
        Self::default()
    }

    /// Register a tool. `parameters` is a JSON schema object.
    pub fn tool<F, Fut>(mut self, name: &str, description: &str, parameters: Value, f: F) -> Self
    where
        F: Fn(Value) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = std::result::Result<Value, String>> + Send + 'static,
    {
        self.specs.push(json!({
            "type": "function",
            "function": {"name": name, "description": description, "parameters": parameters}
        }));
        self.handlers.insert(name.to_owned(), Box::new(move |v| Box::pin(f(v))));
        self
    }

    /// The `tools` array to send.
    pub fn specs(&self) -> Vec<Value> {
        self.specs.clone()
    }

    pub(crate) async fn call(&self, name: &str, args: Value) -> Value {
        match self.handlers.get(name) {
            None => json!({"error": format!("unknown tool {name}")}),
            Some(h) => match h(args).await {
                Ok(v) => v,
                Err(e) => json!({"error": e}),
            },
        }
    }
}
