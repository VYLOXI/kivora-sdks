import pytest

import kivora
from kivora import Kivora, Routing

MSGS = [{"role": "user", "content": "Say hello in three languages."}]


@pytest.fixture()
def client(mock):
    return Kivora("kiv_live_test", base_url=mock.base_url, max_retries=2)


@pytest.fixture(autouse=True)
def fast(monkeypatch):
    monkeypatch.setattr("kivora._client.time.sleep", lambda s: None)
    monkeypatch.setattr("kivora._client.asyncio.sleep", _asleep)


async def _asleep(s):
    return None


def test_success_and_metadata(client, mock):
    r = client.chat.create(model="kivora:free", messages=MSGS, max_tokens=50)
    assert r.text == "Hello, Bonjour, Hola."
    assert r.cost_usd == pytest.approx(0.000041)
    assert r.request_id == "req_8f2c"
    assert r.meta.rate_limit.limit == 60 and r.meta.rate_limit.remaining == 59
    assert r.usage.total_tokens == 23
    req = mock.requests[0]
    assert req["headers"]["authorization"] == "Bearer kiv_live_test"
    assert req["body"]["max_tokens"] == 50 and "temperature" not in req["body"]
    assert req["headers"]["user-agent"].startswith("kivora-python/")


def test_routing_idempotency_project(client, mock):
    client.chat.create(
        model="deepseek-v3",
        messages=MSGS,
        idempotency_key="order-1",
        project="proj_1",
        routing=Routing(strategy="cheapest", fallback=True, max_price={"input": 1.0, "output": 2.0}),
    )
    r = mock.requests[0]
    assert r["body"]["routing"] == {
        "strategy": "cheapest",
        "fallback": True,
        "max_price": {"input": 1.0, "output": 2.0},
    }
    assert r["headers"]["idempotency-key"] == "order-1"
    assert r["headers"]["x-kivora-project"] == "proj_1"


def test_streaming_handles_empty_delta_and_empty_choices(client, mock):
    mock.queue(200, "chat_stream.sse")
    with client.chat.stream(model="kivora:fast", messages=MSGS) as s:
        parts = list(s.text_stream)
        final = s.get_final_completion()
    assert "".join(parts) == "Hello"
    assert final.text == "Hello" and final.finish_reason == "stop"
    assert final.usage.total_tokens == 7
    assert final.cost_usd == pytest.approx(0.000012)


def test_streaming_request_body(client, mock):
    mock.queue(200, "chat_stream.sse")
    list(client.chat.stream(model="kivora:fast", messages=MSGS))
    assert mock.requests[0]["body"]["stream"] is True


def test_streamed_tool_call_assembled(client, mock):
    mock.queue(200, "chat_stream_tool.sse")
    final = client.chat.stream(model="deepseek-v3", messages=MSGS).get_final_completion()
    call = final.tool_calls[0]
    assert call.name == "get_weather" and call.parse_arguments() == {"city": "Douala"}
    assert final.finish_reason == "tool_calls"


def test_tool_call_and_loop(client, mock):
    mock.queue(200, "chat_tool_call.json")
    mock.queue(200, "chat_tool_final.json")

    @kivora.tool(
        description="Weather for a city",
        parameters={"type": "object", "properties": {"city": {"type": "string"}}, "required": ["city"]},
    )
    def get_weather(city: str):
        return {"city": city, "temp_c": 29}

    run = client.chat.run_tools(model="kivora:auto", messages=MSGS, tools=[get_weather])
    assert run.text == "It is 29 C and cloudy in Douala."
    assert run.rounds == 2
    assert run.total_cost_usd == pytest.approx(0.00008)
    first, second = mock.requests[0]["body"], mock.requests[1]["body"]
    assert first["tools"][0]["function"]["name"] == "get_weather"
    assert second["messages"][-1]["role"] == "tool" and second["messages"][-1]["tool_call_id"] == "call_1"
    assert "29" in second["messages"][-1]["content"]


def test_json_mode(client, mock):
    mock.queue(200, "chat_json.json")
    data = client.chat.json(model="kivora:auto", messages=MSGS)
    assert data == {"city": "Paris", "country": "France"}
    assert mock.requests[0]["body"]["response_format"] == {"type": "json_object"}


def test_cached_flag(client, mock):
    mock.queue(200, "chat_json.json")
    assert client.chat.create(model="kivora:auto", messages=MSGS).kivora.cached is True


def test_retry_429_honours_retry_after(client, mock, monkeypatch):
    waits = []
    monkeypatch.setattr("kivora._client.time.sleep", waits.append)
    mock.queue(429, "error_429.json", {"Retry-After": "2"})
    r = client.chat.create(model="kivora:free", messages=MSGS)
    assert r.text and r.meta.attempts == 2 and waits == [2.0]


def test_retry_503_then_success(client, mock):
    mock.queue(503, "error_503.json")
    mock.queue(503, "error_503.json")
    assert client.chat.create(model="kivora:free", messages=MSGS).meta.attempts == 3


def test_retries_exhausted_raises_server_error(client, mock):
    for _ in range(3):
        mock.queue(503, "error_503.json")
    with pytest.raises(kivora.ServerError) as e:
        client.chat.create(model="kivora:free", messages=MSGS)
    assert e.value.retryable is True and e.value.request_id == "req_e503"
    assert len(mock.requests) == 3


def test_rate_limit_error_after_retries(client, mock):
    for _ in range(3):
        mock.queue(429, "error_429.json", {"Retry-After": "1"})
    with pytest.raises(kivora.RateLimitError) as e:
        client.chat.create(model="kivora:free", messages=MSGS)
    assert e.value.retry_after == 1.0


@pytest.mark.parametrize(
    "status,fixture,cls,code",
    [
        (401, "error_401.json", kivora.AuthenticationError, "invalid_api_key"),
        (400, "error_400.json", kivora.BadRequestError, "invalid_request"),
        (402, "error_402.json", kivora.InsufficientBalanceError, "insufficient_balance"),
        (409, "error_409.json", kivora.ConflictError, "idempotency_conflict"),
    ],
)
def test_typed_errors_are_not_retried(client, mock, status, fixture, cls, code):
    mock.queue(status, fixture)
    with pytest.raises(cls) as e:
        client.chat.create(model="kivora:free", messages=MSGS)
    assert e.value.code == code and e.value.status == status and e.value.request_id
    assert len(mock.requests) == 1
    assert isinstance(e.value, kivora.APIStatusError) and isinstance(e.value, kivora.KivoraError)


def test_insufficient_balance_message(client, mock):
    mock.queue(402, "error_402.json")
    with pytest.raises(kivora.InsufficientBalanceError, match="wallet balance is too low"):
        client.chat.create(model="deepseek-v3", messages=MSGS)


def test_models_prices(client):
    models = client.models.list(category="language")
    assert [m.id for m in models] == ["deepseek-v3", "free-model"]
    m = models.data[0]
    assert m.capabilities.tools and m.pricing.input == 0.4
    assert m.estimate_cost(1_000_000, 1_000_000) == pytest.approx(1.5)
    assert models.data[1].is_free


def test_usage_and_balance(client):
    u = client.usage.get(days=7)
    assert u.balance_usd == 18.5 and u.requests == 1840 and u.by_model[0].charge_usd == pytest.approx(3.1)
    assert client.usage.balance() == 18.5


def test_embeddings_images_account(client):
    e = client.embeddings.create(model="embed-1", input=["a", "b"])
    assert e.vectors[1] == [1.0, 0.0, -1.0] and e.cost_usd == pytest.approx(1e-6)
    i = client.images.generate(model="img-1", prompt="a lighthouse", n=1)
    assert i.data[0].url.endswith("img1.png") and i.cost_usd == pytest.approx(0.04)
    assert client.account.me().organization == "Acme"


def test_env_construction(monkeypatch, mock):
    monkeypatch.setenv("KIVORA_API_KEY", "kiv_live_env")
    monkeypatch.setenv("KIVORA_BASE_URL", mock.base_url + "/")
    c = Kivora()
    c.chat.create(model="kivora:free", messages=MSGS)
    assert mock.requests[0]["headers"]["authorization"] == "Bearer kiv_live_env"


def test_missing_key(monkeypatch):
    monkeypatch.delenv("KIVORA_API_KEY", raising=False)
    with pytest.raises(kivora.MissingAPIKeyError):
        Kivora()


def test_connection_error():
    c = Kivora("k", base_url="http://127.0.0.1:1/v1", max_retries=0, timeout=1)
    with pytest.raises(kivora.APIConnectionError):
        c.models.list()


def test_stream_error_event():
    from kivora._stream import iter_chunks

    lines = ['data: {"error":{"message":"boom","code":"upstream_error"}}', ""]
    with pytest.raises(kivora.StreamError, match="boom"):
        list(iter_chunks(lines))
