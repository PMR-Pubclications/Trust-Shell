from __future__ import annotations

import hashlib
import hmac
import importlib.util
import json
import os
import sys
import time
from dataclasses import dataclass
from pathlib import Path
from types import ModuleType
from typing import Any

TARGET_REPOS: tuple[str, ...] = (
    "diagnostic",
    "Trust-Main",
    "Navigator",
    "AnnonOS",
    "MunicipalResources-",
)


@dataclass(frozen=True)
class VocabBridgeConfig:
    repo_name: str
    packet_dir: Path
    manifest_path: Path
    signing_key: bytes
    expected_packet_sha256: str | None = None
    max_skew_seconds: int = 300
    require_verbal_for_ui: bool = True


def _compute_dir_digest(packet_dir: Path) -> str:
    root = packet_dir.resolve()
    h = hashlib.sha256()
    for path in sorted(root.rglob("*.py")):
        if path.is_symlink():
            continue
        rel = path.relative_to(root).as_posix().encode("utf-8")
        h.update(rel + b"\x00" + hashlib.sha256(path.read_bytes()).digest())
    return h.hexdigest()


def _verify_manifest(manifest: dict[str, Any], cfg: VocabBridgeConfig) -> tuple[bool, str]:
    sig = str(manifest.get("signature_hmac_sha256", ""))
    if not sig:
        return False, "missing_signature"

    unsigned = {k: v for k, v in manifest.items() if k != "signature_hmac_sha256"}
    canonical = json.dumps(unsigned, sort_keys=True, separators=(",", ":")).encode("utf-8")
    expected_sig = hmac.new(cfg.signing_key, canonical, hashlib.sha256).hexdigest()
    if not hmac.compare_digest(expected_sig, sig):
        return False, "invalid_hmac_signature"

    repos = manifest.get("repos", [])
    if cfg.repo_name not in repos:
        return False, f"repo_not_authorized:{cfg.repo_name}"

    generated_at = int(manifest.get("generated_at", 0))
    now = int(time.time())
    if abs(now - generated_at) > cfg.max_skew_seconds:
        return False, "manifest_stale_or_skewed"

    actual_digest = _compute_dir_digest(cfg.packet_dir)
    if cfg.expected_packet_sha256 and not hmac.compare_digest(actual_digest, cfg.expected_packet_sha256):
        return False, "packet_digest_mismatch"

    return True, actual_digest


def _load_module_from_file(module_name: str, file_path: Path) -> ModuleType:
    spec = importlib.util.spec_from_file_location(module_name, file_path)
    if spec is None or spec.loader is None:
        raise ImportError(f"Cannot load module {module_name} from {file_path}")
    mod = importlib.util.module_from_spec(spec)
    sys.modules[module_name] = mod
    spec.loader.exec_module(mod)
    return mod


class RepoVocabBridge:
    """Fail-closed bridge wiring annon_vocab_packet into a single repository."""

    def __init__(self, config: VocabBridgeConfig) -> None:
        self.config = config
        self.packet_digest = self._verify_and_attach()
        self._responder_mod = _load_module_from_file(
            f"_annon_vocab_responder_{config.repo_name.replace('-', '_')}",
            config.packet_dir / "responder_phonetics.py",
        )
        self._packet_mod = _load_module_from_file(
            f"_annon_vocab_packet_{config.repo_name.replace('-', '_')}",
            config.packet_dir / "verbal_vs_packet.py",
        )
        self._haptics_mod = _load_module_from_file(
            f"_annon_vocab_haptics_{config.repo_name.replace('-', '_')}",
            config.packet_dir / "haptics.py",
        )

        self.verbal_policy = self._packet_mod.VerbalPolicy()
        self.voice_profile = self._responder_mod.FirstResponderVoiceProfile(
            verbal_policy=self.verbal_policy,
            syllable_pacing=True,
            use_radio_digits=True,
        )
        self.haptics = self._haptics_mod.HapticScreenEncoder()

    def _verify_and_attach(self) -> str:
        manifest = json.loads(self.config.manifest_path.read_text(encoding="utf-8"))
        ok, info = _verify_manifest(manifest, self.config)
        if not ok:
            raise PermissionError(f"Vocab bridge blocked for {self.config.repo_name}: {info}")
        return info

    def verbalize(
        self,
        phrase: str,
        codes: dict[str, str] | None = None,
        lang: str = "en",
    ) -> str:
        return self.voice_profile.build_radio_readback(phrase, critical_codes=codes, lang=lang)  # type: ignore[arg-type]

    def haptic_frames(self, text: str, max_chars: int = 24) -> list[dict]:
        spoken = self.verbal_policy.render_verbal(text, lang="en")
        return self.haptics.encode_text(spoken, max_chars=max_chars)

    def wrap_wire_payload(self, payload: dict[str, Any], verbal_note: str = "") -> dict[str, Any]:
        """Signs the untouched payload and attaches verbal readout only as non-authoritative metadata."""
        dispatcher = self._packet_mod.PacketDispatcher(
            signing_key=self.config.signing_key,
            verbal_policy=self.verbal_policy,
        )
        envelope = dispatcher.build_packet(
            repo=self.config.repo_name,
            payload=payload,
            verbal_note="",
        )
        if verbal_note:
            envelope["ui_verbal_readout"] = self.verbalize(verbal_note)
        envelope["vocab_packet_sha256"] = self.packet_digest
        return envelope


def build_bridge_for_repo(repo_name: str, signing_key: bytes) -> RepoVocabBridge:
    packet_dir = Path(os.environ.get("ANNON_VOCAB_DIR", "/modules/Annon/annon_vocab_packet"))
    manifest_path = Path(
        os.environ.get("ANNON_VOCAB_MANIFEST", str(packet_dir / "packet_manifest.json"))
    )
    expected_digest = os.environ.get("ANNON_VOCAB_SHA256") or None
    cfg = VocabBridgeConfig(
        repo_name=repo_name,
        packet_dir=packet_dir,
        manifest_path=manifest_path,
        signing_key=signing_key,
        expected_packet_sha256=expected_digest,
    )
    return RepoVocabBridge(cfg)
