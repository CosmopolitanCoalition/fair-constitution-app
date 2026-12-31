"""How the assistant's speech is played on this box (lane voice-quality): speaking rate, loudness, the person's voice.

The node sends a "speech_style" field with the answer of a request, when the person or the room chose something:
  speed              slower, normal, quicker or quick
  length_scale       the Piper number of that speed (1.15, 1.0, 0.88, 0.78)
  base_length_scale  the number the node's speech service was started with (VOICE_PIPER_LENGTH_SCALE)
  volume             the speech volume in percent, separate from the volume of music
  voice              the voice the person chose, or absent

The speech service (wyoming-piper) takes its length scale only at start, from its command line
(wyoming_piper/handler.py reads self.cli_args.length_scale; the Wyoming "synthesize" event has no field for it).
A change for one person or one room is therefore made at playback: the player changes the tempo and keeps the pitch
(the ffmpeg filter atempo). The tempo is base_length_scale / length_scale. The rate the service was started with
is changed in .env (VOICE_PIPER_LENGTH_SCALE) and needs the speech service restarted.

Loudness: Piper scales each answer to its loudest sample (piper_tts/voice.py, normalize_audio). Speech has
short peaks and quiet stretches, so its average level is far under the level of the box's tones, which are
steady. The level of the speech is measured here and raised to the level of the box's own sounds, with a
limiter on the peaks. The volume setting is applied on top.
"""
import array
import io
import math
import operator
import os
import shutil
import sys
import threading
import wave

from .config import asset, settings

SPEEDS = {"slower": 1.15, "normal": 1.0, "quicker": 0.88, "quick": 0.78}
VOLUME_MIN, VOLUME_MAX = 50, 150
VOICE_NAME = set("abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.-")

STYLE = {"v": {}}
_LEVEL = {"sounds": None}
_FETCH = {"busy": set(), "lock": threading.Lock()}


def take(answer):
    """Keeps the speech_style of an answer. Only known keys and bounded values are kept. A reply without one keeps
    the style of the last answer, so a failure sentence is said like the answers before it."""
    s = answer.get("speech_style") if isinstance(answer, dict) else None
    if not isinstance(s, dict):
        return STYLE["v"]
    out = {}
    if s.get("speed") in SPEEDS:
        out["speed"] = s["speed"]
    for k in ("length_scale", "base_length_scale"):
        try:
            v = float(s.get(k))
            if 0.3 <= v <= 3.0:
                out[k] = v
        except (TypeError, ValueError):
            pass
    try:
        out["volume"] = max(VOLUME_MIN, min(VOLUME_MAX, int(s.get("volume"))))
    except (TypeError, ValueError):
        pass
    v = s.get("voice")
    if isinstance(v, str) and 0 < len(v) <= 120 and set(v) <= VOICE_NAME:
        out["voice"] = v
    STYLE["v"] = out
    return out


def tempo(style=None, cfg=None):
    """The playback tempo: above 1 is quicker. 1.0 plays the speech as the service made it."""
    style = STYLE["v"] if style is None else style
    cfg = cfg or settings()
    ls = style.get("length_scale") or SPEEDS.get(style.get("speed") or cfg.get("speech_speed") or "normal", 1.0)
    base = 0.0
    if cfg.get("mode") != "satellite":   # a full box makes its own speech: the rate its own service started with
        try:
            base = float(cfg.get("piper_length_scale") or 0)
        except (TypeError, ValueError):
            base = 0.0
    base = base or style.get("base_length_scale") or 1.0
    return max(0.5, min(2.0, base / ls))


def volume(style=None, cfg=None):
    style = STYLE["v"] if style is None else style
    cfg = cfg or settings()
    try:
        v = int(style.get("volume") or cfg.get("speech_volume") or 100)
    except (TypeError, ValueError):
        v = 100
    return max(VOLUME_MIN, min(VOLUME_MAX, v))


def level_dbfs(pcm, rate=22050, width=2, channels=1):
    """The level of the sound while it sounds, in dB under full scale: quiet stretches are left out.
    None for no sound or a sample width other than 16 bits. Read at about 8 kHz, which is enough for a level."""
    if width != 2 or not pcm:
        return None
    a = array.array("h")
    a.frombytes(bytes(pcm[:len(pcm) // 2 * 2]))
    if sys.byteorder == "big":
        a.byteswap()
    channels = max(1, int(channels))
    every = max(1, int(rate) // 8000)
    b = a[::every * channels]
    block = max(1, int(rate / every / 50))   # 20 ms
    gate = (32768.0 * 10 ** (-50 / 20.0)) ** 2 * block   # blocks under -50 dBFS are quiet
    total, n = 0, 0
    for i in range(0, len(b) - block + 1, block):
        part = b[i:i + block]
        e = sum(map(operator.mul, part, part))
        if e > gate:
            total += e
            n += block
    if not n:
        return None
    return 10 * math.log10(total / n / 32768.0 ** 2)


def wav_level(raw):
    """level_dbfs of the bytes of a WAV file. None when they cannot be read."""
    try:
        with wave.open(io.BytesIO(raw), "rb") as w:
            return level_dbfs(w.readframes(w.getnframes()), w.getframerate(), w.getsampwidth(), w.getnchannels())
    except (wave.Error, EOFError, OSError):
        return None


def target_dbfs(cfg=None):
    """The level speech is raised to: speech_target_dbfs when set, else the level of the box's own sounds."""
    cfg = cfg or settings()
    try:
        t = float(cfg.get("speech_target_dbfs") or 0)
    except (TypeError, ValueError):
        t = 0.0
    if t < 0:
        return t
    if _LEVEL["sounds"] is None:
        lv = None
        try:
            with open(asset("sounds", "acknowledge.wav"), "rb") as f:
                lv = wav_level(f.read())
        except OSError:
            pass
        _LEVEL["sounds"] = lv if lv is not None else -16.0
    return _LEVEL["sounds"]


def gain_db(level, style=None, cfg=None):
    """The gain for speech at this level: up to the target (never down), capped by speech_boost_max_db,
    then the volume setting."""
    cfg = cfg or settings()
    g = 0.0
    if level is not None and int(cfg.get("speech_level", 1) or 0):
        try:
            cap = max(0.0, float(cfg.get("speech_boost_max_db", 12.0)))
        except (TypeError, ValueError):
            cap = 12.0
        g = max(0.0, min(cap, target_dbfs(cfg) - level))
    return g + 20 * math.log10(volume(style, cfg) / 100.0)


def audio_filter(rate_tempo, gain):
    """The ffmpeg audio filter for the player, or "" when the speech plays as it is."""
    parts = []
    if abs(rate_tempo - 1.0) > 0.005:
        parts.append("atempo=%.3f" % max(0.5, min(2.0, rate_tempo)))
    if abs(gain) > 0.05:
        parts.append("volume=%.1fdB" % gain)
        if gain > 0:
            parts.append("alimiter=limit=0.89")   # the raised peaks are held under full scale
    return ",".join(parts)


def light():
    """The small player of the sound system. It starts in a fraction of a second; ffplay needs up to 6 s
    on a box with 1 GB of memory, and the first words after the wake word are lost in that time."""
    return shutil.which("paplay")


def sound_player(path):
    """The command line for one of the short sounds of the box, which are WAV files."""
    small = light() if path.endswith(".wav") else None
    return [small, path] if small else player(path)


def small_box():
    try:
        return os.sysconf("SC_PAGE_SIZE") * os.sysconf("SC_PHYS_PAGES") < 1.5 * 1024 ** 3
    except (AttributeError, OSError, ValueError):
        return False


def light_wav(raw, cfg=None):
    """The command line of the small player and the samples for its input, or None when ffplay is needed:
    with another speaking rate, or when the raised speech needs the limiter. A box with 1 GB of memory
    raises the speech only as far as it fits without the limiter."""
    try:
        cfg = cfg or settings()
        if not light() or abs(tempo(None, cfg) - 1.0) > 0.005:
            return None
        with wave.open(io.BytesIO(raw), "rb") as w:
            if w.getsampwidth() != 2:
                return None
            kind = ["--format=s16le", "--rate=%d" % w.getframerate(), "--channels=%d" % w.getnchannels()]
            raw_pcm = w.readframes(w.getnframes())
        pcm = array.array("h", raw_pcm)
        if sys.byteorder == "big":
            pcm.byteswap()
        peak = max(max(pcm), -min(pcm)) if pcm else 0
        gain, room = gain_db(wav_level(raw), None, cfg), 20 * math.log10(0.89 * 32768 / peak) if peak else 0.0
        if gain > room:
            if not small_box():
                return None
            gain = min(gain, max(0.0, room))
        # The volume of the sound system is cubic: 65536 is the level as it is.
        return [os.path.join(os.path.dirname(light()), "pacat"), "--volume=%d" % round(65536 * 10 ** (gain / 60.0))] + kind, raw_pcm
    except Exception:
        return None


def player(source, af=""):
    """The command line of the player for a file, or "pipe:0" for bytes on its input."""
    cmd = ["ffplay", "-nodisp", "-autoexit", "-loglevel", "quiet"]
    if af:
        cmd += ["-af", af]
    return cmd + (["-i", source] if source == "pipe:0" else [source])


def filter_for_pcm(pcm, fmt, cfg=None):
    """The filter for speech made on this box. A failure here never stops the speech: it plays as it is."""
    try:
        cfg = cfg or settings()
        fmt = fmt or {}
        lv = level_dbfs(pcm, fmt.get("rate", 22050), fmt.get("width", 2), fmt.get("channels", 1))
        return audio_filter(tempo(None, cfg), gain_db(lv, None, cfg))
    except Exception:
        return ""


def filter_for_wav(raw, cfg=None):
    """The filter for a WAV file, for example speech the node made. A failure here plays it as it is."""
    try:
        cfg = cfg or settings()
        return audio_filter(tempo(None, cfg), gain_db(wav_level(raw), None, cfg))
    except Exception:
        return ""


def voice(known, cfg=None, fetch=None):
    """The voice the person chose, when this box can say it now. None means the service's own voice.
    A satellite passes the name on: the node makes the speech. A full box uses the voice when its speech
    service lists it; else the service gets the voice in the background (fetch) and the next answer uses it."""
    cfg = cfg or settings()
    v = STYLE["v"].get("voice")
    if not v:
        return None
    if cfg.get("mode") == "satellite" or v in (known or []):
        return v
    if fetch is not None:
        with _FETCH["lock"]:
            start = v not in _FETCH["busy"]
            _FETCH["busy"].add(v)
        if start:
            threading.Thread(target=_fetch, args=(v, fetch), daemon=True).start()
    return None


def _fetch(v, fn):
    try:
        fn(v)
    finally:
        with _FETCH["lock"]:
            _FETCH["busy"].discard(v)


def fetch_timeout(cfg=None):
    cfg = cfg or settings()
    try:
        return max(30.0, float(cfg.get("voice_fetch_timeout_s") or 600))
    except (TypeError, ValueError):
        return 600.0


if __name__ == "__main__":   # prints the filter for a WAV file: python -m statecraft_voice.speechout file.wav
    with open(sys.argv[1], "rb") as f:
        print(filter_for_wav(f.read()) or "(plays as it is)")
    sys.exit(0)
