"""The voices of one piece of meeting sound (work row W-1119).

A small service on this box. Statecraft sends it one short piece of the sound of a meeting device
(16 kHz, one channel, 16 bit) and gets back which parts of the piece belong to which voice:

  voices   one list of numbers for each voice of the piece, made by the speaker model of speaker.py
  parts    start and end in seconds, the place of the voice in that list, and the loudness in decibels

The service knows no names, keeps no sound and keeps no numbers: a piece is answered and forgotten.
Statecraft (app/Services/Transcripts/MeetingSpeakers.php) decides whose name a voice may get.

It speaks the message form of the other voice services of the box (wyoming.py): one JSON line, then
the sound. "describe" is answered with "info" and says whether the model is there.

  python -m statecraft_voice.meeting_voices --host 0.0.0.0 --port 10302

It listens for the app only: the compose file opens no port of the host.
"""
import argparse
import math
import socketserver
import sys
import threading
from array import array

from . import speaker
from .wyoming import _read, _send

RATE = 16000
FRAME = 480            # 30 ms
WINDOW_S = 1.6         # the sound one print is made from: the length the speaker model works on
HOP_S = 0.8
GAP_S = 0.45           # a shorter silence is inside a sentence
SHORT_S = 0.3          # a shorter sound is a knock or a click
VOICE_S = 1.2          # a voice heard for less time in the piece belongs to the nearest other one
PART_S = 0.8           # a shorter part goes to the part beside it: speech to text cannot read it alone
MAX_PARTS = 8
SAME = 0.72            # two prints this near are one voice
MAX_BYTES = 4 * 1024 * 1024


def levels(pcm):
    """The loudness (root mean square) of each frame of 30 ms."""
    samples = array("h")
    samples.frombytes(pcm[:len(pcm) - len(pcm) % 2])
    if sys.byteorder == "big":
        samples.byteswap()
    return [math.sqrt(sum(x * x for x in samples[i:i + FRAME]) / FRAME) for i in range(0, len(samples) - FRAME + 1, FRAME)]


def speech(loud):
    """The stretches of speech as (first frame, frame after the last)."""
    if not loud:
        return []
    order = sorted(loud)
    quiet, high = order[len(order) // 10], order[min(len(order) - 1, len(order) * 95 // 100)]
    limit = max(150.0, min(quiet * 3, high * 0.25))
    out, gap = [], int(GAP_S * RATE / FRAME)
    for i, level in enumerate(loud):
        if level < limit:
            continue
        if out and i - out[-1][1] <= gap:
            out[-1][1] = i + 1
        else:
            out.append([i, i + 1])
    short = SHORT_S * RATE / FRAME
    return [(a, b) for a, b in out if b - a >= short]


def near(a, b):
    """How near two prints are: 1 is the same direction."""
    size = math.sqrt(sum(x * x for x in a)) * math.sqrt(sum(x * x for x in b))
    return sum(x * y for x, y in zip(a, b)) / size if size > 0 else 0.0


def mean(vectors):
    out = [0.0] * len(vectors[0])
    for v in vectors:
        size = math.sqrt(sum(x * x for x in v)) or 1.0
        for i, x in enumerate(v):
            out[i] += x / size / len(vectors)
    return out


def groups(vectors, same=SAME):
    """Puts the prints of one voice together. Returns the group of each print. The two nearest groups are joined
    until none are near enough."""
    sets = [[i] for i in range(len(vectors))]
    means = [list(v) for v in vectors]
    while len(sets) > 1:
        best, pair = same, None
        for i in range(len(sets)):
            for j in range(i + 1, len(sets)):
                n = near(means[i], means[j])
                if n >= best:
                    best, pair = n, (i, j)
        if pair is None:
            break
        i, j = pair
        sets[i] += sets.pop(j)
        means.pop(j)
        means[i] = mean([vectors[k] for k in sets[i]])
    of = [0] * len(vectors)
    for g, members in enumerate(sets):
        for k in members:
            of[k] = g
    return of


def windows(stretches):
    """The sound of each print and the frames it stands for: (first, after, own first, own after)."""
    size, hop = int(WINDOW_S * RATE / FRAME), int(HOP_S * RATE / FRAME)
    out = []
    for a, b in stretches:
        starts = [a] if b - a <= size else list(range(a, b - size + 1, hop))
        if b - a > size and starts[-1] + size < b:
            starts.append(b - size)
        # A window stands for its middle. The change between two windows lies between their middles.
        cuts = [a] + [(s + t + size) // 2 for s, t in zip(starts, starts[1:])] + [b]
        out += [(s, min(b, s + size), cuts[i], cuts[i + 1]) for i, s in enumerate(starts)]
    return out


def split(pcm, embed, same=SAME):
    """{"voices": [numbers, ...], "parts": [{"start", "end", "voice", "level"}, ...]} of one piece."""
    loud = levels(pcm)
    seen, vectors = [], []
    for first, after, own, own_after in windows(speech(loud)):
        vector = embed(pcm[first * FRAME * 2:after * FRAME * 2])
        seen.append([own, own_after, None if vector is None else len(vectors)])
        if vector is not None:
            vectors.append(list(vector))
    if not vectors:
        return {"voices": [], "parts": []}
    of = groups(vectors, same)
    time = {}
    for own, own_after, v in seen:
        if v is not None:
            time[of[v]] = time.get(of[v], 0) + own_after - own
    centre = {g: mean([x for x, y in zip(vectors, of) if y == g]) for g in time}
    # A voice heard for a moment only is mostly the same voice with a noise in it.
    real = [g for g in time if time[g] * FRAME / RATE >= VOICE_S] or [max(time, key=time.get)]
    home = {g: g if g in real else max(real, key=lambda r: near(centre[r], centre[g])) for g in time}
    parts, last = [], None
    for own, own_after, v in seen:
        voice = home[of[v]] if v is not None else last
        last = voice
        parts.append([own, own_after, voice])
    for i in range(len(parts) - 1, -1, -1):    # a sound with no print before the first voice belongs to that voice
        if parts[i][2] is None:
            parts[i][2] = next(p[2] for p in parts[i:] if p[2] is not None)
    parts = join(snap(parts, loud))
    order = []
    for p in parts:
        if p[2] not in order:
            order.append(p[2])
    voices = [mean([vectors[k] for k in range(len(vectors)) if home[of[k]] == g]) for g in order]
    return {"voices": voices, "parts": [{
        "start": round(a * FRAME / RATE, 3), "end": round(b * FRAME / RATE, 3), "voice": order.index(g), "level": decibels(loud[a:b]),
    } for a, b, g in parts]}


def snap(parts, loud):
    """Moves a change of voice inside a stretch of speech to the quietest moment near it, so no word is cut."""
    reach = int(0.5 * RATE / FRAME)
    for left, right in zip(parts, parts[1:]):
        if left[2] != right[2] and left[1] == right[0]:
            a, b = max(left[0] + 1, left[1] - reach), min(right[1] - 1, right[0] + reach)
            if a < b:
                left[1] = right[0] = min(range(a, b), key=lambda i: loud[i])
    return parts


def join(parts):
    """Parts of one voice beside each other are one part. Very short parts go to the part beside them, and so do the shortest over the limit."""
    def merged(rows):
        out = []
        for a, b, g in rows:
            if out and out[-1][2] == g:
                out[-1][1] = b
            else:
                out.append([a, b, g])
        return out
    parts = merged(parts)
    while len(parts) > 1:
        short = min(range(len(parts)), key=lambda i: parts[i][1] - parts[i][0])
        if len(parts) <= MAX_PARTS and (parts[short][1] - parts[short][0]) * FRAME / RATE >= PART_S:
            break
        beside = short - 1 if short > 0 else 1
        parts[short][2] = parts[beside][2]
        parts = merged(parts)
    return parts


def decibels(loud):
    """The loudness of a part below the loudest possible sound, from its louder half: silence does not count."""
    top = sorted(loud)[len(loud) // 2:]
    level = math.sqrt(sum(x * x for x in top) / len(top)) if top else 0.0
    return int(round(20 * math.log10(max(level, 1.0) / 32768.0)))


_ONE = threading.Lock()   # the model answers one piece at a time


def answer(kind, data, pcm):
    """The answer to one message: (type, data)."""
    if kind == "describe":
        with _ONE:
            return "info", {"speakers": {"model": speaker.model_name(), "ready": speaker.encoder() is not None}}
    if kind != "voices":
        return "error", {"text": "This service answers describe and voices."}
    if (data.get("rate"), data.get("width"), data.get("channels")) != (RATE, 2, 1):
        return "error", {"text": "Send 16 kHz sound with one channel and 16 bit."}
    with _ONE:
        if speaker.encoder() is None:
            return "error", {"text": "This box has no speaker model."}
        return "voices", dict(split(pcm, speaker.embed, float(data.get("same") or SAME)), model=speaker.model_name())


class Handler(socketserver.StreamRequestHandler):
    timeout = 60

    def handle(self):
        while True:
            try:
                kind, data, pcm = _read(Capped(self.rfile))
                if kind is None:
                    return
                _send(self.connection, *answer(kind, data, pcm))
            except (OSError, ValueError):
                return   # the other side left, or sent something this service does not read


class Capped:
    """Reads no message longer than a piece of a meeting can be."""

    def __init__(self, f):
        self.f = f

    def readline(self):
        return self.f.readline(65536)

    def read(self, n):
        if not 0 <= int(n) <= MAX_BYTES:
            raise ValueError("too long")
        return self.f.read(int(n))


class Server(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--host", default="127.0.0.1")
    p.add_argument("--port", type=int, default=10302)
    a = p.parse_args()
    print("speaker model:", speaker.model_name() or "not installed", flush=True)
    with Server((a.host, a.port), Handler) as server:
        server.serve_forever()


if __name__ == "__main__":
    main()
