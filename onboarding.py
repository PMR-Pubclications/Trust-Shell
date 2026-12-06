import importlib.util
import json
from pathlib import Path
import sys
from typing import Any, Callable, Dict, List, Optional

from google.auth.transport.requests import Request
from google.oauth2.credentials import Credentials
from google_auth_oauthlib.flow import InstalledAppFlow


# Scoped strictly to files/folders created or opened by Trust-Shell (least-privilege)
DRIVE_SCOPES = ["https://www.googleapis.com/auth/drive.file"]


def _load_research_module(module_stem: str, research_dir: Path):
    """Loads sibling modules from Trust-Main/research without requiring nested packages."""
    candidate = research_dir / f"{module_stem}.py"
    if not candidate.exists():
        raise FileNotFoundError(f"Missing required module: {candidate}")
    spec = importlib.util.spec_from_file_location(module_stem.replace("-", "_"), str(candidate))
    if not spec or not spec.loader:
        raise ImportError(f"Unable to load spec for {candidate}")
    mod = importlib.util.module_from_spec(spec)
    sys.modules[module_stem.replace("-", "_")] = mod
    spec.loader.exec_module(mod)
    return mod


class TrustShellOnboarding:
    """
    First-run onboarding orchestrator for Trust-Shell:
      1. Authenticates user via Google OAuth 2.0 (or refreshes existing local token).
      2. Persists credentials via pluggable local storage/encryption hooks.
      3. Creates /trust-settings and /research folders on Google Drive.
      4. Initializes LibrarianSettings inside /trust-settings/librarian_settings.json.
    """

    def __init__(
        self,
        client_secrets_path: Path,
        token_store_path: Path,
        research_dir: Path,
        encrypt_fn: Optional[Callable[[bytes], bytes]] = None,
        decrypt_fn: Optional[Callable[[bytes], bytes]] = None,
    ) -> None:
        self.client_secrets_path = Path(client_secrets_path)
        self.token_store_path = Path(token_store_path)
        self.research_dir = Path(research_dir)
        # Optional hooks so Trust-Shell can wrap the OAuth token in local offline encryption
        self._encrypt = encrypt_fn or (lambda b: b)
        self._decrypt = decrypt_fn or (lambda b: b)

        # Dynamically load drive_storage.py and librarian.py from Trust-Main/research
        self._drive_mod = _load_research_module("drive_storage", self.research_dir)
        self._librarian_mod = _load_research_module("librarian", self.research_dir)

    def _load_saved_credentials(self) -> Optional[Credentials]:
        if not self.token_store_path.exists():
            return None
        raw_bytes = self._decrypt(self.token_store_path.read_bytes())
        info = json.loads(raw_bytes.decode("utf-8"))
        return Credentials.from_authorized_user_info(info, DRIVE_SCOPES)

    def _save_credentials(self, creds: Credentials) -> None:
        self.token_store_path.parent.mkdir(parents=True, exist_ok=True)
        payload = creds.to_json().encode("utf-8")
        self.token_store_path.write_bytes(self._encrypt(payload))

    def authenticate_google_drive(self, headless_console: bool = False) -> Credentials:
        """
        Runs OAuth 2.0 authorization or silently refreshes an existing token.
        Set headless_console=True on stripped-down Linux terminals without a local browser.
        """
        creds = self._load_saved_credentials()

        if creds and creds.valid:
            return creds

        if creds and creds.expired and creds.refresh_token:
            creds.refresh(Request())
            self._save_credentials(creds)
            return creds

        if not self.client_secrets_path.exists():
            raise FileNotFoundError(
                f"Google OAuth client secrets not found at {self.client_secrets_path}. "
                "Place your OAuth desktop client JSON there before running onboarding."
            )

        flow = InstalledAppFlow.from_client_secrets_file(
            str(self.client_secrets_path),
            scopes=DRIVE_SCOPES,
        )

        if headless_console:
            # Manual copy-paste auth code flow for headless/air-gapped terminal setups
            flow.redirect_uri = "urn:ietf:wg:oauth:2.0:oob"
            auth_url, _ = flow.authorization_url(prompt="consent", access_type="offline")
            print(f"\nOpen this URL to authorize Trust-Shell Google Drive access:\n{auth_url}\n")
            code = input("Paste the authorization code here: ").strip()
            flow.fetch_token(code=code)
            creds = flow.credentials
        else:
            # Standard local loopback browser redirect
            creds = flow.run_local_server(port=0, prompt="consent", access_type="offline")

        self._save_credentials(creds)
        return creds

    def initialize_workspace(
        self,
        user_id: str = "default_user",
        predates_copyright_year: int = 1710,
        preferred_languages: Optional[List[str]] = None,
        headless_console: bool = False,
    ) -> Dict[str, Any]:
        """
        Full onboarding sequence:
          1. Connect Google OAuth
          2. Provision /trust-settings and /research in Google Drive
          3. Seed initial librarian_settings.json if not already present
        """
        creds = self.authenticate_google_drive(headless_console=headless_console)

        StorageCls = self._drive_mod.GoogleDriveResearchStorage
        SettingsCls = self._librarian_mod.LibrarianSettings

        storage = StorageCls(credentials=creds)

        # Provision required Drive directories
        settings_folder_id = storage.ensure_folder("trust-settings")
        research_folder_id = storage.ensure_folder("research")

        # Check if user already has settings in Drive (e.g., migrating to a new device)
        existing_raw = storage.read_text_file(
            folder_name="trust-settings",
            file_name="librarian_settings.json",
        )

        if existing_raw:
            settings = SettingsCls.from_json(existing_raw)
            status = "restored_existing_profile"
        else:
            settings = SettingsCls(
                user_id=user_id,
                search_strategy="bottom_to_top",
                predates_copyright_year=predates_copyright_year,
                forbid_derivative_shortcut=True,
                preferred_languages=preferred_languages or [],
            )
            storage.write_text_file(
                folder_name="trust-settings",
                file_name="librarian_settings.json",
                content=settings.to_json(),
                mime_type="application/json",
            )
            status = "initialized_new_profile"

        return {
            "status": status,
            "user_id": settings.user_id,
            "drive_folders": {
                "trust-settings": settings_folder_id,
                "research": research_folder_id,
            },
            "search_strategy": settings.search_strategy,
            "predates_copyright_year": settings.predates_copyright_year,
        }


# --- CLI / Trust-Shell Entrypoint ---

if __name__ == "__main__":
    # Resolves sibling paths relative to Trust-Main repository root
    repo_root = Path(__file__).resolve().parent.parent
    onboarding = TrustShellOnboarding(
        client_secrets_path=repo_root / "Trust-Shell" / "credentials" / "google_client_secret.json",
        token_store_path=repo_root / "Trust-Shell" / "credentials" / "drive_token.enc",
        research_dir=repo_root / "research",
    )

    summary = onboarding.initialize_workspace(
        user_id="primary_researcher",
        predates_copyright_year=1710,
        preferred_languages=["grc", "he", "la", "en"],
        headless_console=("--headless" in sys.argv),
    )

    print(json.dumps(summary, indent=2))
