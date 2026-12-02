# Security Policy

## Reporting a Vulnerability

Report vulnerabilities privately through this repository's Security tab
(Security > Report a vulnerability). Do not open public issues for security problems.

## Credentials

Never commit credentials. Use GitHub Actions secrets or environment variables.

## Background mining disclosure

A Canaan Avalon Nano 3 mines Bitcoin on its own firmware (pool `btc.f2pool.com`, worker
`avalondazrrj.mobile1`). It is never hidden: `ShellBootloader.py` and `avalon_status.py` only read and print its
hashrate, shares and active pool, so any unexpected pool change is visible. Set `TRUST_SHELL_NO_MINER=1` to
skip the check. A hidden or undisclosed miner is cryptojacking and is treated as a security finding by Annon-Warden.
