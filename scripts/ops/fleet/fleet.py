#!/usr/bin/env python3
"""Fleet control from the desk (W-0795, lane fleet).

One command on the development machine reads or updates every box in a list. Each box's progress
lines print as they come, with the box name and the elapsed time. At the end it prints one line per
box: the state, the version (or the commit), the health and the elapsed time.

  python scripts/ops/fleet/fleet.py state
  python scripts/ops/fleet/fleet.py update
  python scripts/ops/fleet/fleet.py update --only example-one --fail-box example-one --fail-step migrate
  python scripts/ops/fleet/fleet.py update --only example-two --interface-from-desk
  python scripts/ops/fleet/fleet.py update --mode release --tag v2027.1.0
  python scripts/ops/fleet/fleet.py update --proof

The box list is an untracked file, by default scripts/ops/control/boxes.tsv. One box per line, four
columns separated by tabs: name, ssh alias, app folder, branch. Lines that start with # are skipped.
See boxes.example.tsv. Box addresses are never in this repository: the ssh alias is resolved by the
desk's own ssh config, which also holds the key.

A line whose ssh alias is the word "local" is this Windows machine itself, the box where the code is
written (W-1025). Its app folder is a dot for this repository, or a Windows path such as
D:/statecraft. No ssh is used: fleet.py runs box_five.ps1 on that folder beside the other boxes. That
script never moves the code, so the branch column is not used. --proof also runs the practice
proof on that box after its update.

update (the default git mode) sends box_update.sh from this desk to each box over ssh and runs it in
the box's app folder with "--to <branch>". The script asks nothing. A failed update leaves the box on
its former commit and its former migration batch (refused before the switch, rolled back after it).
The desk's copy of the script is always the one that runs, so a box does not need it in its own code
first.

update --interface-from-desk is for a box with too little memory to build the interface. The desk
packs its own public/build and public/i18n with the desk's commit, sends the archive to the box, and
the box puts it in place instead of building. Build the interface on the desk at the same commit the
box moves to first. The box refuses an archive of another commit and rolls back.

ssh runs with keep-alive, so a dead link ends in about two minutes. Each ssh call also has a time
bound (--box-timeout, FLEET_BOX_TIMEOUT, 0 for none). The default comes from the box script's own
step limits on the slowest box class, so the desk never stops a box that still works within them.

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
LOCAL = "local"     # the ssh alias that means: this machine, with box_five.ps1
LOCAL_FOLDER = re.compile(r"^(\.|[A-Za-z]:[/\\][A-Za-z0-9._/\\ -]{0,200})$")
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
            if alias == LOCAL:
                if not LOCAL_FOLDER.match(folder) or ".." in re.split(r"[/\\]", folder):
                    raise BoxListError("Line %d: the app folder of this machine is a dot (this repository) or a "
                                       "plain Windows path such as D:/statecraft." % i)
            elif not FOLDER.match(folder) or ".." in folder.split("/"):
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


def script_command(box, args, env=None, remove_after=None):
    """The remote command: the script comes on standard input, is kept in a temporary file, then runs.
    remove_after is a file on the box (the sent interface archive) that is deleted when the run ends."""
    env_words = " ".join("%s=%s" % (k, shlex.quote(v)) for k, v in sorted((env or {}).items()))
    run = ("env %s bash \"$t\"" % env_words) if env_words else "bash \"$t\""
    extra = (" " + shlex.quote(remove_after)) if remove_after else ""
    return ('cd %s && t="$(mktemp)" && cat > "$t" && %s %s; rc=$?; rm -f "$t"%s; exit $rc'
            % (quote_folder(box["folder"]), run, " ".join(shlex.quote(a) for a in args), extra))


# The interface built on the desk (--interface-from-desk). The archive holds build/, i18n/ and
# fleet-build-commit (the desk's commit). box_update.sh --build-archive checks that commit.
REMOTE_TMP = re.compile(r"^/[A-Za-z0-9._/-]{1,200}$")
UPLOAD_COMMAND = 't="$(mktemp)" && cat > "$t" && printf "%s\\n" "$t"'


class DeskBuildError(Exception):
    pass


def desk_commit(repo):
    p = subprocess.run(["git", "-C", repo, "rev-parse", "HEAD"], capture_output=True)
    commit = p.stdout.decode("utf-8", "replace").strip()
    if p.returncode != 0 or not re.match(r"^[0-9a-f]{40}$", commit):
        raise DeskBuildError("The commit of this machine could not be read.")
    return commit


# The files the interface build reads. The same list as INTERFACE_PATHS in box_update.sh.
INTERFACE_PATHS = ["resources/js", "resources/css", "resources/views", "package.json", "package-lock.json",
                   "vite.config.js", "scripts/i18n"]


def check_desk_build(repo):
    """The desk build must be made from the commit it is stamped with: the interface files have no local
    change, and the build is newer than every interface file (a checkout after the build touches them)."""
    manifest = os.path.join(repo, "public", "build", "manifest.json")
    if not os.path.isfile(manifest):
        raise DeskBuildError("This machine has no built interface (public/build/manifest.json). "
                             "Run npm run build here at the commit the boxes move to, then try again.")
    p = subprocess.run(["git", "-C", repo, "status", "--porcelain", "--untracked-files=normal", "--"]
                       + INTERFACE_PATHS, capture_output=True)
    if p.returncode != 0:
        raise DeskBuildError("The interface files of this machine could not be read with git.")
    if p.stdout.strip():
        raise DeskBuildError("The interface files on this machine have local changes, so its build does not "
                             "match a commit. Keep or drop the changes, run npm run build, then try again.")
    p = subprocess.run(["git", "-C", repo, "ls-files", "-z", "--"] + INTERFACE_PATHS, capture_output=True)
    if p.returncode != 0:
        raise DeskBuildError("The interface files of this machine could not be read with git.")
    built = os.path.getmtime(manifest)
    for name in p.stdout.decode("utf-8", "replace").split("\0"):
        if not name:
            continue
        try:
            changed = os.path.getmtime(os.path.join(repo, name))
        except OSError:
            continue
        if changed > built:
            raise DeskBuildError("The built interface on this machine is older than its interface files "
                                 "(%s). Run npm run build here at the commit the boxes move to, then try again."
                                 % name)


def pack_desk_build(repo, commit):
    """A gzip tar of public/build and public/i18n of the desk, with the commit it was built for."""
    import io
    import tarfile
    public = os.path.join(repo, "public")
    if not os.path.isfile(os.path.join(public, "build", "manifest.json")):
        raise DeskBuildError("This machine has no built interface (public/build/manifest.json). "
                             "Run npm run build here at the commit the boxes move to, then try again.")

    def plain(info):
        info.uid = info.gid = 0
        info.uname = info.gname = ""
        return info

    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode="w:gz") as tar:
        tar.add(os.path.join(public, "build"), arcname="build", filter=plain)
        if os.path.isdir(os.path.join(public, "i18n")):
            tar.add(os.path.join(public, "i18n"), arcname="i18n", filter=plain)
        stamp = (commit + "\n").encode("ascii")
        info = plain(tarfile.TarInfo("fleet-build-commit"))
        info.size = len(stamp)
        info.mtime = int(time.time())
        tar.addfile(info, io.BytesIO(stamp))
    return buf.getvalue()


def send_archive(runner, box, archive, timeout=None, on_line=None):
    """Sends the archive to a temporary file on the box. Returns (path or None, standard error)."""
    rc, out, err = runner(box["alias"], UPLOAD_COMMAND, archive, timeout, on_line)
    lines = (out or "").strip().splitlines()
    path = lines[-1].strip() if lines else ""
    if rc != 0 or not REMOTE_TMP.match(path) or ".." in path.split("/"):
        return None, err
    return path, err


# ssh with the alias only. Keep-alive: a box that stops answering ends the call after
# ServerAliveInterval x ServerAliveCountMax seconds (2 minutes) instead of hanging the run.
SSH_BASE = ["ssh", "-o", "BatchMode=yes", "-o", "ConnectTimeout=30",
            "-o", "ServerAliveInterval=15", "-o", "ServerAliveCountMax=8"]

# The default time bound of one ssh call. The baseline is box_update.sh itself: the base limits of
# its steps (limit_for <step> <seconds>) times its largest slow factor. A box with fewer than 8 cores,
# fewer than 4 cores and less than 4 GB of memory gets factor 4. The bound covers a full update AND a
# full rollback, so the desk never cuts a box that still works within its own limits.
BOX_SLOW_MAX = 4
UPDATE_SCALED = {           # seconds before the slow factor, as in box_update.sh
    "fetch": 300 * 2,       # fetch, and the second fetch for a commit name
    "batch": 300,           # migrate:status
    "packages": 900 * 2,    # composer install, npm ci
    "interface": 900 * 2 + 300 * 2,   # build, retry, workers stop and start
    "migrate": 1800,
    "restart": 300 * 4,     # app, caches, config cache, workers
    "health": 90 + 60,      # the health window and the last node:version
}
ROLLBACK_SCALED = {
    "back_wait": 60, "back_batch": 300, "back_batch_old": 300, "back_migrate": 1800,
    "back_packages": 900 * 2, "back_interface": 900 * 2 + 300 * 2, "back_restart": 300 * 4,
    "back_health": 90 + 60,
}
UNSCALED = 120 + 120 + 120 + 30 * 2   # check_tree, switch, back_code, the last /up of two health checks
SSH_MARGIN = 30 + 60                  # ssh connect, and the script transfer
STATE_SCALED = 90 + 60                # --state: the health window and node:version


def default_box_timeout(kind):
    """Seconds for one ssh call of this kind ("update" or "state"). See the table above."""
    if kind == "update":
        return BOX_SLOW_MAX * (sum(UPDATE_SCALED.values()) + sum(ROLLBACK_SCALED.values())) + UNSCALED + SSH_MARGIN
    return BOX_SLOW_MAX * STATE_SCALED + 30 + SSH_MARGIN


DEFAULT_SSH_CONFIG = os.path.join(CONTROL, "ssh_config")


def ssh_base(config=None, exists=os.path.isfile):
    """The ssh command without the alias. FLEET_SSH_CONFIG, or the untracked file
    scripts/ops/control/ssh_config when it exists, is given to ssh as its settings file (-F). That
    file names the boxes of this desk by address when their names do not resolve, and it may end
    with an Include line for the person's own ssh settings. No address is in this repository."""
    config = config if config is not None else (os.environ.get("FLEET_SSH_CONFIG") or (DEFAULT_SSH_CONFIG if exists(DEFAULT_SSH_CONFIG) else ""))
    # Only the real ssh program takes the file (a test puts a stand-in program in SSH_BASE).
    if not config or os.path.basename(SSH_BASE[0]).lower() not in ("ssh", "ssh.exe"):
        return list(SSH_BASE)
    return SSH_BASE[:1] + ["-F", config] + SSH_BASE[1:]


def ssh_runner(alias, command, stdin=b"", timeout=None, on_line=None):
    """The real runner. Standard error lines go to on_line as they come (box_update.sh writes its
    progress there). Returns (exit code, standard output, standard error)."""
    return run_program(ssh_base() + [alias, command], stdin, timeout, on_line)


BOX_FIVE = os.path.join(HERE, "box_five.ps1")


def local_command(box, action, proof=False):
    """The command of box_five.ps1 for a box of the list whose alias is "local"."""
    folder = REPO if box["folder"] == "." else box["folder"]
    return (["powershell", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", BOX_FIVE,
             "-Action", action, "-Folder", os.path.normpath(folder), "-Box", box["name"]]
            + (["-Proof"] if proof else []))


def local_runner(command, timeout=None, on_line=None):
    """Runs box_five.ps1 here. Its progress and its last JSON line come on standard output."""
    return run_program(command, b"", timeout, on_line, emit_out=True)


def box_local(runner, box, action, proof=False, timeout=None, on_line=None):
    def show(text):   # box_five.ps1 writes its own name and time in front; fleet.py does that already
        if on_line:
            on_line(re.sub(r"^\[%s +[\d.,]+s\] " % re.escape(box["name"]), "", text))

    rc, out, err = runner(local_command(box, action, proof), timeout, show)
    r = from_script(box, rc, out, err, action)
    r["kind"] = "local"
    return r, out + err


def stop_tree(p):
    """Ends the program and, on Windows, the programs it started (docker, npm)."""
    if os.name == "nt":
        subprocess.run(["taskkill", "/T", "/F", "/PID", str(p.pid)], capture_output=True)
    p.kill()


def run_program(argv, stdin=b"", timeout=None, on_line=None, emit_out=False):
    """Runs one program. on_line gets the lines of standard error as they come, and with emit_out also
    the lines of standard output that are not JSON."""
    try:
        p = subprocess.Popen(argv, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    except OSError as e:
        return 127, "", "%s could not start: %s" % (os.path.basename(argv[0]), e)
    out_parts, err_parts = [], []

    def pump(stream, parts, emit):
        for raw in iter(stream.readline, b""):
            text = raw.decode("utf-8", "replace")
            parts.append(text)
            if emit and on_line and not text.startswith("{"):
                try:
                    on_line(text.rstrip("\r\n"))
                except Exception:
                    pass
        stream.close()

    def feed():
        try:
            if stdin:
                p.stdin.write(stdin)
            p.stdin.close()
        except (OSError, ValueError):
            pass

    threads = [threading.Thread(target=pump, args=(p.stdout, out_parts, emit_out), daemon=True),
               threading.Thread(target=pump, args=(p.stderr, err_parts, True), daemon=True),
               threading.Thread(target=feed, daemon=True)]
    for t in threads:
        t.start()
    timed_out = False
    try:
        p.wait(timeout=timeout)
    except subprocess.TimeoutExpired:
        timed_out = True
        stop_tree(p)
        p.wait()
    for t in threads:
        t.join(5)
    out, err = "".join(out_parts), "".join(err_parts)
    if timed_out:
        note = ("The box did not finish within %ds. The desk stopped waiting. The box may still run "
                "its update. Read it with fleet.py state." % int(timeout))
        if on_line:
            on_line(note)
        return 124, out, err + note + "\n"
    return p.returncode, out, err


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
        state = {255: "unreachable", 124: "timeout"}.get(rc, "error")
        return blank(box, state, step, tail[0][:200])
    r["box"] = box["name"]
    r["healthy"] = r.get("healthy") is True
    return r


def box_state(runner, box, script, timeout=None, on_line=None):
    rc, out, err = runner(box["alias"], script_command(box, ["--state", "--box", box["name"]]), script, timeout, on_line)
    return from_script(box, rc, out, err, "state"), err


def box_update(runner, box, script, fail_step=None, timeout=None, on_line=None, archive=None):
    env = {"BOX_UPDATE_FAIL_STEP": fail_step} if fail_step else None
    args = ["--to", box["branch"], "--box", box["name"]]
    log = []
    remote = None
    if archive is not None:
        remote, err = send_archive(runner, box, archive, timeout, on_line)
        log.append(err)
        if remote is None:
            r = blank(box, "refused", "send_interface",
                      "The built interface could not be sent to the box. Nothing was changed.")
            return r, "\n".join(log)
        args += ["--build-archive", remote]
    rc, out, err = runner(box["alias"], script_command(box, args, env, remote), script, timeout, on_line)
    log.append(err)
    return from_script(box, rc, out, err, "update"), "\n".join(log)


def release_call(runner, box, args, timeout, on_line=None):
    cmd = "cd %s && python3 - %s" % (quote_folder(box["folder"]), " ".join(shlex.quote(a) for a in args))
    rc, out, err = runner(box["alias"], cmd, RELEASE_PY.encode("utf-8"), timeout, on_line)
    return last_json(out), err


def box_release(runner, box, script, tag, poll_seconds, wait_seconds, sleep=time.sleep, clock=time.monotonic,
                timeout=None, on_line=None):
    """Starts the release update of node_update.py on the box and polls its state until the run ends."""
    say = on_line or (lambda text: None)
    log = []
    answer, err = release_call(runner, box, ["start", tag], timeout, on_line)
    log.append(err)
    body = (answer or {}).get("body") or {}
    run_id = body.get("run_id")
    if not answer or answer.get("code") != 202 or not run_id:
        r = blank(box, "refused", "start", str(body.get("error") or err.strip()[-200:] or "no answer"))
        st, e2 = box_state(runner, box, script, timeout, on_line)
        r.update({k: st.get(k) for k in ("version", "commit", "healthy")})
        return r, "\n".join(log + [e2])
    say("Release update %s started." % tag)
    started, run, seen = clock(), {}, None
    while clock() - started < wait_seconds:
        sleep(poll_seconds)
        answer, err = release_call(runner, box, ["state"], timeout, on_line)
        run = ((answer or {}).get("body") or {}).get("state") or {}
        steps = run.get("steps") or []
        now = (run.get("status"), steps[-1].get("name") if steps and isinstance(steps[-1], dict) else None)
        if now != seen:
            say("Release update: %s, step %s." % (now[0] or "no answer", now[1] or "-"))
            seen = now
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
    st, e2 = box_state(runner, box, script, timeout, on_line)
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
    if r.get("state") == "state" and "pending" in r:
        pending = r.get("pending")
        if r.get("kind") == "satellite":
            text += "  helper box (%s)  tree %s  display %s" % (r.get("services") or "no room service", r.get("tree") or "?", r.get("display") or "?")
        elif r.get("kind") != "local":
            text += "  pending %s  tree %s  display %s" % ("?" if pending in (None, -1) else pending, r.get("tree") or "?", r.get("display") or "?")
            if r.get("interface") == "old":
                text += "  interface OLDER THAN THE CODE (run update)"
    if r.get("kind") == "local" and "parts" in r:
        text += "  this machine: parts %s  sizes %s  image %s  interface %s  pending %s  proof %s" % (
            r["parts"], r.get("sizes"), r.get("image"), r.get("interface"),
            "?" if r.get("pending") in (None, -1) else r["pending"], r.get("proof"))
        if r.get("off"):
            text += "  OFF: " + str(r["off"])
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


def resolve_timeout(asked, kind):
    """--box-timeout, else FLEET_BOX_TIMEOUT, else the default of this kind. 0 means no limit (None).
    Returns False for a value that is not a number."""
    if asked is None:
        env = os.environ.get("FLEET_BOX_TIMEOUT", "").strip()
        if env:
            try:
                asked = float(env)
            except ValueError:
                return False
    if asked is None:
        return default_box_timeout(kind)
    if asked < 0:
        return False
    return asked if asked > 0 else None


def flush(out):
    try:
        out.flush()
    except (AttributeError, OSError, ValueError):
        pass


def main(argv=None, runner=None, out=None, script=None, sleep=time.sleep, desk_repo=None, here_runner=None):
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
    p.add_argument("--box-timeout", type=float, default=None,
                   help="seconds for one ssh call, 0 for none (default: from the box script's own limits, "
                        "about %d hours for update and %d minutes for state; FLEET_BOX_TIMEOUT also sets it)"
                        % (default_box_timeout("update") // 3600, default_box_timeout("state") // 60))
    p.add_argument("--interface-from-desk", action="store_true",
                   help="send this machine's built interface (public/build) instead of building on the box")
    p.add_argument("--proof", action="store_true",
                   help="also run the practice proof on the box of this machine (the line with the alias local)")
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
    here = {b["name"] for b in boxes if b["alias"] == LOCAL}
    if a.fail_box in here:
        return usage("The proof switch works with a box over ssh. %s is this machine." % a.fail_box)
    if a.mode == "release" and here:
        return usage("--mode release works with boxes over ssh. Name them with --only (%s is this machine)."
                     % ", ".join(sorted(here)))
    if a.proof and (a.command != "update" or not here):
        return usage("--proof needs the update command and a box with the alias local.")
    if a.interface_from_desk and (a.command != "update" or a.mode != "git"):
        return usage("--interface-from-desk works with update in git mode.")

    timeout = resolve_timeout(a.box_timeout, "state" if a.command == "state" or a.mode == "release" else "update")
    if timeout is False:
        return usage("--box-timeout and FLEET_BOX_TIMEOUT take a number of seconds, 0 for none.")

    archive = None
    if a.interface_from_desk:
        try:
            check_desk_build(desk_repo or REPO)
            commit = desk_commit(desk_repo or REPO)
            archive = pack_desk_build(desk_repo or REPO, commit)
        except DeskBuildError as e:
            return usage(str(e))
        print("The interface built on this machine (commit %s, %d KB) goes to each box." % (commit[:12], len(archive) // 1024), file=out)

    runner = runner or ssh_runner
    here_runner = here_runner or local_runner
    if script is None:
        with open(SCRIPT, "rb") as f:
            script = f.read().replace(b"\r\n", b"\n")
    width = lane_width(len(boxes), a.width)
    wait = a.release_wait if a.release_wait else 6 * 3600.0
    print("%s on %d box(es), %d at a time. Each ssh call stops after %s." % (
        a.command, len(boxes), width, ("%ds" % timeout) if timeout else "no limit"), file=out)
    flush(out)

    lock = threading.Lock()
    results = {}

    def say(name, t0, text):
        with lock:
            print("[%s %.1fs] %s" % (name, time.monotonic() - t0, text), file=out)
            flush(out)

    def one(box):
        t0 = time.monotonic()
        name = box["name"]

        def on_line(text):
            if text.strip():
                say(name, t0, text)

        say(name, t0, "started")
        try:
            if box["alias"] == LOCAL:
                r, log = box_local(here_runner, box, a.command, a.proof, timeout, on_line)
            elif a.command == "state":
                r, log = box_state(runner, box, script, timeout, on_line)
            elif a.mode == "release":
                r, log = box_release(runner, box, script, a.tag, a.poll_seconds, wait, sleep=sleep,
                                     timeout=timeout, on_line=on_line)
            else:
                r, log = box_update(runner, box, script, a.fail_step if name == a.fail_box else None,
                                    timeout, on_line, archive)
        except Exception as e:   # one box never stops the others
            r, log = blank(box, "error", "desk", str(e)[:200]), str(e)
        seconds = time.monotonic() - t0
        write_log(a.log_dir, name, log)
        say(name, t0, "ended: " + line_for(r, seconds))
        with lock:
            results[name] = (r, seconds)

    with concurrent.futures.ThreadPoolExecutor(max_workers=width) as pool:
        list(pool.map(one, boxes))

    print("", file=out)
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
