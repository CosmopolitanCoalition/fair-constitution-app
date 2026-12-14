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


def synthesize(text):
    """text -> (pcm bytes, format dict)."""
    s = settings()
    sock = socket.create_connection((s["piper_host"], int(s["piper_port"])), timeout=30)
    f = sock.makefile("rwb")
    f.write((json.dumps({"type": "synthesize", "data": {"text": text}}) + "\n").encode())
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
