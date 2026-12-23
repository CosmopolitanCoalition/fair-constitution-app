"""Measures the changing phrase with the speech services of this box (work row W-0976).

  <venv>/bin/python phrase_check.py <path of voice-assistant> [count]

For each of `count` phrases the speech output of the box says the phrase, and speech to text writes it down.
Counted: how often the right phrase passes (a miss sends the person to the screen), and how often a recording of
an older phrase passes against a new phrase (it must be never). The voice is the synthetic voice of the box. No
recording of a person is used and no audio is kept.
"""
import array
import random
import sys
import time

sys.path.insert(0, sys.argv[1])
sys.path.insert(0, __file__.rsplit("/", 1)[0])
import challenge  # noqa: E402
from statecraft_voice import wyoming  # noqa: E402
from statecraft_voice.config import settings  # noqa: E402

RATE = 16000


def to_16k(pcm, fmt):
    r = int(fmt.get("rate", RATE))
    if r == RATE:
        return pcm
    a = array.array("h")
    a.frombytes(pcm[:len(pcm) // 2 * 2])
    n = int(len(a) * RATE / r)
    return array.array("h", (a[min(len(a) - 1, int(i * r / RATE))] for i in range(n))).tobytes()


def main():
    count = int(sys.argv[2]) if len(sys.argv) > 2 else 20
    rnd = random.Random(976)   # the same phrases each run
    cfg = settings()
    right = replay = no_answer = measured = 0
    heard_all, took = [], []
    for i in range(count):
        p = challenge.new(time.time(), pick=rnd.choice)
        heard = None
        for attempt in range(3):   # a box under load may give no answer in time: the phrase is tried again
            try:
                pcm, fmt = wyoming.synthesize(p["text"])
                t = time.time()
                heard = wyoming.transcribe(bytes(RATE) + to_16k(pcm, fmt) + bytes(RATE * 2), language=str(cfg.get("language") or "en"))
                took.append(time.time() - t)
                break
            except Exception as e:
                print("%2d  no answer of the speech services (%s), try %d" % (i + 1, type(e).__name__, attempt + 1), flush=True)
                no_answer += 1
        if heard is None:
            continue
        measured += 1
        ok = challenge.passes(dict(p, until=time.time() + 60), heard, time.time())
        right += 1 if ok else 0
        heard_all.append(heard)
        print("%2d  %-28s heard as %-34r %s  %.1f s" % (i + 1, p["text"], heard, "pass" if ok else "MISS", took[-1]), flush=True)
    # A recording of an older phrase, played against each new phrase.
    tries = 0
    for i in range(count):
        new = challenge.new(time.time(), pick=rnd.choice)
        for old in heard_all:
            tries += 1
            replay += 1 if challenge.passes(dict(new), old, time.time()) else 0
    print("RESULT right phrase passed %d of %d; a recording of an older phrase passed %d of %d; median speech to text %.1f s; calls with no answer %d"
          % (right, measured, replay, tries, sorted(took)[len(took) // 2] if took else 0.0, no_answer))


if __name__ == "__main__":
    main()
