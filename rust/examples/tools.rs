use kivora::{ChatRequest, Client, Message, ToolSet};
use serde_json::json;

#[tokio::main]
async fn main() -> kivora::Result<()> {
    let client = Client::from_env()?;
    let tools = ToolSet::new().tool(
        "get_weather",
        "Get the current weather for a city",
        json!({"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]}),
        |args| async move { Ok(json!({"city": args["city"], "temp_c": 29, "sky": "cloudy"})) },
    );
    let req = ChatRequest::new("kivora:auto").message(Message::user("What is the weather in Douala?"));
    let run = client.chat().run_tools(req, &tools, 5).await?;
    println!("{}", run.completion.text());
    Ok(())
}
