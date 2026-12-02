#!/usr/bin/env python3
"""Annon-Voice screen reader: captures the screen, extracts the text (OCR) and reads it aloud.

  python3 voice_reader.py screen              read everything visible on the screen
  python3 voice_reader.py clipboard           read the clipboard (select text, copy, then say "read selection")
  python3 voice_reader.py file notes.txt      read a text file; use --image for a picture instead
  python3 voice_reader.py stop                stop reading
Options: --wav out.wav saves the speech instead of playing it, --print shows the text, --region x,y,w,h.
Needs: tesseract (OCR) and a speech engine (espeak-ng, spd-say, macOS say, or Windows SAPI).
"""
from __future__ import annotations

import argparse
import os
import re
import shutil
import signal
import subprocess
import sys
import tempfile
from pathlib import Path
from typing import List, Optional

VENDOR = Path(__file__).resolve().parent / "tts" / "vendor"


def use_vendor() -> None:
    """Prefer the repo-local packages that tts/update.py keeps current."""
    if (VENDOR / "bin").is_dir():
        os.environ["PATH"] = str(VENDOR / "bin") + os.pathsep + os.environ.get("PATH", "")
    if (VENDOR / "python").is_dir() and str(VENDOR / "python") not in sys.path:
        sys.path.insert(0, str(VENDOR / "python"))


use_vendor()
PID_FILE = Path(tempfile.gettempdir()) / "annon_voice_reader.pid"
MAX_CHARS = 20000


class ReaderError(RuntimeError):
    pass


def capture_screen(region: Optional[tuple] = None, path: Optional[str] = None) -> str:
    """Returns the path of a PNG screenshot. SCREEN_IMAGE env var overrides capture (headless/tests)."""
    override = os.environ.get("SCREEN_IMAGE")
    if override and Path(override).exists():
        return override
    out = path or str(Path(tempfile.gettempdir()) / "annon_voice_screen.png")
    try:
        import mss
        import mss.tools
        with getattr(mss, "MSS", None) or mss.mss() as sct:
            mon = ({"left": region[0], "top": region[1], "width": region[2], "height": region[3]}
                   if region else sct.monitors[0])
            shot = sct.grab(mon)
            mss.tools.to_png(shot.rgb, shot.size, output=out)
            return out
    except Exception:
        pass
    attempts = []
    if sys.platform == "darwin":
        attempts.append(["screencapture", "-x", out])
    for tool, cmd in (("grim", ["grim", out]), ("scrot", ["scrot", "-o", out]),
                      ("gnome-screenshot", ["gnome-screenshot", "-f", out]), ("import", ["import", "-window", "root", out])):
        if shutil.which(tool):
            attempts.append(cmd)
    for cmd in attempts:
        if subprocess.run(cmd, capture_output=True).returncode == 0 and Path(out).exists():
            return crop(out, region) if region else out
    try:
        from PIL import ImageGrab
        img = ImageGrab.grab(bbox=(region[0], region[1], region[0] + region[2], region[1] + region[3]) if region else None)
        img.save(out)
        return out
    except Exception as e:
        raise ReaderError(f"Cannot capture the screen (no display or screenshot tool): {e}")


def crop(path: str, region: tuple) -> str:
    from PIL import Image
    Image.open(path).crop((region[0], region[1], region[0] + region[2], region[1] + region[3])).save(path)
    return path


def ocr(image_path: str) -> str:
    if not shutil.which("tesseract"):
        raise ReaderError("tesseract is not installed, so text on the screen cannot be recognised.")
    prepared = prepare(image_path)
    r = subprocess.run(["tesseract", prepared, "stdout", "--psm", "3"], capture_output=True, text=True)
    if prepared != image_path:
        Path(prepared).unlink(missing_ok=True)
    if r.returncode != 0:
        raise ReaderError("OCR failed: " + r.stderr.strip()[-200:])
    return clean(r.stdout)


def prepare(image_path: str) -> str:
    """Greyscale and upscale (up to 2x, max 4000px wide): tesseract misreads small screen text otherwise."""
    try:
        from PIL import Image
    except ImportError:
        return image_path
    img = Image.open(image_path).convert("L")
    scale = min(2.0, 4000 / img.width)
    if scale > 1:
        img = img.resize((int(img.width * scale), int(img.height * scale)), Image.LANCZOS)
    out = tempfile.NamedTemporaryFile(suffix=".png", delete=False).name
    img.save(out)
    return out


def clean(text: str) -> str:
    text = re.sub(r"[ \t]+", " ", text)
    text = re.sub(r"\n{2,}", ". ", text)
    return re.sub(r"\s*\n\s*", " ", text).strip()[:MAX_CHARS]


def clipboard_text() -> str:
    for cmd in (["wl-paste", "-n"], ["xclip", "-selection", "clipboard", "-o"], ["xsel", "-ob"], ["pbpaste"]):
        if shutil.which(cmd[0]):
            r = subprocess.run(cmd, capture_output=True, text=True)
            if r.returncode == 0:
                return clean(r.stdout)
    if sys.platform == "win32":
        r = subprocess.run(["powershell", "-command", "Get-Clipboard"], capture_output=True, text=True)
        return clean(r.stdout)
    raise ReaderError("No clipboard tool available.")


def engine() -> List[str]:
    for tool in ("espeak-ng", "espeak"):
        if shutil.which(tool):
            return [tool]
    if shutil.which("spd-say"):
        return ["spd-say", "-w"]
    if shutil.which("say"):
        return ["say"]
    if sys.platform == "win32":
        return ["powershell", "-command"]
    raise ReaderError("No speech engine found. Install espeak-ng (Linux), or use macOS say / Windows SAPI.")


def speak(text: str, wav: Optional[str] = None, wait: bool = True) -> int:
    """Speaks text aloud (or writes a WAV). Returns the number of characters spoken."""
    text = clean(text)
    if not text:
        raise ReaderError("There is no text to read.")
    stop()
    cmd = engine()
    if cmd[0] == "powershell":
        safe = text.replace("'", "''")
        full = cmd + [f"Add-Type -AssemblyName System.Speech; (New-Object System.Speech.Synthesis.SpeechSynthesizer).Speak('{safe}')"]
    elif wav:
        if cmd[0] not in ("espeak-ng", "espeak"):
            raise ReaderError("Saving to WAV needs espeak-ng.")
        full = cmd + ["-w", wav, text]
    else:
        full = cmd + [text]
    p = subprocess.Popen(full, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    PID_FILE.write_text(str(p.pid))
    if wait:
        p.wait()
        PID_FILE.unlink(missing_ok=True)
        if p.returncode != 0:
            raise ReaderError("The speech engine failed to play audio (is an audio device available?).")
    return len(text)


def stop() -> bool:
    if not PID_FILE.exists():
        return False
    try:
        os.kill(int(PID_FILE.read_text()), signal.SIGTERM)
        stopped = True
    except (ValueError, ProcessLookupError, PermissionError, OSError):
        stopped = False
    PID_FILE.unlink(missing_ok=True)
    return stopped


def read_screen(region: Optional[tuple] = None, wav: Optional[str] = None, wait: bool = True) -> str:
    text = ocr(capture_screen(region))
    if not text:
        raise ReaderError("I could not find any readable text on the screen.")
    speak(text, wav, wait)
    return text


def main() -> None:
    p = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("source", choices=["screen", "clipboard", "file", "stop"])
    p.add_argument("path", nargs="?")
    p.add_argument("--image", action="store_true", help="treat path as an image and OCR it")
    p.add_argument("--wav")
    p.add_argument("--print", dest="show", action="store_true")
    p.add_argument("--region")
    a = p.parse_args()
    try:
        region = tuple(int(v) for v in a.region.split(",")) if a.region else None
        if a.source == "stop":
            print("Stopped." if stop() else "Nothing was being read.")
            return
        if a.source == "screen":
            text = ocr(capture_screen(region))
        elif a.source == "clipboard":
            text = clipboard_text()
        else:
            if not a.path:
                sys.exit("file needs a path")
            text = ocr(a.path) if a.image else clean(Path(a.path).read_text(errors="replace"))
        if a.show:
            print(text)
        speak(text, a.wav)
        print(f"Read {len(text)} characters aloud." if not a.wav else f"Saved speech to {a.wav}.")
    except ReaderError as e:
        sys.exit(str(e))


if __name__ == "__main__":
    main()
