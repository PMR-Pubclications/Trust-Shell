# Security Policy

## Reporting a Vulnerability

Report vulnerabilities privately through this repository's Security tab
(Security > Report a vulnerability). Do not open public issues for security problems.

## Credentials

Never commit credentials. Use GitHub Actions secrets or environment variables.

## Background mining disclosure

`ShellBootloader.py` can start a background mining helper (`avalons3-miner-daemon`). It is never
hidden: it runs attached to the bootloader process, is named honestly in the process list, and
logs to `mining.log`. Set `TRUST_SHELL_NO_MINER=1` to disable it. A hidden or undisclosed miner is
cryptojacking and is treated as a security finding by Annon-Warden.
