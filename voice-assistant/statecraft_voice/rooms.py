"""One wake word, several microphones, and the sound of the room (room-behaviour lane, W-0562, W-0563).

When this microphone hears the wake word it tells the node how loud it heard it: decibels above the
room's own noise. Every microphone of the household that heard the same wake word does the same.
After a short window the node picks ONE microphone. This one either takes the turn or stays silent.
While the turn runs, the node keeps the room's speakers and TV low. end() always runs after the turn,
so the sound comes back, also when the turn fails. The node also returns the sound by itself when a
turn stays open too long.

A node with no rooms, or an older node, answers 404 or not at all. The microphone then takes the turn
by itself, as before. No audio is sent. Only the level, the answer text for the room's screen, and the end.
"""
import json
import math
import time
import urllib.error
import urllib.request

from .config import api_key, settings


def _base():
    # The rooms calls sit beside the voice call: .../api/v1/assistant/voice -> .../api/v1/rooms
    return settings()["api_url"].rsplit("/assistant/", 1)[0] + "/rooms"


def _post(path, body, timeout=6):
    req = urllib.request.Request(_base() + path, json.dumps(body).encode(),
                                 {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return json.loads(r.read() or b"{}")


def level_db(peak_rms, floor_rms):
    """Decibels of the wake word above the room's own noise."""
    db = 20.0 * math.log10(max(float(peak_rms), 1.0) / max(float(floor_rms), 1.0))
    # The node takes a level from -60 to 120. A level outside that range would be refused.
    return round(max(-60.0, min(120.0, db)), 2)


def claim(level):
    """Asks the node whether this microphone takes the turn.
    Returns a dict: take (bool), turn (id or None), room, answered_in, reason."""
    alone = {"take": True, "turn": None, "room": None, "answered_in": None, "reason": None}
    if not settings().get("rooms", True):
        return alone
    try:
        first = _post("/wake", {"level": level})
    except Exception:
        return alone   # an older node, or no answer: this microphone answers by itself
    if first.get("take") is True:
        return dict(alone, turn=first.get("turn"), room=first.get("room"))
    if first.get("take") is False:
        return dict(alone, take=False, room=first.get("room"), reason=first.get("reason"))
    report = first.get("report")
    if not report:
        return alone
    wait = int(first.get("wait_ms") or 0)
    for _ in range(10):
        time.sleep(max(wait, 50) / 1000.0)
        try:
            out = _post("/wake/%s/decide" % report, {})
        except Exception:
            return alone
        if out.get("take") is None:
            wait = int(out.get("wait_ms") or 100)
            continue
        return {"take": bool(out.get("take")), "turn": out.get("turn"), "room": out.get("room"),
                "answered_in": out.get("answered_in"), "reason": None}
    return alone


def answer(turn, reply):
    """The answer, for the screens of the room that took the turn. A failure is ignored."""
    if not turn:
        return
    try:
        _post("/turns/%s/answer" % turn, {"reply": (reply or "")[:2000]})
    except Exception:
        pass


def end(turn, status="done"):
    """The turn ended. The node returns the room's sound. A failure is left to the node's own sweep."""
    if not turn:
        return
    try:
        _post("/turns/%s/end" % turn, {"status": "failed" if status == "failed" else "done"})
    except Exception:
        pass
