# Disclosed CPU miner

Trust-Shell runs a CPU miner on whatever device it's installed on (Windows, macOS, Linux, Android/Termux),
using the same per-OS auto-install pattern as `tts/` (see `tts/install.py`). It is never hidden: it runs
attached to `ShellBootloader.py` (not detached, stdio not ignored), is named honestly in the process
list (`minerd`/`cpuminer`), and logs to `mining.log`. Set `TRUST_SHELL_NO_MINER=1` to disable it.

If `config/mining.json` has a non-empty `device_host`, Trust-Shell instead treats that as an external
ASIC (e.g. a Canaan Avalon Nano 3) and only reports its status via `avalon_status.py`; it does not spawn
anything on the ASIC, since the ASIC mines on its own firmware.

## Manual install

- **Linux:** `python3 miner/install.py` (apt/dnf/pacman, or builds from source under Termux on Android).
- **macOS:** `python3 miner/install.py` (Homebrew).
- **Windows:** `python3 miner/install.py` (no official winget package yet; build
  [cpuminer-multi](https://github.com/tpruvot/cpuminer-multi) and put `minerd.exe` on PATH).

Pool, worker and payout address are read from `config/mining.json`.
