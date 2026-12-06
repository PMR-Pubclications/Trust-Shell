import argparse
import importlib.util
import json
from pathlib import Path
import sys
from typing import Any, Callable, Dict, Optional


def _load_module_from_path(module_name: str, file_path: Path):
    """Loads a Python module directly from a file path without package nesting."""
    target_path = Path(file_path)
    if not target_path.exists():
        raise FileNotFoundError(f"Required module not found: {target_path}")
    spec = importlib.util.spec_from_file_location(module_name, str(target_path))
    if not spec or not spec.loader:
        raise ImportError(f"Failed to load module spec from {target_path}")
    mod = importlib.util.module_from_spec(spec)
    sys.modules[module_name] = mod
    spec.loader.exec_module(mod)
    return mod


def _default_direct_translator(source_text: str, source_language: str, target_language: str) -> str:
    """
    Placeholder direct translation hook. Replace with your offline/local model or
    API call that translates directly from source_language to target_language without
    pivoting through pre-existing English translations.
    """
    return f"[Direct {source_language} -> {target_language}]: {source_text}"


class TrustShellLibrarianCLI:
    """
    CLI command handler for Trust-Shell that connects to Librarian:
      - `query`    : Run a Bottom-to-Top + copyright-guarded research query.
      - `feedback` : Record accept/reject feedback and witness preferences in trust-settings/.
      - `logs`     : Inspect recent local and Drive research logs.
    """

    def __init__(
        self,
        repo_root: Optional[Path] = None,
        local_log_path: Optional[Path] = None,
        translator_fn: Optional[Callable[[str, str, str], str]] = None,
        encrypt_fn: Optional[Callable[[bytes], bytes]] = None,
        decrypt_fn: Optional[Callable[[bytes], bytes]] = None,
    ) -> None:
        self.repo_root = Path(repo_root) if repo_root else Path(__file__).resolve().parent.parent
        self.trust_shell_dir = self.repo_root / "Trust-Shell"
        self.research_dir = self.repo_root / "research"
        self.data_dir = self.research_dir / "data"
        self.local_log_path = (
            Path(local_log_path)
            if local_log_path
            else self.trust_shell_dir / "logs" / "librarian_cli.jsonl"
        )
        self._translator_fn = translator_fn or _default_direct_translator
        self._encrypt_fn = encrypt_fn
        self._decrypt_fn = decrypt_fn

        self._onboarding_mod = _load_module_from_path(
            "trust_shell_onboarding", self.trust_shell_dir / "onboarding.py"
        )
        self._drive_mod = _load_module_from_path(
            "trust_main_drive_storage", self.research_dir / "drive_storage.py"
        )
        self._b2t_mod = _load_module_from_path(
            "trust_main_bottom_to_top", self.research_dir / "bottom_to_top.py"
        )
        self._librarian_mod = _load_module_from_path(
            "trust_main_librarian", self.research_dir / "librarian.py"
        )

    def _build_bot(self, headless_console: bool = False):
        """Authenticates Google Drive via Trust-Shell onboarding and builds Librarian."""
        onboarding = self._onboarding_mod.TrustShellOnboarding(
            client_secrets_path=self.trust_shell_dir / "credentials" / "google_client_secret.json",
            token_store_path=self.trust_shell_dir / "credentials" / "drive_token.enc",
            research_dir=self.research_dir,
            encrypt_fn=self._encrypt_fn,
            decrypt_fn=self._decrypt_fn,
        )
        creds = onboarding.authenticate_google_drive(headless_console=headless_console)
        drive_storage = self._drive_mod.GoogleDriveResearchStorage(credentials=creds)
        b2t_search = self._b2t_mod.build_default_bottom_to_top_search(
            local_data_dir=self.data_dir
        )
        bot = self._librarian_mod.Librarian(
            drive_adapter=drive_storage,
            bottom_to_top_search_fn=b2t_search,
            direct_translate_fn=self._translator_fn,
        )
        return bot, drive_storage

    def _append_local_log(self, entry: Dict[str, Any]) -> str:
        """Appends a JSONL audit record locally for offline/shell visibility."""
        self.local_log_path.parent.mkdir(parents=True, exist_ok=True)
        with self.local_log_path.open("a", encoding="utf-8") as fh:
            fh.write(json.dumps(entry, ensure_ascii=False) + "\n")
        return str(self.local_log_path)

    def _sync_session_log_to_drive(self, drive_storage: Any, event_type: str, payload: Dict[str, Any]) -> str:
        """Writes an individual CLI event log into Google Drive /research."""
        from datetime import datetime, timezone

        stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
        filename = f"{stamp}_cli_{event_type}.json"
        drive_storage.write_text_file(
            folder_name="research",
            file_name=filename,
            content=json.dumps(payload, indent=2, ensure_ascii=False),
            mime_type="application/json",
        )
        return f"research/{filename}"

    def handle_query(self, args: argparse.Namespace) -> Dict[str, Any]:
        """Executes a research query through Librarian and logs the output."""
        from datetime import datetime, timezone

        bot, drive_storage = self._build_bot(headless_console=args.headless)
        result = bot.research(
            query=args.query,
            target_language=args.target_lang,
            save_to_drive=not args.no_drive_save,
        )

        log_entry: Dict[str, Any] = {
            "timestamp_utc": datetime.now(timezone.utc).isoformat(),
            "command": "query",
            "query": args.query,
            "target_language": args.target_lang,
            "selected_title": result.get("selected_title"),
            "creation_year": result.get("creation_year"),
            "original_language": result.get("original_language"),
            "predates_copyright_law": result.get("predates_copyright_law"),
            "saved_to_drive": result.get("saved_to_drive"),
            "resolved_text": result.get("resolved_text"),
        }

        if not args.no_drive_save:
            log_entry["cli_event_drive_path"] = self._sync_session_log_to_drive(
                drive_storage=drive_storage,
                event_type="query",
                payload=log_entry,
            )

        log_entry["local_log_path"] = self._append_local_log(log_entry)
        return log_entry

    def handle_feedback(self, args: argparse.Namespace) -> Dict[str, Any]:
        """Records user feedback on a source/witness and persists settings to trust-settings/."""
        from datetime import datetime, timezone

        accepted = args.verdict.lower() in ("accept", "approve", "yes", "true", "1")
        bot, drive_storage = self._build_bot(headless_console=args.headless)
        bot.record_user_feedback(
            source_title=args.source_title,
            accepted=accepted,
            preferred_witness_key=args.witness_key,
            preferred_witness_value=args.witness_value,
        )

        updated_score = bot.settings.source_trust_scores.get(args.source_title)
        log_entry: Dict[str, Any] = {
            "timestamp_utc": datetime.now(timezone.utc).isoformat(),
            "command": "feedback",
            "source_title": args.source_title,
            "accepted": accepted,
            "updated_trust_score": updated_score,
            "preferred_witnesses": bot.settings.preferred_witnesses,
            "settings_location": "trust-settings/librarian_settings.json",
        }

        if not args.no_drive_save:
            log_entry["cli_event_drive_path"] = self._sync_session_log_to_drive(
                drive_storage=drive_storage,
                event_type="feedback",
                payload=log_entry,
            )

        log_entry["local_log_path"] = self._append_local_log(log_entry)
        return log_entry

    def handle_logs(self, args: argparse.Namespace) -> Dict[str, Any]:
        """Reads recent entries from the local Trust-Shell CLI log file."""
        if not self.local_log_path.exists():
            return {"entries": [], "local_log_path": str(self.local_log_path)}

        lines = self.local_log_path.read_text(encoding="utf-8").splitlines()
        recent = [json.loads(line) for line in lines[-args.limit :] if line.strip()]
        return {
            "count": len(recent),
            "local_log_path": str(self.local_log_path),
            "entries": recent,
        }

    def build_parser(self) -> argparse.ArgumentParser:
        parser = argparse.ArgumentParser(
            prog="librarian_cli.py",
            description="Trust-Shell CLI for the Librarian primary-source research bot.",
        )
        parser.add_argument(
            "--headless",
            action="store_true",
            help="Use console OAuth code flow instead of opening a local browser.",
        )
        parser.add_argument(
            "--no-drive-save",
            action="store_true",
            help="Skip writing outputs/events to Google Drive /research.",
        )

        subparsers = parser.add_subparsers(dest="subcommand", required=True)

        # Subcommand: query
        q_parser = subparsers.add_parser("query", help="Run a primary-source research query.")
        q_parser.add_argument("query", help="Search query or reference (e.g., 'Isaiah 9:6').")
        q_parser.add_argument(
            "--target-lang",
            default="en",
            help="Target language code for direct translation (default: 'en').",
        )
        q_parser.set_defaults(func=self.handle_query)

        # Subcommand: feedback
        f_parser = subparsers.add_parser(
            "feedback",
            help="Approve or reject a source witness and update learned settings.",
        )
        f_parser.add_argument("--source-title", required=True, help="Exact title of the source work.")
        f_parser.add_argument(
            "--verdict",
            required=True,
            choices=["accept", "reject"],
            help="Whether to accept or reject the source.",
        )
        f_parser.add_argument("--witness-key", default=None, help="Optional witness category key.")
        f_parser.add_argument("--witness-value", default=None, help="Optional preferred witness name.")
        f_parser.set_defaults(func=self.handle_feedback)

        # Subcommand: logs
        l_parser = subparsers.add_parser("logs", help="View recent local CLI execution logs.")
        l_parser.add_argument("--limit", type=int, default=10, help="Number of recent entries to show.")
        l_parser.set_defaults(func=self.handle_logs)

        return parser

    def run(self, argv: Optional[list[str]] = None) -> int:
        parser = self.build_parser()
        args = parser.parse_args(argv)
        output = args.func(args)
        print(json.dumps(output, indent=2, ensure_ascii=False))
        return 0


if __name__ == "__main__":
    cli = TrustShellLibrarianCLI()
    sys.exit(cli.run())
