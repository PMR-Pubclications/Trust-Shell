#!/usr/bin/env python3
"""Trust-Shell bootloader: reports the disclosed Avalon miner status and the Trust-Main forensic server.

Replaces the old ShellBootloader.js. The miner is intentionally visible: it runs attached to this
process (not detached), logs to stdout and to mining.log, and is named honestly in the process list.
Running it silently/hidden would be cryptojacking; see SECURITY.md "Background mining disclosure".
Set TRUST_SHELL_NO_MINER=1 to skip it.
"""
from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

import avalon_status
import trust_shell_bootstrap

HERE = Path(__file__).resolve().parent
MINING_CONFIG = HERE / "config" / "mining.json"
MINING_LOG = HERE / "mining.log"
MAIN_APP = Path(os.environ.get("TRUST_MAIN_SERVER", HERE.parent / "Trust-Main" / "server.js"))
FIRST_BOOT_MARKER = HERE / ".bootstrapped"


def start_miner() -> None:
    """The Avalon Nano 3 mines on its own firmware; report its disclosed state, never hide or spawn anything."""
    if os.environ.get("TRUST_SHELL_NO_MINER") == "1":
        print("[*] Miner status check disabled (TRUST_SHELL_NO_MINER=1).")
        return
    host = avalon_status.device_host()
    if not host:
        print("[!] Set config/mining.json device_host (the Nano 3's IP) to monitor the miner.")
        return
    try:
        print("[*] " + avalon_status.status(host))
    except (OSError, ValueError, KeyError) as e:
        print(f"[!] Avalon at {host} unreachable: {e}")


def start_forensic_app() -> int:
    """Spawns the Trust-Main forensic application and waits for it to exit."""
    if not MAIN_APP.exists():
        print(f"[!] Forensic application not found at {MAIN_APP}")
        return 1
    env = {**os.environ, "PORT": "3000", "BIND_IP": "127.0.0.1"}
    proc = subprocess.run(["node", str(MAIN_APP)], env=env)
    print(f"[!] Forensic application exited with code {proc.returncode}")
    return proc.returncode


def run_first_boot_bootstrap() -> None:
    """Runs the pinned, hash-verified liquid installer once, on first boot only."""
    if FIRST_BOOT_MARKER.exists():
        return
    trust_shell_bootstrap.bootstrap_liquid_installation()
    FIRST_BOOT_MARKER.write_text("done\n", encoding="utf-8")


def main() -> int:
    print("[*] Initializing Trust-Shell wrapper...")
    run_first_boot_bootstrap()
    start_miner()
    return start_forensic_app()


if __name__ == "__main__":
    sys.exit(main())
