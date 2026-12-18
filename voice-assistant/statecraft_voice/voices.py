"""The voices of the brains (brain-voices lane, W-0732).

Each brain of the assistant speaks with its own voice. This box tells Statecraft which voices are
installed in its text to speech service, at start and then now and then. Statecraft names the voice
in each answer, and the loop says the answer with it. Only voice names are sent.

A box whose service cannot list its voices sends an empty list. Every answer is then said with the
service's own voice, as before.
"""
import threading
import time

from . import screen, speechout, wyoming
from .config import settings

KNOWN = {"names": []}


def report():
    """Sends the installed voice names. Returns them. A failure is ignored: the voices are an extra."""
    try:
        names = wyoming.voices()
    except Exception:
        names = []
    KNOWN["names"] = names
    try:
        screen.post("voices", {"voices": names})
    except Exception:
        pass
    return names


def pick(answer):
    """The voice an answer names, when this box has it. None means the service's own voice."""
    v = answer.get("voice") if isinstance(answer, dict) else None
    if not isinstance(v, str) or not v:
        return None
    return v if not KNOWN["names"] or v in KNOWN["names"] else None


def fetch(name):
    """Lane voice-quality: has the speech service get a voice it does not have yet. wyoming-piper downloads a voice
    of its own list the first time a request names it (handler.py, ensure_voice_exists, into its data folder).
    One short sentence is made with a long wait; the voice is then known and the node is told."""
    try:
        pcm, _ = wyoming.synthesize("Ready.", name, timeout=speechout.fetch_timeout())
    except Exception as e:
        print("the voice %s could not be got: %s" % (name, type(e).__name__), flush=True)
        return False
    if not pcm:
        return False
    if name not in KNOWN["names"]:
        KNOWN["names"] = sorted(set(KNOWN["names"]) | {name})
    try:
        screen.post("voices", {"voices": KNOWN["names"]})
    except Exception:
        pass
    return True


def start():
    """Reports at start, then every voices_report_s seconds (0 reports only at start)."""
    def run():
        while True:
            report()
            every = float(settings().get("voices_report_s") or 0)
            if every <= 0:
                return
            time.sleep(every)
    threading.Thread(target=run, daemon=True).start()
