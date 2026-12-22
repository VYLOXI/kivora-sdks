"""Tool calling helpers: describe a function once, let the SDK run the loop."""

from __future__ import annotations

import inspect
import json
from collections.abc import Awaitable
from dataclasses import dataclass
from typing import Any, Callable, Dict, List, Optional, Union

from ._types import JSON, ChatCompletion, Message


@dataclass
class Tool:
    name: str
    description: str
    parameters: JSON
    func: Callable[..., Any]

    def spec(self) -> JSON:
        return {
            "type": "function",
            "function": {"name": self.name, "description": self.description, "parameters": self.parameters},
        }


def tool(
    name: Optional[str] = None,
    description: str = "",
    parameters: Optional[JSON] = None,
) -> Callable[[Callable[..., Any]], Tool]:
    """Decorator: ``@kivora.tool(description="...", parameters={...})``."""

    def wrap(fn: Callable[..., Any]) -> Tool:
        return Tool(
            name or fn.__name__,
            description or (inspect.getdoc(fn) or "").split("\n")[0],
            parameters or {"type": "object", "properties": {}},
            fn,
        )

    return wrap


def tool_specs(tools: List[Union[Tool, JSON]]) -> List[JSON]:
    return [t.spec() if isinstance(t, Tool) else t for t in tools]


@dataclass
class ToolRun:
    """Result of a tool loop: the last completion and the full message history."""

    completion: ChatCompletion
    messages: List[Message]
    rounds: int
    total_cost_usd: float

    @property
    def text(self) -> str:
        return self.completion.text


def tool_result_message(call_id: str, result: Any) -> Message:
    content = result if isinstance(result, str) else json.dumps(result, default=str)
    return {"role": "tool", "tool_call_id": call_id, "content": content}


def registry(tools: List[Union[Tool, JSON]]) -> Dict[str, Tool]:
    return {t.name: t for t in tools if isinstance(t, Tool)}


def run_call(reg: Dict[str, Tool], name: str, arguments: Dict[str, Any]) -> Any:
    t = reg.get(name)
    if t is None:
        return {"error": f"unknown tool {name}"}
    try:
        return t.func(**arguments)
    except Exception as exc:  # the model sees the failure and can recover
        return {"error": str(exc)}


async def run_call_async(reg: Dict[str, Tool], name: str, arguments: Dict[str, Any]) -> Any:
    t = reg.get(name)
    if t is None:
        return {"error": f"unknown tool {name}"}
    try:
        out = t.func(**arguments)
        if inspect.isawaitable(out):
            out = await out
        return out
    except Exception as exc:
        return {"error": str(exc)}


AsyncFn = Callable[..., Awaitable[Any]]
