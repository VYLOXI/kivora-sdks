from __future__ import annotations

import random
from collections.abc import Mapping
from typing import Optional

RETRY_STATUS = {408, 429, 500, 502, 503, 504}
NEVER_RETRY_CODES = {"free_limit_reached", "insufficient_balance", "budget_exceeded", "idempotency_conflict"}


def should_retry(status: int, code: Optional[str], retryable: Optional[bool]) -> bool:
    if code in NEVER_RETRY_CODES:
        return False
    if retryable is not None and status != 408:
        return bool(retryable)
    return status in RETRY_STATUS


def retry_delay(attempt: int, headers: Optional[Mapping[str, str]], cap: float = 30.0) -> float:
    """Seconds to wait before retry number ``attempt`` (0 based). Retry-After wins."""
    if headers:
        raw = headers.get("retry-after")
        if raw is not None:
            try:
                return max(0.0, min(float(raw), cap))
            except ValueError:
                pass
    base = min(0.5 * (2**attempt), 8.0)
    return base * (0.75 + random.random() * 0.5)
