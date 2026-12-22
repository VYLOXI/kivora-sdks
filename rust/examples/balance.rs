use kivora::Client;

#[tokio::main]
async fn main() -> kivora::Result<()> {
    let client = Client::from_env()?;
    println!("balance USD: {}", client.usage().balance().await?);
    for m in client.models().list(None).await?.iter().take(5) {
        println!("{} in={} out={}", m.id, m.pricing.input, m.pricing.output);
    }
    Ok(())
}
