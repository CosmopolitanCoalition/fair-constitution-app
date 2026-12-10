"""What the loop hears and says, sent to Statecraft so the screen can show it.
One background sender keeps only the newest state. A failure is ignored: the screen is an extra."""
import json
import threading
import urllib.request

from .config import api_key, settings

_new = threading.Event()
_box = {"body": None}


def post(name, body):
    url = settings()["api_url"].rsplit("/", 1)[0] + "/" + name
    req = urllib.request.Request(url, json.dumps(body).encode(), {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=10) as r:
        return json.loads(r.read() or b"{}")


def _run():
    while True:
        _new.wait()
        _new.clear()
        try:
            post("presence", _box["body"])
        except Exception:
            pass


threading.Thread(target=_run, daemon=True).start()


def show(state, heard=None, reply=None):
    body = {"state": state}
    if heard is not None:
        body["heard"] = heard[-4000:]
    if reply is not None:
        body["reply"] = reply[:2000]
    _box["body"] = body
    _new.set()
