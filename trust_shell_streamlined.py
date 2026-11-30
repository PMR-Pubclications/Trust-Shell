# ==============================================================================
# ADDRESS / TARGET HEADER
# Repository / Path : PMR-Pubclications / Trust-Shell / trust_shell_streamlined.py
# Ecosystem       : First Forensics Mobile Lab / Trust Forensics Mobile Lab (TFML)
# Author          : Anthony Antolic (Anatolie Anatolicivich / Anatoliciva)
# ==============================================================================
"""
Trust Shell Streamlined Module
- Lightweight ZIP-driven dynamic legal library (RESTRICT / GO_AHEAD evaluation)
- Streamlined time clock (login = clock-in, camera off = clock-out, mid-shift camera off = HR lock)
- Pre-shutoff escalation detection & immediate Internal Affairs routing
"""

from __future__ import annotations

import hashlib
import json
import time
from dataclasses import dataclass, field, asdict
from enum import Enum
from pathlib import Path
from typing import Any, Callable, Dict, List, Optional


class LegalPolicyMode(str, Enum):
    RESTRICT = "RESTRICT"
    GO_AHEAD = "GO_AHEAD"


class ShiftState(str, Enum):
    OFF_SHIFT = "OFF_SHIFT"
    ON_SHIFT = "ON_SHIFT"
    HR_LOCKED = "HR_LOCKED"


@dataclass
class OrdinanceRule:
    rule_id: str
    zip_code: str
    district_name: str
    category: str
    summary: str
    action_type: str
    allowed_by_default: bool = True
    requires_escalation_on_violation: bool = False


@dataclass
class LegalEvaluationResult:
    zip_code: str
    action_type: str
    decision: LegalPolicyMode
    matched_rules: List[str] = field(default_factory=list)
    reasons: List[str] = field(default_factory=list)
    timestamp: float = field(default_factory=time.time)


@dataclass
class TimeClockEvent:
    event_type: str
    user_id: str
    zip_code: str
    shift_state: ShiftState
    escalated_to_ia: bool = False
    requires_hr_unlock: bool = False
    details: Dict[str, Any] = field(default_factory=dict)
    timestamp: float = field(default_factory=time.time)


class LightweightZipLegalLibrary:
    """
    Loads public rules/ordinances scoped to a district ZIP code on onboarding
    and evaluates actions against them without heavy global rule bloat.
    """

    def __init__(
        self,
        cache_dir: str = "./trust_shell_legal_cache",
        public_fetcher: Optional[Callable[[str], Dict[str, Any]]] = None,
    ) -> None:
        self.cache_dir = Path(cache_dir)
        self.cache_dir.mkdir(parents=True, exist_ok=True)
        self.public_fetcher = public_fetcher or self._default_public_ordinance_fetcher
        self.active_zip: Optional[str] = None
        self.rules_by_zip: Dict[str, List[OrdinanceRule]] = {}

    def _default_public_ordinance_fetcher(self, zip_code: str) -> Dict[str, Any]:
        normalized = zip_code.strip()
        return {
            "zip_code": normalized,
            "district_name": f"District-{normalized}",
            "ordinances": [
                {
                    "rule_id": f"ORD-{normalized}-CAM-01",
                    "zip_code": normalized,
                    "district_name": f"District-{normalized}",
                    "category": "BodyCam / Shift Continuity",
                    "summary": "Mid-shift camera deactivation locks shift status pending HR review.",
                    "action_type": "camera_off_mid_shift",
                    "allowed_by_default": False,
                    "requires_escalation_on_violation": True,
                },
                {
                    "rule_id": f"ORD-{normalized}-GEN-02",
                    "zip_code": normalized,
                    "district_name": f"District-{normalized}",
                    "category": "Field Operations",
                    "summary": "Standard district field telemetry and reporting permitted when active.",
                    "action_type": "field_telemetry",
                    "allowed_by_default": True,
                    "requires_escalation_on_violation": False,
                },
            ],
        }

    def onboard_zip(self, zip_code: str) -> List[OrdinanceRule]:
        clean_zip = zip_code.strip()
        if not clean_zip:
            raise ValueError("District ZIP code is required during onboarding.")

        cache_file = self.cache_dir / f"rules_{clean_zip}.json"
        if cache_file.exists():
            raw = json.loads(cache_file.read_text(encoding="utf-8"))
        else:
            raw = self.public_fetcher(clean_zip)
            cache_file.write_text(json.dumps(raw, indent=2), encoding="utf-8")

        loaded_rules = [OrdinanceRule(**item) for item in raw.get("ordinances", [])]
        self.rules_by_zip[clean_zip] = loaded_rules
        self.active_zip = clean_zip
        return loaded_rules

    def evaluate_action(
        self,
        action_type: str,
        zip_code: Optional[str] = None,
        policy_mode: LegalPolicyMode = LegalPolicyMode.RESTRICT,
    ) -> LegalEvaluationResult:
        target_zip = (zip_code or self.active_zip or "").strip()
        if not target_zip:
            raise RuntimeError("No active ZIP code loaded. Run onboard_zip(zip_code) first.")

        if target_zip not in self.rules_by_zip:
            self.onboard_zip(target_zip)

        rules = [
            r for r in self.rules_by_zip[target_zip] if r.action_type == action_type
        ]
        matched_ids: List[str] = []
        reasons: List[str] = []
        any_restricted = False

        for rule in rules:
            matched_ids.append(rule.rule_id)
            if not rule.allowed_by_default:
                any_restricted = True
                reasons.append(f"[{rule.rule_id}] {rule.summary}")

        if not any_restricted:
            return LegalEvaluationResult(
                zip_code=target_zip,
                action_type=action_type,
                decision=LegalPolicyMode.GO_AHEAD,
                matched_rules=matched_ids,
                reasons=["Permitted under active ZIP district ruleset."],
            )

        decision = (
            LegalPolicyMode.RESTRICT
            if policy_mode == LegalPolicyMode.RESTRICT
            else LegalPolicyMode.GO_AHEAD
        )
        return LegalEvaluationResult(
            zip_code=target_zip,
            action_type=action_type,
            decision=decision,
            matched_rules=matched_ids,
            reasons=reasons,
        )


class StreamlinedTrustShellTimeClock:
    """
    Streamlined time clock inside Trust Shell:
    - login -> automatic clock-in
    - camera off while on shift -> automatic clock-out + HR lock
    - camera off right after encounter escalation -> immediate Internal Affairs + HR elevation
    """

    def __init__(
        self,
        legal_library: LightweightZipLegalLibrary,
        escalation_threshold: float = 0.65,
        on_hr_alert: Optional[Callable[[TimeClockEvent], None]] = None,
        on_internal_affairs_alert: Optional[Callable[[TimeClockEvent], None]] = None,
    ) -> None:
        self.legal_library = legal_library
        self.escalation_threshold = escalation_threshold
        self.on_hr_alert = on_hr_alert
        self.on_internal_affairs_alert = on_internal_affairs_alert

        self.user_id: Optional[str] = None
        self.state: ShiftState = ShiftState.OFF_SHIFT
        self.camera_active: bool = False
        self.recent_escalation_score: float = 0.0
        self.recent_escalation_signals: List[str] = []
        self.audit_log: List[TimeClockEvent] = []

    def login(self, user_id: str, zip_code: Optional[str] = None) -> TimeClockEvent:
        if self.state == ShiftState.HR_LOCKED and self.user_id == user_id:
            raise PermissionError(
                "Account is HR-locked due to mid-shift camera shutoff. HR unlock required."
            )

        if zip_code:
            self.legal_library.onboard_zip(zip_code)
        if not self.legal_library.active_zip:
            raise RuntimeError("District ZIP code must be set before starting shift.")

        self.user_id = user_id
        self.state = ShiftState.ON_SHIFT
        self.camera_active = True
        self.recent_escalation_score = 0.0
        self.recent_escalation_signals = []

        event = TimeClockEvent(
            event_type="CLOCK_IN_ON_LOGIN",
            user_id=user_id,
            zip_code=self.legal_library.active_zip,
            shift_state=self.state,
            details={"camera_active": self.camera_active},
        )
        self.audit_log.append(event)
        return event

    def record_encounter_telemetry(
        self,
        escalation_score: float,
        signals: Optional[List[str]] = None,
    ) -> None:
        self.recent_escalation_score = max(0.0, min(1.0, float(escalation_score)))
        if signals:
            self.recent_escalation_signals = list(signals)

    def camera_off(self, authorized_shift_end: bool = False) -> TimeClockEvent:
        if not self.user_id or not self.legal_library.active_zip:
            raise RuntimeError("No active session to clock out.")

        self.camera_active = False
        escalated_pre_shutoff = (
            self.recent_escalation_score >= self.escalation_threshold
        )

        if authorized_shift_end and not escalated_pre_shutoff:
            self.state = ShiftState.OFF_SHIFT
            event = TimeClockEvent(
                event_type="CLOCK_OUT_CAMERA_OFF",
                user_id=self.user_id,
                zip_code=self.legal_library.active_zip,
                shift_state=self.state,
                requires_hr_unlock=False,
                escalated_to_ia=False,
                details={"authorized_shift_end": True},
            )
            self.audit_log.append(event)
            return event

        self.state = ShiftState.HR_LOCKED
        event = TimeClockEvent(
            event_type="MID_SHIFT_CAMERA_OFF_LOCK",
            user_id=self.user_id,
            zip_code=self.legal_library.active_zip,
            shift_state=self.state,
            requires_hr_unlock=True,
            escalated_to_ia=escalated_pre_shutoff,
            details={
                "authorized_shift_end": authorized_shift_end,
                "pre_shutoff_escalation_score": self.recent_escalation_score,
                "escalation_signals": self.recent_escalation_signals,
                "routing": ["HR", "INTERNAL_AFFAIRS"] if escalated_pre_shutoff else ["HR"],
            },
        )
        self.audit_log.append(event)

        if self.on_hr_alert:
            self.on_hr_alert(event)

        if escalated_pre_shutoff and self.on_internal_affairs_alert:
            self.on_internal_affairs_alert(event)

        return event

    def hr_unlock_and_relogin(self, user_id: str, hr_ticket_id: str) -> TimeClockEvent:
        if not hr_ticket_id.strip():
            raise ValueError("Valid HR ticket ID is required to unlock account.")
        if self.user_id != user_id:
            raise ValueError("User ID does not match locked session user.")

        self.state = ShiftState.OFF_SHIFT
        self.recent_escalation_score = 0.0
        self.recent_escalation_signals = []

        event = TimeClockEvent(
            event_type="HR_UNLOCK_COMPLETED",
            user_id=user_id,
            zip_code=self.legal_library.active_zip or "",
            shift_state=self.state,
            requires_hr_unlock=False,
            escalated_to_ia=False,
            details={"hr_ticket_id": hr_ticket_id},
        )
        self.audit_log.append(event)
        return event

    def export_audit_digest(self) -> str:
        payload = json.dumps([asdict(e) for e in self.audit_log], default=str)
        return hashlib.sha256(payload.encode("utf-8")).hexdigest()


if __name__ == "__main__":
    alerts_ia: List[TimeClockEvent] = []
    alerts_hr: List[TimeClockEvent] = []

    legal_lib = LightweightZipLegalLibrary(cache_dir="/tmp/trust_shell_legal_cache")
    clock = StreamlinedTrustShellTimeClock(
        legal_library=legal_lib,
        escalation_threshold=0.65,
        on_hr_alert=alerts_hr.append,
        on_internal_affairs_alert=alerts_ia.append,
    )

    loaded = clock.login(user_id="officer_104", zip_code="98660")
    print("Clock-in:", loaded.event_type, "ZIP:", loaded.zip_code, "Rules loaded:", len(legal_lib.rules_by_zip["98660"]))

    eval_res = legal_lib.evaluate_action("camera_off_mid_shift", policy_mode=LegalPolicyMode.RESTRICT)
    print("Legal check:", eval_res.action_type, "->", eval_res.decision.value)

    clock.record_encounter_telemetry(
        escalation_score=0.88,
        signals=["verbal_escalation", "rapid_movement", "high_decibel_spike"],
    )
    shutoff_event = clock.camera_off(authorized_shift_end=False)
    print(
        "Camera shutoff:",
        shutoff_event.event_type,
        "State:",
        shutoff_event.shift_state.value,
        "Escalated to IA:",
        shutoff_event.escalated_to_ia,
    )
    print("Audit SHA-256:", clock.export_audit_digest())
