from __future__ import annotations

import hashlib
import hmac
import json
from pathlib import Path
from typing import Any

from engineer_defense import DefensePolicy, EngineerDefenseGuard


def make_bot_guard(
    bot_name: str,
    allowed_roots: tuple[Path, ...],
    allowed_hosts: tuple[str, ...] = (),
    max_steps: int = 25,
) -> EngineerDefenseGuard:
    """Create a bot-scoped EngineerDefenseGuard using Trust-Main's policy."""
    policy = DefensePolicy(
        allowed_roots=allowed_roots,
        allowed_hosts=allowed_hosts,
        allowed_commands=(),  # Keep shell execution disabled inside liaison/gate bots.
        max_steps=max_steps,
        fail_closed=True,
    )
    guard = EngineerDefenseGuard(policy=policy)
    guard.audit.bot_name = bot_name
    return guard


def verify_known_signature(
    guard: EngineerDefenseGuard,
    payload: dict[str, Any],
    signature_hex: str,
    signing_key: bytes,
    label: str = "envelope",
) -> bool:
    """Scrub/normalize text fields, check size, and verify expected HMAC signature."""
    guard.check_budget()
    raw = json.dumps(payload, sort_keys=True, separators=(",", ":")).encode("utf-8")
    if len(raw) > guard.policy.max_payload_bytes:
        guard.audit.record("payload_boundary", "deny", f"{label} exceeded max_payload_bytes")
        return False

    # Inspect decoded/scrubbed text for hidden control chars or leaked secrets.
    _ = guard.normalize_and_decode(raw.decode("utf-8", errors="replace"))
    expected = hmac.new(signing_key, raw, hashlib.sha256).hexdigest()
    ok = hmac.compare_digest(expected, signature_hex)
    guard.audit.record("signature_check", "allow" if ok else "deny", label)
    return ok
