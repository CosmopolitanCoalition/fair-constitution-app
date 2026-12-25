"""A phrase goes to the voice loop as text (the test harness of the desk, work row W-0795).

  echo "what time is it" | python -m statecraft_voice.heard
  python -m statecraft_voice.heard --speak "open the weather"

The phrase takes the same way as words the microphone heard, from the point after speech to text:
route() sends it to the node with the key of this box, the node answers as the owner of the key, an
app opens on the screen when the answer says so, and the screen shows the words and the answer.
No microphone is used and no sound is recorded. With --speak the answer is also said.

It prints one JSON line: the number of words of the answer, whether the answer asked a question,
the failure code, and the seconds it took. The words of the answer are not printed (--show
prints them, for a phrase the tester wrote).
"""
import json
import sys
import time
import uuid


try:
    from . import script
except ImportError:   # run as a plain file from the voice-assistant folder
    from statecraft_voice import script


def send(text, speak=False, show=False, loop=None, screen=None, pause=time.sleep):
    """One phrase. `loop` and `screen` are the modules of the voice loop; a test gives stand-ins."""
    if loop is None or screen is None:
        try:
            from . import loop as real_loop, screen as real_screen
        except ImportError:   # run as a plain file from the voice-assistant folder
            from statecraft_voice import loop as real_loop, screen as real_screen
        loop = loop or real_loop
        screen = screen or real_screen
    text = " ".join(str(text).split())
    if not text:
        return {"ok": False, "error": "no phrase"}
    loop.SESSION["id"] = str(uuid.uuid4())

    def tell(state, **more):
        # The screen is an extra: a failure here never stops the phrase.
        try:
            screen.post("presence", {"state": state, **more})
        except Exception:
            pass

    started = time.time()
    tell("thinking", heard=text)
    res = loop.route(text)
    speech = res.get("speech") or ""
    out = {
        "ok": not res.get("fault"),
        "heard_words": len(text.split()),
        "answer_words": len(speech.split()),
        "follow": bool(res.get("follow")),
        "window": int(res.get("window") or 0),
        "fault": res.get("fault"),
        "ignored": bool(res.get("ignored")),
        "answered_by": res.get("answered_by"),
        "seconds": round(time.time() - started, 2),
    }
    if show:
        out["answer"] = speech
    if speech:
        tell("speaking", heard=text, reply=speech)
        if speak:
            loop.say(speech, voice=res.get("voice"))
        else:
            pause(min(4.0, 0.5 + 0.05 * len(script.tokens(speech))))
    tell("idle")
    return out


def main(argv=None):
    args = list(sys.argv[1:] if argv is None else argv)
    speak = "--speak" in args
    show = "--show" in args
    words = [a for a in args if a not in ("--speak", "--show")]
    text = " ".join(words) if words else sys.stdin.readline()
    out = send(text, speak=speak, show=show)
    print(json.dumps(out))
    return 0 if out.get("ok") else 1


if __name__ == "__main__":
    sys.exit(main())
