#!/usr/bin/env bash
# Installs the disclosed CPU miner (cpuminer) for this device on Linux, including Termux/Android.
set -euo pipefail
if command -v pkg >/dev/null && [ -d "${PREFIX:-}" ]; then
  # Termux (Android): no prebuilt cpuminer package, build cpuminer-multi from source.
  pkg install -y clang make automake autoconf libtool git
  [ -d "$HOME/cpuminer-multi" ] || git clone --depth 1 https://github.com/tpruvot/cpuminer-multi "$HOME/cpuminer-multi"
  cd "$HOME/cpuminer-multi" && ./autogen.sh && ./configure CFLAGS="-O3" && make -j"$(nproc)"
  mkdir -p "$PREFIX/bin" && cp cpuminer "$PREFIX/bin/minerd"
  exit 0
fi
SUDO=""; [ "$(id -u)" -ne 0 ] && SUDO="sudo"
if command -v apt-get >/dev/null; then
  $SUDO apt-get update -qq && $SUDO apt-get install -y -qq cpuminer
elif command -v dnf >/dev/null; then
  $SUDO dnf install -y cpuminer
elif command -v pacman >/dev/null; then
  $SUDO pacman -S --noconfirm cpuminer
else
  echo "Unsupported package manager; build https://github.com/tpruvot/cpuminer-multi manually." >&2; exit 1
fi
