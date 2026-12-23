"""A changing phrase against a played-back recording (work row W-0976). A design aid for the bench. It is not wired
into the display: who may confirm an act by voice is unchanged.

The box says three words that change each time. The person repeats them. Speech to text writes the answer down. The
answer passes only when it holds the three words in order and comes inside the time limit. A recording of the person
made earlier holds other words, so it does not pass. A phrase is used once.

Limits (they are stated in the report): this does not stop a live copy of the voice made by a machine that hears the
phrase, and it does not stop a person who relays the phrase to the owner of the voice.
"""
import re
import secrets

# Words that speech to text writes the same way each time: no pair that sounds alike.
NUMBERS = ["two", "three", "four", "five", "six", "seven", "nine", "ten", "eleven", "twelve"]
COLOURS = ["red", "green", "blue", "yellow", "orange", "purple", "silver", "golden"]
THINGS = ["tigers", "bridges", "candles", "gardens", "hammers", "islands", "jackets", "kitchens", "ladders", "mountains",
          "pencils", "rivers", "sandwiches", "tables", "umbrellas", "windows"]
DIGITS = {"2": "two", "3": "three", "4": "four", "5": "five", "6": "six", "7": "seven", "9": "nine", "10": "ten", "11": "eleven", "12": "twelve"}
SPELLINGS = {"gold": "golden"}
VALID_S = 20.0


def count():
    """How many different phrases there are."""
    return len(NUMBERS) * len(COLOURS) * len(THINGS)


def new(now, pick=secrets.choice):
    """One phrase, for one use: {"words": [...], "text": "seven green tigers", "until": time}."""
    words = [pick(NUMBERS), pick(COLOURS), pick(THINGS)]
    return {"words": words, "text": " ".join(words), "until": now + VALID_S, "used": False}


def heard_words(text):
    out = []
    for w in re.findall(r"[a-z0-9]+", (text or "").lower()):
        w = DIGITS.get(w, w)
        out.append(SPELLINGS.get(w, w))
    return out


def passes(phrase, heard, now):
    """True once: the answer holds the three words in order, next to each other, inside the time limit."""
    if phrase.get("used") or now > phrase["until"]:
        return False
    phrase["used"] = True
    got, want = heard_words(heard), [SPELLINGS.get(w, w) for w in phrase["words"]]
    return any(got[i:i + len(want)] == want for i in range(len(got) - len(want) + 1))
