"""Wyoming protocol clients for the two local voice services: speech to text (Whisper) and text to speech (Piper).
Audio is sent as 16 kHz mono 16-bit samples. Nothing is written to disk."""
import json
import socket

from .config import settings

RATE = 16000


def _send(sock, typ, data=None, payload=None):
    h = {"type": typ, "data": data or {}}
    if payload:
        h["payload_length"] = len(payload)
    sock.sendall((json.dumps(h) + "\n").encode() + (payload or b""))


def _read(f):
    line = f.readline()
    if not line:
        return None, {}, b""
    h = json.loads(line)
    data = h.get("data") or {}
    if h.get("data_length"):
        data.update(json.loads(f.read(h["data_length"])))
    payload = f.read(h["payload_length"]) if h.get("payload_length") else b""
    return h.get("type"), data, payload


def transcribe(pcm, language="en", port=None, prompt=""):
    """pcm: 16 kHz mono 16-bit little-endian bytes -> text. Raises if the service is down.
    prompt: the primed words of the assistant mode, as a hint. A service that does not read it ignores it."""
    s = settings()
    sock = socket.create_connection((s["whisper_host"], int(port or s["whisper_port"])), timeout=10)
    sock.settimeout(60)
    f = sock.makefile("rb")
    try:
        fmt = {"rate": RATE, "width": 2, "channels": 1}
        _send(sock, "transcribe", dict({"language": language}, **({"initial_prompt": prompt} if prompt else {})))
        _send(sock, "audio-start", fmt)
        step = RATE * 2
        for i in range(0, len(pcm), step):
            _send(sock, "audio-chunk", fmt, bytes(pcm[i:i + step]))
        _send(sock, "audio-stop")
        while True:
            typ, data, _ = _read(f)
            if typ is None:
                raise RuntimeError("The speech service closed the connection.")
            if typ == "transcript":
                return (data.get("text") or "").strip()
    finally:
        sock.close()


def synthesize(text, voice=None, timeout=None):
    """text -> (pcm bytes, format dict). voice is the name of an installed voice, or None for the service's own voice.
    timeout: seconds for the connection and for each read, piper_timeout_s from the settings when None."""
    s = settings()
    sock = socket.create_connection((s["piper_host"], int(s["piper_port"])), timeout=float(timeout or s.get("piper_timeout_s") or 30))
    f = sock.makefile("rwb")
    data = {"text": text}
    if voice:   # brain-voices lane (W-0732): the voice of the brain that answered
        data["voice"] = {"name": voice}
    f.write((json.dumps({"type": "synthesize", "data": data}) + "\n").encode())
    f.flush()
    pcm, fmt = b"", None
    try:
        while True:
            typ, data, payload = _read(f)
            if typ is None:
                break
            if typ == "audio-start":
                fmt = data
            elif typ == "audio-chunk":
                pcm += payload
                fmt = fmt or data
            elif typ == "audio-stop":
                break
    finally:
        sock.close()
    return pcm, fmt or {"rate": 22050, "width": 2, "channels": 1}


def voices(timeout=10):
    """brain-voices lane (W-0732): the names of the voices installed in the text to speech service, sorted.
    Asked with the Wyoming "describe" event. Raises if the service is down."""
    s = settings()
    sock = socket.create_connection((s["piper_host"], int(s["piper_port"])), timeout=timeout)
    sock.settimeout(timeout)
    f = sock.makefile("rwb")
    try:
        f.write((json.dumps({"type": "describe"}) + "\n").encode())
        f.flush()
        while True:
            typ, data, _ = _read(f)
            if typ is None:
                return []
            if typ == "info":
                return voice_names(data)
    finally:
        sock.close()


def voice_names(info):
    """The installed voice names in a Wyoming "info" answer."""
    names = set()
    for program in info.get("tts") or []:
        for v in program.get("voices") or []:
            if v.get("name") and v.get("installed", True):
                names.add(str(v["name"]))
    return sorted(names)
