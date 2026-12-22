#![allow(dead_code)]
//! Local HTTP server replaying ../fixtures. Responses can be queued to script retries and errors.
use std::collections::VecDeque;
use std::path::PathBuf;
use std::sync::{Arc, Mutex};
use tokio::io::{AsyncReadExt, AsyncWriteExt};
use tokio::net::TcpListener;

#[derive(Clone, Debug)]
pub struct Recorded {
    pub method: String,
    pub path: String,
    pub headers: Vec<(String, String)>,
    pub body: serde_json::Value,
}

impl Recorded {
    pub fn header(&self, name: &str) -> Option<&str> {
        self.headers.iter().find(|(k, _)| k.eq_ignore_ascii_case(name)).map(|(_, v)| v.as_str())
    }
}

#[derive(Clone)]
pub struct Mock {
    pub base_url: String,
    script: Arc<Mutex<VecDeque<(u16, String, Vec<(String, String)>)>>>,
    pub requests: Arc<Mutex<Vec<Recorded>>>,
}

fn fixtures() -> PathBuf {
    PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("..").join("fixtures")
}

fn default_for(method: &str, path: &str) -> (u16, &'static str) {
    match (method, path) {
        ("POST", "/v1/chat/completions") => (200, "chat_ok.json"),
        ("POST", "/v1/embeddings") => (200, "embeddings.json"),
        ("POST", "/v1/images/generations") => (200, "images.json"),
        ("GET", "/v1/models") => (200, "models.json"),
        ("GET", "/v1/usage") => (200, "usage.json"),
        ("GET", "/v1/me") => (200, "me.json"),
        _ => (404, "error_400.json"),
    }
}

impl Mock {
    pub async fn start() -> Mock {
        let listener = TcpListener::bind("127.0.0.1:0").await.unwrap();
        let port = listener.local_addr().unwrap().port();
        let m = Mock {
            base_url: format!("http://127.0.0.1:{port}/v1"),
            script: Arc::default(),
            requests: Arc::default(),
        };
        let m2 = m.clone();
        tokio::spawn(async move {
            loop {
                let (mut sock, _) = listener.accept().await.unwrap();
                let m = m2.clone();
                tokio::spawn(async move {
                    let mut buf = Vec::new();
                    let mut tmp = [0u8; 4096];
                    let (head_end, len) = loop {
                        let n = sock.read(&mut tmp).await.unwrap_or(0);
                        if n == 0 {
                            return;
                        }
                        buf.extend_from_slice(&tmp[..n]);
                        if let Some(p) = buf.windows(4).position(|w| w == b"\r\n\r\n") {
                            let head = String::from_utf8_lossy(&buf[..p]).to_lowercase();
                            let len = head
                                .lines()
                                .find_map(|l| l.strip_prefix("content-length:").and_then(|v| v.trim().parse::<usize>().ok()))
                                .unwrap_or(0);
                            break (p + 4, len);
                        }
                    };
                    while buf.len() < head_end + len {
                        let n = sock.read(&mut tmp).await.unwrap_or(0);
                        if n == 0 {
                            break;
                        }
                        buf.extend_from_slice(&tmp[..n]);
                    }
                    let head = String::from_utf8_lossy(&buf[..head_end]).to_string();
                    let mut lines = head.lines();
                    let first: Vec<&str> = lines.next().unwrap().split(' ').collect();
                    let (method, full) = (first[0].to_string(), first[1].to_string());
                    let path = full.split('?').next().unwrap().to_string();
                    let headers: Vec<(String, String)> = lines
                        .filter_map(|l| l.split_once(':').map(|(k, v)| (k.trim().to_string(), v.trim().to_string())))
                        .collect();
                    let body = serde_json::from_slice(&buf[head_end..]).unwrap_or(serde_json::Value::Null);
                    m.requests.lock().unwrap().push(Recorded { method: method.clone(), path: path.clone(), headers, body });
                    let (status, file, extra) = m.script.lock().unwrap().pop_front().unwrap_or_else(|| {
                        let (s, f) = default_for(&method, &path);
                        (s, f.to_string(), vec![])
                    });
                    let data = std::fs::read(fixtures().join(&file)).unwrap();
                    let ctype = if file.ends_with(".sse") { "text/event-stream" } else { "application/json" };
                    let mut head = format!(
                        "HTTP/1.1 {status} X\r\nContent-Type: {ctype}\r\nContent-Length: {}\r\nConnection: close\r\nX-Kivora-Request-ID: req_hdr\r\nX-RateLimit-Limit: 60\r\nX-RateLimit-Remaining: 59\r\nX-RateLimit-Reset: 12\r\n",
                        data.len()
                    );
                    for (k, v) in extra {
                        head.push_str(&format!("{k}: {v}\r\n"));
                    }
                    head.push_str("\r\n");
                    let _ = sock.write_all(head.as_bytes()).await;
                    let _ = sock.write_all(&data).await;
                    let _ = sock.shutdown().await;
                });
            }
        });
        m
    }

    pub fn queue(&self, status: u16, fixture: &str, headers: &[(&str, &str)]) {
        self.script
            .lock()
            .unwrap()
            .push_back((status, fixture.to_string(), headers.iter().map(|(k, v)| (k.to_string(), v.to_string())).collect()));
    }

    pub fn requests(&self) -> Vec<Recorded> {
        self.requests.lock().unwrap().clone()
    }
}
