"""Records voice samples of the people of one household for the speaker bench (work row W-0976).

  python record_samples.py record --out FOLDER --name anna     one person reads the phrases; about two minutes
  python record_samples.py list   --out FOLDER                 the people and the number of clips of each
  python record_samples.py delete --out FOLDER                 every recording is removed

The recordings stay in FOLDER on this box, in a folder only this account can read. They are for the bench only.
Nothing is sent anywhere. Delete them after the bench (household.sh does it). Each person must agree first: the
program asks and stops on any answer but "yes".

The microphone is the default source of PipeWire (pw-record). The program does not change the mute state.
"""
import argparse
import os
import re
import shutil
import subprocess
import sys

RATE = 16000
SECONDS = 6          # the bench needs clips of 4.2 s or more
MARK = ".statecraft-speaker-samples"   # delete removes only a folder this program made
PHRASES = [
    "The quick brown fox jumps over the lazy dog near the river bank.",
    "I would like a cup of tea and some toast with butter, please.",
    "Please turn on the lights in the kitchen and in the hallway.",
    "On Saturday morning we walk to the market and buy fresh bread.",
    "The weather today is cloudy, with some rain in the afternoon.",
    "My favourite colour is green, and my favourite number is seven.",
    "Yes, I confirm my choice, and I want the display to record it.",
    "Open the calendar and show me the plans for the next week.",
    "The children play in the garden until the sun goes down.",
    "Read the shopping list to me and add two bottles of milk.",
    "We travel by train to the coast and come back on Sunday evening.",
    "Set a timer for ten minutes and tell me when it ends.",
    "The library closes at eight, so we must leave the house at seven.",
]

RUN = subprocess.run   # a test puts a fake here


def person_name(value):
    """A folder name: letters, digits, - and _ only."""
    if not re.match(r"^[A-Za-z0-9_-]{1,40}$", value or ""):
        raise SystemExit("The name may hold letters, digits, - and _ only.")
    return value


def clip_command(path, seconds=SECONDS):
    """The fixed argument list of one recording. No shell runs."""
    return ["timeout", "--signal=INT", str(int(seconds)), "pw-record", "--rate", str(RATE), "--channels", "1", "--format", "s16", path]


def record(out, name, ask=input, show=print):
    name = person_name(name)
    show("These recordings of your voice stay on this box. They are used for one test of speaker recognition and are deleted after it.")
    if ask("Do you agree? Type yes: ").strip().lower() != "yes":
        show("Nothing was recorded.")
        return 0
    os.makedirs(out, mode=0o700, exist_ok=True)
    os.chmod(out, 0o700)
    open(os.path.join(out, MARK), "a").close()
    folder = os.path.join(out, name)
    os.makedirs(folder, mode=0o700, exist_ok=True)
    done = 0
    for i, phrase in enumerate(PHRASES):
        path = os.path.join(folder, "%02d.wav" % i)
        if os.path.exists(path) and os.path.getsize(path) > RATE * 2 * 4:
            done += 1
            continue   # a run that stopped goes on at the first phrase that is not recorded
        ask("Phrase %d of %d. Press Enter, then read aloud: %s " % (i + 1, len(PHRASES), phrase))
        RUN(clip_command(path), check=False)
        done += 1 if os.path.exists(path) else 0
    show("%d of %d phrases are recorded for %s." % (done, len(PHRASES), name))
    return done


def listing(out):
    rows = {}
    if os.path.isdir(out):
        for d in sorted(os.listdir(out)):
            p = os.path.join(out, d)
            if os.path.isdir(p):
                rows[d] = len([f for f in os.listdir(p) if f.endswith(".wav")])
    return rows


def delete(out, show=print):
    if not os.path.exists(os.path.join(out, MARK)):
        show("That folder was not made by this program. Nothing was removed.")
        return False
    shutil.rmtree(out)
    show("Every recording is removed.")
    return True


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("step", choices=["record", "list", "delete"])
    ap.add_argument("--out", required=True)
    ap.add_argument("--name")
    a = ap.parse_args()
    if a.step == "record":
        record(a.out, a.name or sys.exit("give --name"))
    elif a.step == "list":
        for name, n in listing(a.out).items():
            print(name, n)
    else:
        delete(a.out)


if __name__ == "__main__":
    main()
