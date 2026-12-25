"""When a spoken request ends.

A request ends on a real pause, not on a short breath inside a long sentence. A pause of
silence_ms ends it. When the words heard so far stop on a word that needs more ("and", "the",
"to", a comma), the loop waits the longer mid_sentence_ms. The whole request never runs past
listen_max_s. All three limits come from the settings (config.py). Nothing here needs a
graphics card: it reads only the times and the words already written down."""
import re

# Words after which a sentence is not finished yet.
CARRY = {
    "and", "or", "but", "so", "because", "then", "if", "when", "while", "until", "unless", "than",
    "the", "a", "an", "my", "your", "our", "their", "his", "her", "its", "this", "that", "these", "those", "some",
    "to", "of", "for", "with", "in", "on", "at", "from", "about", "into", "by", "like", "after", "before",
    "is", "are", "was", "were", "be", "i", "we", "you", "it", "please", "um", "uh", "also",
}


def unfinished(words, carry=None):
    """True when the words so far stop where a sentence goes on. carry is the pattern of the small words
    of the person's language, as the node served it (list loop_carry), or None: the words above."""
    t = (words or "").strip()
    if not t:
        return False
    if t.endswith(("...", "…", ",", "-", "،", "、", "，", "؛")):
        return True
    if t[-1] in ".?!。？！؟।॥۔｡":
        return False
    if carry is not None:
        return bool(carry.search(t.lower()))
    w = re.findall(r"[a-z']+", t.lower())
    return bool(w) and w[-1] in CARRY


def pause_needed(words, cfg, carry=None):
    """Seconds of quiet that end the request after these words."""
    base = int(cfg["silence_ms"]) / 1000.0
    if unfinished(words, carry):
        return max(base, int(cfg["mid_sentence_ms"]) / 1000.0)
    return base


def ended(quiet_s, total_s, words, cfg, max_s=None, carry=None):
    """'limit' when the request ran out of time, 'pause' on a real pause, else None: keep listening."""
    if total_s >= float(max_s or cfg["listen_max_s"]):
        return "limit"
    if quiet_s >= pause_needed(words, cfg, carry):
        return "pause"
    return None
