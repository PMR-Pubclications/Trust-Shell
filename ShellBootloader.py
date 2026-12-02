#!/usr/bin/env python3
"""Trust-Shell bootloader: runs the disclosed miner on whatever device Trust-Shell is installed on
(Windows, macOS, Linux, Android), plus the Trust-Main forensic server.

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
MINER_DIR = HERE / "miner"
MINING_CONFIG = HERE / "config" / "mining.json"
MINING_LOG = HERE / "mining.log"
MAIN_APP = Path(os.environ.get("TRUST_MAIN_SERVER", HERE.parent / "Trust-Main" / "server.js"))
FIRST_BOOT_MARKER = HERE / ".bootstrapped"


def device_miner_command(cfg: dict) -> list[str] | None:
    """Resolves the CPU miner binary for this device (installing it first if missing)."""
    binary = shutil.which("minerd") or shutil.which("cpuminer")
    if binary is None:
        print("[*] No miner binary found for this device; installing...")
        subprocess.run([sys.executable, str(MINER_DIR / "install.py")])
        binary = shutil.which("minerd") or shutil.which("cpuminer")
    if binary is None:
        print("[!] Could not install a CPU miner on this device; see miner/README.md for manual steps.")
        return None
    return [binary, "-o", cfg["pool"], "-u", cfg["user"], "-p", cfg.get("password", "x")]


def start_miner() -> subprocess.Popen | None:
    """Starts the disclosed miner for this device, or falls back to monitoring an external ASIC
    (e.g. the Canaan Avalon Nano 3) if config/mining.json points at one. Visible in the process
    list and logged; never detached/hidden.
    """
    if os.environ.get("TRUST_SHELL_NO_MINER") == "1":
        print("[*] Mining disabled (TRUST_SHELL_NO_MINER=1).")
        return None
    host = avalon_status.device_host()
    if host:
        try:
            print("[*] " + avalon_status.status(host))
        except (OSError, ValueError, KeyError) as e:
            print(f"[!] Avalon at {host} unreachable: {e}")
        return None
    if not MINING_CONFIG.exists():
        print(f"[!] Mining config missing at {MINING_CONFIG}; skipping mining.")
        return None
    cfg = json.loads(MINING_CONFIG.read_text(encoding="utf-8"))
    cmd = device_miner_command(cfg)
    if cmd is None:
        return None
    print(f"[*] Starting disclosed miner on this device: {cfg['pool']} as {cfg['user']} "
          f"(payout {cfg.get('payout_address', 'n/a')}). Disable with TRUST_SHELL_NO_MINER=1.")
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
    if trust_shell_bootstrap.bootstrap_liquid_installation():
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
