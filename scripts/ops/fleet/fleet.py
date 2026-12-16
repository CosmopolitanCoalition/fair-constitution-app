#!/usr/bin/env python3
"""Fleet control from the desk (W-0795, lane fleet).

One command on the development machine reads or updates every box in a list. It prints one line per
box: the state, the version (or the commit), the health and the elapsed time.

  python scripts/ops/fleet/fleet.py state
  python scripts/ops/fleet/fleet.py update
  python scripts/ops/fleet/fleet.py update --only voyager --fail-box voyager --fail-step migrate
  python scripts/ops/fleet/fleet.py update --mode release --tag v2027.1.0

The box list is an untracked file, by default scripts/ops/control/boxes.tsv. One box per line, four
columns separated by tabs: name, ssh alias, app folder, branch. Lines that start with # are skipped.
See boxes.example.tsv. Box addresses are never in this repository: the ssh alias is resolved by the
desk's own ssh config, which also holds the key.

update (the default git mode) sends box_update.sh from this desk to each box over ssh and runs it in
the box's app folder with "--to <branch>". The script asks nothing. A failed step rolls the box back
to its former commit. The desk's copy of the script is always the one that runs, so a box does not
need it in its own code first.

update --mode release --tag vX calls the start verb of device-control/node_update.py on each box (the
release update of W-0650, which needs RELEASE.json in the tag) and polls its state until the run ends.

--fail-box NAME --fail-step STEP is the proof switch: that one box gets BOX_UPDATE_FAIL_STEP=STEP, so
the named step fails on purpose and the box rolls back. The other boxes update normally.

Boxes run in parallel. The width comes from the desk's cores (one lane per core, never more lanes
than boxes). FLEET_WIDTH or --width overrides it. One box's failure never stops the others.

Exit code: 0 when every box is healthy and updated, unchanged or read; 1 otherwise; 2 for a usage
error. Each box's progress lines are kept in scripts/ops/control/fleet-logs/<name>.log (untracked).
"""
import argparse
import concurrent.futures
import json
import os
import re
import shlex
import subprocess
import sys
import threading
import time

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.realpath(os.path.join(HERE, "..", "..", ".."))
CONTROL = os.path.join(REPO, "scripts", "ops", "control")
DEFAULT_LIST = os.path.join(CONTROL, "boxes.tsv")
DEFAULT_LOGS = os.path.join(CONTROL, "fleet-logs")
SCRIPT = os.path.join(HERE, "box_update.sh")

NAME = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$")
ALIAS = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$")
BRANCH = re.compile(r"^(?!-)(?!.*\.\.)[A-Za-z0-9._/-]{1,100}$")
FOLDER = re.compile(r"^(~/|/)[A-Za-z0-9._/ -]{0,200}$")
TAG = re.compile(r"^v[0-9][0-9A-Za-z.-]{0,39}$")
STEP = re.compile(r"^[a-z_]{1,40}$")
GOOD_STATES = ("updated", "unchanged", "state")
RELEASE_STATE = {"done": "updated", "rolled_back": "rolled_back", "failed": "failed"}

# Runs on the box with "python3 - <verb> [tag]" in the app folder. It calls node_update.handle
# and prints its answer as one JSON line. node_update finds the app folder from its own place.
RELEASE_PY = r"""
import json, sys
sys.path.insert(0, "device-control")
import node_update as n
if sys.argv[1] == "start":
    code, body = n.handle({"verb": "start", "kind": "update", "tag": sys.argv[2]})
else:
    code, body = n.handle({"verb": "state"})
print(json.dumps({"code": code, "body": body}))
"""


class BoxListError(Exception):
    pass


def read_boxes(path):
    """The boxes of the list file. Raises BoxListError with the line number for a bad line."""
    if not os.path.isfile(path):
        raise BoxListError("The box list %s does not exist. Copy boxes.example.tsv there and fill it in." % path)
    boxes, names = [], set()
    with open(path, encoding="utf-8") as f:
        for i, raw in enumerate(f, 1):
            line = raw.rstrip("\r\n")
            if not line.strip() or line.lstrip().startswith("#"):
                continue
            cols = [c.strip() for c in line.split("\t")]
            if len(cols) != 4:
                raise BoxListError("Line %d: four columns separated by tabs are needed (name, ssh alias, app folder, branch)." % i)
            name, alias, folder, branch = cols
            if not NAME.match(name):
                raise BoxListError("Line %d: the name is not plain." % i)
            if not ALIAS.match(alias):
                raise BoxListError("Line %d: the ssh alias is not plain. Use an alias from your ssh config, not an address with a user." % i)
            if not FOLDER.match(folder) or ".." in folder.split("/"):
                raise BoxListError("Line %d: the app folder must be a plain absolute path or start with ~/." % i)
            if not BRANCH.match(branch):
                raise BoxListError("Line %d: the branch is not plain." % i)
            if name in names:
                raise BoxListError("Line %d: the name %s is used twice." % (i, name))
            names.add(name)
            boxes.append({"name": name, "alias": alias, "folder": folder, "branch": branch})
    return boxes


def quote_folder(folder):
    """A shell word for the folder. ~/ stays the home folder of the box account."""
    if folder.startswith("~/"):
        rest = folder[2:]
        return '"$HOME"/' + shlex.quote(rest) if rest else '"$HOME"'
    return shlex.quote(folder)


def script_command(box, args, env=None):
    """The remote command: the script comes on standard input, is kept in a temporary file, then runs."""
    env_words = " ".join("%s=%s" % (k, shlex.quote(v)) for k, v in sorted((env or {}).items()))
    run = ("env %s bash \"$t\"" % env_words) if env_words else "bash \"$t\""
    return ('cd %s && t="$(mktemp)" && cat > "$t" && %s %s; rc=$?; rm -f "$t"; exit $rc'
            % (quote_folder(box["folder"]), run, " ".join(shlex.quote(a) for a in args)))


def ssh_runner(alias, command, stdin=b"", timeout=None):
    """The real runner: ssh with the alias only. The desk's ssh config holds the address and the key."""
    try:
        p = subprocess.run(["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=30", alias, command],
                           input=stdin, capture_output=True, timeout=timeout)
    except subprocess.TimeoutExpired:
        return 124, "", "The box did not finish in time."
    except OSError as e:
        return 127, "", "ssh could not start: %s" % e
    return p.returncode, p.stdout.decode("utf-8", "replace"), p.stderr.decode("utf-8", "replace")


def last_json(text):
    for line in reversed((text or "").strip().splitlines()):
        line = line.strip()
        if line.startswith("{"):
            try:
                v = json.loads(line)
                return v if isinstance(v, dict) else None
            except ValueError:
                return None
    return None


def blank(box, state, step, note=""):
    return {"box": box["name"], "from": "", "to": "", "state": state, "version": "", "commit": "",
            "healthy": False, "seconds": 0, "step": step, "note": note}


def from_script(box, rc, out, err, step):
    r = last_json(out)
    if r is None:
        tail = (err or out or "").strip().splitlines()[-1:] or ["no output"]
        return blank(box, "unreachable" if rc == 255 else "error", step, tail[0][:200])
    r["box"] = box["name"]
    r["healthy"] = r.get("healthy") is True
    return r


def box_state(runner, box, script, timeout=None):
    rc, out, err = runner(box["alias"], script_command(box, ["--state", "--box", box["name"]]), script, timeout)
    return from_script(box, rc, out, err, "state"), err


def box_update(runner, box, script, fail_step=None, timeout=None):
    env = {"BOX_UPDATE_FAIL_STEP": fail_step} if fail_step else None
    rc, out, err = runner(box["alias"], script_command(box, ["--to", box["branch"], "--box", box["name"]], env), script, timeout)
    return from_script(box, rc, out, err, "update"), err


def release_call(runner, box, args, timeout):
    cmd = "cd %s && python3 - %s" % (quote_folder(box["folder"]), " ".join(shlex.quote(a) for a in args))
    rc, out, err = runner(box["alias"], cmd, RELEASE_PY.encode("utf-8"), timeout)
    return last_json(out), err


def box_release(runner, box, script, tag, poll_seconds, wait_seconds, sleep=time.sleep, clock=time.monotonic, timeout=None):
    """Starts the release update of node_update.py on the box and polls its state until the run ends."""
    log = []
    answer, err = release_call(runner, box, ["start", tag], timeout)
    log.append(err)
    body = (answer or {}).get("body") or {}
    run_id = body.get("run_id")
    if not answer or answer.get("code") != 202 or not run_id:
        r = blank(box, "refused", "start", str(body.get("error") or err.strip()[-200:] or "no answer"))
        st, e2 = box_state(runner, box, script, timeout)
        r.update({k: st.get(k) for k in ("version", "commit", "healthy")})
        return r, "\n".join(log + [e2])
    started, run = clock(), {}
    while clock() - started < wait_seconds:
        sleep(poll_seconds)
        answer, err = release_call(runner, box, ["state"], timeout)
        run = ((answer or {}).get("body") or {}).get("state") or {}
        if run.get("run_id") == run_id and run.get("status") in RELEASE_STATE:
            break
    else:
        run = {"status": "timeout"}
    steps = run.get("steps") or []
    r = blank(box, RELEASE_STATE.get(run.get("status"), "timeout"), (steps[-1].get("name") if steps and isinstance(steps[-1], dict) else "") or "release")
    r["from"] = (run.get("from") or {}).get("commit") or ""
    r["to"] = (run.get("to") or {}).get("commit") or ""
    if run.get("error"):
        r["note"] = str(run["error"])[:200]
    st, e2 = box_state(runner, box, script, timeout)
    r.update({k: st.get(k) for k in ("version", "commit", "healthy")})
    return r, "\n".join(log + [e2])


def lane_width(n_boxes, asked=None):
    """One lane per desk core, never more lanes than boxes. --width or FLEET_WIDTH overrides."""
    if asked is None:
        env = os.environ.get("FLEET_WIDTH", "").strip()
        asked = int(env) if env.isdigit() else None
    width = asked if asked and asked > 0 else (os.cpu_count() or 1)
    return max(1, min(width, max(1, n_boxes)))


def line_for(r, seconds):
    shown = r.get("version") or (r.get("commit") or "")[:12] or "-"
    health = "healthy" if r.get("healthy") else "NOT HEALTHY"
    text = "%-14s %-13s %-22s %-12s %7.1fs  step %s" % (r["box"], r.get("state", ""), shown, health, seconds, r.get("step") or "-")
    if r.get("state") == "rolled_back" and r.get("commit"):
        text += "  (kept %s)" % r["commit"][:12]
    if r.get("note"):
        text += "  " + r["note"]
    return text


def write_log(log_dir, name, text):
    if not log_dir:
        return
    try:
        os.makedirs(log_dir, exist_ok=True)
        with open(os.path.join(log_dir, name + ".log"), "w", encoding="utf-8") as f:
            f.write(text or "")
    except OSError:
        pass


def main(argv=None, runner=None, out=None, script=None, sleep=time.sleep):
    out = out or sys.stdout
    p = argparse.ArgumentParser(prog="fleet.py", description="Read or update every box in the list.")
    p.add_argument("command", choices=["state", "update"])
    p.add_argument("--boxes", default=DEFAULT_LIST, help="the box list (default scripts/ops/control/boxes.tsv)")
    p.add_argument("--only", default="", help="comma-separated box names to use from the list")
    p.add_argument("--width", type=int, default=None, help="boxes at one time (default: the desk's cores)")
    p.add_argument("--mode", choices=["git", "release"], default="git")
    p.add_argument("--tag", default="", help="the release tag for --mode release")
    p.add_argument("--fail-box", default="", help="proof switch: this box fails on purpose")
    p.add_argument("--fail-step", default="", help="proof switch: the step that fails (for example migrate or health)")
    p.add_argument("--poll-seconds", type=float, default=10.0)
    p.add_argument("--release-wait", type=float, default=None, help="seconds to wait for a release run (default 6 hours)")
    p.add_argument("--box-timeout", type=float, default=None, help="seconds for one ssh call (default: none, the box script has its own limits)")
    p.add_argument("--log-dir", default=DEFAULT_LOGS)
    p.add_argument("--json", action="store_true", help="print the JSON line of each box as well")
    try:
        a = p.parse_args(argv)
    except SystemExit as e:
        return 2 if e.code else 0

    def usage(msg):
        print(msg, file=sys.stderr)
        return 2

    try:
        boxes = read_boxes(a.boxes)
    except BoxListError as e:
        return usage(str(e))
    if a.only:
        want = [x.strip() for x in a.only.split(",") if x.strip()]
        unknown = [x for x in want if x not in {b["name"] for b in boxes}]
        if unknown:
            return usage("Not in the box list: %s" % ", ".join(unknown))
        boxes = [b for b in boxes if b["name"] in want]
    if not boxes:
        return usage("The box list is empty.")
    if a.mode == "release" and (a.command != "update" or not TAG.match(a.tag)):
        return usage("--mode release needs the update command and --tag such as v2027.1.0.")
    if bool(a.fail_box) != bool(a.fail_step):
        return usage("--fail-box and --fail-step go together.")
    if a.fail_step and (a.command != "update" or a.mode != "git" or not STEP.match(a.fail_step)):
        return usage("The proof switch works with update in git mode and a plain step name.")
    if a.fail_box and a.fail_box not in {b["name"] for b in boxes}:
        return usage("--fail-box %s is not in the box list." % a.fail_box)

    runner = runner or ssh_runner
    if script is None:
        with open(SCRIPT, "rb") as f:
            script = f.read().replace(b"\r\n", b"\n")
    width = lane_width(len(boxes), a.width)
    wait = a.release_wait if a.release_wait else 6 * 3600.0
    print("%s on %d box(es), %d at a time." % (a.command, len(boxes), width), file=out)

    lock = threading.Lock()
    results = {}

    def one(box):
        t0 = time.monotonic()
        try:
            if a.command == "state":
                r, log = box_state(runner, box, script, a.box_timeout)
            elif a.mode == "release":
                r, log = box_release(runner, box, script, a.tag, a.poll_seconds, wait, sleep=sleep, timeout=a.box_timeout)
            else:
                r, log = box_update(runner, box, script, a.fail_step if box["name"] == a.fail_box else None, a.box_timeout)
        except Exception as e:   # one box never stops the others
            r, log = blank(box, "error", "desk", str(e)[:200]), str(e)
        seconds = time.monotonic() - t0
        write_log(a.log_dir, box["name"], log)
        with lock:
            results[box["name"]] = (r, seconds)

    with concurrent.futures.ThreadPoolExecutor(max_workers=width) as pool:
        list(pool.map(one, boxes))

    bad = 0
    for box in boxes:
        r, seconds = results[box["name"]]
        print(line_for(r, seconds), file=out)
        if a.json:
            print(json.dumps(r, sort_keys=True), file=out)
        if not r.get("healthy") or r.get("state") not in GOOD_STATES:
            bad += 1
    print("%d of %d box(es) healthy and current." % (len(boxes) - bad, len(boxes)), file=out)
    return 1 if bad else 0


if __name__ == "__main__":
    sys.exit(main())
