import pytest

import kivora
from kivora import AsyncKivora

MSGS = [{"role": "user", "content": "hi"}]


async def _noop(s):
    return None


@pytest.fixture(autouse=True)
def fast(monkeypatch):
    monkeypatch.setattr("kivora._client.asyncio.sleep", _noop)


async def test_async_chat_and_stream(mock):
    async with AsyncKivora("kiv_live_t", base_url=mock.base_url) as c:
        r = await c.chat.create(model="kivora:free", messages=MSGS)
        assert r.text == "Hello, Bonjour, Hola."
        mock.queue(200, "chat_stream.sse")
        s = await c.chat.stream(model="kivora:free", messages=MSGS)
        text = "".join([t async for t in s.text_stream])
        assert text == "Hello"
        assert (await s.get_final_completion()).cost_usd == pytest.approx(0.000012)


async def test_async_retry_and_error(mock):
    c = AsyncKivora("k", base_url=mock.base_url)
    mock.queue(503, "error_503.json")
    assert (await c.chat.create(model="m", messages=MSGS)).meta.attempts == 2
    mock.queue(402, "error_402.json")
    with pytest.raises(kivora.InsufficientBalanceError):
        await c.chat.create(model="m", messages=MSGS)
    assert (await c.usage.balance()) == 18.5
    await c.aclose()


async def test_async_tool_loop(mock):
    c = AsyncKivora("k", base_url=mock.base_url)
    mock.queue(200, "chat_tool_call.json")
    mock.queue(200, "chat_tool_final.json")

    @kivora.tool(description="w", parameters={"type": "object", "properties": {"city": {"type": "string"}}})
    async def get_weather(city: str):
        return {"temp": 29}

    run = await c.chat.run_tools(model="m", messages=MSGS, tools=[get_weather])
    assert run.rounds == 2 and "29" in run.text
    await c.aclose()
