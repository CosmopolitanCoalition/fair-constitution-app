"""Who is speaking (W-0538).

The room box turns a recorded request into a voice print: a short list of numbers made by a speaker
model on this box. Only the numbers go to Statecraft, never the audio, and only to the node in
api_url. Statecraft proposes the closest member of the household and says what the screen must ask.
A voice match never signs anybody in and never opens private items, a locked area, a payment or a vote.

The speaker model is optional. Without it no print is made. The box then asks Statecraft with no
print (ask_without_model): in a household of two or more people the screen asks who is speaking, and
in a household of one person nobody is asked.
The model used is Resemblyzer (pip install resemblyzer), when it is installed on the room box.

A person enrols by their own choice: they press "Teach my voice" on their settings page, then say
"learn my voice" to the room speaker and read the phrases it says.
"""
import json
import urllib.request

from .config import api_key, settings

RATE = 16000
PHRASES = [
    "The quick brown fox jumps over the lazy dog.",
    "I would like a cup of tea and some toast.",
    "Please turn on the lights in the kitchen.",
]
_MODEL = {"enc": None, "tried": False}


def model_name():
    return "resemblyzer-256" if encoder() is not None else ""


def encoder():
    """The speaker model, loaded once. None when it is not installed."""
    if not _MODEL["tried"]:
        _MODEL["tried"] = True
        try:
            from resemblyzer import VoiceEncoder  # optional, see the module text
            _MODEL["enc"] = VoiceEncoder("cpu", verbose=False)
        except Exception:
            _MODEL["enc"] = None
    return _MODEL["enc"]


def embed(pcm):
    """The voice print of 16 kHz mono 16-bit audio, as a list of floats, or None."""
    enc = encoder()
    if enc is None or len(pcm) < RATE:   # less than half a second says too little
        return None
    try:
        import numpy as np
        wav = np.frombuffer(pcm, dtype=np.int16).astype(np.float32) / 32768.0
        from resemblyzer import preprocess_wav
        return [float(x) for x in enc.embed_utterance(preprocess_wav(wav, source_sr=RATE))]
    except Exception:
        return None


def _url(name):
    return settings()["api_url"].rsplit("/", 1)[0] + "/" + name


def _call(name, body=None, timeout=10):
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(_url(name), data, {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"},
                                 method="GET" if body is None else "POST")
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return json.loads(r.read() or b"{}")


def propose(pcm, act="open"):
    """Sends the print of one request. Returns Statecraft's answer ({"proposed", "strength", "ask", "say"}) or None."""
    vector = embed(pcm)
    if vector is None:
        return None
    try:
        return _call("speaker", {"vector": vector, "act": act, "model": model_name()})
    except Exception:
        return None


_NO_MODEL = {"until": 0.0}


def ask_without_model(act="open", now=None):
    """This box has no speaker model. Asks Statecraft what the screen must ask, with no print.
    Returns the answer or None. Statecraft answers "again_s" for a household of one person: this box
    then does not ask again for that time, so a request costs no extra call."""
    import time
    now = time.time() if now is None else now
    if now < _NO_MODEL["until"]:
        return None
    try:
        out = _call("speaker", {"act": act, "model": ""}, timeout=3)
    except Exception:
        _NO_MODEL["until"] = now + 60   # an older node, or no node: try again in a minute
        return None
    if isinstance(out, dict) and out.get("again_s"):
        _NO_MODEL["until"] = now + float(out["again_s"])
    return out if isinstance(out, dict) else None


def answered():
    """The person a member tapped on the screen, or None."""
    try:
        return _call("speaker/answer").get("answer")
    except Exception:
        return None


def enrol(say, listen):
    """The enrolment of the person who pressed "Teach my voice". say(text) speaks. listen() returns the
    audio of one phrase. Returns the sentence to say at the end."""
    if encoder() is None:
        return "This room speaker cannot learn voices. Its operator can install the speaker model."
    try:
        pending = _call("speaker/enrol")
    except Exception:
        return "I could not reach Statecraft."
    if not pending.get("pending"):
        return "First press Teach my voice on your settings page. Then ask me again."
    samples = []
    for phrase in PHRASES:
        say("Please say: " + phrase)
        vector = embed(listen())
        if vector is None:
            return "I did not hear that well. Start again from your settings page."
        samples.append(vector)
    try:
        return _call("speaker/enrol", {"samples": samples, "model": model_name()}).get("say") or "Done."
    except Exception:
        return "I could not save your voice. Nothing was kept."
