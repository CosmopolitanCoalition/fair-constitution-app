"""Lane F29-W1: the guided flows by voice. A person runs a guided flow of the box with no screen:
the assistant says the step, the person answers, the assistant confirms and goes on.

The node decides everything (app/Services/Flows/Spoken/SpokenFlows.php): the words of the step,
what an answer means, and what may be done by voice. This file only knows WHICH words go to the
flow address of the node (assistant/flows) and not to the assistant (assistant/voice):

  outside a flow   words that open one:
                     "what can I practice", "list the guides"              (the list)
                     "practice a chamber vote", "teach me to vote"         (a practice run)
                     "start the hearing guide", "guide me through ..."     (a real run)
                     "continue the guide"                                  (the open run)
                     "how do I pair a screen", "help me make a routine"   (loose: a practice run,
                     only when the words after them are the whole name of a guide of the node)
                     "I want to vote", "vote on the referendum",           (a civic act: its real guide,
                     "endorse a candidate"                                  lane V1, the served list "acts")
                     "rank Maria first", "read my ballot"                  (the words of a ballot, the served
                                                                            list "ballot": the node opens the
                                                                            ballot guide at its ranking step)
  inside a flow    every word: an option by name or number, yes, no, a short text, the names of
                   a ranking, and next, back, repeat, stop, skip, help, "show me", "start again".

THE NAMES OF THE GUIDES AND THE SPOKEN WORDS come from the node (GET assistant/flows), so a new
guide of the node needs no change here. Lane F29-W4: the words that open a flow, the control
words, yes, no and the number words are the lists of the person's language in the catalogue of the
node (SpokenLexicon.php). This file holds no word list. Both are kept for flow_names_ttl_s.

The node answers with a closed token (carry). The loop holds it in memory only and sends it back
with the next words. It is the place in the flow. Nobody but the node can read it.

SEALED WORDS. Some steps take words that are secret: the order of a ballot. The node marks them:
  sealed   the NEXT words the person says are secret
  private  the words of THIS answer of the node are secret (it reads the order back)
The loop then writes no such words anywhere: not in its log, not in the state file, not on the
screen, not in the conversation history. It says them aloud to the person and that is all.

SHORT ANSWERS. Inside a flow that waits for an answer, short answers are the normal case: "yes",
"okay", "two", "next", a single name. short_answer() keeps the ones that fit what the step wants.
A sound written down as a word ("you", "um") fits nothing and is dropped as silence. A yes to an
act is decided by the node from its closed list (act_yes): anything else is asked again.

SILENCE. A step that gets no answer is asked again once (the "reprompt" sentence of the node).
The next silence parks the flow on this box ("parked"): the place stays on the node, and
"continue the guide" takes it up.

BALLOT WORDS (lane V1). "Rank Maria first" said outside a flow is a part of a ballot's order. The
loop treats such words as sealed before the node answers (hides): they go to the flow address only,
and they are in no log line, no screen update and no history.

PAGE WORDS (lane V1). "Press save", "go to the members tab", "what can I say here" are words for the
page in front (the served list "page"). They go to the assistant address, where the node acts on the
page. The loop only knows them, so an answer that repeats the names it just read out is kept
(page_word).

SATELLITE. A box in satellite mode sends sound, not words. The node writes the words down and runs
the same flow turn (SpokenSatellite.php). The satellite holds the token here, the same way, and
sends it with its sound (satellite.ask)."""
import json
import re
import time
import unicodedata
import urllib.error
import urllib.request

from . import failures, lines, script
from .config import api_key, settings

# The place in the flow: the token of the node, when it came, and what the node said about the next words.
STATE = {"carry": None, "t": 0.0, "sealed": False, "wants": None, "flow": None, "silent": 0}

# The names of the guides of the node, as said words, and when they came (GET assistant/flows).
NAMES = {"names": None, "t": 0.0}
# The spoken words of the person's language, compiled, and when they came (GET assistant/flows, "words").
WORDS = {"w": None, "t": 0.0}


# Two words that an apostrophe joins are two words: "l'agenda" is "l agenda". Every other apostrophe is inside
# one word ("don't", "c'è"). The same rule as SpokenLexicon::apart on the node.
APART = re.compile(r"(?:(?<=[bcdfghjklmnpqrstvwxz])|(?<=qu))['’ʼ](?=[aeiouhà-æè-öø-ÿœ][^\W\d_]|\d)")


def plain(text):
    """Lower case, every mark a space, and no apostrophe inside a word: the words only (SpokenLexicon::plain)."""
    t = re.sub(r"['’ʼ]", "", APART.sub(" ", script.letters(text).lower())).replace("i\u0307", "i")
    t = "".join(ch if unicodedata.category(ch)[0] in "LMN" else " " for ch in t)
    return re.sub(r"\s+", " ", t).strip()


def norm(text, w=None):
    """The words as the node reads them (SpokenAnswers::norm): plain, then "please" and "thanks" off."""
    t = plain(text)
    w = w if w is not None else WORDS["w"]
    if w:
        if w.get("lead"):
            t = w["lead"].sub("", t)
        if w.get("tail"):
            t = w["tail"].sub("", t)
        # In a script with no spaces the polite words touch the answer. Words that are a whole entry stay whole ("好的").
        for part in ("lead_joined", "tail_joined"):
            if w.get(part) and not is_entry(t, w):
                t = w[part].sub("", t)
    return t.strip()


def is_entry(t, w):
    """True when the plain words are a whole entry of a list of the guides (SpokenLexicon::isEntry)."""
    return any(_is(w, kind, t) for kind in ("yes", "no", "act_yes", "noise", "number", "list", "resume")) or any(p.match(t) for _, p in w.get("control", []))


def _re(src):
    try:
        return re.compile(src) if isinstance(src, str) and src else None
    except re.error:
        return None


def compile_words(served):
    """The words the node served, as patterns. None when the node sent none."""
    if not isinstance(served, dict):
        return None
    pairs = lambda items: [(p, str(m)) for p, m in ((_re(i[0]), i[1]) for i in (items or []) if isinstance(i, (list, tuple)) and len(i) == 2) if p is not None]
    control = served.get("control") if isinstance(served.get("control"), dict) else {}
    return {
        "language": str(served.get("language") or "en"),
        "list": _re(served.get("list")), "resume": _re(served.get("resume")),
        "start": pairs(served.get("start")), "loose": pairs(served.get("loose")),
        # Lane V1: the sentences of a civic act with the guide each opens, the words of a ballot, the words for a page.
        "acts": pairs(served.get("acts")), "ballot": pairs(served.get("ballot")), "page": pairs(served.get("page")),
        "control": [(k, p) for k, p in ((k, _re(v)) for k, v in control.items()) if p is not None],
        "yes": _re(served.get("yes")), "no": _re(served.get("no")), "act_yes": _re(served.get("act_yes")),
        "noise": _re(served.get("noise")), "number": _re(served.get("number")),
        "lead": _re(served.get("lead")), "tail": _re(served.get("tail")),
        "lead_joined": _re(served.get("lead_joined")), "tail_joined": _re(served.get("tail_joined")),
        # The small words after which a sentence goes on (listening.unfinished).
        "carry": _re(served.get("carry")),
        # The words the loop answers by itself: cancel, learn, dictate, dictate_end, time, date, workout.
        "loop": {k: p for k, p in ((k, _re(v)) for k, v in (served.get("loop") if isinstance(served.get("loop"), dict) else {}).items()) if p is not None},
        "say": {k: str(v) for k, v in (served.get("say") or {}).items() if isinstance(v, str)},
    }


# Lane reader-language: the languages the speech to text of the box (Whisper) hears, by the first part
# of the language code. The same list as WyomingSpeech::HEARS on the node.
HEARS = frozenset("""af am ar az be bg bn bs ca cs cy da de el en es et eu fa fi fr gl gu ha he hi hr hu hy id is it ja jv
ka kk km kn ko lo lt lv mk ml mn mr ms my ne nl no pa pl ps pt ro ru sd si sk sl so sq sr sv sw ta te tg th tk tl tr uk ur uz vi
yo zh""".split())


def speech_language(cfg=None, w=None):
    """The language sent to speech to text: the language of the person, as the node served it with
    the spoken words, when the engine hears it. The "language" setting of this box is the fallback
    only: before the node answered, and for a language the engine does not hear."""
    cfg = cfg if cfg is not None else settings()
    fallback = str(cfg.get("language") or "en")
    w = w if w is not None else WORDS["w"]
    served = str((w or {}).get("language") or "")
    if not served:
        return fallback
    code = re.split(r"[-_]", served)[0].lower()
    code = {"nb": "no", "nn": "no", "fil": "tl"}.get(code, code)
    return code if code in HEARS else fallback


def live_port(cfg=None, w=None):
    """The port of the streaming engine, or 0. The streaming engine hears one language: "live_language",
    or the "language" setting of the box when that is empty. A person with another language gets the
    larger engine, which hears their language."""
    cfg = cfg if cfg is not None else settings()
    port = int(cfg.get("live_port") or 0)
    return port if speech_language(cfg, w) == str(cfg.get("live_language") or cfg.get("language") or "en") else 0


def use_words(served, now=None):
    """Keeps the words the node served (also for tests)."""
    WORDS.update(w=compile_words(served), t=now if now is not None else time.time())
    lines.take((WORDS["w"] or {}).get("say"), served.get("clock") if isinstance(served, dict) else None)
    return WORDS["w"]


def lexicon(now=None, get=None):
    """The spoken words of the person's language, read from the node with the names of the guides."""
    now = now if now is not None else time.time()
    if WORDS["w"] is None or now - WORDS["t"] >= float(settings().get("flow_names_ttl_s", 600)):
        _refresh(now, get)
    return WORDS["w"]


def loop_word(kind, text, w=None):
    """True when the words are a whole entry of a list the loop reads by itself, in the person's language."""
    w = w if w is not None else WORDS["w"]
    p = ((w or {}).get("loop") or {}).get(kind)
    return bool(p and (p.match(plain(text)) or p.match(norm(text, w))))


def loop_end(kind, text, w=None):
    """The words before an entry of the list said at the end, or None when no entry stands there."""
    text = " ".join((text or "").split())
    for at in script.word_starts(text):
        tail = text[at:]
        if len(tail.split()) <= 8 and len(tail) <= 80 and loop_word(kind, tail, w):
            return text[:at].rstrip(" ,.;:،؛。、，；：।۔")
    return None


def english(w=None):
    """True when the person speaks English to this box, or the node has not said a language yet."""
    w = w if w is not None else WORDS["w"]
    return str((w or {}).get("language") or "en").split("-")[0].split("_")[0].lower() == "en"


def noise(text, w=None):
    """True for a word that is only a sound of speech in the person's language ("eh", "gracias")."""
    w = w if w is not None else WORDS["w"]
    return _is(w, "noise", plain(text))


def _is(w, kind, t):
    p = (w or {}).get(kind)
    return bool(p and p.match(t))


def control(text, w=None):
    """The control word of the words (next, back, repeat, stop, ...), or None."""
    w = w if w is not None else WORDS["w"]
    t = norm(text, w)
    for name, p in (w or {}).get("control", []):
        if p.match(t):
            return name
    return None


def intent(text, names=None, now=None):
    """The words open a flow: {"kind": "list" | "resume" | "start", "name", "mode"}, or None.
    The node decides again with the same words; this only chooses the address. Loose words
    ("how do I ...") are a start only when the rest is a whole name of a guide of the node.
    With no words from the node (it is not reached), nothing opens a flow here."""
    w = lexicon(now)
    if not w:
        return None
    t = norm(text, w)
    if _is(w, "list", t):
        return {"kind": "list"}
    if _is(w, "resume", t):
        return {"kind": "resume"}
    for pattern, mode in w["start"]:
        m = pattern.match(t)
        if m and m.group(1).strip():
            return {"kind": "start", "name": m.group(1).strip(), "mode": mode}
    for pattern, mode in w["loose"]:
        m = pattern.match(t)
        if m and m.group(1).strip() and names_a_guide(m.group(1).strip(), known_names(now) if names is None else names):
            return {"kind": "start", "name": m.group(1).strip(), "mode": mode, "loose": True}
    # Lane V1 (W-0993): a free sentence that asks for a civic act opens the real guide of that act.
    for pattern, flow in w["acts"]:
        if pattern.match(t):
            return {"kind": "act", "flow": flow, "mode": "real"}
    # Lane V1 (W-0962): the words of a ballot. The node opens the ballot guide at its ranking step.
    for pattern, kind in w["ballot"]:
        if pattern.match(t):
            return {"kind": "ballot", "word": kind}
    return None


def ballot_word(text):
    """The kind of ballot words these are ("rank", "read", "cast"), or None. Read from the words kept:
    it is asked while a person speaks, so it never waits for the node."""
    w = WORDS["w"]
    if not w:
        return None
    t = norm(text, w)
    for pattern, kind in w.get("ballot", []):
        if pattern.match(t):
            return kind
    return None


def page_word(text):
    """The kind of page words these are ("press", "tab", "set", "help", ...), or None."""
    w = WORDS["w"]
    if not w:
        return None
    t = norm(text, w)
    for pattern, kind in w.get("page", []):
        if pattern.match(t):
            return kind
    return None


def hides(text, now=None):
    """These words are written nowhere: the step is sealed, or the words are a part of a ballot's order."""
    return sealed(now) or ballot_word(text) == "rank"


def short_answer(text, now=None):
    """Lane F29-W4: a short answer to keep. A flow waits for an answer and the words fit what the
    step wants:
      yes      a yes, a no or a control word (the node decides an act by its closed list)
      option   a number, a yes, a no, a control word, or any word that is not a sound
      text     any word that is not a sound (a name), or a control word
      names    as text
      next     a control word, a yes or a no ("okay" goes on)
    A sound written down as a word ("you", "um") is kept only when it fits one of the lists.
    Outside a flow this is False: the loop keeps its own rule."""
    if not active(now):
        return False
    w = WORDS["w"]
    t = norm(text, w)
    if not t:
        return False
    wants = STATE.get("wants") or "next"
    listed = control(text, w) is not None or _is(w, "yes", t) or _is(w, "no", t)
    if not w:
        # No words from the node: digits and anything that is not one of the usual sounds.
        return t.isdigit() or t not in ("you", "um", "uh", "hmm", "thank you", "thanks", "bye")
    if wants in ("yes", "next", "back"):
        return listed
    if wants == "option" and _is(w, "number", t):
        return True
    return listed or not _is(w, "noise", t)


def sentence(name):
    """A sentence of the node the loop says by itself in a flow (reprompt, parked)."""
    w = WORDS["w"] or {}
    return (w.get("say") or {}).get(name) or FALLBACK.get(name, "")


# Said only when the node sent no sentence (it was not reached when the words were read).
FALLBACK = {"reprompt": "I am still here. Say your answer, or say repeat.",
            "parked": "I paused the guide. Your place is kept. Say continue the guide when you are ready."}


def silent(now=None):
    """A step got no answer. Returns "reprompt" the first time, then "park": the flow ends on this
    box and its place stays on the node."""
    STATE["silent"] = int(STATE.get("silent") or 0) + 1
    if STATE["silent"] <= 1:
        STATE["t"] = now if now is not None else time.time()
        return "reprompt"
    clear()
    return "park"


def names_a_guide(name, names):
    """The words are a whole name of a guide, as the node reads them (SpokenIntents::resolve, exact)."""
    t = re.sub(r"^(a|an|the|my|how to|to) ", "", norm(name)).strip()   # the same small words as SpokenIntents::resolve
    return bool(t) and t in set(names or ())


def known_names(now=None, get=None):
    """The names of the guides of the node, read from the node and kept for a while. A node that does
    not answer gives none: the loose words then go to the assistant."""
    now = now if now is not None else time.time()
    if NAMES["names"] is not None and now - NAMES["t"] < float(settings().get("flow_names_ttl_s", 600)):
        return NAMES["names"]
    _refresh(now, get)
    return NAMES["names"]


def _refresh(now, get=None):
    """One read of the node: the names of the guides and the spoken words. A failure keeps the words
    there were, and is tried again after a minute, not on every word."""
    ttl = float(settings().get("flow_names_ttl_s", 600))
    try:
        j = (get or _get)()
        names = sorted({plain(n) for f in (j.get("flows") or []) if isinstance(f, dict) for n in (f.get("names") or []) if isinstance(n, str) and plain(n)})
        NAMES.update(names=names, t=now)
        if isinstance(j.get("words"), dict):
            use_words(j["words"], now)
        else:
            WORDS["t"] = now
    except Exception:
        NAMES.update(names=NAMES["names"] or [], t=now - ttl + 60)
        WORDS["t"] = now - ttl + 60


def start():
    """Reads the names and the words once in the background, so the first request does not wait for them."""
    import threading
    threading.Thread(target=lambda: _refresh(time.time()), name="flow-words", daemon=True).start()


def active(now=None):
    """A flow is spoken now. It ends by itself after flow_idle_s with no words: the place stays on the node."""
    if not STATE["carry"]:
        return False
    if (now if now is not None else time.time()) - STATE["t"] > float(settings().get("flow_idle_s", 900)):
        clear()
        return False
    return True


def sealed(now=None):
    """The next words the person says are secret (a ballot's order). They are written nowhere."""
    return active(now) and bool(STATE["sealed"])


def takes(text, now=None):
    """These words go to the flow address of the node."""
    return active(now) or intent(text) is not None


def wait_s(cfg=None):
    """Seconds the microphone waits for an answer inside a flow. A person thinks about a step."""
    return float((cfg or settings()).get("flow_wait_s", 20))


def clear():
    STATE.update(carry=None, t=0.0, sealed=False, wants=None, flow=None, silent=0)


def carry(now=None):
    """The closed token of the open flow, or None. A satellite sends it with its sound."""
    return STATE["carry"] if active(now) else None


def flows_url():
    """The flow address of the node. api_url is the voice address (.../api/v1/assistant/voice); the flow
    address is its neighbour .../api/v1/assistant/flows (work row W-0867: the address had the word
    assistant twice, so a full box got no names and no words, and no guide opened by voice)."""
    return settings()["api_url"].rsplit("/", 1)[0] + "/flows"


def _get():
    url = flows_url()
    req = urllib.request.Request(url, None, {"Authorization": "Bearer " + api_key(), "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=float(settings().get("flow_names_timeout_s", 5))) as r:
        return json.loads(r.read() or b"{}")


def _post(body):
    url = flows_url()
    req = urllib.request.Request(url, json.dumps(body).encode(), {"Authorization": "Bearer " + api_key(), "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=float(settings().get("flow_timeout_s", 45))) as r:
        return json.loads(r.read() or b"{}")


def take(j, now=None):
    """Keeps the place the node answered. Returns the answer in the shape the loop plays (loop.answer_out),
    or None when the node passed: the words were not for a flow."""
    if not isinstance(j, dict) or j.get("mode") != "flow":
        clear()
        return None
    carry = j.get("carry") if j.get("active") else None
    if isinstance(carry, str) and carry:
        STATE.update(carry=carry, t=now if now is not None else time.time(), sealed=bool(j.get("sealed")), wants=j.get("wants"), flow=j.get("flow"), silent=0)
    else:
        clear()
    return {"speech": (j.get("speech") or "").strip(), "follow": bool(j.get("follow")) and bool(STATE["carry"]), "window": 0, "fault": None,
            "ignored": False, "confirm": None, "private": bool(j.get("private")), "flow": True}


def ask(text, post=None, now=None, log=None):
    """Sends the words to the flow address. Returns the answer to play, or None when the words go to the assistant.
    No word of the request or of the answer is logged here."""
    say = log or (lambda *a: None)
    body = {"message": text}
    if active(now):
        body["carry"] = STATE["carry"]
    try:
        j = (post or _post)(body)
    except urllib.error.HTTPError as e:
        say("flows: the node answered HTTP", e.code)
        if e.code in (404, 405):   # a node from before the spoken flows: the assistant answers
            clear()
            return None
        code = failures.for_http(e.code)
        return {"speech": failures.sentence(code), "follow": False, "window": 0, "fault": code, "ignored": False, "confirm": None, "private": False, "flow": True}
    except Exception as e:
        say("flows: the node is not reachable:", type(e).__name__)
        code = failures.for_exception(e)
        return {"speech": failures.sentence(code), "follow": False, "window": 0, "fault": code, "ignored": False, "confirm": None, "private": False, "flow": True}
    ans = take(j, now)
    if ans is not None:
        # The count of words only. Never the words.
        say("flows: %s, %d words%s" % (STATE["flow"] or j.get("flow") or "no flow", len(ans["speech"].split()), ", not shown" if ans["private"] else ""))
    return ans
