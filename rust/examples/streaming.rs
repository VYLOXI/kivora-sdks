use kivora::{ChatRequest, Client, Message};
use std::io::Write;

#[tokio::main]
async fn main() -> kivora::Result<()> {
    let client = Client::from_env()?;
    let mut stream = client
        .chat()
        .stream(ChatRequest::new("kivora:free").message(Message::user("Write a haiku about rivers.")))
        .await?;
    while let Some(chunk) = stream.next().await {
        print!("{}", chunk?.text());
        std::io::stdout().flush().ok();
    }
    let done = stream.into_completion().await?;
    println!("\ncost USD: {:?}", done.cost_usd());
    Ok(())
}
