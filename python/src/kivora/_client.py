"""Sync and async clients."""

from __future__ import annotations

import asyncio
import os
import time
from collections.abc import AsyncIterator, Iterator, Mapping, Sequence
from typing import Any, Dict, List, Optional, Tuple, Union

import httpx

from . import __version__
from ._errors import (
    APIConnectionError,
    APIStatusError,
    APITimeoutError,
    KivoraError,
    MissingAPIKeyError,
    error_from_response,
)
from ._retry import retry_delay, should_retry
from ._stream import Accumulator, SSEDecoder, parse_event
from ._tools import Tool, ToolRun, registry, run_call, run_call_async, tool_result_message, tool_specs
from ._types import (
    JSON,
    Account,
    ChatChunk,
    ChatCompletion,
    EmbeddingResponse,
    ImageResponse,
    Message,
    Model,
    ModelList,
    RateLimit,
    ResponseMeta,
    Routing,
    UsageReport,
)

DEFAULT_BASE_URL = "https://kivoraai.io/v1"
Opts = Dict[str, Any]
RoutingArg = Union[Routing, Mapping[str, Any], None]
ToolsArg = Optional[Sequence[Union[Tool, JSON]]]


def json_object() -> JSON:
    """``response_format`` for JSON mode."""
    return {"type": "json_object"}


def json_schema(name: str, schema: JSON, strict: bool = True) -> JSON:
    """``response_format`` asking for output that matches a JSON schema (the model must support it)."""
    return {"type": "json_schema", "json_schema": {"name": name, "schema": schema, "strict": strict}}


class _Config:
    def __init__(
        self,
        api_key: Optional[str],
        base_url: Optional[str],
        timeout: float,
        max_retries: int,
        project: Optional[str],
        default_headers: Optional[Mapping[str, str]],
    ) -> None:
        key = api_key or os.environ.get("KIVORA_API_KEY")
        if not key:
            raise MissingAPIKeyError(
                "No API key. Pass api_key=... or set the KIVORA_API_KEY environment variable."
            )
        self.api_key = key
        self.base_url = (base_url or os.environ.get("KIVORA_BASE_URL") or DEFAULT_BASE_URL).rstrip("/")
        self.timeout = timeout
        self.max_retries = max_retries
        self.project = project
        self.default_headers = dict(default_headers or {})

    def headers(self, o: Opts) -> Dict[str, str]:
        h = {
            "Authorization": f"Bearer {self.api_key}",
            "Content-Type": "application/json",
            "Accept": "application/json",
            "User-Agent": f"kivora-python/{__version__}",
            **self.default_headers,
        }
        p = o.get("project") or self.project
        if p:
            h["X-Kivora-Project"] = p
        if o.get("idempotency_key"):
            h["Idempotency-Key"] = o["idempotency_key"]
        if o.get("extra_headers"):
            h.update(o["extra_headers"])
        return h

    def retries(self, o: Opts) -> int:
        r = o.get("max_retries")
        return self.max_retries if r is None else int(r)

    def timeout_for(self, o: Opts) -> float:
        return o.get("timeout") or self.timeout


def _chat_body(
    model: str,
    messages: Sequence[Message],
    *,
    stream: bool = False,
    routing: RoutingArg = None,
    **params: Any,
) -> JSON:
    body: JSON = {"model": model, "messages": list(messages)}
    extra = params.pop("extra_body", None)
    for k, v in params.items():
        if v is not None:
            body[k] = v
    if "tools" in body:
        body["tools"] = tool_specs(list(body["tools"]))
    if routing is not None:
        body["routing"] = routing.to_dict() if isinstance(routing, Routing) else dict(routing)
    if stream:
        body["stream"] = True
        body.setdefault("stream_options", {"include_usage": True})
    if extra:
        body.update(extra)
    return body


def _opts(
    idempotency_key: Optional[str],
    project: Optional[str],
    timeout: Optional[float],
    max_retries: Optional[int],
    extra_headers: Optional[Mapping[str, str]],
) -> Opts:
    return dict(
        idempotency_key=idempotency_key,
        project=project,
        timeout=timeout,
        max_retries=max_retries,
        extra_headers=extra_headers,
    )


def _meta(resp: httpx.Response, attempts: int) -> ResponseMeta:
    h = {k.lower(): v for k, v in resp.headers.items()}
    return ResponseMeta(
        resp.status_code, h.get("x-kivora-request-id"), RateLimit.from_headers(h), attempts, h
    )


def _decode_error(resp: httpx.Response) -> APIStatusError:
    try:
        body: Any = resp.json()
    except ValueError:
        body = resp.text
    return error_from_response(resp.status_code, body, {k.lower(): v for k, v in resp.headers.items()})


def _wrap_exc(exc: Exception) -> KivoraError:
    if isinstance(exc, httpx.TimeoutException):
        return APITimeoutError("Request timed out.")
    return APIConnectionError(f"Connection error: {exc}")


# --------------------------------------------------------------------------- sync


class _Transport:
    def __init__(self, cfg: _Config, http: Optional[httpx.Client]) -> None:
        self.cfg = cfg
        self.http = http or httpx.Client(timeout=cfg.timeout)

    def request(
        self,
        method: str,
        path: str,
        body: Optional[JSON] = None,
        *,
        query: Optional[Mapping[str, Any]] = None,
        o: Opts,
    ) -> Tuple[Any, ResponseMeta]:
        retries = self.cfg.retries(o)
        headers = self.cfg.headers(o)
        for attempt in range(retries + 1):
            try:
                r = self.http.request(
                    method,
                    self.cfg.base_url + path,
                    json=body,
                    params=query,
                    headers=headers,
                    timeout=self.cfg.timeout_for(o),
                )
            except httpx.HTTPError as exc:
                if attempt < retries:
                    time.sleep(retry_delay(attempt, None))
                    continue
                raise _wrap_exc(exc) from exc
            if r.status_code < 400:
                return r.json(), _meta(r, attempt + 1)
            err = _decode_error(r)
            if attempt < retries and should_retry(err.status, err.code, err.retryable):
                time.sleep(retry_delay(attempt, err.headers))
                continue
            raise err
        raise AssertionError("unreachable")

    def stream(self, path: str, body: JSON, o: Opts) -> Tuple[httpx.Response, ResponseMeta]:
        retries = self.cfg.retries(o)
        headers = self.cfg.headers(o)
        headers["Accept"] = "text/event-stream"
        for attempt in range(retries + 1):
            try:
                req = self.http.build_request(
                    "POST",
                    self.cfg.base_url + path,
                    json=body,
                    headers=headers,
                    timeout=self.cfg.timeout_for(o),
                )
                r = self.http.send(req, stream=True)
            except httpx.HTTPError as exc:
                if attempt < retries:
                    time.sleep(retry_delay(attempt, None))
                    continue
                raise _wrap_exc(exc) from exc
            if r.status_code < 400:
                return r, _meta(r, attempt + 1)
            r.read()
            err = _decode_error(r)
            r.close()
            if attempt < retries and should_retry(err.status, err.code, err.retryable):
                time.sleep(retry_delay(attempt, err.headers))
                continue
            raise err
        raise AssertionError("unreachable")


class ChatStream:
    """Iterator of chunks and a context manager. Use ``.text_stream`` for plain text."""

    def __init__(self, response: httpx.Response, meta: ResponseMeta) -> None:
        self._r = response
        self.meta = meta
        self._acc = Accumulator()
        self._it: Optional[Iterator[ChatChunk]] = None

    def _chunks(self) -> Iterator[ChatChunk]:
        dec = SSEDecoder()
        try:
            for line in self._r.iter_lines():
                payload = dec.feed(line)
                if payload is None:
                    continue
                chunk = parse_event(payload, self.meta.request_id)
                if chunk is None:
                    return
                self._acc.add(chunk)
                yield chunk
            tail = dec.flush()
            if tail is not None:
                chunk = parse_event(tail, self.meta.request_id)
                if chunk is not None:
                    self._acc.add(chunk)
                    yield chunk
        except httpx.HTTPError as exc:
            raise _wrap_exc(exc) from exc
        finally:
            self._r.close()

    def __iter__(self) -> Iterator[ChatChunk]:
        if self._it is None:
            self._it = self._chunks()
        return self._it

    def __enter__(self) -> ChatStream:
        return self

    def __exit__(self, *a: Any) -> None:
        self.close()

    def close(self) -> None:
        self._r.close()

    @property
    def text_stream(self) -> Iterator[str]:
        for c in self:
            t = c.text
            if t:
                yield t

    def get_final_completion(self) -> ChatCompletion:
        """Drain the stream (if needed) and return the assembled completion with usage and charge."""
        for _ in self:
            pass
        return self._acc.build(self.meta)


class Chat:
    def __init__(self, t: _Transport) -> None:
        self._t = t

    def create(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        temperature: Optional[float] = None,
        top_p: Optional[float] = None,
        max_tokens: Optional[int] = None,
        stop: Union[str, Sequence[str], None] = None,
        tools: ToolsArg = None,
        tool_choice: Union[str, JSON, None] = None,
        response_format: Optional[JSON] = None,
        routing: RoutingArg = None,
        n: Optional[int] = None,
        seed: Optional[int] = None,
        frequency_penalty: Optional[float] = None,
        presence_penalty: Optional[float] = None,
        extra_body: Optional[JSON] = None,
        idempotency_key: Optional[str] = None,
        project: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
        extra_headers: Optional[Mapping[str, str]] = None,
    ) -> ChatCompletion:
        body = _chat_body(
            model,
            messages,
            routing=routing,
            temperature=temperature,
            top_p=top_p,
            max_tokens=max_tokens,
            stop=stop,
            tools=list(tools) if tools else None,
            tool_choice=tool_choice,
            response_format=response_format,
            n=n,
            seed=seed,
            frequency_penalty=frequency_penalty,
            presence_penalty=presence_penalty,
            extra_body=extra_body,
        )
        data, meta = self._t.request(
            "POST",
            "/chat/completions",
            body,
            o=_opts(idempotency_key, project, timeout, max_retries, extra_headers),
        )
        return ChatCompletion.from_dict(data, meta)

    def stream(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        temperature: Optional[float] = None,
        top_p: Optional[float] = None,
        max_tokens: Optional[int] = None,
        stop: Union[str, Sequence[str], None] = None,
        tools: ToolsArg = None,
        tool_choice: Union[str, JSON, None] = None,
        response_format: Optional[JSON] = None,
        routing: RoutingArg = None,
        extra_body: Optional[JSON] = None,
        idempotency_key: Optional[str] = None,
        project: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
        extra_headers: Optional[Mapping[str, str]] = None,
    ) -> ChatStream:
        body = _chat_body(
            model,
            messages,
            stream=True,
            routing=routing,
            temperature=temperature,
            top_p=top_p,
            max_tokens=max_tokens,
            stop=stop,
            tools=list(tools) if tools else None,
            tool_choice=tool_choice,
            response_format=response_format,
            extra_body=extra_body,
        )
        r, meta = self._t.stream(
            "/chat/completions", body, _opts(idempotency_key, project, timeout, max_retries, extra_headers)
        )
        return ChatStream(r, meta)

    def json(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        schema: Optional[JSON] = None,
        schema_name: str = "result",
        **kw: Any,
    ) -> Any:
        """Ask for JSON and return the parsed value. Pass ``schema`` to request a JSON schema."""
        rf = json_schema(schema_name, schema) if schema else json_object()
        return self.create(model=model, messages=messages, response_format=rf, **kw).parse_json()

    def run_tools(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        tools: Sequence[Tool],
        max_rounds: int = 8,
        **kw: Any,
    ) -> ToolRun:
        """Run the call/answer loop: execute the tools the model asks for until it gives a final answer."""
        history: List[Message] = list(messages)
        reg = registry(list(tools))
        cost = 0.0
        for rounds in range(1, max_rounds + 1):
            c = self.create(model=model, messages=history, tools=list(tools), **kw)
            cost += c.cost_usd or 0.0
            if not c.tool_calls:
                return ToolRun(c, history, rounds, cost)
            history.append(c.choices[0].message.to_message())
            for call in c.tool_calls:
                try:
                    out = run_call(reg, call.name, call.parse_arguments())
                except ValueError as exc:
                    out = {"error": f"invalid arguments: {exc}"}
                history.append(tool_result_message(call.id, out))
        raise KivoraError(f"Tool loop did not finish within {max_rounds} rounds.")


class Embeddings:
    def __init__(self, t: _Transport) -> None:
        self._t = t

    def create(
        self,
        *,
        model: str,
        input: Union[str, Sequence[str]],
        idempotency_key: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
    ) -> EmbeddingResponse:
        body = {"model": model, "input": input if isinstance(input, str) else list(input)}
        data, meta = self._t.request(
            "POST", "/embeddings", body, o=_opts(idempotency_key, None, timeout, max_retries, None)
        )
        return EmbeddingResponse.from_dict(data, meta)


class Images:
    def __init__(self, t: _Transport) -> None:
        self._t = t

    def generate(
        self,
        *,
        model: str,
        prompt: str,
        n: Optional[int] = None,
        extra_body: Optional[JSON] = None,
        idempotency_key: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
    ) -> ImageResponse:
        body: JSON = {"model": model, "prompt": prompt}
        if n is not None:
            body["n"] = n
        body.update(extra_body or {})
        data, meta = self._t.request(
            "POST", "/images/generations", body, o=_opts(idempotency_key, None, timeout, max_retries, None)
        )
        return ImageResponse.from_dict(data, meta)


class Models:
    def __init__(self, t: _Transport) -> None:
        self._t = t

    def list(self, *, category: Optional[str] = None) -> ModelList:
        """List models with context length, capabilities and USD per million token prices."""
        data, meta = self._t.request(
            "GET", "/models", query={"category": category} if category else None, o={}
        )
        return ModelList([Model.from_dict(m) for m in data.get("data", [])], meta)

    def get(self, model_id: str) -> Model:
        data, _ = self._t.request("GET", f"/models/{model_id}", o={})
        return Model.from_dict(data)


class UsageResource:
    def __init__(self, t: _Transport) -> None:
        self._t = t

    def get(self, days: int = 30) -> UsageReport:
        """Usage totals and wallet balance."""
        data, meta = self._t.request("GET", "/usage", query={"days": days}, o={})
        return UsageReport.from_dict(data, meta)

    def balance(self) -> float:
        """Spendable wallet balance in USD."""
        return self.get(1).balance_usd


class AccountResource:
    def __init__(self, t: _Transport) -> None:
        self._t = t

    def me(self) -> Account:
        data, meta = self._t.request("GET", "/me", o={})
        return Account.from_dict(data, meta)


class Kivora:
    """Synchronous client. ``Kivora()`` reads KIVORA_API_KEY and KIVORA_BASE_URL."""

    def __init__(
        self,
        api_key: Optional[str] = None,
        *,
        base_url: Optional[str] = None,
        timeout: float = 60.0,
        max_retries: int = 2,
        project: Optional[str] = None,
        default_headers: Optional[Mapping[str, str]] = None,
        http_client: Optional[httpx.Client] = None,
    ) -> None:
        cfg = _Config(api_key, base_url, timeout, max_retries, project, default_headers)
        self._t = _Transport(cfg, http_client)
        self.base_url = cfg.base_url
        self.chat = Chat(self._t)
        self.embeddings = Embeddings(self._t)
        self.images = Images(self._t)
        self.models = Models(self._t)
        self.usage = UsageResource(self._t)
        self.account = AccountResource(self._t)

    def close(self) -> None:
        self._t.http.close()

    def __enter__(self) -> Kivora:
        return self

    def __exit__(self, *a: Any) -> None:
        self.close()


# -------------------------------------------------------------------------- async


class _AsyncTransport:
    def __init__(self, cfg: _Config, http: Optional[httpx.AsyncClient]) -> None:
        self.cfg = cfg
        self.http = http or httpx.AsyncClient(timeout=cfg.timeout)

    async def request(
        self,
        method: str,
        path: str,
        body: Optional[JSON] = None,
        *,
        query: Optional[Mapping[str, Any]] = None,
        o: Opts,
    ) -> Tuple[Any, ResponseMeta]:
        retries = self.cfg.retries(o)
        headers = self.cfg.headers(o)
        for attempt in range(retries + 1):
            try:
                r = await self.http.request(
                    method,
                    self.cfg.base_url + path,
                    json=body,
                    params=query,
                    headers=headers,
                    timeout=self.cfg.timeout_for(o),
                )
            except httpx.HTTPError as exc:
                if attempt < retries:
                    await asyncio.sleep(retry_delay(attempt, None))
                    continue
                raise _wrap_exc(exc) from exc
            if r.status_code < 400:
                return r.json(), _meta(r, attempt + 1)
            err = _decode_error(r)
            if attempt < retries and should_retry(err.status, err.code, err.retryable):
                await asyncio.sleep(retry_delay(attempt, err.headers))
                continue
            raise err
        raise AssertionError("unreachable")

    async def stream(self, path: str, body: JSON, o: Opts) -> Tuple[httpx.Response, ResponseMeta]:
        retries = self.cfg.retries(o)
        headers = self.cfg.headers(o)
        headers["Accept"] = "text/event-stream"
        for attempt in range(retries + 1):
            try:
                req = self.http.build_request(
                    "POST",
                    self.cfg.base_url + path,
                    json=body,
                    headers=headers,
                    timeout=self.cfg.timeout_for(o),
                )
                r = await self.http.send(req, stream=True)
            except httpx.HTTPError as exc:
                if attempt < retries:
                    await asyncio.sleep(retry_delay(attempt, None))
                    continue
                raise _wrap_exc(exc) from exc
            if r.status_code < 400:
                return r, _meta(r, attempt + 1)
            await r.aread()
            err = _decode_error(r)
            await r.aclose()
            if attempt < retries and should_retry(err.status, err.code, err.retryable):
                await asyncio.sleep(retry_delay(attempt, err.headers))
                continue
            raise err
        raise AssertionError("unreachable")


class AsyncChatStream:
    def __init__(self, response: httpx.Response, meta: ResponseMeta) -> None:
        self._r = response
        self.meta = meta
        self._acc = Accumulator()
        self._it: Optional[AsyncIterator[ChatChunk]] = None

    async def _chunks(self) -> AsyncIterator[ChatChunk]:
        dec = SSEDecoder()
        try:
            async for line in self._r.aiter_lines():
                payload = dec.feed(line)
                if payload is None:
                    continue
                chunk = parse_event(payload, self.meta.request_id)
                if chunk is None:
                    return
                self._acc.add(chunk)
                yield chunk
            tail = dec.flush()
            if tail is not None:
                chunk = parse_event(tail, self.meta.request_id)
                if chunk is not None:
                    self._acc.add(chunk)
                    yield chunk
        except httpx.HTTPError as exc:
            raise _wrap_exc(exc) from exc
        finally:
            await self._r.aclose()

    def __aiter__(self) -> AsyncIterator[ChatChunk]:
        if self._it is None:
            self._it = self._chunks()
        return self._it

    async def __aenter__(self) -> AsyncChatStream:
        return self

    async def __aexit__(self, *a: Any) -> None:
        await self.close()

    async def close(self) -> None:
        await self._r.aclose()

    @property
    def text_stream(self) -> AsyncIterator[str]:
        async def gen() -> AsyncIterator[str]:
            async for c in self:
                t = c.text
                if t:
                    yield t

        return gen()

    async def get_final_completion(self) -> ChatCompletion:
        async for _ in self:
            pass
        return self._acc.build(self.meta)


class AsyncChat:
    def __init__(self, t: _AsyncTransport) -> None:
        self._t = t

    async def create(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        temperature: Optional[float] = None,
        top_p: Optional[float] = None,
        max_tokens: Optional[int] = None,
        stop: Union[str, Sequence[str], None] = None,
        tools: ToolsArg = None,
        tool_choice: Union[str, JSON, None] = None,
        response_format: Optional[JSON] = None,
        routing: RoutingArg = None,
        n: Optional[int] = None,
        seed: Optional[int] = None,
        frequency_penalty: Optional[float] = None,
        presence_penalty: Optional[float] = None,
        extra_body: Optional[JSON] = None,
        idempotency_key: Optional[str] = None,
        project: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
        extra_headers: Optional[Mapping[str, str]] = None,
    ) -> ChatCompletion:
        body = _chat_body(
            model,
            messages,
            routing=routing,
            temperature=temperature,
            top_p=top_p,
            max_tokens=max_tokens,
            stop=stop,
            tools=list(tools) if tools else None,
            tool_choice=tool_choice,
            response_format=response_format,
            n=n,
            seed=seed,
            frequency_penalty=frequency_penalty,
            presence_penalty=presence_penalty,
            extra_body=extra_body,
        )
        data, meta = await self._t.request(
            "POST",
            "/chat/completions",
            body,
            o=_opts(idempotency_key, project, timeout, max_retries, extra_headers),
        )
        return ChatCompletion.from_dict(data, meta)

    async def stream(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        temperature: Optional[float] = None,
        top_p: Optional[float] = None,
        max_tokens: Optional[int] = None,
        stop: Union[str, Sequence[str], None] = None,
        tools: ToolsArg = None,
        tool_choice: Union[str, JSON, None] = None,
        response_format: Optional[JSON] = None,
        routing: RoutingArg = None,
        extra_body: Optional[JSON] = None,
        idempotency_key: Optional[str] = None,
        project: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
        extra_headers: Optional[Mapping[str, str]] = None,
    ) -> AsyncChatStream:
        body = _chat_body(
            model,
            messages,
            stream=True,
            routing=routing,
            temperature=temperature,
            top_p=top_p,
            max_tokens=max_tokens,
            stop=stop,
            tools=list(tools) if tools else None,
            tool_choice=tool_choice,
            response_format=response_format,
            extra_body=extra_body,
        )
        r, meta = await self._t.stream(
            "/chat/completions", body, _opts(idempotency_key, project, timeout, max_retries, extra_headers)
        )
        return AsyncChatStream(r, meta)

    async def json(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        schema: Optional[JSON] = None,
        schema_name: str = "result",
        **kw: Any,
    ) -> Any:
        rf = json_schema(schema_name, schema) if schema else json_object()
        return (await self.create(model=model, messages=messages, response_format=rf, **kw)).parse_json()

    async def run_tools(
        self,
        *,
        model: str,
        messages: Sequence[Message],
        tools: Sequence[Tool],
        max_rounds: int = 8,
        **kw: Any,
    ) -> ToolRun:
        history: List[Message] = list(messages)
        reg = registry(list(tools))
        cost = 0.0
        for rounds in range(1, max_rounds + 1):
            c = await self.create(model=model, messages=history, tools=list(tools), **kw)
            cost += c.cost_usd or 0.0
            if not c.tool_calls:
                return ToolRun(c, history, rounds, cost)
            history.append(c.choices[0].message.to_message())
            for call in c.tool_calls:
                try:
                    out = await run_call_async(reg, call.name, call.parse_arguments())
                except ValueError as exc:
                    out = {"error": f"invalid arguments: {exc}"}
                history.append(tool_result_message(call.id, out))
        raise KivoraError(f"Tool loop did not finish within {max_rounds} rounds.")


class AsyncEmbeddings:
    def __init__(self, t: _AsyncTransport) -> None:
        self._t = t

    async def create(
        self,
        *,
        model: str,
        input: Union[str, Sequence[str]],
        idempotency_key: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
    ) -> EmbeddingResponse:
        body = {"model": model, "input": input if isinstance(input, str) else list(input)}
        data, meta = await self._t.request(
            "POST", "/embeddings", body, o=_opts(idempotency_key, None, timeout, max_retries, None)
        )
        return EmbeddingResponse.from_dict(data, meta)


class AsyncImages:
    def __init__(self, t: _AsyncTransport) -> None:
        self._t = t

    async def generate(
        self,
        *,
        model: str,
        prompt: str,
        n: Optional[int] = None,
        extra_body: Optional[JSON] = None,
        idempotency_key: Optional[str] = None,
        timeout: Optional[float] = None,
        max_retries: Optional[int] = None,
    ) -> ImageResponse:
        body: JSON = {"model": model, "prompt": prompt}
        if n is not None:
            body["n"] = n
        body.update(extra_body or {})
        data, meta = await self._t.request(
            "POST", "/images/generations", body, o=_opts(idempotency_key, None, timeout, max_retries, None)
        )
        return ImageResponse.from_dict(data, meta)


class AsyncModels:
    def __init__(self, t: _AsyncTransport) -> None:
        self._t = t

    async def list(self, *, category: Optional[str] = None) -> ModelList:
        data, meta = await self._t.request(
            "GET", "/models", query={"category": category} if category else None, o={}
        )
        return ModelList([Model.from_dict(m) for m in data.get("data", [])], meta)

    async def get(self, model_id: str) -> Model:
        data, _ = await self._t.request("GET", f"/models/{model_id}", o={})
        return Model.from_dict(data)


class AsyncUsageResource:
    def __init__(self, t: _AsyncTransport) -> None:
        self._t = t

    async def get(self, days: int = 30) -> UsageReport:
        data, meta = await self._t.request("GET", "/usage", query={"days": days}, o={})
        return UsageReport.from_dict(data, meta)

    async def balance(self) -> float:
        return (await self.get(1)).balance_usd


class AsyncAccountResource:
    def __init__(self, t: _AsyncTransport) -> None:
        self._t = t

    async def me(self) -> Account:
        data, meta = await self._t.request("GET", "/me", o={})
        return Account.from_dict(data, meta)


class AsyncKivora:
    """Asynchronous client (same surface, every call is awaitable)."""

    def __init__(
        self,
        api_key: Optional[str] = None,
        *,
        base_url: Optional[str] = None,
        timeout: float = 60.0,
        max_retries: int = 2,
        project: Optional[str] = None,
        default_headers: Optional[Mapping[str, str]] = None,
        http_client: Optional[httpx.AsyncClient] = None,
    ) -> None:
        cfg = _Config(api_key, base_url, timeout, max_retries, project, default_headers)
        self._t = _AsyncTransport(cfg, http_client)
        self.base_url = cfg.base_url
        self.chat = AsyncChat(self._t)
        self.embeddings = AsyncEmbeddings(self._t)
        self.images = AsyncImages(self._t)
        self.models = AsyncModels(self._t)
        self.usage = AsyncUsageResource(self._t)
        self.account = AsyncAccountResource(self._t)

    async def aclose(self) -> None:
        await self._t.http.aclose()

    async def __aenter__(self) -> AsyncKivora:
        return self

    async def __aexit__(self, *a: Any) -> None:
        await self.aclose()
