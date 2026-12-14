"""Lines the notifier wants said in the room (lane notifier, W-0736).

The node's one notifier keeps the spoken lines of P1 and P2 signals. A small thread asks the node for
them every few seconds and hands each line to the loop once. The node marks a line as said when it
hands it out, so two rooms never say the same line.

The setting "notices_s" is the wait between two asks. 0 turns the asking off. A node without the
notifier answers 404: the thread then waits ten times longer before it asks again. No audio is sent.
"""
import json
import queue
import threading
import time
import urllib.error
import urllib.request

from .config import api_key, settings

_LINES = queue.Queue()
_STARTED = {"t": None}


def _url():
    # The notifier call sits beside the voice call: .../api/v1/assistant/voice -> .../api/v1/assistant/notifier/unspoken
    return settings()["api_url"].rsplit("/voice", 1)[0] + "/notifier/unspoken"


def _post(timeout=6):
    req = urllib.request.Request(_url(), b"{}", {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return json.loads(r.read() or b"{}")


def fetch():
    """The lines the node hands out now, most urgent first. A failure gives none and the error kind."""
    try:
        out = _post()
    except urllib.error.HTTPError as e:
        return [], "missing" if e.code == 404 else "error"
    except Exception:
        return [], "error"
    lines = [d for d in (out.get("data") or []) if isinstance(d, dict) and str(d.get("said") or "").strip()]
    lines.sort(key=lambda d: int(d.get("priority") or 2))
    return [str(d["said"]).strip()[:400] for d in lines], None


def _run():
    while True:
        every = float(settings().get("notices_s", 20) or 0)
        if every <= 0:
            time.sleep(60)
            continue
        lines, err = fetch()
        for line in lines:
            _LINES.put(line)
        time.sleep(every * 10 if err == "missing" else every)


def start():
    """Starts the asking thread once."""
    if _STARTED["t"] is None:
        t = threading.Thread(target=_run, name="notices", daemon=True)
        t.start()
        _STARTED["t"] = t


def due():
    """The lines that wait to be said. Each line is returned once."""
    out = []
    while True:
        try:
            out.append(_LINES.get_nowait())
        except queue.Empty:
            return out
