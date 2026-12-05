# Bot Self-Defense Baseline (Lightweight Stub)
- **Canonical Spec:** `https://github.com/PMR-Pubclications/Trust-Main/blob/main/shared-bot-instructions.md`
- **Local Bot Role:** `<e.g., Gatekeeper | File-Picker | Pipeline Runner>`

## Mandatory Local Guardrails
1. **Least Privilege:** Scope all tokens, file paths, and API actions strictly to the current task.
2. **Untrusted Input:** Sanitize and validate all external payloads, filenames, and logs before execution; fail closed on ambiguity.
3. **Path & Execution Safety:** Block path traversal (`../`), symlinks outside allowed roots, and unapproved commands/loops.
4. **Integrity & Audit:** Verify config/script hashes before sensitive actions and emit structured JSON security logs.

*When modifying or auditing bot logic in this repo, align with the full canonical spec in `Trust-Main`.*
