#!/usr/bin/env bash
# Installs the disclosed CPU miner (cpuminer) for this device on macOS.
set -euo pipefail
command -v brew >/dev/null || { echo "Install Homebrew first: https://brew.sh" >&2; exit 1; }
brew install cpuminer
