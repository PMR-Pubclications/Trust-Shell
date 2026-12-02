#!/usr/bin/env python3
"""Fetches the Trust-Main liquid installer pinned to a known commit and SHA-256, then runs it.

The old version fetched from the mutable "main" branch and ran it with no integrity check, which
let anyone who could write to Trust-Main run arbitrary code here on first boot. This version is
pinned and verified; it refuses to run anything that does not match PINNED_SHA256.
"""
from __future__ import annotations

import hashlib
import os
import subprocess
import sys
import urllib.request

PINNED_COMMIT = "c40c3b50f560480a98f54c045653453539bc9ca1"
PINNED_SHA256 = "da3ee60f4ecec0952fafc04b11849af4ca98b4edf649cb37a0675cb89ef0ea25"
INSTALLER_URL = (
    f"https://raw.githubusercontent.com/PMR-Pubclications/Trust-Main/{PINNED_COMMIT}/asset/py/liquid-installer.py"
)
LOCAL_INSTALLER_PATH = "liquid-installer.py"


def bootstrap_liquid_installation() -> bool:
    """Pulls the master liquid installer script from Trust-Main (pinned commit) and runs it."""
    print(f"[BOOTSTRAP] Fetching liquid installer pinned to commit {PINNED_COMMIT}...")
    try:
        with urllib.request.urlopen(INSTALLER_URL, timeout=30) as r:
            payload = r.read()
        digest = hashlib.sha256(payload).hexdigest()
        if digest != PINNED_SHA256:
            raise ValueError(f"integrity check failed: expected {PINNED_SHA256}, got {digest}. Refusing to run it.")
        with open(LOCAL_INSTALLER_PATH, "wb") as f:
            f.write(payload)
        print("[BOOTSTRAP] Integrity verified. Executing local architecture deployment...")
        subprocess.run([sys.executable, LOCAL_INSTALLER_PATH], check=True)
        print("[BOOTSTRAP] Installation lifecycle complete.")
        return True
    except Exception as e:
        print(f"[BOOTSTRAP ERROR] Failed to execute bootstrap sequence: {e}")
        return False
    finally:
        if os.path.exists(LOCAL_INSTALLER_PATH):
            os.remove(LOCAL_INSTALLER_PATH)


if __name__ == "__main__":
    bootstrap_liquid_installation()
