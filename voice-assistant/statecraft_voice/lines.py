"""The sentences the voice loop says by itself, in the language of the person.

The node holds them in its catalogue and serves them with the spoken words (GET assistant/flows,
"words": "say" and "clock", SpokenLexicon.php). flows.use_words puts them here. The English below is
said only when the node sent none: it was not reached yet, or it is an older node. A test on the node
(SpokenLoopLinesTest.php) checks that this list and the English catalogue are the same."""
from datetime import datetime

# name -> the English sentence. {name} marks a value.
ENGLISH = {
    "miss": "I did not catch that. Please say it again.",
    "time": "It is {time}.",
    "date": "Today is {weekday}, {month} {day}.",
    "dictate_start": "I am listening. Say end dictation when you are done.",
    "dictate_empty": "I heard nothing to write down.",
    "dictate_message": "It is in the message box.",
    "dictate_notes": "Saved to your scratch notes.",
    "dictate_failed": "I could not save that. It is still on the screen.",
    "learn_no_model": "This room speaker cannot learn voices. Its operator can install the speaker model.",
    "learn_no_node": "I could not reach Statecraft.",
    "learn_press": "First press Teach my voice on your settings page. Then ask me again.",
    "learn_say": "Please say: {phrase}",
    "learn_unheard": "I did not hear that well. Start again from your settings page.",
    "learn_failed": "I could not save your voice. Nothing was kept.",
    "learn_done": "Done.",
    "phrase_1": "The quick brown fox jumps over the lazy dog.",
    "phrase_2": "I would like a cup of tea and some toast.",
    "phrase_3": "Please turn on the lights in the kitchen.",
}

# What the node served: "say" is name -> sentence, "clock" is the names of the days and months.
SERVED = {"say": {}, "clock": {}}


def take(say, clock=None):
    """Keeps the sentences of one answer of the node. None empties them."""
    SERVED["say"] = {k: v for k, v in (say or {}).items() if isinstance(v, str) and v.strip()}
    SERVED["clock"] = clock if isinstance(clock, dict) else {}


def line(name, **values):
    """The sentence in the language of the person, with its {places} filled."""
    text = SERVED["say"].get(name) or ENGLISH.get(name, "")
    for k, v in values.items():
        text = text.replace("{" + k + "}", str(v))
    return text


def phrases():
    """The three sentences a person reads for a voice print."""
    return [line("phrase_%d" % n) for n in (1, 2, 3)]


def _names(key, count):
    names = SERVED["clock"].get(key)
    return names if isinstance(names, list) and len(names) == count and all(isinstance(n, str) and n for n in names) else None


def time_line(at=None):
    """"It is 7:05 P M." in English. A language that counts 24 hours says "19:05"."""
    at = at or datetime.now()
    clock = SERVED["clock"]
    if clock.get("hours") == 24:
        return line("time", time="%d:%02d" % (at.hour, at.minute))
    half = str(clock.get("pm") or "P M") if at.hour >= 12 else str(clock.get("am") or "A M")
    # Some languages have more than two parts of a day (Hindi, Bengali), and some say the part before the hour.
    parts = _names("halves", 24)
    half = parts[at.hour] if parts else half
    hour = "%d:%02d" % (at.hour % 12 or 12, at.minute)
    return line("time", time="%s %s" % ((half, hour) if clock.get("half_first") else (hour, half)))


def date_line(at=None):
    """"Today is Thursday, December 3." The names of the day and the month come from the node."""
    at = at or datetime.now()
    days = _names("days", 7) or ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"]
    months = _names("months", 12) or ["January", "February", "March", "April", "May", "June", "July", "August", "September",
                                      "October", "November", "December"]
    return line("date", weekday=days[at.weekday()], month=months[at.month - 1], day=at.day)
