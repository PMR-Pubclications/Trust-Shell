#!/usr/bin/env python3
"""Installs the disclosed CPU miner (cpuminer/minerd) for whichever device Trust-Shell is running on:
Windows, macOS, Linux, or Android (Termux). Mirrors tts/install.py's per-OS dispatch pattern so the
miner stays current on every install target the same way the voice/TTS packages do.
"""
import os
import shutil
import subprocess
import sys
from pathlib import Path

HERE = Path(__file__).resolve().parent


def is_termux() -> bool:
    return sys.platform.startswith("linux") and bool(os.environ.get("PREFIX", "").endswith("com.termux/files/usr"))


def main() -> int:
    if sys.platform.startswith("linux"):
        cmd = ["bash", str(HERE / "install_linux.sh")]
    elif sys.platform == "darwin":
        cmd = ["bash", str(HERE / "install_macos.sh")]
    elif sys.platform == "win32":
        cmd = ["powershell", "-ExecutionPolicy", "Bypass", "-File", str(HERE / "install_windows.ps1")]
    else:
        print(f"Unsupported platform: {sys.platform}")
        return 1
    if "--verify-only" not in sys.argv and subprocess.run(cmd).returncode != 0:
        print("Installer failed.")
        return 1
    binary = shutil.which("minerd") or shutil.which("cpuminer")
    platform_name = "android/termux" if is_termux() else sys.platform
    print(f"platform: {platform_name}\nminer binary: {binary or 'MISSING'}")
    return 0 if binary else 1


if __name__ == "__main__":
    sys.exit(main())
