"""Warden security bot internal self-defense wrapper for Trust-Main."""

from __future__ import annotations

import base64
import hashlib
import json
import re
import subprocess
import time
import urllib.parse
from dataclasses import dataclass, field
from pathlib import Path
from typing import Any, Callable


@dataclass(frozen=True)
class WardenPolicy:
    allowed_roots: tuple[Path, ...]
    allowed_hosts: tuple[str, ...]
    allowed_commands: tuple[tuple[str, ...], ...]
    protected_files: tuple[Path, ...] = ()
    expected_hashes: dict[str, str] = field(default_factory=dict)
    max_steps: int = 20
    command_timeout_sec: float = 10.0
    fail_closed: bool = True
    secret_patterns: tuple[re.Pattern[str], ...] = (
        re.compile(r"(?i)(token|secret|password|api[_-]?key|bearer)\s*[:=]\s*['\"]?[\w\-./+]{8,}"),
        re.compile(r"\b(ghp_|github_pat_)[A-Za-z0-9_]{10,}\b"),
    )


@dataclass
class WardenAuditLog:
    bot_name: str = "warden"
    steps_used: int = 0
    events: list[dict[str, Any]] = field(default_factory=list)

    def record(self, category: str, decision: str, detail: str) -> None:
        self.events.append(
            {
                "ts": round(time.time(), 3),
                "bot": self.bot_name,
                "category": category,
                "decision": decision,
                "detail": detail,
            }
        )


class WardenDefenseGuard:
    """Hardens the Warden security bot against alert poisoning, tampering, and bypass."""

    CONTROL_CHARS = re.compile(r"[\x00-\x08\x0b\x0c\x0e-\x1f\u200b-\u200f\u202a-\u202e]")

    def __init__(self, policy: WardenPolicy) -> None:
        self.policy = policy
        self.audit = WardenAuditLog()

    def scrub_text(self, value: str) -> str:
        """Strips hidden/control characters and redacts secrets in alerts or logs."""
        cleaned = self.CONTROL_CHARS.sub("", value)
        for pattern in self.policy.secret_patterns:
            cleaned = pattern.sub("[REDACTED]", cleaned)
        return cleaned

    def sanitize_alert_input(self, raw: str) -> str:
        """Normalizes and decodes external/log/alert text before security evaluation."""
        current = self.scrub_text(raw)
        try:
            unquoted = urllib.parse.unquote(current)
            if unquoted != current:
                current = self.scrub_text(urllib.parse.unquote(unquoted))
        except Exception:
            self.audit.record("alert_input", "deny", "malformed URL encoding")
            if self.policy.fail_closed:
                raise PermissionError("Warden rejected malformed alert payload")

        compact = "".join(current.split())
        if len(compact) >= 16 and len(compact) % 4 == 0 and re.fullmatch(r"[A-Za-z0-9+/=]+", compact):
            try:
                decoded = base64.b64decode(compact, validate=True).decode("utf-8", errors="ignore")
                if decoded and all(ch.isprintable() or ch.isspace() for ch in decoded):
                    current = f"{current} | decoded:{self.scrub_text(decoded)}"
            except Exception:
                pass
        return current

    def check_budget(self) -> None:
        self.audit.steps_used += 1
        if self.audit.steps_used > self.policy.max_steps:
            self.audit.record("execution_budget", "deny", "max_steps exceeded")
            raise RuntimeError("Warden step budget exceeded; failing closed")

    @staticmethod
    def sha256_file(path: Path) -> str:
        digest = hashlib.sha256()
        with path.open("rb") as handle:
            for chunk in iter(lambda: handle.read(65536), b""):
                digest.update(chunk)
        return digest.hexdigest()

    def verify_protected_integrity(self) -> None:
        """Ensures Warden's own rules, configs, and critical files have not been tampered with."""
        self.check_budget()
        for target in self.policy.protected_files:
            resolved = target.resolve(strict=False)
            if target.is_symlink() or not resolved.exists() or not resolved.is_file():
                self.audit.record("self_integrity", "deny", f"missing or symlinked protected file: {resolved}")
                raise PermissionError(f"Protected file check failed: {resolved}")

            expected = self.policy.expected_hashes.get(str(target)) or self.policy.expected_hashes.get(str(resolved))
            if expected:
                actual = self.sha256_file(resolved)
                if actual.lower() != expected.lower():
                    self.audit.record("self_integrity", "deny", f"hash mismatch on {resolved}")
                    raise PermissionError(f"Integrity mismatch detected on {resolved}")
                self.audit.record("self_integrity", "allow", f"verified hash for {resolved}")

    def resolve_safe_path(self, target: str | Path, *, allow_write: bool = False) -> Path:
        """Enforces root containment, blocks symlinks, and protects security rule files."""
        self.check_budget()
        cleaned_str = self.sanitize_alert_input(str(target)).split(" | decoded:", 1)[0]
        candidate = Path(cleaned_str)

        if candidate.is_symlink():
            self.audit.record("path_boundary", "deny", f"symlink rejected: {self.scrub_text(str(target))}")
            raise PermissionError("Symlink targets are blocked by Warden policy")

        resolved = candidate.resolve(strict=False)
        protected_resolved = {p.resolve(strict=False) for p in self.policy.protected_files}
        if allow_write and resolved in protected_resolved:
            self.audit.record("path_boundary", "deny", f"write blocked to protected file: {resolved}")
            raise PermissionError(f"Cannot overwrite protected file: {resolved}")

        for root in self.policy.allowed_roots:
            allowed_root = root.resolve(strict=False)
            if resolved == allowed_root or allowed_root in resolved.parents:
                self.audit.record("path_boundary", "allow", str(resolved))
                return resolved

        self.audit.record("path_boundary", "deny", f"outside allowed roots: {resolved}")
        raise PermissionError(f"Path outside Warden allowed roots: {resolved}")

    def validate_host(self, url_or_host: str) -> str:
        """Restricts Warden outbound checks or telemetry calls to allowlisted hosts only."""
        self.check_budget()
        normalized = self.sanitize_alert_input(url_or_host)
        parsed = urllib.parse.urlparse(normalized if "://" in normalized else f"https://{normalized}")
        host = (parsed.hostname or "").lower()
        if host not in {h.lower() for h in self.policy.allowed_hosts}:
            self.audit.record("egress_boundary", "deny", f"blocked host: {self.scrub_text(host)}")
            raise PermissionError(f"Host not in Warden allowlist: {host}")
        self.audit.record("egress_boundary", "allow", host)
        return host

    def run_guarded_command(self, args: list[str], cwd: Path) -> subprocess.CompletedProcess[str]:
        """Executes only allowlisted argv arrays with strict timeouts and no shell."""
        self.check_budget()
        safe_cwd = self.resolve_safe_path(cwd)
        normalized_args = [self.sanitize_alert_input(a).split(" | decoded:", 1)[0] for a in args]

        matched_prefix = next(
            (prefix for prefix in self.policy.allowed_commands if tuple(normalized_args[: len(prefix)]) == prefix),
            None,
        )
        if not matched_prefix:
            self.audit.record(
                "command_boundary",
                "deny",
                f"blocked argv: {self.scrub_text(' '.join(normalized_args))}",
            )
            raise PermissionError("Command not in Warden allowlist")

        proc = subprocess.run(
            normalized_args,
            cwd=safe_cwd,
            shell=False,
            capture_output=True,
            text=True,
            timeout=self.policy.command_timeout_sec,
            check=False,
        )
        self.audit.record("command_boundary", "allow", f"rc={proc.returncode} cmd={matched_prefix[0]}")
        return proc

    def export_audit_json(self) -> str:
        sanitized = [{**ev, "detail": self.scrub_text(str(ev.get("detail", "")))} for ev in self.audit.events]
        return json.dumps(sanitized, indent=2)


def run_warden_task(guard: WardenDefenseGuard, task_fn: Callable[[WardenDefenseGuard], Any]) -> Any:
    """Verifies Warden integrity up front and fails closed on any security or policy error."""
    try:
        guard.verify_protected_integrity()
        return task_fn(guard)
    except Exception as exc:
        guard.audit.record("warden_lifecycle", "fail_closed", guard.scrub_text(str(exc)))
        if guard.policy.fail_closed:
            return {"status": "halted_fail_closed", "audit": json.loads(guard.export_audit_json())}
        raise
