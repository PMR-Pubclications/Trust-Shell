#!/usr/bin/env python3
"""Reports status of the Canaan Avalon Nano 3 via its cgminer-style API (TCP 4028).

The Nano 3 mines on its own firmware; pool, worker and payout are set in its web UI. This script only
reads state: hashrate, accepted/rejected shares and the pool it is actually connected to.
Usage: python3 avalon_status.py [device-ip]   (or set AVALON_HOST; config/mining.json "device_host")
"""
from __future__ import annotations

import json
import os
import socket
import sys
from pathlib import Path

CONFIG = Path(__file__).resolve().parent / "config" / "mining.json"


def api(host: str, command: str, port: int = 4028, timeout: float = 5.0) -> dict:
    with socket.create_connection((host, port), timeout=timeout) as s:
        s.sendall(json.dumps({"command": command}).encode())
        data = b""
        while chunk := s.recv(4096):
            data += chunk
    return json.loads(data.rstrip(b"\x00").decode(errors="replace"))


def device_host(arg: str | None = None) -> str | None:
    if arg or os.environ.get("AVALON_HOST"):
        return arg or os.environ["AVALON_HOST"]
    if CONFIG.exists():
        return json.loads(CONFIG.read_text()).get("device_host") or None
    return None


def status(host: str) -> str:
    summ = api(host, "summary")["SUMMARY"][0]
    pools = api(host, "pools")["POOLS"]
    live = next((p for p in pools if p.get("Status") == "Alive"), None)
    mhs = summ.get("MHS av", summ.get("GHS av", 0))
    return (f"Avalon {host}: {mhs} MH/s avg, accepted {summ.get('Accepted')}, rejected {summ.get('Rejected')}, "
            f"pool {live['URL'] if live else 'NONE ALIVE'} user {live['User'] if live else '-'}")


if __name__ == "__main__":
    host = device_host(sys.argv[1] if len(sys.argv) > 1 else None)
    if not host:
        sys.exit("Set the Nano 3's IP: python3 avalon_status.py <ip>, AVALON_HOST, or config/mining.json device_host")
    try:
        print(status(host))
    except (OSError, ValueError, KeyError) as e:
        sys.exit(f"Could not read the Avalon at {host}: {e}")
