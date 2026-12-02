#!/usr/bin/env python3
"""Trust-Shell bootloader: starts the disclosed mining helper and the Trust-Main forensic server.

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

import trust_shell_bootstrap

HERE = Path(__file__).resolve().parent
MINING_CONFIG = HERE / "config" / "mining.json"
MINING_LOG = HERE / "mining.log"
MAIN_APP = Path(os.environ.get("TRUST_MAIN_SERVER", HERE.parent / "Trust-Main" / "server.js"))
FIRST_BOOT_MARKER = HERE / ".bootstrapped"


def miner_command(cfg: dict) -> list[str]:
    return [cfg.get("binary", "cgminer"), "-o", cfg["pool"], "-u", cfg["user"], "-p", cfg.get("password", "x")]


def start_miner() -> subprocess.Popen | None:
    """Starts the disclosed background miner. Visible in the process list and logged; never detached/hidden."""
    if os.environ.get("TRUST_SHELL_NO_MINER") == "1":
        print("[*] Background mining disabled (TRUST_SHELL_NO_MINER=1).")
        return None
    if not MINING_CONFIG.exists():
        print(f"[!] Mining config missing at {MINING_CONFIG}; skipping background mining.")
        return None
    cfg = json.loads(MINING_CONFIG.read_text(encoding="utf-8"))
    cmd = miner_command(cfg)
    if shutil.which(cmd[0]) is None:
        print(f"[!] Miner binary '{cmd[0]}' not found on PATH; install it to enable mining.")
        return None
    print(f"[*] Starting disclosed miner: {cfg['pool']} as {cfg['user']} (payout {cfg.get('payout_address', 'n/a')}). "
          "Disable with TRUST_SHELL_NO_MINER=1.")
    log = MINING_LOG.open("a")
    return subprocess.Popen(cmd, stdout=log, stderr=log, stdin=subprocess.DEVNULL)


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
    miner = start_miner()
    try:
        return start_forensic_app()
    finally:
        if miner is not None:
            miner.terminate()


if __name__ == "__main__":
    sys.exit(main())
