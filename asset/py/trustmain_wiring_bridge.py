from __future__ import annotations

import hashlib
import hmac
import json
import time
from typing import Callable


class ReplayCache:
    """Bounded in-memory nonce guard; swap for persistent store if multi-worker."""

    def __init__(self, ttl_s: int = 300) -> None:
        self.ttl_s = ttl_s
        self._seen: dict[str, int] = {}

    def seen_or_record(self, nonce: str, now: int) -> bool:
        expired = [k for k, ts in self._seen.items() if now - ts > self.ttl_s]
        for k in expired:
            del self._seen[k]
        if nonce in self._seen:
            return True
        self._seen[nonce] = now
        return False


def verify_and_dispatch_wiring(
    raw_body: bytes,
    headers: dict[str, str],
    bridge_key: bytes,
    build_signed_wiring_fn: Callable[[dict], dict],
    replay_cache: ReplayCache,
    max_skew_s: int = 120,
) -> tuple[int, dict]:
    norm_headers = {k.lower(): v for k, v in headers.items()}
    sig = norm_headers.get("x-trust-signature", "")
    nonce = norm_headers.get("x-trust-nonce", "")
    ts_raw = norm_headers.get("x-trust-timestamp", "")

    if not sig or not nonce or not ts_raw.isdigit():
        return 401, {"ok": False, "error": "missing_bridge_auth_headers"}

    now = int(time.time())
    ts = int(ts_raw)
    if abs(now - ts) > max_skew_s:
        return 401, {"ok": False, "error": "bridge_timestamp_skew"}

    if replay_cache.seen_or_record(nonce, now):
        return 409, {"ok": False, "error": "replay_nonce_detected"}

    expected = hmac.new(bridge_key, raw_body, hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected, sig):
        return 403, {"ok": False, "error": "invalid_bridge_signature"}

    try:
        envelope = json.loads(raw_body.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        return 400, {"ok": False, "error": "invalid_json_envelope"}

    if envelope.get("source_repo") != "Trust-Shell" or envelope.get("target_repo") != "Trust-Main":
        return 400, {"ok": False, "error": "invalid_bridge_routing"}

    payload = envelope.get("payload")
    if not isinstance(payload, dict):
        return 400, {"ok": False, "error": "missing_wiring_payload"}

    try:
        receipt = build_signed_wiring_fn(payload)
        return 200, receipt
    except ValueError as exc:
        return 422, {"ok": False, "error": str(exc)}
