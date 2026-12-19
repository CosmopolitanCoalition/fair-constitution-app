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
  inside a flow    every word: an option by name or number, yes, no, a short text, the names of
                   a ranking, and next, back, repeat, stop, skip, help, "show me", "start again".

THE NAMES OF THE GUIDES come from the node (GET assistant/flows), so a new guide of the node
needs no change here. They are read only for the loose words, and kept for flow_names_ttl_s.

The node answers with a closed token (carry). The loop holds it in memory only and sends it back
with the next words. It is the place in the flow. Nobody but the node can read it.

SEALED WORDS. Some steps take words that are secret: the order of a ballot. The node marks them:
  sealed   the NEXT words the person says are secret
  private  the words of THIS answer of the node are secret (it reads the order back)
The loop then writes no such words anywhere: not in its log, not in the state file, not on the
screen, not in the conversation history. It says them aloud to the person and that is all.

A box in satellite mode sends sound, not words, so it cannot send words here: on a satellite a
flow is run on a screen. The flow address is tried only on a box that writes the words down."""
import json
import re
import time
import urllib.error
import urllib.request

from . import failures
from .config import api_key, settings

# The place in the flow: the token of the node, when it came, and what the node said about the next words.
STATE = {"carry": None, "t": 0.0, "sealed": False, "wants": None, "flow": None}

LIST = re.compile(r"^(what can i (practice|practise|learn|try|rehearse)( here| now)?|what (guides|lessons|practices) (are there|do you have|can i (do|start|try))|(list|name|tell me|read me) (the |my |all the )?(guides|lessons|practices)|which (guides|lessons|practices) (are there|do you have)|what can you teach me)$")
RESUME = re.compile(r"^((continue|resume|go on with|carry on with|back to|pick up|open) (the |my )?(guide|practice|practise|lesson)( again)?|(continue|resume) where i (was|left off|stopped))$")
START = (
    (re.compile(r"^(?:lets |let us |i want to |i would like to |can i |help me )?(?:practice|practise|rehearse)(?: how to| to| how i)? (.+)$"), "practice"),
    (re.compile(r"^(?:teach me|show me how|learn|i want to learn|let me learn)(?: how)?(?: to)? (.+)$"), "practice"),
    (re.compile(r"^(?:start|open|begin|run|do) (?:the |a |an |my )?(.+?) (?:practice|practise|lesson)$"), "practice"),
    (re.compile(r"^(?:start|open|begin|run) (?:the |a |an |my )?(?:practice|practise|lesson) (?:for|of|on|to) (.+)$"), "practice"),
    (re.compile(r"^(?:start|open|begin|run) (?:the |a |an |my )?(.+?) (?:guide|flow)$"), "real"),
    (re.compile(r"^(?:start|open|begin|run) (?:the |a |an |my )?guide (?:for|to|on|of) (.+)$"), "real"),
    (re.compile(r"^(?:guide|walk|take) me through (.+)$"), "real"),
)
# Words a person also says for other things. They open a guide only when the rest is a whole name of a guide.
LOOSE = (
    (re.compile(r"^(?:how do i|how can i|how would i|how to) (.+)$"), "practice"),
    (re.compile(r"^(?:help me|can you help me|please help me)(?: to)? (.+)$"), "practice"),
)

# The names of the guides of the node, as said words, and when they came (GET assistant/flows).
NAMES = {"names": None, "t": 0.0}


def norm(text):
    """The words in lower case with no marks, as the node reads them (SpokenAnswers::norm)."""
    t = re.sub(r"[’']", "", (text or "").lower())
    return re.sub(r"\s+", " ", re.sub(r"[^a-z0-9 ]", " ", t)).strip()


def intent(text, names=None, now=None):
    """The words open a flow: {"kind": "list" | "resume" | "start", "name", "mode"}, or None.
    The node decides again with the same patterns; this only chooses the address. Loose words
    ("how do I ...") are a start only when the rest is a whole name of a guide of the node."""
    t = norm(text)
    if LIST.match(t):
        return {"kind": "list"}
    if RESUME.match(t):
        return {"kind": "resume"}
    for pattern, mode in START:
        m = pattern.match(t)
        if m and m.group(1).strip():
            return {"kind": "start", "name": m.group(1).strip(), "mode": mode}
    for pattern, mode in LOOSE:
        m = pattern.match(t)
        if m and m.group(1).strip() and names_a_guide(m.group(1).strip(), known_names(now) if names is None else names):
            return {"kind": "start", "name": m.group(1).strip(), "mode": mode, "loose": True}
    return None


def names_a_guide(name, names):
    """The words are a whole name of a guide, as the node reads them (SpokenIntents::resolve, exact)."""
    t = re.sub(r"^(a|an|the|my|how to|to) ", "", norm(name)).strip()
    return bool(t) and t in set(names or ())


def known_names(now=None, get=None):
    """The names of the guides of the node, read from the node and kept for a while. A node that does
    not answer gives none: the loose words then go to the assistant."""
    now = now if now is not None else time.time()
    cfg = settings()
    if NAMES["names"] is not None and now - NAMES["t"] < float(cfg.get("flow_names_ttl_s", 600)):
        return NAMES["names"]
    try:
        j = (get or _get)()
        names = sorted({norm(n) for f in (j.get("flows") or []) if isinstance(f, dict) for n in (f.get("names") or []) if isinstance(n, str) and norm(n)})
        NAMES.update(names=names, t=now)
    except Exception:
        # Try again after a minute, not on every word.
        NAMES.update(names=NAMES["names"] or [], t=now - float(cfg.get("flow_names_ttl_s", 600)) + 60)
    return NAMES["names"]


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
    STATE.update(carry=None, t=0.0, sealed=False, wants=None, flow=None)


def _get():
    url = settings()["api_url"].rsplit("/", 1)[0] + "/assistant/flows"
    req = urllib.request.Request(url, None, {"Authorization": "Bearer " + api_key(), "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=float(settings().get("flow_names_timeout_s", 5))) as r:
        return json.loads(r.read() or b"{}")


def _post(body):
    url = settings()["api_url"].rsplit("/", 1)[0] + "/assistant/flows"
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
        STATE.update(carry=carry, t=now if now is not None else time.time(), sealed=bool(j.get("sealed")), wants=j.get("wants"), flow=j.get("flow"))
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
