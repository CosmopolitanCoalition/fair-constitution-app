"""Satellite mode of the room voice loop (W-0726).

The same program runs in two modes. The setting "mode" chooses:
  full       the box runs speech to text and text to speech itself (Whisper and Piper), as before.
  satellite  the box runs only the wake word. The recorded request goes to the node as audio, in pieces
             of a bounded size. The node turns it into text with its own engine, answers through the
             same voice path, and turns the answer into speech when the box asks for it.

What stays on the box: the wake word, the recording in memory, the confirm sounds (sounds/*.wav), and
a few failure sentences the node said once, kept as sound files (sentences/<code>.wav in the settings
folder). Those let the box say "I cannot reach the node" when the node is slow or gone.
A recorded request is never written to disk. It is sent from memory and dropped.

When the node cannot be reached, the box plays the error sound and the stored sentence. A background
check then asks the node again after a wait that doubles each time, up to sat_backoff_max_s. Nothing
is queued on disk while the node is away, and the log gets one line when the node goes and one when
it comes back.

The node calls (prefix /api/v1/assistant/satellite, each with the paired voice key):
  GET  hello   the bounds, the room of the device and the failure sentences to keep
  POST audio   one piece: raw 16-bit mono samples, headers X-Utterance, X-Seq and X-Rate
  POST turn    {"utterance", "session", "wakeless", "history", "tz", "carry"}: the answer, as for a full box, plus "heard".
               Lane F29-W4: "carry" is the closed token of a guided flow (flows.py). The node writes the
               words down and runs the flow turn for this satellite's room; the answer is then a flow
               answer ("mode": "flow"), and the box keeps its new token as a full box does.
  POST speak   {"text"}: a WAV file
A room set in the settings ("room") is sent as X-Room. The node refuses a room that is not the room
the device was paired for.

This module needs only the standard library. Playback is given by the loop (audio.py).
"""
import json
import os
import re
import threading
import time
import urllib.error
import urllib.request
import uuid

from . import failures, flows, modes, speechout
from .config import CONF_DIR, api_key, settings

RATE = 16000
SENT_DIR = os.path.join(CONF_DIR, "sentences")
MAX_SENTENCE_BYTES = 2 * 1024 * 1024
# The bounds the node gave in its hello. Until then the settings of this box are used.
LIMITS = {"chunk_max_bytes": None, "max_seconds": None, "sentences": {}}
HEALTH = {"down": False, "delay": 0.0, "watching": False}
_LOCK = threading.Lock()


def log(*a):
    print(*a, flush=True)


def on():
    """True when the settings say this box is a satellite."""
    return str(settings().get("mode") or "full").strip().lower() == "satellite"


def _sleep(seconds):
    time.sleep(seconds)


def _base():
    # The satellite calls sit beside the voice call: .../api/v1/assistant/voice -> .../api/v1/assistant/satellite
    return settings()["api_url"].rsplit("/", 1)[0] + "/satellite"


def _call(path, data=None, ctype="application/json", headers=None, timeout=None, method=None):
    """One call to the node. Returns (body bytes, content type). Raises on a failure."""
    h = {"Authorization": "Bearer " + api_key(), "Accept": "application/json"}
    if data is not None:
        h["Content-Type"] = ctype
    room = str(settings().get("room") or "").strip()
    if room:
        h["X-Room"] = room
    h.update(headers or {})
    req = urllib.request.Request(_base() + path, data=data, headers=h, method=method or ("POST" if data is not None else "GET"))
    with urllib.request.urlopen(req, timeout=timeout or float(settings()["sat_timeout_s"])) as r:
        return r.read(), r.headers.get("Content-Type", "")


def _json(path, body, timeout=None):
    raw, _ = _call(path, json.dumps(body).encode(), timeout=timeout)
    return json.loads(raw or b"{}")


# ---------------------------------------------------------------- the node comes and goes
def mark_down(reason=""):
    """The node did not answer. One log line, then a background check with a growing wait."""
    with _LOCK:
        if not HEALTH["down"]:
            log("satellite: the node is not reachable" + (" (%s)" % reason if reason else ""))
            HEALTH["down"] = True
            HEALTH["delay"] = float(settings()["sat_retry_s"])
        start = not HEALTH["watching"]
        HEALTH["watching"] = True
    if start:
        threading.Thread(target=_watch, name="satellite-watch", daemon=True).start()


def mark_up():
    with _LOCK:
        if HEALTH["down"]:
            log("satellite: the node is back")
        HEALTH["down"] = False
        HEALTH["delay"] = 0.0


def next_delay(delay):
    """The wait before the next check: twice the last wait, never more than sat_backoff_max_s."""
    cap = float(settings()["sat_backoff_max_s"])
    return min(cap, max(float(settings()["sat_retry_s"]), delay * 2.0))


def check_once():
    """Asks the node once. True when it answered. Keeps the failure sentences when it did."""
    try:
        hello()
    except Exception:
        return False
    mark_up()
    keep_sentences()
    return True


def _watch():
    try:
        while True:
            with _LOCK:
                delay = HEALTH["delay"] or float(settings()["sat_retry_s"])
            _sleep(delay)
            if check_once():
                return
            with _LOCK:
                HEALTH["delay"] = next_delay(delay)
    finally:
        with _LOCK:
            HEALTH["watching"] = False


def hello():
    """Reads the bounds and the failure sentences from the node."""
    j = json.loads(_call("/hello")[0] or b"{}")
    LIMITS["chunk_max_bytes"] = int(j.get("chunk_max_bytes") or 0) or None
    LIMITS["max_seconds"] = int(j.get("max_seconds") or 0) or None
    if isinstance(j.get("sentences"), dict):
        LIMITS["sentences"] = {k: str(v) for k, v in j["sentences"].items() if k in failures.SENTENCES}
    return j


def start():
    """At start: ask the node once in the background. A node that is away starts the check with backoff."""
    def run():
        if not check_once():
            mark_down("at start")
    threading.Thread(target=run, name="satellite-hello", daemon=True).start()


# ---------------------------------------------------------------- stored failure sentences
def sentence_path(code):
    return os.path.join(SENT_DIR, code + ".wav")


def keep_sentences():
    """Asks the node once for each failure sentence the box keeps. A sentence already kept is not asked again.
    The set of sentences is fixed and each file is overwritten, so the folder never grows."""
    codes = list(LIMITS["sentences"] or {}) or ["node_down", "key_refused", "server_error"]
    for code in codes:
        if code not in failures.SENTENCES or os.path.exists(sentence_path(code)):
            continue
        try:
            raw, ctype = _call("/speak", json.dumps({"text": failures.sentence(code)}).encode())
        except Exception as e:
            log("satellite: the sentence %s was not kept: %s" % (code, type(e).__name__))
            return
        if not raw.startswith(b"RIFF") or len(raw) > MAX_SENTENCE_BYTES:
            continue
        os.makedirs(SENT_DIR, exist_ok=True)
        tmp = sentence_path(code) + ".tmp"
        with open(tmp, "wb") as f:
            f.write(raw)
        os.replace(tmp, sentence_path(code))


def stored(text):
    """The kept sound file of a failure sentence, as bytes, or None."""
    for code, said in failures.SENTENCES.items():
        if said == text:
            try:
                with open(sentence_path(code), "rb") as f:
                    return f.read()
            except OSError:
                return None
    return None


# ---------------------------------------------------------------- speech
def speech(text, voice=None):
    """The bytes of a WAV file that says the text, or None.
    A failure sentence the box keeps is played from its file, so it works when the node is slow or gone.
    Anything else is made by the node. When the node is away, the kept "cannot reach the node" sentence
    is played in its place."""
    kept = stored(text)
    if kept is not None:
        return kept
    try:
        body = {"text": text}
        if isinstance(voice, str) and voice:   # lane satellite-node (W-0726): the voice of the brain that answered, made by the node
            body["voice"] = voice
        raw, ctype = _call("/speak", json.dumps(body).encode())
        mark_up()
        return raw if raw.startswith(b"RIFF") else None
    except urllib.error.HTTPError as e:
        log("satellite: the node did not make the speech, HTTP", e.code)
        return None
    except Exception as e:
        mark_down(type(e).__name__)
        return stored(failures.sentence("node_down"))


# ---------------------------------------------------------------- one request
def chunk_size():
    """Bytes in each piece: the setting, never more than the node takes, always whole samples."""
    n = int(settings()["sat_chunk_bytes"])
    if LIMITS["chunk_max_bytes"]:
        n = min(n, int(LIMITS["chunk_max_bytes"]))
    return max(2, n - n % 2)


def bounded(pcm):
    """The request, cut to the longest request the node takes."""
    secs = LIMITS["max_seconds"] or int(settings()["listen_max_s"])
    most = int(secs) * RATE * 2
    return pcm[:most]


def send_audio(pcm):
    """Sends the request in pieces, in order. Returns the request id. Raises on a failure."""
    utterance = uuid.uuid4().hex
    step = chunk_size()
    for seq, i in enumerate(range(0, len(pcm), step)):
        _call("/audio", bytes(pcm[i:i + step]), ctype="application/octet-stream",
              headers={"X-Utterance": utterance, "X-Seq": str(seq), "X-Rate": str(RATE)})
    return utterance


def _send_with_retry(pcm):
    """Sends the audio. A call that got no answer is tried again after a short wait that doubles.
    A refusal of the node is not tried again."""
    tries = max(1, int(settings()["sat_tries"]))
    delay = float(settings()["sat_retry_s"])
    for attempt in range(tries):
        try:
            return send_audio(pcm)
        except urllib.error.HTTPError:
            raise
        except Exception:
            if attempt == tries - 1:
                raise
            _sleep(delay)
            delay = next_delay(delay)


def _failed(code):
    return {"speech": failures.sentence(code), "follow": False, "window": 0, "fault": code, "ignored": False,
            "confirm": None, "voice": None, "heard": "", "open": None}


def ask(pcm, session="", wakeless=False, history=None, tz="", carry=None):
    """Sends one recorded request to the node and returns its answer in the form the loop reads
    (loop.route): speech, follow, window, fault, ignored, confirm, voice, plus heard and open.
    The audio is sent from memory and kept nowhere."""
    pcm = bounded(pcm)
    if not pcm:
        return dict(_failed("server_error"), speech="", fault=None, ignored=True)
    try:
        utterance = _send_with_retry(pcm)
        body = {"utterance": utterance, "session": session, "history": list(history or [])[-20:]}
        if wakeless:
            body["wakeless"] = True
        if tz:
            body["tz"] = tz
        if carry:
            body["carry"] = carry
        j = _json("/turn", body)
    except urllib.error.HTTPError as e:
        log("satellite: the node answered HTTP", e.code)
        return _failed(failures.for_http(e.code))
    except Exception as e:
        code = failures.for_exception(e)
        if code == "node_down":
            mark_down(type(e).__name__)
        else:
            log("satellite: the answer was not read:", type(e).__name__)
        return _failed(code)
    finally:
        pcm = None
    mark_up()
    modes.take(j)
    speechout.take(j)   # lane voice-quality: the speed, volume and voice the person or the room chose
    heard = str(j.get("heard") or "")
    if j.get("mode") == "flow":
        # Lane F29-W4: a turn of a guided flow. The token is kept in memory, as on a full box.
        ans = flows.take(j)
        # The answer is said as on a full box: its words, with no confirm sound of the assistant.
        return dict(ans, heard=heard, open=None, voice=_voice_of(j), answered_by=None)
    if carry:
        flows.clear()   # the node passed the words to the assistant: no flow is open now
    if j.get("mode") == "ignored":
        return dict(_failed("server_error"), speech="", fault=None, ignored=True, heard=heard)
    code = j.get("fault") if j.get("fault") in failures.SENTENCES else None
    return {"speech": (j.get("speech") or "").strip(), "follow": bool(j.get("follow")), "window": int(j.get("approval_window") or 0),
            "fault": code, "ignored": False, "confirm": j.get("confirm") if isinstance(j.get("confirm"), dict) else None,
            "voice": _voice_of(j), "heard": heard, "open": j.get("open"), "answered_by": answered_by(j)}


def answered_by(answer):
    """Lane wb-turn-model: the short key of the brain that answered, as the node names it, or None.
    Only a short key of lower case letters and underscores is taken, so no words of the answer reach the log."""
    v = answer.get("answered_by") if isinstance(answer, dict) else None
    return v if isinstance(v, str) and re.fullmatch(r"[a-z_]{1,20}", v) else None


def took_line(name, seconds, ans):
    """The log line of the time of one turn, with the key of the brain that answered when the node named one.
    scripts/ops/room_proof.sh reads it: "satellite turn took 3.2 s, answered by program"."""
    by = ans.get("answered_by") if isinstance(ans, dict) else None
    return "%s took %.1f s" % (name, seconds) + (", answered by %s" % by if by else "")


def _voice_of(answer):
    """The voice of the brain that answered, as the node names it, or None. The node makes the speech in that voice."""
    v = answer.get("voice") if isinstance(answer, dict) else None
    return v if isinstance(v, str) and re.fullmatch(r"[A-Za-z0-9_.\-]{1,120}", v) else None


class NoWords:
    """Stands in for the phrase writer of a full box. A satellite writes nothing down: the node does."""
    failed = 0
    ended = False

    def add(self, pcm):
        pass

    def text(self):
        return ""

    def finish(self):
        return ""
