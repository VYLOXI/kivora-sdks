"""Response and request types. Plain dataclasses, no runtime dependency."""

from __future__ import annotations

import json
from collections.abc import Mapping
from dataclasses import dataclass, field
from typing import Any, Dict, List, Optional

JSON = Dict[str, Any]
Message = Dict[str, Any]


@dataclass
class RateLimit:
    limit: Optional[int] = None
    remaining: Optional[int] = None
    reset_seconds: Optional[float] = None
    retry_after: Optional[float] = None

    @classmethod
    def from_headers(cls, h: Mapping[str, str]) -> RateLimit:
        def num(*names: str) -> Optional[float]:
            for n in names:
                if n in h:
                    try:
                        return float(h[n])
                    except ValueError:
                        return None
            return None

        lim = num("x-ratelimit-limit", "x-ratelimit-limit-requests")
        rem = num("x-ratelimit-remaining", "x-ratelimit-remaining-requests")
        return cls(
            int(lim) if lim is not None else None,
            int(rem) if rem is not None else None,
            num("x-ratelimit-reset", "x-ratelimit-reset-requests"),
            num("retry-after"),
        )


@dataclass
class ResponseMeta:
    """HTTP level facts about a response."""

    status: int = 200
    request_id: Optional[str] = None
    rate_limit: RateLimit = field(default_factory=RateLimit)
    attempts: int = 1
    headers: Dict[str, str] = field(default_factory=dict)


@dataclass
class Routing:
    """The Kivora ``routing`` object."""

    strategy: Optional[str] = None  # auto, cheapest, fastest, balanced, quality
    fallback: Optional[bool] = None
    max_price: Optional[Dict[str, float]] = None  # {"input": 1.0, "output": 2.0} USD per million tokens
    require: Optional[List[str]] = None  # ["no_training"]
    region: Optional[str] = None

    def to_dict(self) -> JSON:
        out: JSON = {}
        for k in ("strategy", "fallback", "max_price", "require", "region"):
            v = getattr(self, k)
            if v is not None:
                out[k] = v
        return out


@dataclass
class KivoraMeta:
    """The ``kivora`` block Kivora adds to responses: id, routing mode, exact charge."""

    request_id: Optional[str] = None
    charge_usd: Optional[float] = None
    cached: bool = False
    latency_ms: Optional[int] = None
    routing_mode: Optional[str] = None
    cached_tokens: Optional[int] = None
    prompt_cache_saved_usd: Optional[float] = None
    raw: JSON = field(default_factory=dict)

    @classmethod
    def from_dict(cls, d: Optional[Mapping[str, Any]]) -> Optional[KivoraMeta]:
        if not isinstance(d, Mapping):
            return None

        def f(v: Any) -> Optional[float]:
            try:
                return float(v) if v is not None else None
            except (TypeError, ValueError):
                return None

        return cls(
            request_id=d.get("request_id"),
            charge_usd=f(d.get("charge_usd")),
            cached=bool(d.get("cached", False)),
            latency_ms=d.get("latency_ms"),
            routing_mode=d.get("routing_mode"),
            cached_tokens=d.get("cached_tokens"),
            prompt_cache_saved_usd=f(d.get("prompt_cache_saved_usd")),
            raw=dict(d),
        )


@dataclass
class Usage:
    prompt_tokens: int = 0
    completion_tokens: int = 0
    total_tokens: int = 0
    cached_tokens: Optional[int] = None

    @classmethod
    def from_dict(cls, d: Optional[Mapping[str, Any]]) -> Optional[Usage]:
        if not isinstance(d, Mapping):
            return None
        details = d.get("prompt_tokens_details") or {}
        return cls(
            int(d.get("prompt_tokens") or 0),
            int(d.get("completion_tokens") or 0),
            int(d.get("total_tokens") or 0),
            details.get("cached_tokens") if isinstance(details, Mapping) else None,
        )


@dataclass
class FunctionCall:
    name: str = ""
    arguments: str = ""

    def parse_arguments(self) -> Dict[str, Any]:
        """Decode the JSON arguments (empty dict when the model sent none)."""
        if not self.arguments.strip():
            return {}
        data = json.loads(self.arguments)
        return data if isinstance(data, dict) else {"value": data}


@dataclass
class ToolCall:
    id: str = ""
    name: str = ""
    arguments: str = ""
    type: str = "function"

    @property
    def function(self) -> FunctionCall:
        return FunctionCall(self.name, self.arguments)

    def parse_arguments(self) -> Dict[str, Any]:
        return self.function.parse_arguments()

    def to_dict(self) -> JSON:
        return {
            "id": self.id,
            "type": self.type,
            "function": {"name": self.name, "arguments": self.arguments},
        }

    @classmethod
    def from_dict(cls, d: Mapping[str, Any]) -> ToolCall:
        fn = d.get("function") or {}
        return cls(
            str(d.get("id") or ""),
            str(fn.get("name") or ""),
            str(fn.get("arguments") or ""),
            d.get("type", "function"),
        )


@dataclass
class AssistantMessage:
    role: str = "assistant"
    content: Optional[str] = None
    tool_calls: List[ToolCall] = field(default_factory=list)

    def to_message(self) -> Message:
        """The message to append to the history when you continue a conversation."""
        m: Message = {"role": self.role, "content": self.content}
        if self.tool_calls:
            m["tool_calls"] = [t.to_dict() for t in self.tool_calls]
        return m


@dataclass
class Choice:
    index: int = 0
    message: AssistantMessage = field(default_factory=AssistantMessage)
    finish_reason: Optional[str] = None


@dataclass
class ChatCompletion:
    id: str = ""
    model: str = ""
    created: int = 0
    choices: List[Choice] = field(default_factory=list)
    usage: Optional[Usage] = None
    kivora: Optional[KivoraMeta] = None
    meta: ResponseMeta = field(default_factory=ResponseMeta)
    raw: JSON = field(default_factory=dict)

    @property
    def text(self) -> str:
        """Content of the first choice ('' when there is none)."""
        return (self.choices[0].message.content or "") if self.choices else ""

    @property
    def tool_calls(self) -> List[ToolCall]:
        return self.choices[0].message.tool_calls if self.choices else []

    @property
    def finish_reason(self) -> Optional[str]:
        return self.choices[0].finish_reason if self.choices else None

    @property
    def request_id(self) -> Optional[str]:
        return (self.kivora.request_id if self.kivora else None) or self.meta.request_id

    @property
    def cost_usd(self) -> Optional[float]:
        """Exact charge for this request in USD, when the API reports it."""
        return self.kivora.charge_usd if self.kivora else None

    def parse_json(self) -> Any:
        """Parse the answer as JSON (use with JSON mode)."""
        return json.loads(self.text)

    @classmethod
    def from_dict(cls, d: Mapping[str, Any], meta: Optional[ResponseMeta] = None) -> ChatCompletion:
        choices = []
        for c in d.get("choices") or []:
            m = c.get("message") or {}
            choices.append(
                Choice(
                    int(c.get("index") or 0),
                    AssistantMessage(
                        m.get("role", "assistant"),
                        m.get("content"),
                        [ToolCall.from_dict(t) for t in (m.get("tool_calls") or [])],
                    ),
                    c.get("finish_reason"),
                )
            )
        return cls(
            str(d.get("id") or ""),
            str(d.get("model") or ""),
            int(d.get("created") or 0),
            choices,
            Usage.from_dict(d.get("usage")),
            KivoraMeta.from_dict(d.get("kivora")),
            meta or ResponseMeta(),
            dict(d),
        )


@dataclass
class ChunkChoice:
    index: int = 0
    content: Optional[str] = None
    role: Optional[str] = None
    tool_call_deltas: List[JSON] = field(default_factory=list)
    finish_reason: Optional[str] = None


@dataclass
class ChatChunk:
    """One streamed chunk. ``choices`` may be empty (the final usage chunk); that is normal."""

    id: str = ""
    model: str = ""
    choices: List[ChunkChoice] = field(default_factory=list)
    usage: Optional[Usage] = None
    kivora: Optional[KivoraMeta] = None

    @property
    def text(self) -> str:
        """Text carried by this chunk, '' when it has none."""
        return "".join(c.content or "" for c in self.choices)

    @classmethod
    def from_dict(cls, d: Mapping[str, Any]) -> ChatChunk:
        out: List[ChunkChoice] = []
        for c in d.get("choices") or []:
            delta = c.get("delta")
            # PHP encodes an empty object as []: treat any non dict delta as empty.
            if not isinstance(delta, Mapping):
                delta = {}
            out.append(
                ChunkChoice(
                    int(c.get("index") or 0),
                    delta.get("content"),
                    delta.get("role"),
                    list(delta.get("tool_calls") or []),
                    c.get("finish_reason"),
                )
            )
        return cls(
            str(d.get("id") or ""),
            str(d.get("model") or ""),
            out,
            Usage.from_dict(d.get("usage")),
            KivoraMeta.from_dict(d.get("kivora")),
        )


@dataclass
class ModelPricing:
    input: float = 0.0  # USD per million tokens
    output: float = 0.0
    currency: str = "USD"
    unit: str = "per 1M tokens"


@dataclass
class ModelCapabilities:
    streaming: bool = False
    tools: bool = False
    json_mode: bool = False
    reasoning: bool = False
    vision: bool = False


@dataclass
class Model:
    id: str
    owned_by: Optional[str] = None
    name: Optional[str] = None
    category: Optional[str] = None
    context_length: Optional[int] = None
    max_output_tokens: Optional[int] = None
    capabilities: ModelCapabilities = field(default_factory=ModelCapabilities)
    pricing: ModelPricing = field(default_factory=ModelPricing)
    description: Optional[str] = None
    available: Optional[bool] = None

    @property
    def is_free(self) -> bool:
        return self.pricing.input == 0 and self.pricing.output == 0

    def estimate_cost(self, input_tokens: int, output_tokens: int) -> float:
        """USD cost of a request at the listed price."""
        return (input_tokens * self.pricing.input + output_tokens * self.pricing.output) / 1_000_000

    @classmethod
    def from_dict(cls, d: Mapping[str, Any]) -> Model:
        c = d.get("capabilities") or {}
        p = d.get("pricing") or {}
        return cls(
            id=str(d.get("id")),
            owned_by=d.get("owned_by"),
            name=d.get("name"),
            category=d.get("category"),
            context_length=d.get("context_length"),
            max_output_tokens=d.get("max_output_tokens"),
            capabilities=ModelCapabilities(
                bool(c.get("streaming")),
                bool(c.get("tools")),
                bool(c.get("json_mode")),
                bool(c.get("reasoning")),
                bool(c.get("vision")),
            ),
            pricing=ModelPricing(
                float(p.get("input") or 0),
                float(p.get("output") or 0),
                p.get("currency", "USD"),
                p.get("unit", "per 1M tokens"),
            ),
            description=d.get("description"),
            available=d.get("available"),
        )


@dataclass
class ModelList:
    data: List[Model] = field(default_factory=list)
    meta: ResponseMeta = field(default_factory=ResponseMeta)

    def __iter__(self):  # type: ignore[no-untyped-def]
        return iter(self.data)

    def __len__(self) -> int:
        return len(self.data)


@dataclass
class Wallet:
    available_usd: float = 0.0
    reserved_usd: float = 0.0


@dataclass
class ModelUsage:
    model: str = ""
    requests: int = 0
    charge_micro: int = 0

    @property
    def charge_usd(self) -> float:
        return self.charge_micro / 1_000_000


@dataclass
class UsageReport:
    period_days: int = 30
    requests: int = 0
    input_tokens: int = 0
    output_tokens: int = 0
    charged_usd: float = 0.0
    wallet: Wallet = field(default_factory=Wallet)
    by_model: List[ModelUsage] = field(default_factory=list)
    meta: ResponseMeta = field(default_factory=ResponseMeta)

    @property
    def balance_usd(self) -> float:
        """Spendable wallet balance."""
        return self.wallet.available_usd

    @classmethod
    def from_dict(cls, d: Mapping[str, Any], meta: Optional[ResponseMeta] = None) -> UsageReport:
        w = d.get("wallet") or {}
        return cls(
            int(d.get("period_days") or 0),
            int(d.get("requests") or 0),
            int(d.get("input_tokens") or 0),
            int(d.get("output_tokens") or 0),
            float(d.get("charged_usd") or 0),
            Wallet(float(w.get("available_usd") or 0), float(w.get("reserved_usd") or 0)),
            [
                ModelUsage(str(m.get("model")), int(m.get("requests") or 0), int(m.get("charge_micro") or 0))
                for m in d.get("by_model") or []
            ],
            meta or ResponseMeta(),
        )


@dataclass
class EmbeddingItem:
    index: int
    embedding: List[float]


@dataclass
class EmbeddingResponse:
    data: List[EmbeddingItem] = field(default_factory=list)
    model: str = ""
    usage: Optional[Usage] = None
    kivora: Optional[KivoraMeta] = None
    meta: ResponseMeta = field(default_factory=ResponseMeta)

    @property
    def vectors(self) -> List[List[float]]:
        return [d.embedding for d in self.data]

    @property
    def cost_usd(self) -> Optional[float]:
        return self.kivora.charge_usd if self.kivora else None

    @classmethod
    def from_dict(cls, d: Mapping[str, Any], meta: Optional[ResponseMeta] = None) -> EmbeddingResponse:
        return cls(
            [
                EmbeddingItem(int(i.get("index") or 0), [float(x) for x in i.get("embedding") or []])
                for i in d.get("data") or []
            ],
            str(d.get("model") or ""),
            Usage.from_dict(d.get("usage")),
            KivoraMeta.from_dict(d.get("kivora")),
            meta or ResponseMeta(),
        )


@dataclass
class ImageItem:
    url: Optional[str] = None
    b64_json: Optional[str] = None
    revised_prompt: Optional[str] = None


@dataclass
class ImageResponse:
    data: List[ImageItem] = field(default_factory=list)
    created: int = 0
    kivora: Optional[KivoraMeta] = None
    meta: ResponseMeta = field(default_factory=ResponseMeta)

    @property
    def cost_usd(self) -> Optional[float]:
        return self.kivora.charge_usd if self.kivora else None

    @classmethod
    def from_dict(cls, d: Mapping[str, Any], meta: Optional[ResponseMeta] = None) -> ImageResponse:
        return cls(
            [
                ImageItem(i.get("url"), i.get("b64_json"), i.get("revised_prompt"))
                for i in d.get("data") or []
            ],
            int(d.get("created") or 0),
            KivoraMeta.from_dict(d.get("kivora")),
            meta or ResponseMeta(),
        )


@dataclass
class Account:
    organization: Optional[str] = None
    user_name: Optional[str] = None
    user_email: Optional[str] = None
    features: Dict[str, Any] = field(default_factory=dict)
    meta: ResponseMeta = field(default_factory=ResponseMeta)

    @classmethod
    def from_dict(cls, d: Mapping[str, Any], meta: Optional[ResponseMeta] = None) -> Account:
        u = d.get("user") or {}
        return cls(
            d.get("organization"),
            u.get("name"),
            u.get("email"),
            dict(d.get("features") or {}),
            meta or ResponseMeta(),
        )
