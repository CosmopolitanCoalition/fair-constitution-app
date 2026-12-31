"""The room voice loop.

  microphone -> wake word (local model) -> chime -> record until quiet -> Whisper -> route -> Piper

Route: a few exact commands run here with no model (stop, time, date). Everything else goes to Statecraft
(POST /api/v1/assistant/voice) with this node's voice key. Statecraft answers as the key's owner and checks
the person's rights before every tool run.

The wake word during speech stops the speech and starts a new turn. After an answer that asks a question,
the microphone stays open for a few seconds without the wake word. After an answer that asks for approval,
the next yes or no is taken without the wake word for a few seconds, and only in the same listening session.
After any other answer the microphone closes. A request ends on a real pause (listening.py), within the
limits of the settings. Every failure is said and shown in one plain sentence (failures.py).
No audio is stored. The log holds counts, and three lines for each request that the room proof reads
(scripts/ops/room_proof.sh): "wake word heard", "transcript: <the words of the request>" and
"answer sent to the speaker: <count> words". The words of a request go to the log of this box and nowhere else.
While the owner of the voice key has a live workout, "done", "next" and "pause" need no wake word (workout.py).
The recording, echo and silence rules come from the Voyager loop that ran on the living room TV box.
"""
import collections
import difflib
import json
import os
import queue
import re
import shutil
import subprocess
import sys
import threading
import time
import uuid
import urllib.error
import urllib.request

from . import apps, audio, failures, lines, listening, modes, rooms, screen, script, sounds, speaker, speechout, voices, wakewords, wyoming
from .config import STATE_DIR, api_key, asset, settings
from . import notices  # lane notifier (W-0736)
from . import satellite  # lane voice-satellite (W-0726)
from . import flows  # lane F29-W1: the guided flows by voice
from . import workout  # work row W-0629: "done", "next" and "pause" with no wake word during a live workout

RATE, CHUNK = 16000, 2048   # 1024 samples = 64 ms
STATE = os.path.join(STATE_DIR, "loop.json")
FLOOR = {"v": 15.0}         # running estimate of the room noise
SPOKE = {"text": "", "t": 0.0, "end": 0.0}
INTR = {"t": 0.0}
WAKE = {"t": 0.0}             # the time the chunk with the newest wake word came from the microphone
SESSION = {"id": ""}          # one listening session: from the wake word until the microphone closes
# stt_failed: speech to text failed in the last request.
# pcm: the audio of the newest request, in memory only, for the speaker print (W-0538).
LAST = {"stt_failed": False, "pcm": b""}
HISTORY = collections.deque(maxlen=8)
# room-behaviour lane (W-0562, W-0563): the room turn this microphone holds, the turn whose sound
# still has to come back after the answer is read, and the sound levels of the last half second.
ROOM = {"turn": None}
PENDING = {"turn": None, "status": "done"}
RECENT = collections.deque(maxlen=8)
EVEN = 24                     # chunks, 1.5 s: speech goes up and down in this time, the noise of a room or a microphone does not
LEVELS = collections.deque(maxlen=EVEN)
LEARN = re.compile(r"^(learn my voice|learn who i am|teach you my voice|enrol my voice|enroll my voice)$")

JUNK = re.compile(r"^(thank you|thanks|bye|you|okay|ok|um|uh|hmm|yeah)[.! ]*$", re.I)
CANCEL = re.compile(r"^(stop|stop it|stop that|stop talking|stop reading|be quiet|quiet|hush|never ?mind|cancel|cancel that|enough|that is enough|thats enough|ok stop|okay stop|thanks|thank you|that is all|thats all)$")
KEEP = {"next", "back", "pause", "resume", "play", "yes", "no", "previous", "okay", "ok", "mute", "unmute", "up", "down", "home", "louder", "quieter", "volume", "approve", "approved", "reject", "deny"}
HEYJ = re.compile(r"^\W*(?:(?:hey|hi|okay|ok)\W+)?(?:jarvis|computer)\b[\W]*", re.I)


def log(*a):
    print(*a, flush=True)


class Steps:
    """Timing lines for the steps of one request. Written only when log_level is "debug".
    Each line: "timing: <step> <seconds since the last step> s (<seconds since the start> s)"."""
    def __init__(self, cfg=None):
        self.on = str((cfg or settings()).get("log_level", "info")).lower() == "debug"
        self.t0 = self.t = time.time()

    def mark(self, step):
        now = time.time()
        if self.on:
            log("timing: %s %.2f s (%.2f s)" % (step, now - self.t, now - self.t0))
        self.t = now
        return now


def chunk_s():
    """Seconds of sound in one chunk of the microphone."""
    return CHUNK / 2.0 / RATE


def stale_bound(cfg):
    """Seconds the loop may fall behind the microphone (setting stale_s). 0 derives it: the wake window
    (wait_s, the time the loop waits for the first word after the wake word) and one chunk. A wake word
    older than that can no longer be answered inside its own window, so the person has stopped waiting."""
    s = float(cfg.get("stale_s") or 0)
    return s if s > 0 else float(cfg["wait_s"]) + chunk_s()


class MicWatch:
    """The microphone gives no sound. A short gap is logged. A gap of no_mic_say_s is said, one time,
    until the sound comes back. Then one line says the microphone is back. Nothing about it is said then."""
    def __init__(self):
        self.gap = False
        self.lost = False

    def silent(self, seconds, cfg):
        """Returns "gap" (log it), "lost" (say it) or None (nothing new)."""
        if not self.lost and seconds > float(cfg["no_mic_say_s"]):
            self.lost = True
            return "lost"
        if not self.gap and seconds > float(cfg["no_mic_s"]):
            self.gap = True
            return "gap"
        return None

    def sound(self):
        """Sound came. Returns "back" after a gap, "back_lost" after a gap that was said, else None."""
        if not self.gap and not self.lost:
            return None
        out = "back_lost" if self.lost else "back"
        self.gap = self.lost = False
        return out


SHOWN = {"state": "idle", "mic": None, "window": None, "fault": None}   # what the screen shows now


def publish(state, heard="", reply=None, mic=None, fault=None, window=None):
    """Tells the screen the state. The node shows the microphone open only while it records a request."""
    if fault:
        SHOWN["fault"] = fault
    else:
        SHOWN.update(state=state, mic=mic, window=window, fault=None)
    screen.show(state, heard or None, reply, mic=mic, fault=fault, window=window)
    try:
        os.makedirs(STATE_DIR, exist_ok=True)
        tmp = STATE + ".tmp"
        with open(tmp, "w") as f:
            json.dump({"state": state, "heard": heard, "t": time.time()}, f)
        os.replace(tmp, STATE)
    except OSError:
        pass


def fault(code, speak=True, mic=None):
    """One failure: shown on the screen and said in one plain sentence that says what to do."""
    text = failures.sentence(code)
    log("failure:", code)
    publish("error", reply=text, mic=mic, fault=code)
    if speak and code != "tts_down":
        confirm({"speech": text, "fault": code})   # lane voice-sounds: the error sound, then the sentence


def speech_back():
    """The speech output answers again (audio.ON_BACK, from its check thread at any time). The failure on the
    screen goes, and the screen shows again what it showed before it, for example an open microphone.
    When another state came after the failure, nothing changes."""
    if SHOWN["fault"] != "tts_down":
        return
    state = SHOWN["state"]
    if state == "speaking" and not audio.speaking():
        state = "idle"
    publish(state, mic=SHOWN["mic"], window=SHOWN["window"])


def confirm(answer):
    """Lane voice-sounds (W-0731): plays the sound the node chose and says the sentence it chose.
    A device, media or screen action that worked only plays the done sound."""
    sound, text = sounds.plan(answer)
    sounds.deliver(sound, text, sounds.play, lambda t: say(t, answer.get("voice")))


def cue(name, sentence=""):
    """Lane voice-sounds (W-0731): a sound the loop decides by itself, with the sentence when the choices ask for it."""
    sound, text = sounds.local(name, sentence)
    sounds.deliver(sound, text, sounds.play, say)


def thresholds():
    f = FLOOR["v"]
    if audio.aec_up(wait=False):   # the cached answer: a slow wpctl never delays the start of a recording
        return max(110.0, f * 4.0), max(70.0, f * 2.5)
    return max(300.0, f * 2.6), max(210.0, f * 1.9)


# The wake sound is in the microphone this long after its player ended: the speaker, the room and the sound system
# each hold it back. Without this time it counted as the start of the request, and the quiet after it as the end.
ECHO_S = 0.45


def even(levels):
    """The level of a sound that stays the same for 1.5 s, or None. It is the noise of the room or of the
    microphone, and never speech: speech has gaps between its words and syllables."""
    if len(levels) < EVEN or max(levels) > 1.6 * min(levels) + 8:
        return None
    return sum(levels) / len(levels)


def quiet_zone():
    """True while the assistant talks and for 1.5 s after. Only the wake word is heard then."""
    if audio.speaking():
        SPOKE["end"] = time.time()
        return True
    return time.time() - SPOKE["end"] < 1.5


def say(text, voice=None, kind=""):
    """Says the text. voice is the voice of the brain that answered (brain-voices lane), or None.
    kind "answer" marks the answer of a request in the log (audio._sent)."""
    SPOKE["text"], SPOKE["t"] = text, time.time()
    # Lane voice-quality: the voice of the brain that answered wins; else the voice the person chose (speechout).
    audio.speak(text, voice or speechout.voice(voices.KNOWN["names"], fetch=voices.fetch), kind)


def echo_of(text, spoken):
    """The text is the assistant's own voice returning through the microphone: a long run of the same words in the same order."""
    t, sp = script.tokens(flows.plain(text)), script.tokens(flows.plain(spoken))
    if len(t) < 2 or not sp:
        return False
    blocks = difflib.SequenceMatcher(None, t, sp, autojunk=False).get_matching_blocks()
    longest, inorder = max(b.size for b in blocks), sum(b.size for b in blocks)
    if script.unspaced(text):
        # Each letter counts here, and two letters are one word: a command of two or three letters is no echo.
        return (longest == len(t) if len(t) <= 6 else longest >= max(6, 0.8 * len(t)) or (inorder >= 0.9 * len(t) and longest >= 6)) and len(t) >= 4
    if len(t) <= 3:
        return longest == len(t)
    return longest >= max(3, 0.8 * len(t)) or (inorder >= 0.9 * len(t) and longest >= 3)


def clean(text):
    """The words of a request, or "" for words that are only a sound ("um", "thank you" on silence).
    Lane F29-W4: inside a guided flow that waits for an answer, a short answer that fits the step
    ("yeah", "okay", "two") is kept (flows.short_answer). Outside a flow the rule is as before."""
    t = HEYJ.sub("", (text or "").strip()).strip()
    words = flows.plain(t).split()
    if not words or ((JUNK.match(t) or flows.noise(t)) and not flows.short_answer(t)):
        return ""
    if len(words) >= 4 and len(set(words)) <= 2:   # "Thank you Thank you ..." on silence
        return ""
    return t


def recorder(source):
    """The program that gives the sound of a microphone. parec needs a thirtieth of the processor time of ffmpeg
    (a Raspberry Pi 3, 2026-12-31: 0.6 % of a core against 20 %). A box without it takes ffmpeg."""
    if shutil.which("parec"):
        return ["parec", "--raw", "--format=s16le", "--channels=1", "--rate=" + str(RATE), "--latency-msec=60"] + ([] if source == "default" else ["--device=" + source])
    return ["ffmpeg", "-loglevel", "quiet", "-f", "pulse", "-i", source, "-ac", "1", "-ar", str(RATE), "-f", "s16le", "-"]


class Mic:
    """The recorder reads the source through PipeWire. A thread keeps the pipe empty and queues 64 ms chunks.
    Each chunk carries the time its sound was made, not the time the thread read it. Sound can wait in
    PipeWire, in the recorder and in the pipe before the thread reads it. A read that waits for its sound is at
    the live edge. A read that does not wait took sound from a buffer, 64 ms after the chunk before it.
    t_got is the time of the chunk get() returned last."""
    def __init__(self, start=True):
        self.q = queue.Queue(maxsize=400)
        self.last = time.time()   # when the last sound data came; no data for a while means no microphone
        self.t_got = time.time()
        if start:
            threading.Thread(target=self._run, daemon=True).start()

    def put(self, b, t=None):
        """Queues one chunk. When the queue is full the oldest chunk goes."""
        item = (time.time() if t is None else t, b)
        try:
            self.q.put_nowait(item)
        except queue.Full:
            try:
                self.q.get_nowait()
            except queue.Empty:
                pass
            self.q.put_nowait(item)

    def _run(self):
        while True:
            try:
                p = subprocess.Popen(recorder(audio.mic_source()),
                                     stdout=subprocess.PIPE, env=audio.ENV)
                self.pump(p.stdout)
            except Exception as e:
                log("mic error", e)
            log("microphone stream ended, restarting")
            time.sleep(2)

    LIVE_READS = 8   # the reads that decide the reader is at the live edge: half a second of sound

    def pump(self, stream, clock=time.time):
        """Reads the stream to its end and queues each chunk with the time its sound was made.
        Chunk n ends at origin + n chunks. A chunk cannot be read before its sound ends, so each read gives
        a latest lawful origin (its edge). A late reader (a busy box, sound waiting upstream) gives a later
        edge, never an earlier one, so origin keeps the earliest edge and the wait shows as lag.
        Sound lost upstream makes the old origin too early. The reader is at the live edge when its last
        LIVE_READS reads waited for sound for at least half of the sound they gave. Each read counts at
        most two chunks of wait, so one long read (the reader stopped inside it) cannot make the reader
        look live. At the live edge origin moves to the earliest edge of those reads.
        The recorder may give sound in blocks. Blocks up to two chunks keep the half; larger blocks were not measured."""
        step = chunk_s()
        origin, n = None, 0
        waits = collections.deque(maxlen=self.LIVE_READS)
        edges = collections.deque(maxlen=self.LIVE_READS)
        while True:
            t_call = clock()
            b = stream.read(CHUNK)
            if len(b) < CHUNK:
                return
            now = clock()
            self.last = now   # sound data came: the microphone works
            n += 1
            edge = now - n * step   # the origin if this chunk were live
            waits.append(min(now - t_call, 2 * step))
            edges.append(edge)
            live = len(waits) == waits.maxlen and sum(waits) >= waits.maxlen * step / 2
            if origin is None or edge < origin:
                origin = edge
            elif live:
                origin = min(edges)
            self.put(b, origin + n * step)

    def get(self, timeout=1.0):
        try:
            t, b = self.q.get(timeout=timeout)
        except queue.Empty:
            return None
        self.t_got = t
        return b

    def behind(self):
        """Seconds between the chunk get() returned last and now."""
        return time.time() - self.t_got

    def drain(self, before=None):
        """Drops the queued sound. With before set, only the chunks that came before that time.
        Returns the seconds of sound dropped."""
        n = 0
        while True:
            with self.q.mutex:
                if not self.q.queue or (before is not None and self.q.queue[0][0] >= before):
                    return n * chunk_s()
                self.q.queue.popleft()
                self.q.not_full.notify()
            n += 1


class Detectors(wakewords.Bank):
    """Lane voice-sounds (W-0743): the model trained on the box name and every alias (wakewords.py).
    Each word that loads wakes the box. A missing model is logged and reported in a plain sentence.
    The words that work are sent to the node each time they change and every wake_check_s seconds,
    for the settings page. The answer of the node names the word a person chose for this box there:
    it is written to settings.json and the words load again (wakewords.Sync)."""

    def __init__(self):
        from pymicro_wakeword import MicroWakeWord, MicroWakeWordFeatures
        self._sync = wakewords.Sync(lambda body: screen.post("wake-words", body), settings, log=log)
        self._ask = threading.Event()   # the words changed: tell the node now
        self._again = False             # a person chose another word: load the words again
        super().__init__(MicroWakeWord, MicroWakeWordFeatures, settings(), log=log)
        threading.Thread(target=self._talk, daemon=True).start()

    def reset(self):
        self.cfg = settings()
        before = self.report
        super().reset()
        if self.report != before:
            self._ask.set()

    def feed(self, chunk, cutoff):
        if self._again:
            self._again = False
            self.reset()
        return super().feed(chunk, cutoff)

    def _talk(self):
        """One small request each wake_check_s seconds, and at once when the words changed."""
        while True:
            self._ask.clear()
            if self._sync.once(self):
                self._again = True
            try:
                wait = max(10.0, float(settings().get("wake_check_s") or 60))
            except (TypeError, ValueError):
                wait = 60.0
            self._ask.wait(wait)


def record(mic, wait_s, silence_ms, max_s=None, before="", state="listening", window=None, start_after=0.0, mode_read=None):
    """Listen to one request. Returns (text, heard_speech, seconds).
    The request ends on a real pause: silence_ms, or mid_sentence_ms when the words so far stop mid sentence.
    It never runs past max_s, or listen_max_s from the settings.
    start_after: sound that came before this time is kept, but cannot start the request. It is the wake
    sound of this box on a box with no echo cancelling. The words said while the wake sound plays are
    then not written down: with no echo cancelling they cannot be told apart from the wake sound.
    mode_read: the thread that reads the mode of the display. Each phrase waits for it before it is written down."""
    cfg = dict(settings(), silence_ms=silence_ms)
    limit = float(max_s or cfg["listen_max_s"])
    LAST["stt_failed"] = False
    buf = bytearray()
    t0 = time.time()
    started, loud_run, last_loud = False, 0, 0.0
    SPEECH, QUIET = thresholds()
    levels = collections.deque(maxlen=EVEN)
    if not before:
        publish(state, window=window)
    # Lane voice-satellite (W-0726): a satellite writes nothing down. The node turns the audio into text.
    sat = satellite.on()
    phrases, seg, start_at = (satellite.NoWords() if sat else Phrases(before, mode_read)), None, None
    log("record: speech above %d, quiet below %d (noise floor %d)" % (SPEECH, QUIET, FLOOR["v"]))
    while time.time() - t0 < limit:
        c = mic.get(0.5)
        if c is None:
            continue
        buf.extend(c)
        r = audio.rms(c)
        now = time.time()
        if r > SPEECH and getattr(mic, "t_got", now) < start_after:
            r = 0.0   # the box's own wake sound
        levels.append(r)
        noise = even(levels)
        if noise is not None and max(levels) >= QUIET:
            # The noise is louder than the room was before the request. Without this the request never ends.
            FLOOR["v"] = noise
            SPEECH, QUIET = thresholds()
            last_loud = min(last_loud, now - EVEN * chunk_s())
        if r > SPEECH:
            loud_run += 1
            if loud_run >= 2:
                if not started:
                    log("speech starts %.2f s after the recording" % (now - t0))
                started = True
                if seg is None:
                    seg = max(0, len(buf) - CHUNK * 6)   # about 0.4 s before the first loud sound
                    start_at = seg if start_at is None else start_at
            last_loud = now
        else:
            loud_run = 0
        if not started:
            if now - t0 > wait_s:
                phrases.finish()   # nothing to write down: the writer thread ends
                return "", False, 0.0
            continue
        if seg is not None and now - last_loud > 0.45 and r < QUIET:   # a pause: write this phrase down now
            phrases.add(bytes(buf[seg:]))
            seg = None
        if r < QUIET:
            end = listening.ended(now - last_loud, now - t0, phrases.text(), cfg, max_s=limit, carry=(flows.WORDS["w"] or {}).get("carry"))
            if end:
                log("request ended:", end)
                break
    secs = len(buf) / float(RATE * 2)
    if not started:
        phrases.finish()
        return "", False, secs
    t_stop = time.time()
    if not before and state in ("listening", "waiting"):
        # Lane wi-voice-state-card: the microphone closed. Until the words are written down the screen says so,
        # never "thinking". A phrase written down after this point shows under the same state.
        phrases.ended = True
        publish("transcribing", "" if flows.hides(HEYJ.sub("", phrases.text())) else phrases.text())   # lane F29-W1: secret words are shown nowhere
    if seg is not None:
        phrases.add(bytes(buf[seg:]))
    text = clean(phrases.finish())
    LAST["stt_failed"] = phrases.failed > 0 and not text
    # A satellite sends the request from shortly before the first loud sound. The quiet before it is not sent.
    LAST["pcm"] = bytes(buf[start_at or 0:]) if sat else bytes(buf)
    log("speech to text finished %.1f s after you stopped" % (time.time() - t_stop))
    return text, True, secs


class Phrases:
    """Each phrase is written down at a natural pause while you are still talking, so the words on screen
    grow as you speak and only the last phrase is left when you stop. The streaming engine does the
    work. The larger engine is used only when the streaming one fails.
    The larger engine pads every call to 30 s of sound, so one call costs about the same for one word as for
    a whole request. When the streaming engine is off or failed, the phrases wait and go to the larger
    engine in ONE call when the request ends, never one call for each phrase. That costs two things while
    the request runs: no words show on the screen, and the longer pause after unfinished words
    (mid_sentence_ms) does not apply, because no words are known yet.
    mode_read: the thread that reads the mode of the display, or None. A phrase waits for it, so its
    primed words are the words of the mode now, not of the mode before."""
    def __init__(self, before="", mode_read=None):
        self.before, self.words, self.q = before, [], queue.Queue()
        self.mode_read = mode_read
        self.failed = 0
        cfg = settings()
        self.lang = flows.speech_language(cfg)       # lane reader-language: the language of the person, as the node served it
        self.live = flows.live_port(cfg)             # 0 once the streaming engine failed in this request, and for a language it does not hear
        self.held = []                               # phrases that wait for the larger engine
        self.ended = False                           # the microphone closed: the words still come in as "transcribing"
        self.th = threading.Thread(target=self._run, daemon=True)
        self.th.start()

    def _prompt(self):
        """The primed words of the mode. The mode read has its own 2 s limit (modes.fetch)."""
        if self.mode_read is not None:
            self.mode_read.join(5)
            self.mode_read = None
        return modes.prompt()

    def _live(self, pcm):
        """The words of one phrase from the streaming engine, or None when it failed (it is then off for this request)."""
        hint = self._prompt()   # assistant-modes lane: the words of the display's mode are heard first
        try:
            return wyoming.transcribe(pcm + bytes(RATE), language=self.lang, port=self.live, prompt=hint)   # half a second of quiet flushes the last word
        except Exception as e:
            log("streaming speech to text failed:", type(e).__name__)
            self.live = 0
            return None

    def _batch(self):
        """All the phrases that wait, in one call to the larger engine."""
        pcm, self.held = b"".join(self.held), []
        if not pcm:
            return
        t0 = time.time()
        try:
            self.words.append(wyoming.transcribe(pcm, language=self.lang, prompt=self._prompt()).strip())
        except Exception as e:
            log("speech to text failed:", type(e).__name__, str(e)[:80])
            self.failed += 1
            return
        log("speech to text (larger engine): %.1f s of sound in %.1f s" % (len(pcm) / float(RATE * 2), time.time() - t0))

    def _run(self):
        while True:
            pcm = self.q.get()
            if pcm is None:
                self._batch()
                return
            text = self._live(pcm) if self.live else None
            if text is None:
                self.held.append(pcm)
                continue
            self.words.append(text.strip())
            shown = (self.before.strip() + " " + HEYJ.sub("", self.text())).strip()
            if shown and not flows.hides(shown):   # lane F29-W1: secret words (a ballot's order) are shown nowhere
                screen.show("dictating" if self.before else ("transcribing" if self.ended else "listening"), shown)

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


def dictated(text):
    """The words of one phrase without the words that end the dictation, and whether they were said."""
    if DICTATE_END.search(text):
        return DICTATE_END.sub("", text).strip(), True
    rest = flows.loop_end("dictate_end", text)
    return (text.strip(), False) if rest is None else (rest, True)


def dictate(mic):
    """Each pause is written down. A stop phrase or two long quiets end it. The text becomes a scratch note."""
    cue("dictation_start", lines.line("dictate_start"))
    while quiet_zone():
        time.sleep(0.2)
    mic.drain()
    words, t0, silent = [], time.time(), 0
    while time.time() - t0 < int(settings()["dictate_max_s"]):
        done = " ".join(words)
        screen.show("dictating", done)
        text, heard, _ = record(mic, 15.0, 1200, max_s=45, before=done or " ", state="dictating")
        if not text and LAST["stt_failed"]:
            fault("stt_down")
            return
        if not text:
            silent += 1
            if silent >= 2:
                break
            continue
        silent = 0
        rest, end = dictated(text)
        words.append(rest)
        if end:
            break
    full = " ".join(w for w in words if w).strip()
    publish("idle", full)
    cue("dictation_end")
    if not full:
        say(lines.line("dictate_empty"))
        return
    try:
        where = screen.post("dictation", {"text": full}).get("where")
        say(lines.line("dictate_message" if where == "message" else "dictate_notes"))
    except Exception as e:
        log("dictation not saved:", type(e).__name__)
        say(lines.line("dictate_failed"))


# ---------------------------------------------------------------- route
def cancels(norm, text):
    """The words only stop the speech: a word of the list of the person's language, or in English one word heard nearly right."""
    if CANCEL.match(norm) or flows.loop_word("cancel", text):
        return True
    # The near words are English. "Siguiente" is near "quiet", so another language is read from its list only.
    return flows.english() and len(norm.split()) == 1 and norm not in KEEP and bool(difflib.get_close_matches(norm, ["stop", "cancel", "quiet", "hush", "enough"], n=1, cutoff=0.5))


def local_intent(norm, text=""):
    """Exact commands that need no model. Returns a spoken reply or None."""
    if flows.loop_word("time", text):
        return lines.time_line()
    if flows.loop_word("date", text):
        return lines.date_line()
    if re.fullmatch(r"(what )?(time is it|is the time|s the time)( now)?|what time is it|tell me the time|the time", norm):
        return lines.time_line()
    if re.fullmatch(r"(what )?(is today|s today|day is it|is the date|s the date)|what day is it|what is the date|todays date|the date", norm):
        return lines.date_line()
    return None


def route(text, wakeless=False):
    """Sends the words to Statecraft. Returns a dict: speech (the words to say), follow (the answer asked
    a question), window (seconds to wait for a spoken yes or no after an approval question, 0 for none),
    fault (a failure code or None) and ignored (the node did not take words said without the wake word)."""
    zone = os.path.realpath("/etc/localtime").split("zoneinfo/")[-1]
    body = {"message": text, "history": list(HISTORY), "tz": zone, "session": SESSION["id"]}
    if wakeless:
        body["wakeless"] = True
    req = urllib.request.Request(settings()["api_url"], json.dumps(body).encode(), {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            j = json.loads(r.read())
    except urllib.error.HTTPError as e:
        log("route: statecraft answered HTTP", e.code)
        code = failures.for_http(e.code)
        return {"speech": failures.sentence(code), "follow": False, "window": 0, "fault": code, "ignored": False, "confirm": None}
    except Exception as e:
        log("route: statecraft not reachable:", type(e).__name__)
        code = failures.for_exception(e)
        return {"speech": failures.sentence(code), "follow": False, "window": 0, "fault": code, "ignored": False, "confirm": None}
    modes.take(j)   # assistant-modes lane: every answer carries the mode of the display when it changed
    speechout.take(j)   # lane voice-quality: the speed, volume and voice the person or the room chose
    if j.get("mode") == "ignored":
        log("route: words without the wake word were not an answer")
        return {"speech": "", "follow": False, "window": 0, "fault": None, "ignored": True, "confirm": None}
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
    code = j.get("fault") if j.get("fault") in failures.SENTENCES else None
    return {"speech": speech, "follow": bool(j.get("follow")), "window": int(j.get("approval_window") or 0), "fault": code, "ignored": False,
            "confirm": j.get("confirm") if isinstance(j.get("confirm"), dict) else None,
            "voice": voices.pick(j), "answered_by": satellite.answered_by(j)}


def turn(mic, first, window=0):
    """One request. Returns a dict: follow (the answer asked a question, so a follow-up can open),
    window (seconds to wait for a yes or no without the wake word) and fault (a failure code or None).
    With window set, this turn is that wait: only a yes or no is sent, and nothing else runs here."""
    done = {"follow": False, "window": 0, "fault": None}
    cfg = settings()
    steps = Steps(cfg)
    if audio.speaking():
        audio.stop_speech()
        time.sleep(0.25)
        steps.mark("speech stopped")
    fetch, start_after = None, 0.0
    if first:
        # assistant-modes lane: the mode of the display, for the primed words and dictation. It is read
        # while the wake sound plays and the recording runs: the first turn needs it only after the recording.
        fetch = threading.Thread(target=modes.fetch, daemon=True)
        fetch.start()
        publish("listening")
        steps.mark("screen told")
        if not sounds.play("wake"):   # lane voice-sounds: the made wake sound, else the older chime
            audio.chime(True)
        sound_end = steps.mark("wake sound")
        # Only the sound from before the wake word goes. Words said straight after the wake word are kept.
        dropped = mic.drain(before=WAKE["t"]) if WAKE["t"] else mic.drain()
        steps.mark("drain %.2f s of sound older than the wake word" % (dropped or 0.0))
        if not audio.aec_up(wait=False):
            start_after = sound_end + ECHO_S   # with no echo cancelling the wake sound is in the microphone
    else:
        while quiet_zone():
            time.sleep(0.2)
        time.sleep(0.8 if not window else 0.2)
        mic.drain()
        steps.mark("quiet after the answer")
    if window:
        wait = float(window)
    elif not first and modes.dictating():
        wait = float(cfg["dictate_wait_s"])
    else:
        wait = cfg["wait_s"] if first else float(cfg["followup_s"])
        if not first and flows.active():   # lane F29-W1: a person thinks about a step of a guided flow
            wait = max(float(wait), flows.wait_s(cfg))
    silence = int(cfg["silence_ms"])
    t_rec = steps.mark("recording starts")
    text, heard, secs = record(mic, wait, silence, state="waiting" if window else "listening", window=window or None, start_after=start_after,
                               mode_read=fetch)
    log("listened %.1f s (%.1f s of audio)" % (time.time() - t_rec, secs))
    steps.mark("recording and speech to text")
    if fetch is not None:
        fetch.join(5)   # modes.fetch has its own 2 s limit
        steps.mark("mode read")
    dictating = modes.dictating() and not window   # assistant-modes lane: every phrase is text, only the end words act
    if satellite.on():   # lane voice-satellite (W-0726): the request goes to the node as audio
        return satellite_turn(heard, window, done)
    if not text and heard and first and secs < 4 and not LAST["stt_failed"]:   # only the wake word was said: listen once more
        mic.drain()
        text, heard, secs = record(mic, 6.0, silence)
    if not text:
        if LAST["stt_failed"]:
            fault("stt_down")
            return dict(done, fault="stt_down")
        if not first and not window and flows.active():   # lane F29-W4: a step of a guided flow got no answer
            return flow_silence(done)
        if heard and first and cfg["miss_say"]:
            say(lines.line("miss"))
        publish("idle")
        log("turn: nothing heard")
        return done
    # The English commands of the loop itself. A sentence in another script that holds one English word is no English command.
    norm = re.sub(r"\s+", " ", re.sub(r"[^a-z ]", "", text.lower())).strip() if script.latin(text) else ""
    # Lane F29-W1: words for a guided flow. Inside a flow every word is an answer of the step, "stop" too
    # (the node ends the flow and keeps the place). The words of a sealed step are a ballot's order: they
    # are written nowhere on this box, and they go to the flow address only.
    in_flow = not window and not dictating and flows.takes(text)
    secret = in_flow and flows.hides(text)   # lane V1: "rank Maria first" outside a flow is a part of a ballot's order
    if not window and not dictating and not in_flow and cancels(norm, text):
        log("cancel word: nothing sent")
        audio.stop_speech()
        publish("idle")
        cue("acknowledge")
        return done
    spoke = SPOKE["text"] if time.time() - SPOKE["t"] < 45 else ""
    quiet_wake = first and not audio.speaking()
    # An answer inside a flow may repeat the words of the step (the names of a list, in the same order).
    # The microphone opened after the speech ended, so those words are the person's.
    # Lane V1: words for the page in front may repeat the names the assistant just read out ("press save").
    own_answer = (in_flow or flows.page_word(text) is not None) and not first
    if echo_of(text, spoke) and not quiet_wake and not own_answer and time.time() - INTR["t"] > 30:
        log("dropped: %d words sounded like my own voice" % len(text.split()))
        publish("idle")
        return done
    if secret:
        log("transcript: %d words, not kept" % len(text.split()))
        publish("thinking")
    else:
        log("transcript: %s" % " ".join(text.split()))   # one line, for the room proof
        publish("thinking", text)
    if not window and not dictating and not in_flow and (DICTATE.match(norm) or flows.loop_word("dictate", text)):
        dictate(mic)
        return done
    if not window and not dictating and not in_flow and (LEARN.match(norm) or flows.loop_word("learn", text)):
        learn_voice(mic)
        return done
    if window or in_flow:   # the wait for a yes or no, or a step of a flow: nobody is asked who speaks, the session is the same
        LAST["pcm"] = b""
    else:
        ask_who()
    if in_flow:
        t_rt = time.time()
        ans = flows.ask(text, log=log)
        steps.mark("flow")
        if ans is not None:
            log("flow answer took %.1f s" % (time.time() - t_rt))
            return answer_out(ans, "" if secret else text, done)
        # The node passed: the words were not for a flow. The assistant answers them.
    reply = None if (window or dictating) else local_intent(norm, text)
    ans = {"speech": reply, "follow": False, "window": 0, "fault": None, "ignored": False, "confirm": None}
    if reply is None:
        t_rt = time.time()
        ans = route(text, wakeless=bool(window))
        log(satellite.took_line("route", time.time() - t_rt, ans))
        steps.mark("route")
    return answer_out(ans, text, done)


def after_answer(res, cfg, follow, dictating=False, flow_active=False):
    """W-0551: what the microphone does after one answer was read out. Returns "window" (the answer asked
    for approval: one short wait for a yes or no without the wake word), "follow" (the answer asked a
    question: the microphone stays open for a follow-up) or "close" (the microphone closes; only the wake
    word opens it again). An answer that asked nothing closes it. A dictation keeps it open until its end
    words or a long quiet, and a guided flow keeps it open step after step (assistant-modes lane, F29-W1).
    Follow-ups stop after max_followups, or at once when followup_s is 0."""
    if res.get("window"):
        return "window"
    if not res.get("follow"):
        return "close"
    if not dictating and not flow_active and (float(cfg["followup_s"]) <= 0 or follow > int(cfg["max_followups"])):
        return "close"
    return "follow"


def answer_out(ans, text, done):
    """Plays and says one answer of the node, and shows it. Used by a full box and by a satellite."""
    if ans["ignored"]:
        publish("idle")
        return done
    if ans["fault"]:
        publish("error", text, failures.sentence(ans["fault"]), fault=ans["fault"])
        if ans["speech"]:
            rooms.answer(ROOM["turn"], ans["speech"])   # room-behaviour lane: the answer shows on this room's screen
            confirm(ans)   # lane voice-sounds: the error sound, then the sentence
        return dict(done, fault=ans["fault"])
    if ans["speech"] or ans["confirm"]:
        # lane voice-sounds: a sound, a sentence or both, as the node chose. The screen shows speaking only when a sentence is said.
        sound, said = sounds.plan(ans)
        if ans["speech"] and ans.get("private"):
            # Lane F29-W1: the answer reads a ballot's order back. It is said aloud and shown on no screen.
            publish("speaking" if said else "idle", text)
        elif ans["speech"]:
            publish("speaking" if said else "idle", text, ans["speech"])
            rooms.answer(ROOM["turn"], ans["speech"])   # room-behaviour lane: the answer shows on this room's screen
        # brain-voices lane: the sentence is said in the voice of the brain that answered
        sounds.deliver(sound, said, sounds.play, lambda t: say(t, ans.get("voice"), "answer"))
    return {"follow": ans["follow"], "window": ans["window"], "fault": None}


def workout_step(got):
    """Work row W-0629: one workout step heard without the wake word during a live workout.
    A full box sends the words to the node as words without the wake word. A satellite already has
    the node's answer. The node acts only when the speaker has a live workout; else it ignores the
    words and nothing is said. A failure is not said either: nobody asked the assistant anything."""
    done = {"follow": False, "window": 0, "fault": None}
    SESSION["id"] = uuid.uuid4().hex
    try:
        if "ans" in got:
            ans, text = got["ans"], (got["ans"].get("heard") or "")
        else:
            text = got["text"]
            ans = route(text, wakeless=True)
        if ans.get("ignored") or ans.get("fault"):
            return done
        log("workout step heard without the wake word: %d words" % len(text.split()))
        return answer_out(ans, text, done)
    finally:
        SESSION["id"] = ""


def flow_silence(done):
    """Lane F29-W4: a step of a guided flow got no answer in flow_wait_s. The first time the step is
    asked again in one short sentence and the microphone stays open. The second time the flow is
    parked on this box: the place stays on the node, and "continue the guide" takes it up."""
    step = flows.silent()
    log("flow: no answer, %s" % ("asked again" if step == "reprompt" else "parked"))
    line = flows.sentence("reprompt" if step == "reprompt" else "parked")
    publish("speaking" if line else "idle", reply=line or None)
    if line:
        say(line)
    return dict(done, follow=step == "reprompt")


def satellite_turn(heard, window, done):
    """Lane voice-satellite (W-0726): sends the recorded request to the node and plays the answer.
    The audio is held in memory only, and dropped when it is sent.
    Lane F29-W4: inside a guided flow the token of the flow goes with the sound. The node writes the
    words down and runs the flow turn for this satellite's room. The words of a sealed step come back
    as no words, and a flow turn is not conversation history."""
    pcm, LAST["pcm"] = LAST["pcm"], b""
    if not heard or not pcm:
        if not window and flows.active():
            return flow_silence(done)
        publish("idle")
        log("turn: nothing heard")
        return done
    # Lane wi-voice-state-card: the node writes the words down. Until it returns them the screen says
    # "Heard you. Writing down your words.", never "thinking".
    publish("transcribing")
    t_rt = time.time()
    zone = os.path.realpath("/etc/localtime").split("zoneinfo/")[-1]
    secret = flows.sealed()
    token = None if window else flows.carry()
    ans = satellite.ask(pcm, SESSION["id"], wakeless=bool(window), history=list(HISTORY), tz=zone, **({"carry": token} if token else {}))
    pcm = None
    log(satellite.took_line("satellite turn", time.time() - t_rt, ans))
    heard_text = "" if secret else (ans.get("heard") or "")
    if secret:
        log("transcript: written down on the node, not kept")
    if heard_text:
        log("transcript: %s" % " ".join(heard_text.split()))
        if not ans["ignored"] and not ans["fault"]:
            publish("thinking", heard_text)
    if heard_text and not ans["ignored"] and not ans["fault"] and not ans.get("flow"):
        HISTORY.append({"role": "user", "text": heard_text})
        HISTORY.append({"role": "assistant", "text": ans["speech"]})
    target = ans.get("open")
    if target:
        try:
            apps.close() if target == "close" else apps.show(target)
        except OSError as e:
            log("could not open the app:", type(e).__name__)
    return answer_out(ans, heard_text, done)


def learn_voice(mic):
    """The enrolment the person started on their settings page. Each phrase is recorded and turned into a print here."""
    def speak(text):
        say(text)
        while quiet_zone():
            time.sleep(0.2)
        mic.drain()

    def listen():
        LAST["pcm"] = b""
        record(mic, 8.0, 1000, max_s=12)
        return LAST["pcm"]

    end = speaker.enrol(speak, listen)
    LAST["pcm"] = b""
    publish("idle")
    say(end)


def ask_who():
    """Proposes who spoke. When the match is weak the screen asks, and the loop waits a few seconds for a tap.
    The request still goes on as the key's owner, as before: a voice match changes no sign-in."""
    # No speaker model on this box: Statecraft is asked with no print, and the screen asks in a household of two or more.
    answer = speaker.ask_without_model("open") if speaker.encoder() is None else speaker.propose(LAST["pcm"], "open")
    LAST["pcm"] = b""
    if not answer or answer.get("ask") != "who":
        return
    if answer.get("say"):
        say(answer["say"])
    t0 = time.time()
    while time.time() - t0 < float(settings()["speaker_wait_s"]):
        if speaker.answered():
            return
        time.sleep(1.0)


def finish_room(force=False):
    """room-behaviour lane: the room's sound comes back once the answer has been read, or at once when forced."""
    if PENDING["turn"] and (force or not quiet_zone()):
        turn_id, status = PENDING["turn"], PENDING["status"]
        PENDING["turn"] = None
        if force:
            rooms.end(turn_id, status)
        else:   # from the microphone loop: a slow node must not hold the microphone back
            threading.Thread(target=rooms.end, args=(turn_id, status), daemon=True).start()


def warm_up():
    """Sends one second of quiet to speech to text, so each engine loads its model before the first request.
    The engines load a model on the first sound they get, not when they start."""
    cfg = settings()
    for port in [p for p in (int(cfg.get("live_port") or 0), int(cfg["whisper_port"])) if p]:
        t0 = time.time()
        try:
            wyoming.transcribe(bytes(RATE * 2), language=str(cfg.get("language") or "en"), port=port)
            log("speech to text on port %d is ready (%.1f s)" % (port, time.time() - t0))
        except Exception as e:
            log("speech to text on port %d did not answer the warm up:" % port, type(e).__name__)


def wait_speech_end(mic, det, show=True):
    """While the answer is read: only the wake word is heard. Returns 'wake' if it interrupts, else 'done'.
    The screen shows speaking with the microphone closed, unless a failure is on it."""
    mic.drain()
    det.reset()
    t0 = time.time()
    if show and audio.speaking():   # nothing is said after a request that was not heard: the screen never shows speaking then
        publish("speaking")
    while time.time() - t0 < 120:
        c = mic.get(0.3)
        if c is not None and det.feed(c, settings()["wake_cutoff_speaking"]):
            WAKE["t"] = getattr(mic, "t_got", time.time())
            return "wake"
        if not quiet_zone():
            return "done"
    return "done"


def main():
    cfg = settings()
    log("statecraft voice loop starting (wake words %s, cutoff %.2f, microphone %s)" % (",".join(wakewords.names(cfg)), cfg["wake_cutoff"], audio.mic_source()))
    api_key()   # fails early and clearly if the key file is missing
    mic, det = Mic(), Detectors()
    audio.ON_FAIL["fn"] = lambda code: fault(code, speak=False)
    audio.ON_BACK["fn"] = speech_back   # the failure on the screen clears
    if satellite.on():
        # Lane voice-satellite (W-0726): the node makes the speech, and the box asks the node for its bounds.
        audio.SOURCE["fn"] = satellite.speech
        satellite.start()
        log("satellite mode: speech to text and speech output run on the node")
    else:
        voices.start()   # brain-voices lane: tell the node which voices this box has
        if int(cfg.get("stt_warm_up") or 0):
            threading.Thread(target=warm_up, daemon=True).start()
    publish("idle")
    last_end = 0.0
    notices.start()   # lane notifier (W-0736): ask the node for lines to say
    flows.start()     # lane F29-W4: the names of the guides and the spoken words of the person's language
    workout.start()   # work row W-0629: ask the node whether a workout is live
    watch = MicWatch()
    stale = False   # True while old sound is dropped: one log line for each time the loop falls behind
    while True:
        c = mic.get(1.0)
        if c is None:
            # No sound data. A short gap is logged. A long one is said once and shown until sound comes back.
            away = time.time() - mic.last
            seen = watch.silent(away, settings())
            if seen == "gap":
                log("microphone gap: no sound for %.0f s" % away)
            elif seen == "lost":
                fault("no_mic", mic="none")
            continue
        back = watch.sound()
        if back:
            log("the microphone is back")
            if back == "back_lost":
                publish("idle")
        bound = stale_bound(cfg)
        late = mic.behind() if hasattr(mic, "behind") else 0.0
        if late > bound:
            # The loop is behind the microphone: the old sound goes, and a wake word in it is never acted on.
            # Old sound that still waits upstream comes in after this drain. It goes too, with no new line.
            gone = mic.drain() or 0.0
            if not stale:
                log("the loop was %.1f s behind the microphone, so the old sound is dropped (bound %.1f s, %.1f s queued)" % (late, bound, gone + chunk_s()))
            stale = True
            det.reset()
            continue
        stale = False
        sp = quiet_zone()
        woke = det.feed(c, cfg["wake_cutoff_speaking"] if sp else cfg["wake_cutoff"])
        r = audio.rms(c)
        RECENT.append(r)
        if not sp:   # the floor follows steady quiet quickly and loud sound very slowly
            f = FLOOR["v"]
            LEVELS.append(r)
            noise = even(LEVELS)
            FLOOR["v"] = noise if noise is not None and noise > f else (0.9 * f + 0.1 * r) if r < f else (0.97 * f + 0.03 * r) if r < f * 1.5 else (0.9995 * f + 0.0005 * r)
        finish_room()
        # Lane notifier (W-0736): a notifier line is said when no request runs. The node already held it through quiet hours.
        if not woke and not sp:
            for line in notices.due():
                say(line)
        # Work row W-0629: during a live workout "done", "next" and "pause" need no wake word. The wake word models were
        # fed first, so the wake word works as before. With no live workout nothing is cut and nothing is written down.
        if woke or sp or not workout.live():
            workout.reset()
        else:
            workout.feed(c, r, thresholds(), chunk_s())
            for got in workout.due():
                try:
                    workout_step(got)
                except Exception as e:
                    log("workout step error", type(e).__name__)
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
        WAKE["t"] = getattr(mic, "t_got", time.time())
        ROOM["turn"], status = held, "done"
        if sp:
            audio.stop_speech()
            INTR["t"] = time.time()
            log("wake word interrupted the speech")
        else:
            log("wake word heard (%s)" % det.last)
        SESSION["id"] = uuid.uuid4().hex
        first, follow, window = True, 0, 0
        try:
            while True:
                try:
                    res = turn(mic, first, window)
                except Exception as e:
                    log("turn error", type(e).__name__, str(e)[:100])
                    res = {"follow": False, "window": 0, "fault": None}
                    status = "failed"
                first, window = False, res["window"]
                follow += 1
                # The answer is read with the microphone closed. Only the wake word can cut in.
                if wait_speech_end(mic, det, show=not res["fault"]) == "wake":
                    audio.stop_speech()
                    INTR["t"] = time.time()
                    log("wake word interrupted the answer")
                    SESSION["id"] = uuid.uuid4().hex
                    first, follow, window = True, 0, 0
                    continue
                if after_answer(res, cfg, follow, modes.dictating(), flows.active()) == "close":
                    break
        finally:
            # The return step always runs: the room's sound comes back after the answer is read.
            PENDING["turn"], PENDING["status"] = held, status
            ROOM["turn"] = None
        publish("idle")
        SESSION["id"] = ""
        det.reset()
        mic.drain()
        last_end = time.time()


if __name__ == "__main__":
    sys.exit(main())
