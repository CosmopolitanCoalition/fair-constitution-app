"""The room voice loop.

  microphone -> wake word (local model) -> chime -> record until quiet -> Whisper -> route -> Piper

Route: a few exact commands run here with no model (stop, time, date). Everything else goes to Statecraft
(POST /api/v1/assistant/voice) with this node's voice key. Statecraft answers as the key's owner and checks
the person's rights before every tool run.

The wake word during speech stops the speech and starts a new turn. After an answer that asks a question,
the microphone stays open for a few seconds without the wake word. No audio is stored. Logs hold counts only.
The recording, echo and silence rules come from the Voyager loop that ran on the living room TV box.
"""
import collections
import difflib
import json
import os
import queue
import re
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.request
from datetime import datetime

from . import apps, audio, rooms, screen, wyoming
from .config import STATE_DIR, api_key, asset, settings

RATE, CHUNK = 16000, 2048   # 1024 samples = 64 ms
STATE = os.path.join(STATE_DIR, "loop.json")
FLOOR = {"v": 15.0}         # running estimate of the room noise
SPOKE = {"text": "", "t": 0.0, "end": 0.0}
INTR = {"t": 0.0}
HISTORY = collections.deque(maxlen=8)
# room-behaviour lane (W-0562, W-0563): the room turn this microphone holds, the turn whose sound
# still has to come back after the answer is read, and the sound levels of the last half second.
ROOM = {"turn": None}
PENDING = {"turn": None, "status": "done"}
RECENT = collections.deque(maxlen=8)
MISS = "I did not catch that. Please say it again."

JUNK = re.compile(r"^(thank you|thanks|bye|you|okay|ok|um|uh|hmm|yeah)[.! ]*$", re.I)
CANCEL = re.compile(r"^(stop|stop it|stop that|stop talking|stop reading|be quiet|quiet|hush|never ?mind|cancel|cancel that|enough|that is enough|thats enough|ok stop|okay stop|thanks|thank you|that is all|thats all)$")
KEEP = {"next", "back", "pause", "resume", "play", "yes", "no", "previous", "okay", "ok", "mute", "unmute", "up", "down", "home", "louder", "quieter", "volume", "approve", "approved", "reject", "deny"}
HEYJ = re.compile(r"^\W*(?:(?:hey|hi|okay|ok)\W+)?(?:jarvis|computer)\b[\W]*", re.I)


def log(*a):
    print(*a, flush=True)


def publish(state, heard="", reply=None):
    screen.show(state, heard or None, reply)
    try:
        os.makedirs(STATE_DIR, exist_ok=True)
        tmp = STATE + ".tmp"
        with open(tmp, "w") as f:
            json.dump({"state": state, "heard": heard, "t": time.time()}, f)
        os.replace(tmp, STATE)
    except OSError:
        pass


def thresholds():
    f = FLOOR["v"]
    if audio.aec_up():
        return max(110.0, f * 4.0), max(70.0, f * 2.5)
    return max(300.0, f * 2.6), max(210.0, f * 1.9)


def quiet_zone():
    """True while the assistant talks and for 1.5 s after. Only the wake word is heard then."""
    if audio.speaking():
        SPOKE["end"] = time.time()
        return True
    return time.time() - SPOKE["end"] < 1.5


def say(text):
    SPOKE["text"], SPOKE["t"] = text, time.time()
    audio.speak(text)


def echo_of(text, spoken):
    """The text is the assistant's own voice returning through the microphone: a long run of the same words in the same order."""
    t = re.findall(r"[a-z0-9']+", (text or "").lower())
    sp = re.findall(r"[a-z0-9']+", (spoken or "").lower())
    if len(t) < 2 or not sp:
        return False
    blocks = difflib.SequenceMatcher(None, t, sp, autojunk=False).get_matching_blocks()
    longest, inorder = max(b.size for b in blocks), sum(b.size for b in blocks)
    if len(t) <= 3:
        return longest == len(t)
    return longest >= max(3, 0.8 * len(t)) or (inorder >= 0.9 * len(t) and longest >= 3)


def clean(text):
    t = HEYJ.sub("", (text or "").strip()).strip()
    words = re.findall(r"[a-z0-9']+", t.lower())
    if not words or JUNK.match(t):
        return ""
    if len(words) >= 4 and len(set(words)) <= 2:   # "Thank you Thank you ..." on silence
        return ""
    return t


class Mic:
    """ffmpeg reads the source through PipeWire. A thread keeps the pipe empty and queues 64 ms chunks."""
    def __init__(self):
        self.q = queue.Queue(maxsize=400)
        threading.Thread(target=self._run, daemon=True).start()

    def _run(self):
        while True:
            try:
                p = subprocess.Popen(["ffmpeg", "-loglevel", "quiet", "-f", "pulse", "-i", audio.mic_source(), "-ac", "1", "-ar", str(RATE), "-f", "s16le", "-"],
                                     stdout=subprocess.PIPE, env=audio.ENV)
                while True:
                    b = p.stdout.read(CHUNK)
                    if len(b) < CHUNK:
                        break
                    try:
                        self.q.put_nowait(b)
                    except queue.Full:
                        try:
                            self.q.get_nowait()
                        except queue.Empty:
                            pass
                        self.q.put_nowait(b)
            except Exception as e:
                log("mic error", e)
            log("microphone stream ended, restarting")
            time.sleep(2)

    def get(self, timeout=1.0):
        try:
            return self.q.get(timeout=timeout)
        except queue.Empty:
            return None

    def drain(self):
        while True:
            try:
                self.q.get_nowait()
            except queue.Empty:
                return


class Detectors:
    """Wake word models from the wakewords folder. Default: Hey Jarvis only."""
    def __init__(self):
        from pymicro_wakeword import MicroWakeWord, MicroWakeWordFeatures
        self._cls, self._feat = MicroWakeWord, MicroWakeWordFeatures
        self.last = ""
        self.reset()

    def reset(self):
        self.models = {}
        for n in settings()["wake_words"]:
            try:
                self.models[n] = self._cls.from_config(config_path=asset("wakewords", n + ".json"))
            except Exception as e:
                log("wake word model %s not loaded: %s" % (n, e))
        self.feats = self._feat()

    def feed(self, chunk, cutoff):
        hit = False
        for x in self.feats.process_streaming(chunk):
            for n, m in self.models.items():
                m.probability_cutoff = cutoff
                if m.process_streaming(x):
                    hit, self.last = True, n
        return hit


def record(mic, wait_s, silence_ms, max_s=40, before=""):
    """Listen to one request. Returns (text, heard_speech, seconds)."""
    buf = bytearray()
    t0 = time.time()
    started, loud_run, last_loud = False, 0, 0.0
    SPEECH, QUIET = thresholds()
    if not before:
        publish("listening")
    phrases, seg = Phrases(before), None
    log("record: speech above %d, quiet below %d (noise floor %d)" % (SPEECH, QUIET, FLOOR["v"]))
    while time.time() - t0 < max_s:
        c = mic.get(0.5)
        if c is None:
            continue
        buf.extend(c)
        r = audio.rms(c)
        now = time.time()
        if r > SPEECH:
            loud_run += 1
            if loud_run >= 2:
                started = True
                if seg is None:
                    seg = max(0, len(buf) - CHUNK * 6)   # about 0.4 s before the first loud sound
            last_loud = now
        else:
            loud_run = 0
        if not started:
            if now - t0 > wait_s:
                return "", False, 0.0
            continue
        if seg is not None and now - last_loud > 0.45 and r < QUIET:   # a pause: write this phrase down now
            phrases.add(bytes(buf[seg:]))
            seg = None
        if now - last_loud > silence_ms / 1000.0 and r < QUIET:
            break
    secs = len(buf) / float(RATE * 2)
    if not started:
        return "", False, secs
    t_stop = time.time()
    if seg is not None:
        phrases.add(bytes(buf[seg:]))
    text = clean(phrases.finish())
    log("speech to text finished %.1f s after you stopped" % (time.time() - t_stop))
    return text, True, secs


class Phrases:
    """Each phrase is written down at a natural pause while you are still talking, so the words on screen
    grow as you speak and only the last phrase is left when you stop. The streaming engine does the
    work. The larger engine is used only when the streaming one fails."""
    def __init__(self, before=""):
        self.before, self.words, self.q = before, [], queue.Queue()
        self.th = threading.Thread(target=self._run, daemon=True)
        self.th.start()

    def _one(self, pcm):
        port = settings()["live_port"]
        if port:
            try:
                return wyoming.transcribe(pcm + bytes(RATE), port=port)   # half a second of quiet flushes the last word
            except Exception as e:
                log("streaming speech to text failed:", type(e).__name__)
        return wyoming.transcribe(pcm)

    def _run(self):
        while True:
            pcm = self.q.get()
            if pcm is None:
                return
            try:
                self.words.append(self._one(pcm).strip())
            except Exception as e:
                log("speech to text failed:", type(e).__name__, str(e)[:80])
                continue
            shown = (self.before.strip() + " " + HEYJ.sub("", self.text())).strip()
            if shown:
                screen.show("dictating" if self.before else "listening", shown)

    def add(self, pcm):
        if len(pcm) >= RATE:   # at least half a second
            self.q.put(pcm)

    def text(self):
        return " ".join(w for w in self.words if w)

    def finish(self):
        self.q.put(None)
        self.th.join(60)
        return self.text()


DICTATE = re.compile(r"^(start dictating|start dictation|take dictation|take a dictation|let me ramble)$")
DICTATE_END = re.compile(r"[\s,.]*\b(stop listening|end dictation|stop dictating|stop dictation|end the ramble|end ramble)\b[\s.!]*$", re.I)


def dictate(mic):
    """Each pause is written down. A stop phrase or two long quiets end it. The text becomes a scratch note."""
    say("I am listening. Say end dictation when you are done.")
    while quiet_zone():
        time.sleep(0.2)
    mic.drain()
    words, t0, silent = [], time.time(), 0
    while time.time() - t0 < int(settings()["dictate_max_s"]):
        done = " ".join(words)
        screen.show("dictating", done)
        text, heard, _ = record(mic, 15.0, 1200, max_s=45, before=done or " ")
        if not text:
            silent += 1
            if silent >= 2:
                break
            continue
        silent = 0
        end = DICTATE_END.search(text)
        words.append(DICTATE_END.sub("", text).strip())
        if end:
            break
    full = " ".join(w for w in words if w).strip()
    publish("idle", full)
    if not full:
        say("I heard nothing to write down.")
        return
    try:
        where = screen.post("dictation", {"text": full}).get("where")
        say("It is in the message box." if where == "message" else "Saved to your scratch notes.")
    except Exception as e:
        log("dictation not saved:", type(e).__name__)
        say("I could not save that. It is still on the screen.")


# ---------------------------------------------------------------- route
def local_intent(norm):
    """Exact commands that need no model. Returns a spoken reply or None."""
    if re.fullmatch(r"(what )?(time is it|is the time|s the time)( now)?|what time is it|tell me the time|the time", norm):
        return datetime.now().strftime("It is %-I:%M %p.").replace("AM", "A M").replace("PM", "P M")
    if re.fullmatch(r"(what )?(is today|s today|day is it|is the date|s the date)|what day is it|what is the date|todays date|the date", norm):
        return datetime.now().strftime("Today is %A, %B %-d.")
    return None


def route(text):
    """Returns (spoken reply, asked_question)."""
    zone = os.path.realpath("/etc/localtime").split("zoneinfo/")[-1]
    body = json.dumps({"message": text, "history": list(HISTORY), "tz": zone}).encode()
    req = urllib.request.Request(settings()["api_url"], body, {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            j = json.loads(r.read())
    except urllib.error.HTTPError as e:
        log("route: statecraft answered HTTP", e.code)
        return ("My key was refused." if e.code in (401, 403) else "Statecraft could not answer."), False
    except Exception as e:
        log("route: statecraft not reachable:", type(e).__name__)
        return "I could not reach Statecraft.", False
    speech = (j.get("speech") or "").strip()
    target = j.get("open")
    if target:
        try:
            apps.close() if target == "close" else apps.show(target)
        except OSError as e:
            log("could not open the app:", type(e).__name__)
    HISTORY.append({"role": "user", "text": text})
    HISTORY.append({"role": "assistant", "text": speech})
    log("route: %s, %d words" % (j.get("mode", "?"), len(speech.split())))
    return speech, bool(j.get("follow"))


def turn(mic, first):
    """One request. Returns True if the answer asked a question, so a follow-up can open."""
    cfg = settings()
    if audio.speaking():
        audio.stop_speech()
        time.sleep(0.25)
    if first:
        publish("listening")
        audio.chime(True)
    else:
        while quiet_zone():
            time.sleep(0.2)
        time.sleep(0.8)
    mic.drain()
    wait = cfg["wait_s"] if first else float(cfg["followup_s"])
    silence = int(cfg["silence_ms"])
    t_rec = time.time()
    text, heard, secs = record(mic, wait, silence)
    log("listened %.1f s (%.1f s of audio)" % (time.time() - t_rec, secs))
    if not text and heard and first and secs < 4:   # only the wake word was said: listen once more
        mic.drain()
        text, heard, secs = record(mic, 6.0, silence)
    if not text:
        if heard and first and cfg["miss_say"]:
            say(MISS)
        publish("idle")
        log("turn: nothing heard")
        return False
    norm = re.sub(r"\s+", " ", re.sub(r"[^a-z ]", "", text.lower())).strip()
    if CANCEL.match(norm) or (len(norm.split()) == 1 and norm not in KEEP and difflib.get_close_matches(norm, ["stop", "cancel", "quiet", "hush", "enough"], n=1, cutoff=0.5)):
        log("cancel word: nothing sent")
        audio.stop_speech()
        publish("idle")
        return False
    spoke = SPOKE["text"] if time.time() - SPOKE["t"] < 45 else ""
    quiet_wake = first and not audio.speaking()
    if echo_of(text, spoke) and not quiet_wake and time.time() - INTR["t"] > 30:
        log("dropped: %d words sounded like my own voice" % len(text.split()))
        publish("idle")
        return False
    log("heard: %d words" % len(text.split()))
    publish("thinking", text)
    if DICTATE.match(norm):
        dictate(mic)
        return False
    reply = local_intent(norm)
    asked = False
    if reply is None:
        t_rt = time.time()
        reply, asked = route(text)
        log("route took %.1f s" % (time.time() - t_rt))
    if reply:
        publish("speaking", text, reply)
        rooms.answer(ROOM["turn"], reply)   # room-behaviour lane: the answer shows on this room's screen
        say(reply)
    return asked


def finish_room(force=False):
    """room-behaviour lane: the room's sound comes back once the answer has been read, or at once when forced."""
    if PENDING["turn"] and (force or not quiet_zone()):
        rooms.end(PENDING["turn"], PENDING["status"])
        PENDING["turn"] = None


def wait_speech_end(mic, det):
    """While the answer is read: only the wake word is heard. Returns 'wake' if it interrupts, else 'done'."""
    mic.drain()
    det.reset()
    t0 = time.time()
    publish("speaking")
    while time.time() - t0 < 120:
        c = mic.get(0.3)
        if c is not None and det.feed(c, settings()["wake_cutoff_speaking"]):
            return "wake"
        if not quiet_zone():
            return "done"
    return "done"


def main():
    cfg = settings()
    log("statecraft voice loop starting (wake words %s, cutoff %.2f, microphone %s)" % (",".join(cfg["wake_words"]), cfg["wake_cutoff"], audio.mic_source()))
    api_key()   # fails early and clearly if the key file is missing
    mic, det = Mic(), Detectors()
    publish("idle")
    last_end = 0.0
    while True:
        c = mic.get(1.0)
        if c is None:
            continue
        sp = quiet_zone()
        woke = det.feed(c, cfg["wake_cutoff_speaking"] if sp else cfg["wake_cutoff"])
        r = audio.rms(c)
        RECENT.append(r)
        if not sp:   # the floor follows steady quiet quickly and loud sound very slowly
            f = FLOOR["v"]
            FLOOR["v"] = (0.9 * f + 0.1 * r) if r < f else (0.97 * f + 0.03 * r) if r < f * 1.5 else (0.9995 * f + 0.0005 * r)
        finish_room()
        if not woke or time.time() - last_end < 1.5:
            continue
        # room-behaviour lane (W-0563): an interruption keeps this room's turn. A new wake word asks
        # the node which microphone answers. Another room answering, or a quiet room, means silence here.
        if sp and PENDING["turn"]:
            held = PENDING["turn"]
            PENDING["turn"] = None
        else:
            finish_room(force=True)
            got = rooms.claim(rooms.level_db(max(RECENT) if RECENT else 0, FLOOR["v"]))
            if not got["take"]:
                log("silent: " + ("another room answers" if got.get("answered_in") else "this room is quiet now"))
                publish("idle")
                det.reset()
                mic.drain()
                last_end = time.time()
                continue
            held = got["turn"]
        ROOM["turn"], status = held, "done"
        if sp:
            audio.stop_speech()
            INTR["t"] = time.time()
            log("wake word interrupted the speech")
        else:
            log("wake word (%s)" % det.last)
        first, follow = True, 0
        try:
            while True:
                try:
                    asked = turn(mic, first)
                except Exception as e:
                    log("turn error", type(e).__name__, str(e)[:100])
                    asked = False
                    status = "failed"
                first = False
                follow += 1
                if not asked:   # the answer asked nothing: the microphone closes
                    break
                if wait_speech_end(mic, det) == "wake":
                    audio.stop_speech()
                    INTR["t"] = time.time()
                    log("wake word interrupted the answer")
                    first, follow = True, 0
                    continue
                if float(cfg["followup_s"]) <= 0 or follow > int(cfg["max_followups"]):
                    break
        finally:
            # The return step always runs: the room's sound comes back after the answer is read.
            PENDING["turn"], PENDING["status"] = held, status
            ROOM["turn"] = None
        publish("idle")
        det.reset()
        mic.drain()
        last_end = time.time()


if __name__ == "__main__":
    sys.exit(main())
