"""Speech output, the chime and the level meter. Playback uses ffplay on the PipeWire (PulseAudio) session of this account.
When the PipeWire echo-cancel pair is running, speech goes to its sink and the microphone is read from its source,
so the loop does not hear its own voice. One sound at a time. Speech can be stopped from any thread."""
import array
import math
import os
import re
import subprocess
import threading
import time
import wave

from . import wyoming
from .config import STATE_DIR, asset, settings

# The PipeWire session of the account that runs the loop. A box with no desktop keeps it up by linger
# (scripts/install/room-headless.sh). A system with no user ids (a test on Windows) reads uid 0.
_UID = os.getuid() if hasattr(os, "getuid") else 0
ENV = dict(os.environ, PULSE_SERVER="unix:/run/user/%d/pulse/native" % _UID, XDG_RUNTIME_DIR="/run/user/%d" % _UID)
SPEAK_WAV = os.path.join(STATE_DIR, "speak.wav")
SPEAK_PID = os.path.join(STATE_DIR, "speak.pid")
CHIME = asset("sounds", "wake_word_triggered.flac")
_PLAY = threading.Lock()
_PLOCK = threading.Lock()
_PENDING = {"n": 0, "stop": 0.0}
_AEC = {"t": 0.0, "v": False}
# Called with a failure code when speech cannot be made or played. The loop shows the failure on the screen.
ON_FAIL = {"fn": None}
# Lane voice-satellite (W-0726): in satellite mode the node makes the speech. fn(text, voice) returns the
# bytes of a WAV file, or None. The bytes are played from memory through the player's input. No file is written.
SOURCE = {"fn": None}


def rms(chunk):
    a = array.array("h")
    a.frombytes(chunk[:len(chunk) // 2 * 2])
    sub = a[::4]
    return math.sqrt(sum(x * x for x in sub) / max(1, len(sub))) if sub else 0.0


def aec_up():
    """Is the echo-cancel pair present? Cached for 30 s."""
    if time.time() - _AEC["t"] > 30:
        _AEC["t"] = time.time()
        try:
            out = subprocess.run(["wpctl", "status"], capture_output=True, text=True, timeout=5, env=ENV).stdout
            _AEC["v"] = "echo_cancel.sink" in out and "echo_cancel.source" in out
        except Exception:
            _AEC["v"] = False
    return _AEC["v"]


def mic_source():
    s = settings()
    return s["mic"] or ("echo_cancel.source" if aec_up() else "default")


def play_env():
    s = settings()
    sink = s["sink"] or ("echo_cancel.sink" if aec_up() else "")
    return dict(ENV, PULSE_SINK=sink) if sink else ENV


def plain(text, limit=1200):
    """Text for the speaker: no code, links or markup. The wake word is never spoken."""
    t = re.sub(r"```.*?```", " code omitted. ", text, flags=re.S)
    t = re.sub(r"`([^`]*)`", r"\1", t)
    t = re.sub(r"https?://\S+", " link ", t)
    t = re.sub(r"[*_#>|~]+", " ", t)
    t = re.sub(r"(?i)\bhey[, ]+jarvis\b", "the assistant", t)
    t = re.sub(r"(?i)\bjarvis\b", "the assistant", t)
    return re.sub(r"\s+", " ", t).strip()[:limit]


def chime(wait=True):
    if not os.path.exists(CHIME):
        return
    try:
        p = subprocess.Popen(["ffplay", "-nodisp", "-autoexit", "-loglevel", "quiet", CHIME], env=play_env())
        if wait:
            p.wait(timeout=2)   # a Bluetooth speaker that sleeps can stall the chime; never hold the microphone for long
    except Exception:
        pass


def _pid():
    try:
        with open(SPEAK_PID) as f:
            pid = int(f.read().strip())
        with open("/proc/%d/cmdline" % pid, "rb") as f:
            return pid if b"ffplay" in f.read() else 0
    except (OSError, ValueError):
        return 0


def speaking():
    """True from the moment speak() is called until the player has ended."""
    return _PENDING["n"] > 0 or _pid() != 0


def stop_speech():
    _PENDING["stop"] = time.time()
    pid = _pid()
    if pid:
        try:
            os.kill(pid, 15)
        except OSError:
            pass


def _sent(kind, text):
    """One log line when a sentence goes to the speaker. kind "answer" marks the answer of a request,
    which the room proof (scripts/ops/room_proof.sh) counts. The line holds a count of words only."""
    n = len(text.split())
    if kind == "answer":
        print("answer sent to the speaker: %d words" % n, flush=True)
    else:
        print("speech sent to the speaker: %d words" % n, flush=True)


def play_wav(wav):
    """Lane voice-satellite (W-0726): plays the bytes of a WAV file through the player's input.
    Nothing is written to disk but the player's process id, which stop_speech reads."""
    os.makedirs(STATE_DIR, exist_ok=True)
    pr = subprocess.Popen(["ffplay", "-nodisp", "-autoexit", "-loglevel", "quiet", "-i", "pipe:0"], stdin=subprocess.PIPE, env=play_env())
    try:
        with open(SPEAK_PID, "w") as f:
            f.write(str(pr.pid))
        try:
            pr.communicate(wav, timeout=300)
        except subprocess.TimeoutExpired:
            pr.kill()
        except OSError:
            pass   # the speech was stopped while it was handed to the player
    finally:
        try:
            os.unlink(SPEAK_PID)
        except OSError:
            pass


def speak(text, voice=None, kind=""):
    """Says the text. voice is the voice of the brain that answered (brain-voices lane, W-0732), or None.
    kind is "answer" for the answer of a request, else empty (see _sent)."""
    t = plain(text)
    if not t:
        return
    t0 = time.time()
    with _PLOCK:
        _PENDING["n"] += 1

    def run():
        try:
            if SOURCE["fn"] is not None:   # lane voice-satellite: the speech comes from the node
                wav = SOURCE["fn"](t, voice)
                if wav:
                    with _PLAY:
                        if _PENDING["stop"] <= t0:
                            _sent(kind, t)
                            play_wav(wav)
                return
            try:
                pcm, fmt = wyoming.synthesize(t, voice)
            except Exception:
                if not voice:
                    raise
                pcm, fmt = wyoming.synthesize(t)   # a voice that is gone: the service's own voice says it
            if not pcm and voice:
                pcm, fmt = wyoming.synthesize(t)
            os.makedirs(STATE_DIR, exist_ok=True)
            with _PLAY:
                if _PENDING["stop"] > t0:
                    return
                with wave.open(SPEAK_WAV, "wb") as w:
                    w.setnchannels(fmt.get("channels", 1))
                    w.setsampwidth(fmt.get("width", 2))
                    w.setframerate(fmt.get("rate", 22050))
                    w.writeframes(pcm)
                _sent(kind, t)
                pr = subprocess.Popen(["ffplay", "-nodisp", "-autoexit", "-loglevel", "quiet", SPEAK_WAV], env=play_env())
                try:
                    with open(SPEAK_PID, "w") as f:
                        f.write(str(pr.pid))
                    pr.wait(timeout=300)
                except subprocess.TimeoutExpired:
                    pr.kill()
                finally:
                    try:
                        os.unlink(SPEAK_PID)
                    except OSError:
                        pass
        except Exception as e:
            print("speak failed", e, flush=True)
            if ON_FAIL["fn"]:
                try:
                    ON_FAIL["fn"]("tts_down")
                except Exception:
                    pass
        finally:
            with _PLOCK:
                _PENDING["n"] = max(0, _PENDING["n"] - 1)
    threading.Thread(target=run, daemon=True).start()
