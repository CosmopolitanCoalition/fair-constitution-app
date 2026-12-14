"""Makes the short sounds of the voice loop (W-0731).

  python voice-assistant/tools/make_sounds.py            writes voice-assistant/sounds/*.wav
  python voice-assistant/tools/make_sounds.py <folder>   writes them to another folder

Each sound is a few sine tones with a soft start and a soft end, made here in code. Nothing is
copied from a recording. The same script always writes the same bytes, so a test can check that
the committed files came from this script. Only the Python standard library is used.

The sounds:
  wake             the wake word was heard: the microphone is open
  acknowledge      the request was taken, or a stop word was heard
  done             a device, media or screen action worked
  error            something failed: one plain sentence follows
  notice           something needs attention: a sentence follows
  dictation_start  dictation begins
  dictation_end    dictation ends
"""
import math
import os
import struct
import sys
import wave

RATE = 22050
PEAK = 0.45          # share of full scale, so the sounds are never louder than speech
FADE_S = 0.008       # soft start and soft end of each tone, so no tone clicks

HERE = os.path.dirname(os.path.abspath(__file__))
SOUNDS = os.path.join(os.path.dirname(HERE), "sounds")

# Each sound is a list of parts. A part is (start Hz, end Hz, seconds); start Hz 0 is a pause.
# A part whose start and end differ glides between them.
SHAPES = {
    "wake": [(1047, 1047, 0.07), (1319, 1319, 0.11)],
    "acknowledge": [(880, 880, 0.08)],
    "done": [(660, 660, 0.07), (0, 0, 0.02), (990, 990, 0.09)],
    "error": [(440, 440, 0.13), (0, 0, 0.03), (330, 330, 0.18)],
    "notice": [(988, 988, 0.07), (0, 0, 0.05), (988, 988, 0.07)],
    "dictation_start": [(520, 1040, 0.16)],
    "dictation_end": [(1040, 520, 0.16)],
}

NAMES = tuple(SHAPES)


def samples(name):
    """The 16-bit samples of one sound, as a list of ints."""
    out = []
    for f0, f1, secs in SHAPES[name]:
        n = int(round(secs * RATE))
        fade = max(1, int(FADE_S * RATE))
        phase = 0.0
        for i in range(n):
            if f0 == 0:
                out.append(0)
                continue
            f = f0 + (f1 - f0) * (i / float(max(1, n - 1)))
            phase += 2.0 * math.pi * f / RATE
            env = min(1.0, i / float(fade), (n - 1 - i) / float(fade))
            # A quiet octave above gives the tone a softer, rounder sound than a bare sine.
            v = math.sin(phase) + 0.25 * math.sin(2.0 * phase)
            out.append(int(round(max(-1.0, min(1.0, v / 1.25 * PEAK * env)) * 32767)))
    return out


def wav_bytes(name):
    """The whole WAV file of one sound, made in memory."""
    import io
    buf = io.BytesIO()
    w = wave.open(buf, "wb")
    w.setnchannels(1)
    w.setsampwidth(2)
    w.setframerate(RATE)
    w.writeframes(b"".join(struct.pack("<h", s) for s in samples(name)))
    w.close()
    return buf.getvalue()


def write_all(folder=SOUNDS):
    os.makedirs(folder, exist_ok=True)
    written = []
    for name in NAMES:
        path = os.path.join(folder, name + ".wav")
        with open(path, "wb") as f:
            f.write(wav_bytes(name))
        written.append(path)
    return written


if __name__ == "__main__":
    for p in write_all(sys.argv[1] if len(sys.argv) > 1 else SOUNDS):
        print("wrote", p)
