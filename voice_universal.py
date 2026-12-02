#!/usr/bin/env python3
"""Universal voice command resolver, identical in every PMR-Pubclications repository.

Spoken (or typed) text is matched against voice_vocabulary.json, the single shared vocabulary.
Usage:
  python3 voice_universal.py say "hey annon check camera"
  python3 voice_universal.py listen        # microphone loop; needs speech_recognition
  python3 voice_universal.py vocab
Replies are spoken aloud in listen mode (--quiet to mute); add --speak to 'say'.
Say "read the screen" and voice_reader.py OCRs the display and reads it out; "stop reading" interrupts.
Commands are matched exactly first, then fuzzily to tolerate recognition errors.
Learned phrases ("learn X means Y") persist in voice_learned.json next to this file.
"""
from __future__ import annotations

import argparse
import difflib
import json
import re
import shutil
import subprocess
import sys
from pathlib import Path
from typing import Any, Dict, List, Optional, Tuple

HERE = Path(__file__).resolve().parent
VOCAB_FILE = HERE / "voice_vocabulary.json"
LEARNED_FILE = HERE / "voice_learned.json"

# Components the spoken checks look for; a repository without them says so instead of failing.
COMPONENTS = {
    "audio": ["audio_input_driver.hpp", "AudioVideoEngine.cpp"],
    "acoustics": ["lmsAdaptiveFilter.cpp", "LMSAdaptiveFilter.h"],
    "camera": ["CameraInterface.h", "LinuxCamera.cpp"],
    "engine": ["SensorMonitor.h", "AudioVideoEngine.cpp"],
}


def normalize(text: str) -> str:
    return re.sub(r"\s+", " ", re.sub(r"[^a-z0-9 ]", " ", text.lower())).strip()


def load_vocab(path: Path = VOCAB_FILE) -> Dict[str, Any]:
    return json.loads(path.read_text(encoding="utf-8"))


def load_learned() -> Dict[str, str]:
    if LEARNED_FILE.exists():
        try:
            return json.loads(LEARNED_FILE.read_text(encoding="utf-8"))
        except ValueError:
            return {}
    return {}


def strip_wake_word(text: str, vocab: Dict[str, Any]) -> Tuple[str, bool]:
    for w in sorted(vocab.get("wake_words", []), key=len, reverse=True):
        w = normalize(w)
        if text == w or text.startswith(w + " "):
            return text[len(w):].strip(), True
    return text, False


def phrase_index(vocab: Dict[str, Any]) -> Dict[str, Dict[str, Any]]:
    index: Dict[str, Dict[str, Any]] = {}
    by_id = {i["id"]: i for i in vocab["intents"]}
    for intent in vocab["intents"]:
        for p in intent["phrases"]:
            index.setdefault(normalize(p), intent)
    for phrase, intent_id in load_learned().items():
        if intent_id in by_id:
            index.setdefault(normalize(phrase), by_id[intent_id])
    return index


def resolve(text: str, vocab: Optional[Dict[str, Any]] = None) -> Tuple[Optional[Dict[str, Any]], float]:
    """Returns (intent, confidence); intent is None when nothing is close enough."""
    vocab = vocab or load_vocab()
    cleaned, _ = strip_wake_word(normalize(text), vocab)
    if not cleaned:
        return None, 0.0
    index = phrase_index(vocab)
    if cleaned in index:
        return index[cleaned], 1.0
    close = difflib.get_close_matches(cleaned, list(index), n=1, cutoff=float(vocab.get("fuzzy_cutoff", 0.82)))
    if close:
        return index[close[0]], difflib.SequenceMatcher(None, cleaned, close[0]).ratio()
    return None, 0.0


def suggestions(text: str, vocab: Dict[str, Any], n: int = 3) -> List[str]:
    cleaned, _ = strip_wake_word(normalize(text), vocab)
    return difflib.get_close_matches(cleaned, list(phrase_index(vocab)), n=n, cutoff=0.4)


def has_component(kind: str) -> bool:
    names = set(COMPONENTS[kind])
    return any(p.name in names for p in HERE.rglob("*") if p.is_file() and ".git" not in p.parts)


def component_check(kind: str, label: str) -> str:
    if not has_component(kind):
        return f"This repository has no {label} component."
    return f"{label} component is present. " + sensor_summary()


def sensor_summary(only: Optional[str] = None) -> str:
    try:
        sys.path.insert(0, str(HERE))
        from sensor_status import off_intervals, read_events, log_path
    except ImportError:
        return "Sensor logging is not installed here."
    if not log_path().exists():
        return "No sensor log found, so camera and microphone state cannot be verified."
    intervals = [i for i in off_intervals(read_events()) if only in (None, i["sensor"])]
    if not intervals:
        return "All cameras and microphones have been continuously on."
    now_off = [i for i in intervals if i["still_off"]]
    if now_off:
        names = ", ".join(sorted({f"{i['sensor']} {i['device']}" for i in now_off}))
        return f"Warning. Currently off: {names}."
    return f"{len(intervals)} sensor outage{'s' if len(intervals) != 1 else ''} recorded. All sensors are on now."


def read_aloud(action: str) -> str:
    """Reads the screen or clipboard through voice_reader.py; the text itself is the spoken reply."""
    try:
        sys.path.insert(0, str(HERE))
        import voice_reader as vr
    except ImportError:
        return "The screen reader is not installed in this repository."
    try:
        if action == "stop_reading":
            return "Stopped reading." if vr.stop() else "I was not reading anything."
        if action == "read_screen":
            text = vr.ocr(vr.capture_screen())
            if not text:
                return "I could not find any readable text on the screen."
        else:
            text = vr.clipboard_text()
        vr.speak(text, wait=False)
        return "Reading: " + text[:300]
    except vr.ReaderError as e:
        return str(e)


def run_command(argv: List[str]) -> Tuple[bool, str]:
    if not (HERE / argv[1]).exists():
        return False, f"{argv[1]} is not available in this repository."
    r = subprocess.run(argv, cwd=HERE, capture_output=True, text=True)
    tail = (r.stdout + r.stderr).strip().splitlines()[-1:] or [""]
    return r.returncode == 0, tail[0]


def perform(intent: Dict[str, Any], history: List[str]) -> str:
    action = intent["action"]
    if action == "help":
        return intent["say"]
    if action == "repeat":
        return history[-1] if history else "Nothing to repeat yet."
    if action == "vocabulary":
        vocab = load_vocab()
        domains: Dict[str, int] = {}
        for i in vocab["intents"]:
            domains[i["domain"]] = domains.get(i["domain"], 0) + len(i["phrases"])
        return "I know " + ", ".join(f"{n} {d} phrases" for d, n in sorted(domains.items())) + "."
    if action == "sensor_status":
        return sensor_summary()
    if action == "sensor_off_report":
        return sensor_summary()
    if action == "audio_check":
        return component_check("audio", "Audio")
    if action == "acoustics_check":
        return component_check("acoustics", "Acoustics")
    if action == "camera_check":
        return component_check("camera", "Camera")
    if action == "engine_check":
        return component_check("engine", "Audio video engine")
    if action in ("read_screen", "read_clipboard", "stop_reading"):
        return read_aloud(action)
    if action == "command":
        ok, last = run_command(intent["argv"])
        return (intent.get("say") or "Done.") + ("" if ok else " It reported a problem: " + last)
    return "That action is not supported."


class Session:
    def __init__(self) -> None:
        self.vocab = load_vocab()
        self.history: List[str] = []
        self.pending: Optional[Dict[str, Any]] = None

    def hear(self, text: str) -> str:
        reply = self._hear(text)
        if reply and self.history[-1:] != [reply]:
            self.history.append(reply)
        return reply

    def _hear(self, text: str) -> str:
        cleaned, _ = strip_wake_word(normalize(text), self.vocab)
        if self.pending:
            intent, self.pending = self.pending, None
            if cleaned in map(normalize, self.vocab["confirm_words"]):
                return perform(intent, self.history)
            return "Cancelled."
        m = re.match(r"learn (.+) means (.+)", cleaned)
        if m:
            target, _c = resolve(m.group(2), self.vocab)
            if not target:
                return "I don't know the command you want to map that to."
            learned = load_learned()
            learned[m.group(1)] = target["id"]
            LEARNED_FILE.write_text(json.dumps(learned, indent=2, sort_keys=True), encoding="utf-8")
            return f"Learned. {m.group(1)} now means {m.group(2)}."
        intent, _conf = resolve(text, self.vocab)
        if not intent:
            alt = suggestions(text, self.vocab)
            return "I didn't understand." + (f" Did you mean {alt[0]}?" if alt else " Say help for commands.")
        if intent.get("confirm"):
            self.pending = intent
            return f"This will run {intent['id'].replace('_', ' ')}. Say yes to confirm or no to cancel."
        return perform(intent, self.history)


def speak(text: str) -> None:
    try:
        sys.path.insert(0, str(HERE))
        import voice_reader as vr
        vr.speak(text)
    except Exception:
        for tool in ("espeak-ng", "espeak", "spd-say", "say"):
            if shutil.which(tool):
                subprocess.run([tool, text], capture_output=True)
                return


def listen_loop(session: Session, aloud: bool) -> None:
    try:
        import speech_recognition as sr
    except ImportError:
        sys.exit("speech_recognition is not installed; use 'say' for typed commands.")
    rec = sr.Recognizer()
    with sr.Microphone() as source:
        rec.adjust_for_ambient_noise(source, duration=0.5)
        while True:
            try:
                audio = rec.listen(source, timeout=10, phrase_time_limit=15)
                heard = rec.recognize_google(audio)
            except sr.WaitTimeoutError:
                continue
            except sr.UnknownValueError:
                print("(unintelligible)")
                continue
            except sr.RequestError as e:
                sys.exit(f"Speech recognition unavailable: {e}")
            print(f"> {heard}")
            reply = session.hear(heard)
            print(reply)
            if aloud and not reply.startswith("Reading: "):
                speak(reply)


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("command", choices=["say", "listen", "vocab"])
    p.add_argument("text", nargs="*")
    p.add_argument("--speak", action="store_true")
    p.add_argument("--quiet", action="store_true", help="listen mode: print replies without speaking them")
    p.add_argument("--yes", action="store_true", help="auto-confirm commands that ask for confirmation")
    a = p.parse_args()
    s = Session()
    if a.command == "vocab":
        for i in s.vocab["intents"]:
            print(f"[{i['domain']}] {i['id']}: " + " | ".join(i["phrases"]))
    elif a.command == "say":
        reply = s.hear(" ".join(a.text))
        print(reply)
        if a.yes and s.pending:
            reply = s.hear("yes")
            print(reply)
        if a.speak and not reply.startswith("Reading: "):
            speak(reply)
    else:
        listen_loop(s, not a.quiet)


if __name__ == "__main__":
    main()
