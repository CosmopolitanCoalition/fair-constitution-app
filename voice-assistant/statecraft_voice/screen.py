"""What the loop hears and says, sent to Statecraft so the screen can show it.
One background sender sends every change of state, in order. A failure is ignored: the screen is an extra.
Lane wi-voice-state-card: no change of state is dropped. Only updates of the same state that follow
each other are joined (the words grow while you speak): the newest words of that state are sent.
The queue holds at most QUEUE_MAX bodies. When the node does not answer for a long time the oldest
word updates go first; a change of state is the last thing dropped.
The newest state is sent again every 30 seconds, so the screen can tell a loop that stopped
from a loop that is quiet. The repeat is marked as a repeat ("beat") and carries only the state:
never the words, and never the seconds of an approval window again. So the words panel of the
screen does not come back every 30 seconds."""
import collections
import json
import threading
import urllib.request

from .config import api_key, settings

HEARTBEAT_S = 30
QUEUE_MAX = 64

_lock = threading.Lock()
_new = threading.Event()
_queue = collections.deque()
_box = {"body": None}   # the last body sent, for the 30 second repeat


def post(name, body):
    url = settings()["api_url"].rsplit("/", 1)[0] + "/" + name
    req = urllib.request.Request(url, json.dumps(body).encode(), {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=10) as r:
        return json.loads(r.read() or b"{}")


def _next():
    with _lock:
        return _queue.popleft() if _queue else None


def _send(body):
    try:
        post("presence", body)
    except Exception:
        pass


def _run():
    while True:
        fresh = _new.wait(HEARTBEAT_S)
        _new.clear()
        if fresh:
            body = _next()
            while body is not None:
                _box["body"] = body
                _send(body)
                body = _next()
            continue
        body = _box["body"]
        if body is None:
            continue
        _send(dict({k: v for k, v in body.items() if k not in ("window", "heard", "reply")}, beat=True))


def enqueue(body):
    """Adds one body to the queue. An update of the same state as the last body that waits replaces it."""
    with _lock:
        if _queue and _queue[-1]["state"] == body["state"] and not _queue[-1].get("fault") and not body.get("fault"):
            _queue[-1] = body
        else:
            _queue.append(body)
        while len(_queue) > QUEUE_MAX:
            # The oldest body whose state the next body repeats goes first. Else the oldest body.
            for i in range(len(_queue) - 1):
                if _queue[i]["state"] == _queue[i + 1]["state"]:
                    del _queue[i]
                    break
            else:
                _queue.popleft()
    _new.set()


def pending():
    """The bodies that wait to be sent, oldest first. For the tests."""
    with _lock:
        return list(_queue)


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
    enqueue(body)
