"""Short sounds in place of spoken confirmations (W-0731).

The node says how to confirm each answer in the "confirm" field of its reply:
  {"sound": "done" | "error" | ... | null, "say": true | false, "text": "...",
   "sounds": true | false, "speak_confirmations": true | false}

A device, media or screen action that worked plays the done sound and says nothing.
An answer that carries information is always said. A failure plays the error sound and then
one plain sentence. A person or a room with "speak confirmations" on hears the sentence too.
A person or a room with sounds off hears sentences only.

The sounds are made by tools/make_sounds.py into the sounds folder. Nothing here needs more than
the standard library. Playback uses the same player as speech (audio.py), loaded only when a sound
plays, so the planning part runs and is tested on any box.
"""
import os
import subprocess

from .config import asset

NAMES = ("wake", "acknowledge", "done", "error", "notice", "dictation_start", "dictation_end")

# The newest choices the node sent: sounds on or off, and sentences for confirmations.
# The loop uses them for what it decides by itself (the wake sound, dictation, a stop word, a failure it finds).
PREFS = {"sounds": True, "speak_confirmations": False}


def path(name):
    """The file of one sound, or None when it is not a known sound or the file is missing."""
    if name not in NAMES:
        return None
    p = asset("sounds", name + ".wav")
    return p if os.path.exists(p) else None


def remember(confirm):
    """Keeps the person's and the room's choices from one reply of the node."""
    if isinstance(confirm, dict):
        for k in PREFS:
            if isinstance(confirm.get(k), bool):
                PREFS[k] = confirm[k]


def plan(answer):
    """What to play and what to say for one answer of the node.

    answer holds "speech" (the words of the answer), "fault" (a failure code or None) and
    "confirm" (the field of the node, or None from an older node). Returns (sound, text):
    sound is a name from NAMES or None, text is the sentence to say or "".
    """
    confirm = answer.get("confirm")
    speech = (answer.get("speech") or "").strip()
    if isinstance(confirm, dict):
        remember(confirm)
        sound = confirm.get("sound") if confirm.get("sound") in NAMES else None
        text = (confirm.get("text") or speech).strip() if confirm.get("say") else ""
        return sound, text
    # An older node, or a failure the loop found itself: the error sound first, then the sentence.
    if answer.get("fault"):
        return ("error" if PREFS["sounds"] else None), speech
    return None, speech


def local(name, sentence=""):
    """A confirmation the loop decides by itself. Returns (sound, text) under the newest choices.
    With sounds off the sentence is said. With speak confirmations on the sentence is said too."""
    sound = name if PREFS["sounds"] and name in NAMES else None
    text = sentence if (sentence and (sound is None or PREFS["speak_confirmations"])) else ""
    return sound, text


def deliver(sound, text, play, say):
    """Plays the sound first and waits for it, then says the sentence. play(name) and say(text) are given by the loop."""
    if sound:
        play(sound)
    if text:
        say(text)


def play(name, wait=True):
    """Plays one sound on the speaker of this box. A missing file or player is skipped quietly."""
    p = path(name)
    if p is None:
        return False
    try:
        from . import audio   # loaded here: audio.py needs the PipeWire session of a Linux account
        pr = subprocess.Popen(["ffplay", "-nodisp", "-autoexit", "-loglevel", "quiet", p], env=audio.play_env())
    except Exception:
        return False
    if wait:
        try:
            pr.wait(timeout=2)   # a speaker that sleeps can stall a sound; never hold the loop for long
        except Exception:
            pass                 # the sound started; a slow end is no reason to play the older chime as well
    return True
