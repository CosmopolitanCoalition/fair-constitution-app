"""The change lab of the node, run on the host for the node (work row W-0553).

The node runs in a container. The lab works on a copy of the code on the host and deploys to the live
tree on the host, so its program (host-admin/box_admin.py lab tree-...) must run in the host account.
The node asks this service to run one lab verb.

What the node sends is one verb from a fixed list, the values of that verb, the text for standard
input (the diff of tree-apply, the request of tree-agent), a time limit and an output limit. It never
sends a command or a folder. This service checks every value again, builds the command line itself
and starts box_admin.py of this repository with the Python that runs this service. No shell reads
anything.

The owner allows this at the box, one time:

    python3 host-admin/box_admin.py lab bridge-on

That writes "bridge": true in lab.json in the state folder of box_admin (BOX_ADMIN_STATE, default
~/.local/state/statecraft-admin). This service reads the file on every call, so a change needs no
restart. `lab bridge-off` takes it away. With the bridge off every call is refused with "lab-off".

box_admin.py keeps its own rules for every verb: the paths a change may never touch, the backup
before a deploy, the hash of the approved diff and the rollback. This service adds none and removes
none. One lab verb runs at a time: a second call while one runs gets "busy". The exception is
tree-status: the open page reads it every few seconds and it changes nothing, so it never holds up a
deploy or a rollback, and it answers while one runs.
"""
import json
import os
import re
import sys
import threading

import host_agent   # the runner: a time limit, an output limit, no shell

REPO = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))

CHANGE_ID = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")
HEX64 = re.compile(r"^[0-9a-f]{64}$")
TEST_FILE = re.compile(r"^tests/[A-Za-z0-9_/]+Test\.php$")
DIGITS = re.compile(r"^[0-9]{1,7}$")

VERBS = ("tree-status", "tree-open", "tree-diff", "tree-check", "tree-agent", "tree-apply", "tree-rollback")
TESTS_MAX = 50
SECONDS_MIN, SECONDS_MAX = 5, 7200
BYTES_MIN, BYTES_MAX = 4096, 16 * 1024 * 1024
INPUT_MAX = 4 * 1024 * 1024

_LOCK = threading.Lock()


def program():
    """The lab program of this repository. Tests point BOX_ADMIN_PROGRAM at a stand-in."""
    return os.environ.get("BOX_ADMIN_PROGRAM") or os.path.join(REPO, "host-admin", "box_admin.py")


def allowed():
    """True when the owner allowed the lab bridge at the box (lab.json, "bridge": true)."""
    try:
        with open(os.path.join(host_agent.state_dir(), "lab.json"), encoding="utf-8") as f:
            d = json.load(f)
    except (OSError, ValueError):
        return False
    return isinstance(d, dict) and d.get("bridge") is True


def arguments(verb, args):
    """The arguments of one verb after the check, or None when a value is not allowed."""
    if not isinstance(args, list) or not all(isinstance(a, str) for a in args):
        return None
    if verb in ("tree-status", "tree-open", "tree-diff"):
        return [] if args == [] else None
    if verb == "tree-check":
        return list(args) if len(args) <= TESTS_MAX and all(TEST_FILE.match(a) and ".." not in a for a in args) else None
    if verb == "tree-agent":
        ok = len(args) == 4 and args[0] == "--seconds" and DIGITS.match(args[1]) and args[2] == "--bytes" and DIGITS.match(args[3])
        return list(args) if ok else None
    if verb == "tree-apply":
        ok = len(args) == 3 and CHANGE_ID.match(args[0]) and args[1] == "--hash" and HEX64.match(args[2])
        return list(args) if ok else None
    if verb == "tree-rollback":
        return list(args) if len(args) == 1 and CHANGE_ID.match(args[0]) else None
    return None


def environment():
    env = host_agent.environment(sys.executable or "/usr/bin/python3")
    # box_admin keeps its state where the owner pointed it. Docker needs its own address when the owner set one.
    for name in ("BOX_ADMIN_STATE", "DOCKER_HOST", "COMPOSE_PROJECT_NAME", "COMPOSE_FILE"):
        if name in os.environ:
            env[name] = os.environ[name]
    return env


def handle(body):
    """One call of the node: {"verb": "...", "args": [...], "input": "...", "seconds": N, "max_bytes": M}.
    Returns (status, answer). The answer of a run has the shape of host_agent.run."""
    if not isinstance(body, dict) or body.get("verb") not in VERBS:
        return 400, {"error": "verb", "reason": "bad-verb"}
    args = arguments(body["verb"], body.get("args", []))
    if args is None:
        return 400, {"error": "args", "reason": "bad-args"}
    text = body.get("input", "")
    if not isinstance(text, str) or len(text) > INPUT_MAX:
        return 400, {"error": "input", "reason": "bad-input"}
    try:
        seconds = max(SECONDS_MIN, min(int(body.get("seconds", 120)), SECONDS_MAX))
        nbytes = max(BYTES_MIN, min(int(body.get("max_bytes", 65536)), BYTES_MAX))
    except (TypeError, ValueError):
        return 400, {"error": "limits", "reason": "bad-limits"}
    if not allowed():
        return 409, {"error": "The owner has not allowed the lab on this box.", "reason": "lab-off"}
    script = program()
    if not os.path.isfile(script):
        return 409, {"error": "The lab program is not on this box.", "reason": "no-program"}
    alone = body["verb"] != "tree-status"
    if alone and not _LOCK.acquire(blocking=False):
        return 429, {"error": "The lab already runs another step.", "reason": "busy"}
    try:
        out = host_agent.run([sys.executable or "python3", script, "lab", body["verb"]] + args, REPO, text, seconds, nbytes, environment())
    finally:
        if alone:
            _LOCK.release()
    # The service log names the verb and how it ended. It never holds the diff, the request or the output.
    print("lab %s: exit %s, timed out %s, cut %s" % (body["verb"], out["exit"], out["timed_out"], out["cut"]), flush=True)
    return 200, out
