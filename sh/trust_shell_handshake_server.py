#!/usr/bin/env python3
import hashlib
import hmac
import json
import os
import sqlite3
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

RBAC_PATH = Path(os.environ.get("TRUST_SHELL_RBAC_PATH", "/etc/trust_shell/trust_shell_rbac.json"))
NONCE_DB_PATH = Path(os.environ.get("TRUST_SHELL_NONCE_DB", "/var/lib/trust_shell/handshake_nonces.sqlite"))
TRADER_SECRET_HEX = os.environ["TRUST_SHELL_TRADER_HMAC_HEX"]
SHELL_ACK_SECRET_HEX = os.environ.get("TRUST_SHELL_ACK_HMAC_HEX", TRADER_SECRET_HEX)


def init_nonce_db(db_path: Path) -> sqlite3.Connection:
    db_path.parent.mkdir(parents=True, exist_ok=True)
    conn = sqlite3.connect(str(db_path))
    conn.execute(
        """
        CREATE TABLE IF NOT EXISTS used_nonces (
            nonce TEXT PRIMARY KEY,
            principal TEXT NOT NULL,
            seen_epoch INTEGER NOT NULL
        )
        """
    )
    conn.commit()
    return conn


def claim_nonce(conn: sqlite3.Connection, nonce: str, principal: str, now_epoch: int, ttl_seconds: int) -> bool:
    cutoff = now_epoch - ttl_seconds
    with conn:
        conn.execute("DELETE FROM used_nonces WHERE seen_epoch < ?", (cutoff,))
        cur = conn.execute(
            "INSERT OR IGNORE INTO used_nonces (nonce, principal, seen_epoch) VALUES (?, ?, ?)",
            (nonce, principal, now_epoch),
        )
        return cur.rowcount == 1


def sign_ack(session_id: str, principal: str, role: str, scope: str, nonce: str, ack_epoch: int) -> str:
    canonical = f"ACK|{session_id}|{principal}|{role}|{scope}|{nonce}|{ack_epoch}".encode("utf-8")
    return hmac.new(bytes.fromhex(SHELL_ACK_SECRET_HEX), canonical, hashlib.sha256).hexdigest()


class TrustShellHandshakeHandler(BaseHTTPRequestHandler):
    def do_POST(self) -> None:
        if self.path != "/v1/handshake":
            self._send_json(404, {"ok": False, "reason": "not_found"})
            return

        length = int(self.headers.get("Content-Length", "0"))
        raw = self.rfile.read(length)
        try:
            payload = json.loads(raw.decode("utf-8"))
        except Exception:
            self._send_json(400, {"ok": False, "reason": "invalid_json"})
            return

        rbac = json.loads(RBAC_PATH.read_text(encoding="utf-8"))
        principal = payload.get("principal", "")
        target = payload.get("target", "")
        scope = payload.get("scope", "")
        ts = payload.get("timestamp_epoch")
        nonce = payload.get("nonce", "")
        sig = payload.get("signature_hex", "")

        if target != "Trust-Shell":
            self._send_json(403, {"ok": False, "reason": "invalid_target"})
            return

        role = rbac.get("principal_bindings", {}).get(principal)
        if role != "Trust-Admin":
            self._send_json(403, {"ok": False, "reason": "role_not_trust_admin"})
            return

        role_cfg = rbac["roles"]["Trust-Admin"]
        if scope in role_cfg["denied_scopes"] or scope not in role_cfg["allowed_scopes"]:
            self._send_json(403, {"ok": False, "reason": "scope_denied"})
            return

        now_epoch = int(time.time())
        skew = int(role_cfg["max_skew_seconds"])
        if not isinstance(ts, int) or abs(now_epoch - ts) > skew:
            self._send_json(401, {"ok": False, "reason": "stale_or_future_timestamp"})
            return

        canonical = f"{principal}|Trust-Shell|{scope}|{ts}|{nonce}".encode("utf-8")
        expected = hmac.new(bytes.fromhex(TRADER_SECRET_HEX), canonical, hashlib.sha256).hexdigest()
        if not hmac.compare_digest(expected, sig):
            self._send_json(401, {"ok": False, "reason": "bad_signature"})
            return

        conn = init_nonce_db(NONCE_DB_PATH)
        try:
            if not nonce or not claim_nonce(conn, nonce, principal, now_epoch, ttl_seconds=skew * 2):
                self._send_json(409, {"ok": False, "reason": "nonce_replay"})
                return
        finally:
            conn.close()

        session_id = uuid.uuid4().hex
        ack_sig = sign_ack(session_id, principal, role, scope, nonce, now_epoch)
        self._send_json(
            200,
            {
                "ok": True,
                "session_id": session_id,
                "principal": principal,
                "role": role,
                "scope": scope,
                "nonce": nonce,
                "ack_epoch": now_epoch,
                "ack_alg": "HMAC-SHA256",
                "ack_signature_hex": ack_sig,
            },
        )

    def _send_json(self, code: int, body: dict) -> None:
        encoded = json.dumps(body).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(encoded)))
        self.end_headers()
        self.wfile.write(encoded)

    def log_message(self, format: str, *args) -> None:
        return


def main() -> None:
    listen_host = os.environ.get("TRUST_SHELL_BIND_HOST", "127.0.0.1")
    listen_port = int(os.environ.get("TRUST_SHELL_BIND_PORT", "8443"))
    server = ThreadingHTTPServer((listen_host, listen_port), TrustShellHandshakeHandler)
    server.serve_forever()


if __name__ == "__main__":
    main()
