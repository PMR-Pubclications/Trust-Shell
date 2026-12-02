"""Camera/microphone status evidence shared by Annon-Setinel and the outgoing incident packages.

The AudioVideoEngine-CPP SensorMonitor appends one JSON object per line to the sensor log:
  {"ts": "2026-01-01T00:00:00Z", "sensor": "camera|microphone", "state": "on|off", "device": "...", "reason": "..."}
"""
import json
import os
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Dict, List, Optional

ROOT_DIR = Path(__file__).resolve().parent
DEFAULT_LOG = ROOT_DIR / "var" / "lib" / "trust" / "security" / "sensor_events.jsonl"
SENSORS = ("camera", "microphone")


def log_path() -> Path:
    return Path(os.environ.get("SENTINEL_SENSOR_LOG", DEFAULT_LOG))


def parse_ts(value: str) -> datetime:
    dt = datetime.fromisoformat(value.replace("Z", "+00:00"))
    return dt if dt.tzinfo else dt.replace(tzinfo=timezone.utc)


def read_events(path: Optional[Path] = None) -> List[Dict[str, Any]]:
    path = path or log_path()
    if not path.exists():
        return []
    events = []
    for line in path.read_text(encoding="utf-8", errors="replace").splitlines():
        try:
            ev = json.loads(line)
            parse_ts(ev["ts"])
        except (ValueError, KeyError, TypeError):
            continue
        if ev.get("sensor") in SENSORS and ev.get("state") in ("on", "off"):
            events.append(ev)
    return sorted(events, key=lambda e: parse_ts(e["ts"]))


def off_intervals(events: List[Dict[str, Any]], until: Optional[datetime] = None) -> List[Dict[str, Any]]:
    """Pair each 'off' with the next 'on' for the same sensor/device; an unmatched 'off' is still open."""
    until = until or datetime.now(timezone.utc)
    open_off: Dict[tuple, Dict[str, Any]] = {}
    out: List[Dict[str, Any]] = []
    for ev in events:
        key = (ev["sensor"], ev.get("device", ""))
        if ev["state"] == "off" and key not in open_off:
            open_off[key] = ev
        elif ev["state"] == "on" and key in open_off:
            start = open_off.pop(key)
            out.append(_interval(start, ev["ts"]))
    for start in open_off.values():
        out.append(_interval(start, None, until))
    return sorted(out, key=lambda i: i["off_at"])


def _interval(start: Dict[str, Any], on_at: Optional[str], until: Optional[datetime] = None) -> Dict[str, Any]:
    end = parse_ts(on_at) if on_at else until
    return {
        "sensor": start["sensor"],
        "device": start.get("device", ""),
        "off_at": start["ts"],
        "on_at": on_at,
        "still_off": on_at is None,
        "duration_seconds": round((end - parse_ts(start["ts"])).total_seconds(), 1),
        "reason": start.get("reason", "unknown"),
    }


def sensor_status_section(
    start: Optional[str] = None, end: Optional[str] = None, path: Optional[Path] = None
) -> Dict[str, Any]:
    """Block to embed in an outgoing incident package; limited to intervals overlapping [start, end]."""
    path = path or log_path()
    if not path.exists():
        return {
            "flag": "SENSOR_LOG_UNAVAILABLE",
            "detail": "No camera/microphone status log found; sensor activity cannot be verified.",
            "camera_off_events": [],
            "microphone_off_events": [],
        }
    until = parse_ts(end) if end else None
    intervals = off_intervals(read_events(path), until)
    if start or end:
        lo = parse_ts(start) if start else datetime.min.replace(tzinfo=timezone.utc)
        hi = until or datetime.max.replace(tzinfo=timezone.utc)
        intervals = [
            i for i in intervals
            if parse_ts(i["off_at"]) <= hi and (i["on_at"] is None or parse_ts(i["on_at"]) >= lo)
        ]
    cam = [i for i in intervals if i["sensor"] == "camera"]
    mic = [i for i in intervals if i["sensor"] == "microphone"]
    return {
        "flag": "SENSOR_OFF_DETECTED" if intervals else "SENSORS_CONTINUOUS",
        "camera_off_events": cam,
        "microphone_off_events": mic,
    }
