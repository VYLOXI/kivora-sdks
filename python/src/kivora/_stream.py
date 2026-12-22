"""Server sent events decoding and stream accumulation."""

from __future__ import annotations

import json
from collections.abc import Iterable, Iterator
from typing import Any, Dict, List, Optional

from ._errors import StreamError
from ._types import (
    AssistantMessage,
    ChatChunk,
    ChatCompletion,
    Choice,
    KivoraMeta,
    ResponseMeta,
    ToolCall,
    Usage,
)


class SSEDecoder:
    """Feed lines, get the ``data`` payload of each complete event. Comments are ignored."""

    def __init__(self) -> None:
        self._data: List[str] = []

    def feed(self, line: str) -> Optional[str]:
        line = line.rstrip("\r\n")
        if line == "":
            if not self._data:
                return None
            payload = "\n".join(self._data)
            self._data = []
            return payload
        if line.startswith(":"):
            return None
        name, _, value = line.partition(":")
        if name == "data":
            self._data.append(value[1:] if value.startswith(" ") else value)
        return None

    def flush(self) -> Optional[str]:
        if self._data:
            payload = "\n".join(self._data)
            self._data = []
            return payload
        return None


def parse_event(payload: str, request_id: Optional[str] = None) -> Optional[ChatChunk]:
    """Turn one event payload into a chunk. Returns None for ``[DONE]``."""
    payload = payload.strip()
    if payload == "[DONE]":
        return None
    try:
        data = json.loads(payload)
    except json.JSONDecodeError as exc:
        raise StreamError(f"Malformed stream event: {exc}", request_id=request_id) from exc
    if isinstance(data, dict) and isinstance(data.get("error"), dict):
        e = data["error"]
        raise StreamError(
            str(e.get("message") or "Stream error"), e.get("code"), e.get("request_id") or request_id
        )
    if not isinstance(data, dict):
        raise StreamError("Unexpected stream event", request_id=request_id)
    return ChatChunk.from_dict(data)


def iter_chunks(lines: Iterable[str], request_id: Optional[str] = None) -> Iterator[ChatChunk]:
    dec = SSEDecoder()
    for line in lines:
        payload = dec.feed(line)
        if payload is not None:
            chunk = parse_event(payload, request_id)
            if chunk is None:
                return
            yield chunk
    tail = dec.flush()
    if tail is not None:
        chunk = parse_event(tail, request_id)
        if chunk is not None:
            yield chunk


class Accumulator:
    """Merges chunks into a full ChatCompletion (content, tool calls, usage, charge)."""

    def __init__(self) -> None:
        self.id = ""
        self.model = ""
        self.content: List[str] = []
        self.finish_reason: Optional[str] = None
        self.role = "assistant"
        self._tools: Dict[int, Dict[str, Any]] = {}
        self.usage: Optional[Usage] = None
        self.kivora: Optional[KivoraMeta] = None
        self.seen = False

    def add(self, chunk: ChatChunk) -> None:
        self.seen = True
        self.id = chunk.id or self.id
        self.model = chunk.model or self.model
        if chunk.usage:
            self.usage = chunk.usage
        if chunk.kivora:
            self.kivora = chunk.kivora
        for c in chunk.choices:
            if c.index != 0:
                continue
            if c.role:
                self.role = c.role
            if c.content:
                self.content.append(c.content)
            if c.finish_reason:
                self.finish_reason = c.finish_reason
            for td in c.tool_call_deltas:
                i = int(td.get("index", len(self._tools)))
                slot = self._tools.setdefault(i, {"id": "", "name": "", "arguments": ""})
                if td.get("id"):
                    slot["id"] = td["id"]
                fn = td.get("function") or {}
                if fn.get("name"):
                    slot["name"] += fn["name"]
                if fn.get("arguments"):
                    slot["arguments"] += fn["arguments"]

    def build(self, meta: ResponseMeta) -> ChatCompletion:
        calls = [ToolCall(s["id"], s["name"], s["arguments"]) for _, s in sorted(self._tools.items())]
        text = "".join(self.content)
        msg = AssistantMessage(self.role, text if (text or not calls) else None, calls)
        return ChatCompletion(
            id=self.id,
            model=self.model,
            choices=[Choice(0, msg, self.finish_reason)],
            usage=self.usage,
            kivora=self.kivora,
            meta=meta,
        )
