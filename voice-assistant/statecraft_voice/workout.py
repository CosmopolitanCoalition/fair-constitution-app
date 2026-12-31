"""The workout words (work row W-0629).

While the owner of this box's voice key has a live workout on the node, "done", "next" and "pause"
need no wake word. ("resume" too, after a pause.) With no live workout this file does nothing: the
loop hears only the wake word, as before.

How it works:

  - a small thread asks the node every few seconds whether a workout is live (GET .../assistant/workout).
    An older node answers 404: the thread then waits ten times longer before it asks again.
  - while one is live, the loop hands every piece of microphone sound to feed(). A short run of
    sound between two quiet moments is one segment. A long run (talk, music) is dropped.
  - one worker turns a segment into words, one segment at a time. A segment that comes while the
    worker is busy is dropped, so the work stays bounded on a small box.
  - only words that name a workout step are handed to the loop (due()). Every other word is dropped
    here: it is not sent, not logged and not kept.
  - the loop sends the step to the node as words without the wake word. The node checks again that
    the speaker has a live workout before it acts.

The wake word keeps working during a workout: the loop feeds its wake word models first, and a wake
word resets the segment (reset()).

A satellite writes nothing down. It sends the short segment to the node as sound, marked as words
without the wake word. The node writes it down and ignores every word that is not a workout step.

Settings: "workout_words" (False turns all of this off), "workout_poll_s" (seconds between two asks,
0 turns the asking off), "workout_max_s" (the longest segment), "workout_gap_s" (the shortest wait
between two segments). No audio is stored.
"""
import collections
import json
import queue
import re
import threading
import time
import urllib.error
import urllib.request

from . import flows, satellite, wyoming
from .config import api_key, settings

RATE = 16000
PRE_ROLL = 6          # pieces of sound kept from before the first loud piece (about 0.4 s)
QUIET_END_S = 0.45    # this much quiet ends a segment
MIN_S = 0.25          # a shorter sound is a click, not a word
STALE_S = 6.0         # a step that was written down later than this after it was said is dropped
HINT = "done, next, pause, resume"

# The same words the node reads (App\Services\Workouts\SpokenWorkout). The node decides; this list only
# keeps every other word on this box.
WORDS = re.compile(
    r"^(?:done|set done|im done|i am done|finished|finished (?:the |that |this )?set|done with (?:the |that |this )?set"
    r"|next|next one|next exercise|skip|skip it|skip this|skip this one|skip (?:this|the) exercise"
    r"|pause|pause (?:the |my )?workout"
    r"|resume|continue|unpause|go on|(?:resume|continue) (?:the |my )?workout)$")

# One short word alone is hard for speech to text. Measured on a box on 2026-12-23 with the speech
# service of the box and two spoken samples of "Pause": one sample was right 8 of 8 times, the other was
# written down as "Pulse" (4 of 4, the main model) and as "Paul's" or "Poles" (4 of 4, the quick model).
# "Done" and "Next" were right. A segment that is only one of these
# words, heard during a live workout, is the step it sounds like. The node holds the same list
# (SpokenWorkout::SOUNDS_LIKE) for a satellite, where the node writes the sound down.
SOUNDS_LIKE = {"pulse": "pause", "pauls": "pause", "poles": "pause", "paws": "pause", "pours": "pause",
               "pores": "pause", "polls": "pause", "pose": "pause", "paused": "pause"}

LIVE = {"on": False, "t": 0.0, "every": 0.0}   # every: the wait until the next ask
_STARTED = {"poll": None, "work": None}
_SEGMENTS = queue.Queue(maxsize=1)
_DUE = queue.Queue()
COUNTS = {"segments": 0, "dropped": 0, "steps": 0}


def norm(text):
    """The words as the node reads them: lower case, no marks."""
    return re.sub(r"\s+", " ", re.sub(r"[^a-z0-9 ]+", " ", (text or "").lower().replace("'", ""))).strip()


def step_words(text):
    """The words when they name a workout step, else ""."""
    t = norm(text)
    t = SOUNDS_LIKE.get(t, t)
    if WORDS.match(t):
        return t
    return flows.plain(text) if flows.loop_word("workout", text) else ""   # the lists of the person's language


def _url():
    # The workout call sits beside the voice call: .../api/v1/assistant/voice -> .../api/v1/assistant/workout
    return settings()["api_url"].rsplit("/", 1)[0] + "/workout"


def _get(timeout=4):
    req = urllib.request.Request(_url(), headers={"Authorization": "Bearer " + api_key(), "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return json.loads(r.read() or b"{}")


def fetch(now=None):
    """One ask. Keeps the answer and returns the error kind: None, "missing" (an older node) or "error"."""
    now = time.time() if now is None else now
    try:
        out = _get()
    except urllib.error.HTTPError as e:
        LIVE["on"] = False
        return "missing" if e.code == 404 else "error"
    except Exception:
        return "error"   # the last answer stays until it is too old (live())
    LIVE["on"], LIVE["t"] = bool(out.get("live")) if isinstance(out, dict) else False, now
    return None


def live(now=None, cfg=None):
    """True while the node said, a short time ago, that a workout is live. An old answer counts as no."""
    cfg = settings() if cfg is None else cfg
    every = float(cfg.get("workout_poll_s", 5) or 0)
    if not cfg.get("workout_words", True) or every <= 0 or not LIVE["on"]:
        return False
    now = time.time() if now is None else now
    return now - LIVE["t"] <= max(10.0, every * 4, LIVE["every"] * 2)


class Segments:
    """Cuts the microphone sound into short segments: the sound between two quiet moments.
    feed() returns the sound of one finished segment, or None. A segment longer than max_s is not a
    workout word: it is dropped, and nothing is returned until the room was quiet again."""

    def __init__(self, chunk_s, max_s=3.0, gap_s=1.0):
        self.chunk_s, self.max_s, self.gap_s = float(chunk_s), float(max_s), float(gap_s)
        self.pre = collections.deque(maxlen=PRE_ROLL)
        self.reset()
        self.last_end = 0.0

    def reset(self):
        """Forgets the sound so far: the assistant talks, or the wake word was heard."""
        self.buf, self.loud_run, self.quiet_s, self.started, self.too_long = bytearray(), 0, 0.0, False, False
        self.pre.clear()

    def feed(self, chunk, level, speech, quiet, now=None):
        now = time.time() if now is None else now
        if not self.started:
            self.pre.append(chunk)
            self.loud_run = self.loud_run + 1 if level > speech else 0
            if self.loud_run >= 2 and now - self.last_end >= self.gap_s:
                self.started, self.quiet_s, self.too_long = True, 0.0, False
                self.buf = bytearray(b"".join(self.pre))
                self.pre.clear()
            return None
        if not self.too_long:
            self.buf.extend(chunk)
        self.quiet_s = self.quiet_s + self.chunk_s if level < quiet else 0.0
        if len(self.buf) / float(RATE * 2) > self.max_s + QUIET_END_S:
            self.too_long, self.buf = True, bytearray()   # talk or music: wait for quiet, keep nothing
        if self.quiet_s < QUIET_END_S:
            return None
        pcm, long_one = bytes(self.buf), self.too_long
        self.reset()
        self.last_end = now
        if long_one or len(pcm) / float(RATE * 2) - QUIET_END_S < MIN_S:
            return None
        return pcm


_CUT = {"seg": None}


def feed(chunk, level, thresholds, chunk_s, now=None):
    """The loop hands in one piece of microphone sound while a workout is live. A finished segment
    goes to the worker. A segment that comes while the worker is busy is dropped."""
    cfg = settings()
    if _CUT["seg"] is None:
        _CUT["seg"] = Segments(chunk_s, cfg.get("workout_max_s", 3.0), cfg.get("workout_gap_s", 1.0))
    speech, quiet = thresholds
    pcm = _CUT["seg"].feed(chunk, level, speech, quiet, now)
    if pcm is None:
        return False
    COUNTS["segments"] += 1
    try:
        _SEGMENTS.put_nowait((pcm, time.time() if now is None else now))
    except queue.Full:
        COUNTS["dropped"] += 1
        return False
    _start_worker()
    return True


def reset():
    """The assistant talks or the wake word was heard: the sound so far is not a workout word."""
    if _CUT["seg"] is not None and (_CUT["seg"].started or _CUT["seg"].pre):
        _CUT["seg"].reset()


def write_down(pcm, said_at):
    """One segment. Returns what the loop gets, or None when the sound names no workout step.
    A full box writes the words down here and keeps only a workout step. A satellite sends the
    sound to the node, which writes it down and ignores every other word."""
    if satellite.on():
        ans = satellite.ask(pcm, "", wakeless=True)
        if ans.get("ignored") or ans.get("fault"):
            return None
        return {"ans": ans, "t": said_at}
    cfg = settings()
    try:
        text = wyoming.transcribe(pcm + bytes(RATE), language=flows.speech_language(cfg),
                                  port=flows.live_port(cfg) or None, prompt=HINT if flows.english() else "")
    except Exception:
        return None
    words = step_words(text)
    return {"text": words, "t": said_at} if words else None


def _work():
    while True:
        pcm, said_at = _SEGMENTS.get()
        try:
            got = write_down(pcm, said_at)
        except Exception:
            got = None
        pcm = None
        if got is not None:
            COUNTS["steps"] += 1
            _DUE.put(got)


def _start_worker():
    if _STARTED["work"] is None:
        t = threading.Thread(target=_work, name="workout-words", daemon=True)
        t.start()
        _STARTED["work"] = t


def due(now=None):
    """The workout steps that wait for the loop. Each is returned once. A step written down too late is dropped."""
    now = time.time() if now is None else now
    out = []
    while True:
        try:
            got = _DUE.get_nowait()
        except queue.Empty:
            return out
        if now - float(got.get("t") or 0) <= STALE_S:
            out.append(got)


def wait_s(every, took, err=None):
    """Seconds until the next ask. A box that answers late has much to do (a film on a Raspberry Pi 3): the asks are then
    a twentieth of its time at the most, and at least one each minute."""
    return every * 10 if err == "missing" else max(every, min(60.0, took * 20))


def _poll():
    while True:
        cfg = settings()
        every = float(cfg.get("workout_poll_s", 5) or 0)
        if every <= 0 or not cfg.get("workout_words", True):
            LIVE["on"] = False
            time.sleep(60)
            continue
        asked = time.monotonic()
        err = fetch()
        LIVE["every"] = wait_s(every, time.monotonic() - asked, err)
        time.sleep(LIVE["every"])


def start():
    """Starts the asking thread once."""
    if _STARTED["poll"] is None:
        t = threading.Thread(target=_poll, name="workout-live", daemon=True)
        t.start()
        _STARTED["poll"] = t
