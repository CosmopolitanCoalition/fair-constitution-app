"""What the loop hears and says, sent to Statecraft so the screen can show it.
One background sender keeps only the newest state. A failure is ignored: the screen is an extra.
The newest state is sent again every 30 seconds, so the screen can tell a loop that stopped
from a loop that is quiet. The repeat is marked as a repeat ("beat") and carries only the state:
never the words, and never the seconds of an approval window again. So the words panel of the
screen does not come back every 30 seconds."""
import json
import threading
import urllib.request

from .config import api_key, settings

HEARTBEAT_S = 30

_new = threading.Event()
_box = {"body": None}


def post(name, body):
    url = settings()["api_url"].rsplit("/", 1)[0] + "/" + name
    req = urllib.request.Request(url, json.dumps(body).encode(), {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=10) as r:
        return json.loads(r.read() or b"{}")


def _run():
    while True:
        fresh = _new.wait(HEARTBEAT_S)
        _new.clear()
        body = _box["body"]
        if body is None:
            continue
        if not fresh:
            body = dict({k: v for k, v in body.items() if k not in ("window", "heard", "reply")}, beat=True)
        try:
            post("presence", body)
        except Exception:
            pass


threading.Thread(target=_run, daemon=True).start()


def show(state, heard=None, reply=None, mic=None, fault=None, window=None):
    body = {"state": state}
    if heard is not None:
        body["heard"] = heard[-4000:]
    if reply is not None:
        body["reply"] = reply[:2000]
    if mic is not None:
        body["mic"] = mic
    if fault is not None:
        body["fault"] = fault
    if window:
        body["window"] = int(window)
    _box["body"] = body
    _new.set()
