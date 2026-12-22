//! Rust SDK for [Kivora](https://kivoraai.io), the OpenAI compatible model gateway.
//!
//! ```no_run
//! # async fn run() -> kivora::Result<()> {
//! let client = kivora::Client::from_env()?;
//! let reply = client
//!     .chat()
//!     .create(kivora::ChatRequest::new("kivora:free").message(kivora::Message::user("Say hello.")))
//!     .await?;
//! println!("{} (cost {:?} USD)", reply.text(), reply.cost_usd());
//! # Ok(()) }
//! ```

mod client;
mod error;
mod stream;
mod tools;
mod types;

pub use client::*;
pub use error::{ApiError, Error, ErrorKind, Result};
pub use stream::{ChatChunk, ChatStream, ChunkChoice};
pub use tools::ToolSet;
pub use types::*;

pub const VERSION: &str = env!("CARGO_PKG_VERSION");
pub const DEFAULT_BASE_URL: &str = "https://kivoraai.io/v1";
