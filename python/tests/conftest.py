"""Replays the shared fixtures from ../../fixtures over a local HTTP server."""

from __future__ import annotations

import json
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

import pytest

FIX = Path(__file__).resolve().parents[2] / "fixtures"

DEFAULTS = {
    ("POST", "/v1/chat/completions"): (200, "chat_ok.json"),
    ("POST", "/v1/embeddings"): (200, "embeddings.json"),
    ("POST", "/v1/images/generations"): (200, "images.json"),
    ("GET", "/v1/models"): (200, "models.json"),
    ("GET", "/v1/usage"): (200, "usage.json"),
    ("GET", "/v1/me"): (200, "me.json"),
}


class Mock:
    def __init__(self) -> None:
        self.script: List[Tuple[int, str, Dict[str, str]]] = []
        self.requests: List[Dict[str, Any]] = []

    def queue(self, status: int, fixture: str, headers: Optional[Dict[str, str]] = None) -> None:
        self.script.append((status, fixture, headers or {}))

    @property
    def base_url(self) -> str:
        return f"http://127.0.0.1:{self.port}/v1"


@pytest.fixture()
def mock():
    m = Mock()

    class H(BaseHTTPRequestHandler):
        def log_message(self, *a: Any) -> None:
            pass

        def _serve(self, method: str) -> None:
            n = int(self.headers.get("Content-Length") or 0)
            raw = self.rfile.read(n) if n else b""
            path = self.path.split("?")[0]
            m.requests.append(
                {
                    "method": method,
                    "path": path,
                    "query": self.path,
                    "headers": {k.lower(): v for k, v in self.headers.items()},
                    "body": json.loads(raw) if raw else None,
                }
            )
            if m.script:
                status, fx, hdrs = m.script.pop(0)
            else:
                status, fx = DEFAULTS.get((method, path), (404, "error_400.json"))
                hdrs = {}
            data = (FIX / fx).read_bytes()
            ctype = "text/event-stream" if fx.endswith(".sse") else "application/json"
            self.send_response(status)
            self.send_header("Content-Type", ctype)
            self.send_header("Content-Length", str(len(data)))
            self.send_header("X-Kivora-Request-ID", "req_hdr")
            self.send_header("X-RateLimit-Limit", "60")
            self.send_header("X-RateLimit-Remaining", "59")
            self.send_header("X-RateLimit-Reset", "12")
            for k, v in hdrs.items():
                self.send_header(k, v)
            self.end_headers()
            self.wfile.write(data)

        def do_GET(self) -> None:
            self._serve("GET")

        def do_POST(self) -> None:
            self._serve("POST")

    srv = ThreadingHTTPServer(("127.0.0.1", 0), H)
    m.port = srv.server_address[1]
    t = threading.Thread(target=srv.serve_forever, daemon=True)
    t.start()
    yield m
    srv.shutdown()
    srv.server_close()
