use kivora::{ChatRequest, Client, Message};

#[tokio::main]
async fn main() -> kivora::Result<()> {
    let client = Client::from_env()?; // KIVORA_API_KEY
    let reply = client
        .chat()
        .create(ChatRequest::new("kivora:free").message(Message::user("Say hello in three languages.")))
        .await?;
    println!("{}", reply.text());
    println!("cost USD: {:?}, request: {:?}", reply.cost_usd(), reply.request_id());
    Ok(())
}
