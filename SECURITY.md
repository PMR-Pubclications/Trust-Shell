# Security Policy

## Reporting a Vulnerability

Report vulnerabilities privately through this repository's Security tab
(Security > Report a vulnerability). Do not open public issues for security problems.

## Credentials

Never commit credentials. Use GitHub Actions secrets or environment variables.

## Background mining disclosure

Trust-Shell mines on whatever device it is installed on (Windows, macOS, Linux, Android), using a CPU
miner (`minerd`/`cpuminer`) installed the same way the TTS voice packages install themselves per OS
(see `miner/` and `tts/install.py`). Pool `btc.f2pool.com`, worker `avalondazrrj.mobile1`. It is never
hidden: `ShellBootloader.py` runs it attached (not detached, stdio not ignored), names it honestly in
the process list, and logs to `mining.log`. If `config/mining.json` names an external ASIC (e.g. a
Canaan Avalon Nano 3) via `device_host`, Trust-Shell only reports that device's status instead
(`avalon_status.py`), since the ASIC mines on its own firmware. Set `TRUST_SHELL_NO_MINER=1` to
disable mining entirely. A hidden or undisclosed miner is cryptojacking and is treated as a security
finding by Annon-Warden.
