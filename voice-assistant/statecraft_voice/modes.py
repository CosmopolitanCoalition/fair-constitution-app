"""Assistant modes (lane assistant-modes, W-0733).

The node keeps the mode of the display this loop speaks through: Home, Network, Dictation and so on.
The loop reads it at each wake word and from every answer. Two things change with the mode:

  - the primed words: a short list the speech recognition is given as a hint, so the words of the
    mode are heard first. The node also reads every request against the same list.
  - dictation: in a dictation mode the microphone stays open after each phrase, and the words go to
    the node as text for the focused field. Only the words that end the dictation act.

An older node, or no answer, keeps the last mode. With no mode at all the loop works as before.
"""
import json
import urllib.request

from .config import api_key, settings

CURRENT = {"mode": None}


def _url():
    # The mode call sits beside the voice call: .../api/v1/assistant/voice -> .../api/v1/assistant/mode
    return settings()["api_url"].rsplit("/", 1)[0] + "/mode"


def take(answer):
    """Keeps the mode an answer of the node carries. Returns the mode now kept."""
    m = (answer or {}).get("assistant_mode") if isinstance(answer, dict) else None
    if isinstance(m, dict) and isinstance(m.get("key"), str):
        CURRENT["mode"] = m
    return CURRENT["mode"]


def fetch():
    """Reads the mode from the node. A failure keeps the last mode."""
    req = urllib.request.Request(_url(), headers={"Authorization": "Bearer " + api_key(), "Accept": "application/json"})
    try:
        # A short wait: this read runs before the listening chime, so a slow node must not hold the chime back.
        with urllib.request.urlopen(req, timeout=2) as r:
            return take(json.loads(r.read() or b"{}"))
    except Exception:
        return CURRENT["mode"]


def dictating():
    return bool((CURRENT["mode"] or {}).get("dictation"))


def prompt(limit=None):
    """The primed words as one short hint for the speech recognition. Its length is a setting."""
    if not settings().get("prime_stt", True):
        return ""
    words = [w.strip() for w in (CURRENT["mode"] or {}).get("primed") or [] if isinstance(w, str) and w.strip()]
    limit = int(settings()["prime_chars"] if limit is None else limit)
    text = ", ".join(words)
    if limit <= 0:
        return ""
    if len(text) > limit:
        # Cut at the last whole phrase that fits.
        text = text[:limit].rsplit(",", 1)[0] if "," in text[:limit] else ""
    return text
