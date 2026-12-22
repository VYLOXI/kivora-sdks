"""Typed errors. Every API failure carries the Kivora code, request id and retryable flag."""

from __future__ import annotations

from collections.abc import Mapping
from typing import Any, Optional


class KivoraError(Exception):
    """Base class of every error raised by this SDK."""


class MissingAPIKeyError(KivoraError):
    """No API key was passed and KIVORA_API_KEY is not set."""


class APIConnectionError(KivoraError):
    """The request never got an HTTP answer (DNS, TLS, reset)."""


class APITimeoutError(APIConnectionError):
    """The request timed out."""


class StreamError(KivoraError):
    """The server reported an error in the middle of a stream."""

    def __init__(self, message: str, code: Optional[str] = None, request_id: Optional[str] = None):
        super().__init__(message)
        self.code = code
        self.request_id = request_id


class APIStatusError(KivoraError):
    """The API answered with a non 2xx status."""

    def __init__(
        self,
        message: str,
        *,
        status: int,
        code: Optional[str] = None,
        type: Optional[str] = None,
        request_id: Optional[str] = None,
        retryable: Optional[bool] = None,
        body: Any = None,
        headers: Optional[Mapping[str, str]] = None,
    ) -> None:
        super().__init__(message)
        self.message = message
        self.status = status
        self.code = code
        self.type = type
        self.request_id = request_id
        self.retryable = retryable
        self.body = body
        self.headers = dict(headers or {})

    def __str__(self) -> str:
        rid = f" (request {self.request_id})" if self.request_id else ""
        return f"{self.status} {self.code or 'error'}: {self.message}{rid}"


class BadRequestError(APIStatusError):
    """400: invalid_request, unsupported_capability, upstream_rejected_request."""


class AuthenticationError(APIStatusError):
    """401: invalid_api_key."""


class InsufficientBalanceError(APIStatusError):
    """402 insufficient_balance: add credit to the wallet."""


class BudgetExceededError(APIStatusError):
    """402 budget_exceeded: a budget or key limit was reached."""


class PermissionDeniedError(APIStatusError):
    """403: model_not_permitted."""


class NotFoundError(APIStatusError):
    """404: model_not_found."""


class ConflictError(APIStatusError):
    """409: idempotency_conflict."""


class RateLimitError(APIStatusError):
    """429: rate_limit_exceeded, service_busy, free_limit_reached."""

    @property
    def retry_after(self) -> Optional[float]:
        raw = self.headers.get("retry-after")
        try:
            return float(raw) if raw is not None else None
        except ValueError:
            return None


class ServerError(APIStatusError):
    """5xx: internal_error, upstream_error, service_unavailable, request_timeout."""


def error_from_response(status: int, body: Any, headers: Mapping[str, str]) -> APIStatusError:
    err = body.get("error") if isinstance(body, dict) else None
    if not isinstance(err, dict):
        err = {}
    message = err.get("message") or (body if isinstance(body, str) and body else f"HTTP {status}")
    kwargs: dict[str, Any] = dict(
        status=status,
        code=err.get("code"),
        type=err.get("type"),
        request_id=err.get("request_id") or headers.get("x-kivora-request-id"),
        retryable=err.get("retryable"),
        body=body,
        headers=headers,
    )
    cls: type[APIStatusError]
    if status == 400:
        cls = BadRequestError
    elif status == 401:
        cls = AuthenticationError
    elif status == 402:
        cls = InsufficientBalanceError if err.get("code") == "insufficient_balance" else BudgetExceededError
    elif status == 403:
        cls = PermissionDeniedError
    elif status == 404:
        cls = NotFoundError
    elif status == 409:
        cls = ConflictError
    elif status == 429:
        cls = RateLimitError
    elif status >= 500:
        cls = ServerError
    else:
        cls = APIStatusError
    return cls(str(message), **kwargs)
