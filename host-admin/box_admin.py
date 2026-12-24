#!/usr/bin/env python3
"""box_admin: owner-only admin commands and the self-improvement lab. Runs on the box, never from the website.

  box_admin.py run "<command>" --why "<reason>"   ask on the box's own screen, then run it
  box_admin.py grant <minutes>                    ask once; ordinary commands then run without asking for that long
  box_admin.py off                                end the grant
  box_admin.py log                                the last entries
  box_admin.py lab stage <file>                   copy a live host-service file into the lab (edit the lab copy)
  box_admin.py lab diff | check | discard
  box_admin.py lab propose "<summary>"            check, show the changes on screen, deploy only after a click
  box_admin.py lab undo                           put back what the last deployment replaced

The change lab of the website (W-0553, W-0564). The node owner reads and approves each change on the
lab page. These verbs print one JSON document. They only work in a separate git working copy of this
repository; the live tree is changed only by tree-apply and tree-rollback.

  box_admin.py lab tree-status                    is there a working copy, a coding agent and php
  box_admin.py lab tree-open                      a fresh working copy at the live commit
  box_admin.py lab tree-diff                      the change in the working copy, its files and its hash
  box_admin.py lab tree-check [tests/...Test.php ...]   syntax checks of the changed files, then the named tests
  box_admin.py lab tree-agent --seconds N --bytes M     the coding agent works in the working copy (request on stdin)
  box_admin.py lab tree-apply <id> --hash <sha256>      deploy the approved change (the diff on stdin), backup first
  box_admin.py lab tree-rollback <id>             undo the last applied change
  box_admin.py lab bridge-on | bridge-off | bridge-status   allow the node in a container to run the tree verbs
                                                  through the box service (device-control/host_lab.py)
  box_admin.py lab agent-set <program> [args...]  the owner names the coding agent program, at the box
  box_admin.py lab agent-clear                    the owner removes it

Code changes by several agents (W-1111). Each change request has its own working copy and its own
branch. The verbs are the tree verbs with the id of the change request. They print one JSON document.

  box_admin.py lab work-status                    the tree-status answer, and is the agent kept in a contained place
  box_admin.py lab work-open <id> <branch>        a fresh working copy of this change request, on its branch
  box_admin.py lab work-take <id> <branch>        the same, with a change from a linked box put in (the diff on stdin)
  box_admin.py lab work-diff <id>                 the change in that working copy, its files and its hash
  box_admin.py lab work-check <id> [tests...]     syntax checks of the changed files, then the named tests
  box_admin.py lab work-agent <id> --seconds N --bytes M    the coding agent works there (request on stdin)
  box_admin.py lab work-review <id> --seconds N --bytes M   an agent reads the change there; what it edits is put back
  box_admin.py lab work-progress <id>             the last lines the agent printed, and is it still running
  box_admin.py lab work-stop <id>                 end the agent run of this change request now
  box_admin.py lab work-join <id> --hash <sha256> deploy the approved change (the diff on stdin), backup first
  box_admin.py lab work-close <id>                remove that working copy and its branch
  A joined change is undone with tree-rollback <id>.
  The agent of a change request runs only in a contained place (the bubblewrap program). A box without it
  refuses the run. The owner can allow a run that is not contained with "contain": false in lab.json.

The agent program of the assistant (lane wb-agent). The device service (device-control/host_agent.py)
runs it for the node's turns, in this account, with the owner's own sign-in to it.

  box_admin.py assistant agent-set --folder <folder> <program> [args...]   the owner names it, at the box
  box_admin.py assistant agent-status             is one set, and does it answer plain questions
  box_admin.py assistant agent-clear              the owner removes it

There is no network listener and no web route. Approval is a click on the box's own display (swaynag).
For the tree verbs the approval is the owner's click on the lab page, for that exact diff: tree-apply
checks the hash of the diff it is given and of the working copy against the approved hash.
Limit, stated plainly: a program already running as this user can get around any check made by this user.
The checks stop mistakes, and stop an assistant that is only given this command. They are not a sandbox.
Based on the admin mode and the lab of the Voyager assistant.
"""
import base64
import difflib
import hashlib
import json
import os
import re
import shutil
import signal
import subprocess
import sys
import time

HOME = os.path.expanduser("~")
REPO = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))
STATE = os.environ.get("BOX_ADMIN_STATE") or os.path.join(HOME, ".local/state/statecraft-admin")
LAB = os.path.join(HOME, "statecraft-lab")
LAB_DIRS = {"voice-assistant": "statecraft-voice", "device-control": "statecraft-device"}   # directory -> user service to restart
APPROVE_S, RUN_S, MAX_GRANT_MIN, MAX_LEN = 120, 900, 30, 300

NEVER = [
    (r"\.env\b|\.ssh\b|id_ed25519|id_rsa|\.gnupg|/etc/shadow|api_key|kiosk_key|credentials|\.pem\b|secrets?/", "reading or copying secrets and keys is never allowed"),
    (r"\bprintenv\b|\bexport\s+-p\b|/environ\b|(^|[;&|]\s*)env\s*($|[|>;&])", "dumping the environment is never allowed"),
    (r"\brm\s+(-\S+\s+)*-\S*[rRf]\S*\s+(-\S+\s+)*(/|~|\$HOME|/home|/srv|/etc|/usr|/var|/boot)/?\*?\s*($|[;&|])", "deleting a top-level folder is never allowed"),
    (r"\b(mkfs|wipefs|fdisk|parted|shred)\b|\bdd\b.*\bof=/dev/|>\s*/dev/(sd|nvme|mmcblk)|:\(\)\s*\{", "formatting or overwriting disks is never allowed"),
    (r"\bvisudo\b|sudoers|\b(useradd|usermod|userdel|adduser|passwd|chpasswd)\b", "changing users or sudo rights is never allowed"),
    (r"\b(pg_dump|pg_dumpall)\b|/pgdata\b", "copying the database is never allowed from here"),
    (r"box_admin|statecraft-admin|swaynag|swaymsg|ydotool|wtype", "changing or driving the approval itself is never allowed"),
]
# These always need their own click, even while a grant is active.
INDIVIDUAL = r"\bsudo\b|\bsu\b|\bdocker\b|\b(rm|reboot|shutdown|poweroff|halt|kill|pkill|systemctl|apt|apt-get|pip|npm|curl|wget|ssh|scp|rsync|nc|chmod|chown|mv|git|crontab)\b|>"
SECRET = re.compile(r"(?i)((?:token|secret|passw(?:or)?d|api[_-]?key|authorization|bearer)\s*[=:]\s*)\S+|\b(sk-[A-Za-z0-9_-]{10,}|ghp_[A-Za-z0-9]{20,}|cga_[A-Za-z0-9]{20,}|eyJ[A-Za-z0-9_-]{20,}\.[\w-]{10,}\.[\w-]{10,})")


def classify(cmd):
    """('never', why) | ('individual', '') | ('ordinary', ''). Only short one-line plain text is accepted, so the screen shows all of it."""
    if not cmd.strip() or len(cmd) > MAX_LEN or not all(32 <= ord(c) < 127 for c in cmd):
        return "never", "the command must be one line of plain text, at most %d characters" % MAX_LEN
    for rx, why in NEVER:
        if re.search(rx, cmd):
            return "never", why
    return ("individual" if re.search(INDIVIDUAL, cmd) else "ordinary"), ""


def scrub(text):
    return SECRET.sub(lambda m: (m.group(1) or "") + "[hidden]", text)


def record(**entry):
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    entry["at"] = time.strftime("%Y-%m-%d %H:%M:%S")
    with open(os.path.join(STATE, "log.jsonl"), "a") as f:
        f.write(json.dumps(entry) + "\n")


def screen_env():
    env = dict(os.environ)
    env.setdefault("XDG_RUNTIME_DIR", "/run/user/%d" % os.getuid())
    env.setdefault("WAYLAND_DISPLAY", "wayland-1")
    return env


def ask(message, details=""):
    """A bar on the box's own display. Anything other than a click on Approve is a no."""
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    flag = os.path.join(STATE, "yes-%d-%d" % (os.getpid(), time.time_ns()))
    args = ["swaynag", "-y", "overlay", "-t", "warning", "-f", "sans 16", "-m", message,
            "-Z", "Approve", "touch '%s'" % flag, "-Z", "Reject", "true", "-s", "Close"]
    if details:
        args += ["-l", "-L", "Show details"]
    try:
        subprocess.run(args, input=details if details else None, text=True, timeout=APPROVE_S, env=screen_env(),
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    except subprocess.TimeoutExpired:
        pass
    except OSError:
        print("No display to ask on.")
    ok = os.path.exists(flag)
    if ok:
        os.unlink(flag)
    return ok


def grant_left():
    try:
        with open(os.path.join(STATE, "grant")) as f:
            return max(0, float(f.read()) - time.time())
    except (OSError, ValueError):
        return 0


def run(cmd, why):
    cls, refusal = classify(cmd)
    if cls == "never":
        record(kind="run", cmd=scrub(cmd)[:MAX_LEN], result="refused: " + refusal)
        print("Refused: " + refusal)
        return 1
    if not (cls == "ordinary" and grant_left()):
        if not ask("Run this command?  %s    Reason: %s" % (cmd, why[:120] or "none given")):
            record(kind="run", cmd=cmd, why=why, result="not approved")
            print("Not approved.")
            return 1
    try:
        r = subprocess.run(["bash", "-c", cmd], capture_output=True, text=True, timeout=RUN_S, cwd=HOME, stdin=subprocess.DEVNULL)
        out = scrub((r.stdout + (("\n[stderr]\n" + r.stderr) if r.stderr.strip() else "")).strip())[-3500:]
        code = r.returncode
    except subprocess.TimeoutExpired:
        out, code = "stopped after %d s" % RUN_S, 124
    record(kind="run", cmd=cmd, why=why, result="exit %d" % code, output=out[-800:])
    print(out)
    return code


def grant(minutes):
    minutes = max(1, min(int(minutes), MAX_GRANT_MIN))
    if not ask("Admin mode: let ordinary commands run without asking for %d minutes?" % minutes):
        print("Not approved.")
        return 1
    with open(os.path.join(STATE, "grant"), "w") as f:
        f.write(str(time.time() + minutes * 60))
    record(kind="grant", result="%d minutes" % minutes)
    print("Admin mode on for %d minutes." % minutes)
    return 0


# ---------------------------------------------------------------- the lab
def lab_rel(path):
    """The repository-relative name of a file the lab may change, or None."""
    full = os.path.realpath(os.path.join(REPO, path))
    rel = os.path.relpath(full, REPO).replace(os.sep, "/")
    return rel if rel.split("/")[0] in LAB_DIRS and os.path.isfile(full) and rel.endswith((".py", ".json", ".example", ".md")) else None


def staged():
    out = []
    for top, _, files in os.walk(LAB):
        for f in files:
            rel = os.path.relpath(os.path.join(top, f), LAB).replace(os.sep, "/")
            if lab_rel(rel):
                out.append(rel)
    return sorted(out)


def read(path):
    with open(path, encoding="utf-8") as f:
        return f.read()


def diff():
    return "".join("".join(difflib.unified_diff(read(os.path.join(REPO, r)).splitlines(True), read(os.path.join(LAB, r)).splitlines(True), r, r + " (lab)"))
                   for r in staged())


def check():
    bad = []
    for r in staged():
        text = read(os.path.join(LAB, r))
        try:
            if r.endswith(".py"):
                compile(text, r, "exec")
            elif r.endswith(".json"):
                json.loads(text)
        except (SyntaxError, ValueError) as e:
            bad.append("%s: %s" % (r, e))
    return bad


def restart(services):
    for s in services:
        subprocess.run(["systemctl", "--user", "restart", s], env=screen_env())
    time.sleep(8)
    return [s for s in services if subprocess.run(["systemctl", "--user", "is-active", "--quiet", s], env=screen_env()).returncode]


def propose(summary):
    files, changes = staged(), diff()
    if not changes:
        print("Nothing is changed in the lab.")
        return 1
    bad = check()
    if bad:
        print("\n".join(bad))
        return 1
    if not ask("Change this box's own code?  %s    Files: %s" % (summary[:120], ", ".join(files)), changes[:20000]):
        record(kind="lab", summary=summary, result="not approved")
        print("Not approved.")
        return 1
    backup = os.path.join(STATE, "backup")
    shutil.rmtree(backup, ignore_errors=True)
    for r in files:
        os.makedirs(os.path.dirname(os.path.join(backup, r)), exist_ok=True)
        shutil.copy2(os.path.join(REPO, r), os.path.join(backup, r))
    with open(os.path.join(STATE, "change-%s.patch" % time.strftime("%Y%m%d-%H%M%S")), "w", encoding="utf-8") as f:
        f.write(changes)   # keep it: the next release from the repository replaces the live files
    for r in files:
        shutil.copyfile(os.path.join(LAB, r), os.path.join(REPO, r))
    services = sorted({LAB_DIRS[r.split("/")[0]] for r in files})
    down = restart(services)
    if down:
        undo()
        record(kind="lab", summary=summary, result="rolled back: %s did not start" % ", ".join(down))
        print("Rolled back. Did not start: " + ", ".join(down))
        return 1
    shutil.rmtree(LAB, ignore_errors=True)
    record(kind="lab", summary=summary, files=files, result="deployed")
    print("Deployed. Commit the saved patch to the repository, or the next release replaces it.")
    return 0


def undo():
    backup = os.path.join(STATE, "backup")
    done = []
    for top, _, files in os.walk(backup):
        for f in files:
            r = os.path.relpath(os.path.join(top, f), backup).replace(os.sep, "/")
            shutil.copyfile(os.path.join(backup, r), os.path.join(REPO, r))
            done.append(r)
    if done:
        restart(sorted({LAB_DIRS[r.split("/")[0]] for r in done}))
    print("Restored: " + (", ".join(done) or "nothing"))
    return 0


# ---------------------------------------------------------------- the change lab of the website
# Paths a change of the lab may never touch. The same list is in app/Services/Admin/Lab/ChangeLabGuard.php,
# and a test checks that the two lists agree. A path is refused when it is one of these files or lies
# under one of these folders (an entry that ends in "/"). Any part of a path that starts with ".env" is refused too.
TREE_NEVER = (
    # the lab's own code
    "app/Services/Admin/", "app/Http/Controllers/Node/ChangeLabController.php", "app/Jobs/Admin/",
    "config/change_lab.php", "resources/js/Pages/Node/ChangeLab.vue",
    "database/migrations/2027_01_03_190000_create_change_lab_tables.php", "tests/Feature/ChangeLabTest.php",
    # code changes by several agents (W-1111)
    "app/Http/Controllers/Node/CodeWorkController.php", "app/Http/Controllers/Federation/CodeOfferController.php",
    "resources/js/Pages/Node/CodeWork.vue", "database/migrations/2027_02_02_100000_create_code_work_tables.php",
    "tests/Feature/CodeWorkTest.php", "device-control/host_lab.py",
    # the approval and the audit code
    "app/Services/Assistant/Approvals.php", "app/Services/Assistant/AssistantAccess.php", "app/Services/Assistant/Permit.php",
    "app/Services/Assistant/Brain/", "app/Http/Controllers/Personal/OverlayController.php",
    "app/Services/AuditService.php", "app/Models/AuditEntry.php", "app/Services/ChainReconciliationService.php",
    # the credential vault, the sign-in and the wiring of the app
    "app/Services/Credentials/", "app/Services/Auth/", "app/Http/Controllers/Auth/", "app/Http/Middleware/",
    "app/Support/DisplaySession.php", "app/Models/User.php", "app/Providers/", "config/auth.php", "config/session.php", "bootstrap/",
    # the protected files named in CLAUDE.md
    "app/Services/VoteCountingService.php", "app/Domain/Counting/", "app/Services/DistrictingService.php",
    "app/Services/ElectionLifecycleService.php", "app/Services/ConstitutionalValidator.php",
    "app/Services/Organizations/CoDeterminationService.php", "app/Models/ConstitutionalSettings.php",
    "app/Models/Jurisdiction.php", "database/schema/pgsql-schema.sql",
    # this program, the repository itself and its hooks
    "host-admin/", ".git/", ".github/", ".githooks/",
)
# Code changes by several agents (W-1111): a branch is change/<agent name>/<first part of the id>.
WORK_BRANCH = re.compile(r"^change/[a-z0-9][a-z0-9-]{0,39}/[0-9a-f]{8}$")
WORK = None   # the id of the change request a work verb acts on; None for the one working copy of the lab
PROGRESS_B = 4000
STREAM_B = 32 * 1024 * 1024   # the most an agent may print when it reports its work as one JSON event on each line
PACKAGES = ("vendor", "node_modules")
# What a coding agent program needs in its home folder: its own files to run (read only), and its own sign-in
# and session files (it writes them). Every other part of the home folder is hidden from it.
AGENT_PROGRAMS = (".local/bin", ".local/lib", ".local/share/claude", ".nvm", ".npm-global", ".volta", ".bun", ".cargo/bin")
AGENT_HOMES = (".claude", ".codex")
# Files in those folders that name commands the program runs. The agent may not write them: a line there would
# run later outside the contained place. "" is a folder, any other value is the text of a new empty file.
AGENT_FIXED = {".claude": {"settings.json": "{}", "CLAUDE.md": "\n", "hooks": "", "commands": "", "agents": "", "skills": "", "plugins": ""},
               ".codex": {"config.toml": "\n", "AGENTS.md": "\n", "hooks": "", "skills": ""}}
# Earlier work of the owner in those folders: the talks with the program can hold secrets. The agent finds them empty.
AGENT_PAST = {".claude": ("projects", "file-history", "shell-snapshots", "history.jsonl"), ".codex": ("sessions", "history.jsonl")}
# The folders of the box that are empty in the contained place. /run holds the docker socket and the session of the account.
HIDDEN = ("/run", "/home", "/root", "/srv", "/mnt", "/media", "/var/tmp", "/var/backups")
TREE_TEST = re.compile(r"^tests/[A-Za-z0-9_/]+Test\.php$")
CHANGE_ID = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")
HEX64 = re.compile(r"^[0-9a-f]{64}$")
LINK_MODE = re.compile(r"^(?:(?:new file|deleted file|old|new) mode 1[26]0000|index [0-9a-f]+\.\.[0-9a-f]+ 1[26]0000)$")
CHECK_S, DEPLOY_S, AGENT_MIN_S, AGENT_MAX_S, AGENT_MIN_B, AGENT_MAX_B, REQUEST_MAX = 600, 1800, 10, 1800, 4096, 524288, 65536


def tree_dir():
    return os.path.join(STATE, "work", WORK) if WORK else os.path.join(STATE, "tree")


def work_out():
    """The file that holds what the agent of this change request printed. The page reads its end while the agent works."""
    return os.path.join(STATE, "work", WORK + ".out")


def work_pid():
    """The file that holds the process number of the agent that works on this change request now."""
    return os.path.join(STATE, "work", WORK + ".pid")


def applied_dir():
    return os.path.join(STATE, "applied")


def lab_settings():
    """Optional settings of this box in STATE/lab.json: "app_exec" (how to run a command in the app) and "php"."""
    try:
        with open(os.path.join(STATE, "lab.json"), encoding="utf-8") as f:
            d = json.load(f)
        return d if isinstance(d, dict) else {}
    except (OSError, ValueError):
        return {}


def lab_bridge(on):
    """Work row W-0553: writes "bridge" in STATE/lab.json and keeps the other settings of the file. With the
    bridge on, the box service (device-control/host_lab.py) runs the tree verbs for the node in the container."""
    d = lab_settings()
    d["bridge"] = bool(on)
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    with open(os.path.join(STATE, "lab.json"), "w", encoding="utf-8") as f:
        json.dump(d, f)
    record(kind="lab-bridge", result="on" if on else "off")
    print("The lab bridge is on. The node on this machine can run the change lab." if on
          else "The lab bridge is off. The node cannot run the change lab through the box service.")
    return 0


def argv_setting(name, default):
    v = lab_settings().get(name)
    return list(v) if isinstance(v, list) and v and all(isinstance(x, str) and x for x in v) else default


def app_exec():
    return argv_setting("app_exec", ["docker", "compose", "exec", "-T", "app"])


def php():
    return argv_setting("php", ["php"])


def never_path(path):
    """True when a change of the lab may never touch this repository path."""
    p = path.replace("\\", "/")
    if not p or "\0" in p or p.startswith("/") or re.match(r"^[A-Za-z]:", p) or ".." in p.split("/"):
        return True
    low = p.lower()
    if any(part.startswith(".env") for part in low.split("/")):
        return True
    return any(low == n.lower().rstrip("/") or (n.endswith("/") and low.startswith(n.lower())) for n in TREE_NEVER)


def sha(text):
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def emit(**d):
    """The one JSON document a tree verb prints. The exit code is 0 when ok is true."""
    print(json.dumps(d))
    return 0 if d.get("ok") else 1


def git(args, cwd, inp=None, timeout=120, strict=False):
    kw = {"input": inp} if inp is not None else {"stdin": subprocess.DEVNULL}
    return subprocess.run(["git", "-C", cwd] + args, capture_output=True, text=True, encoding="utf-8",
                          errors="strict" if strict else "replace", timeout=timeout, **kw)


def patch_files(patch):
    """The repository paths a git diff touches, on both sides. None for a binary change, a symbolic link, a submodule or a name that is not plain."""
    files, in_hunk = [], False
    for line in patch.splitlines():
        if line.startswith("diff --git "):
            in_hunk = False
            m = re.match(r"^diff --git a/(\S+) b/(\S+)$", line)
            if not m:
                return None
            files += [m.group(1), m.group(2)]
        elif in_hunk and line[:1] in (" ", "+", "-", "\\", ""):
            continue
        elif line.startswith("@@ "):
            in_hunk = True
        elif line.startswith(("Binary files ", "GIT binary patch")):
            return None
        elif LINK_MODE.match(line):
            # A symbolic link or a submodule can point outside the files read here (a link to .env in public/).
            return None
        elif line.startswith(("--- ", "+++ ")):
            name = line[4:]
            if name != "/dev/null":
                m = re.match(r"^[ab]/(\S+)$", name)
                if not m:
                    return None
                files.append(m.group(1))
        elif line.startswith(("rename from ", "rename to ", "copy from ", "copy to ")):
            files.append(line.split(" ", 2)[2])
    return sorted(set(files))


def tree_diff():
    """(diff text, files, error): the whole change in the working copy against its base commit, new files included."""
    tree = tree_dir()
    if not os.path.exists(os.path.join(tree, ".git")):
        return None, [], "There is no working copy. Open one first."
    try:
        a = git(["add", "-A", "--", ".", ":(exclude)vendor", ":(exclude)node_modules"], tree)
        if a.returncode:
            return None, [], "git add failed: " + a.stderr.strip()[:300]
        d = git(["diff", "--cached", "--no-color", "--no-ext-diff", "--no-renames"], tree, strict=True)
    except UnicodeDecodeError:
        return None, [], "The change is not plain UTF-8 text."
    except subprocess.TimeoutExpired:
        return None, [], "git took too long."
    if d.returncode:
        return None, [], "git diff failed: " + d.stderr.strip()[:300]
    files = patch_files(d.stdout)
    if files is None:
        return None, [], "The change holds a binary file or a file name that is not plain text."
    return d.stdout, files, None


def tree_status():
    tree = tree_dir()
    has_tree = os.path.exists(os.path.join(tree, ".git"))
    argv = agent_argv()
    base = git(["rev-parse", "HEAD"], tree).stdout.strip() if has_tree else None
    return emit(ok=True, tree=has_tree, base=base, agent=argv is not None,
                agent_program=os.path.basename(argv[0]) if argv else None, php=shutil.which(php()[0]) is not None)


def tree_open(branch=None, patch=None):
    """A fresh working copy at the live commit. Edits left in an older working copy are thrown away.
    With a branch (a change request, W-1111) the working copy stands on that branch. With a patch (a change
    from a linked box) the patch is put into the fresh working copy; one that does not fit is refused."""
    tree = tree_dir()
    if branch is not None and not WORK_BRANCH.match(branch):
        return emit(ok=False, error="The branch name is not allowed.")
    head = git(["rev-parse", "HEAD"], REPO)
    base = head.stdout.strip()
    if head.returncode or not re.match(r"^[0-9a-f]{40,64}$", base):
        return emit(ok=False, error="The live commit could not be read.")
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    if os.path.exists(os.path.join(tree, ".git")):
        steps = (["reset", "--hard", "-q"], ["clean", "-fdq", "-e", "vendor", "-e", "node_modules"],
                 ["checkout", "-q", "-B", branch, base] if branch else ["checkout", "-q", "--detach", base])
        for args in steps:
            r = git(args, tree)
            if r.returncode:
                return emit(ok=False, error="git %s failed: %s" % (args[0], r.stderr.strip()[:300]))
    else:
        shutil.rmtree(tree, ignore_errors=True)
        git(["worktree", "prune"], REPO)
        os.makedirs(os.path.dirname(tree), mode=0o700, exist_ok=True)
        r = git(["worktree", "add", "-q", "-B", branch, tree, base] if branch else ["worktree", "add", "-q", "--detach", tree, base], REPO)
        if r.returncode:
            return emit(ok=False, error="git worktree add failed: " + r.stderr.strip()[:300])
    # The live tree holds the lab changes applied since the live commit. The working copy starts from the same code.
    err = tree_catch_up(tree)
    if err:
        return emit(ok=False, error=err)
    # The checks need the installed packages. They are linked, never copied, and never part of a change.
    # W-1111: a change request gets an empty folder in place of the link. The contained place puts the packages
    # there. Behind a link, PHP would load the classes of the live code, and the tests would not test the change.
    if WORK:
        for d in PACKAGES:
            if os.path.isdir(os.path.join(REPO, d)) and not os.path.lexists(os.path.join(tree, d)):
                os.makedirs(os.path.join(tree, d))
    elif os.path.isdir(os.path.join(REPO, "vendor")) and not os.path.exists(os.path.join(tree, "vendor")):
        try:
            os.symlink(os.path.join(REPO, "vendor"), os.path.join(tree, "vendor"))
        except OSError:
            pass
    if patch is not None:
        files = patch_files(patch)
        if files is None or any(never_path(f) for f in files):
            return emit(ok=False, error="This change touches files the lab may never change, or holds a file that cannot be read.")
        if git(["apply", "--whitespace=nowarn", "-"], tree, inp=patch).returncode:
            return emit(ok=False, error="The change does not fit the code of this box.")
    record(kind="lab-tree", result="opened at " + base, work=WORK, branch=branch)
    return emit(ok=True, path=tree, base=base, branch=branch)


def tree_catch_up(tree):
    """Puts the applied lab changes into a fresh working copy as one local commit, so its diff holds only the new change.
    A change that is already in the live commit is left out. Returns an error text, or None."""
    moved = False
    for pid in load_stack():
        try:
            patch = read(os.path.join(applied_dir(), pid + ".patch"))
        except (OSError, ValueError):
            return "The record of an applied change is missing: " + pid
        if git(["apply", "--check", "--whitespace=nowarn", "-"], tree, inp=patch).returncode == 0:
            if git(["apply", "--whitespace=nowarn", "-"], tree, inp=patch).returncode:
                return "An applied change could not be put into the working copy: " + pid
            moved = True
        elif git(["apply", "-R", "--check", "--whitespace=nowarn", "-"], tree, inp=patch).returncode:
            return "An applied change does not fit the live commit: " + pid
    if not moved:
        return None
    # Plumbing only: no hook runs and no setting of the live repository changes.
    who = ["-c", "user.name=change lab", "-c", "user.email=lab@localhost"]
    steps = (["add", "-A", "--", ".", ":(exclude)vendor", ":(exclude)node_modules"], ["write-tree"])
    out = None
    for args in steps:
        r = git(args, tree)
        if r.returncode:
            return "git %s failed: %s" % (args[0], r.stderr.strip()[:300])
        out = r.stdout.strip()
    c = git(who + ["commit-tree", out, "-p", "HEAD", "-m", "change lab: the applied changes"], tree)
    if c.returncode:
        return "git commit-tree failed: " + c.stderr.strip()[:300]
    r = git(["reset", "-q", "--soft", c.stdout.strip()], tree)
    return None if r.returncode == 0 else "git reset failed: " + r.stderr.strip()[:300]


def check_one(name, argv, cwd, timeout, inp=None):
    given = {"stdin": subprocess.DEVNULL} if inp is None else {"input": inp}
    try:
        r = subprocess.run(argv, cwd=cwd, capture_output=True, text=True, encoding="utf-8", errors="replace", timeout=timeout, **given)
        return {"name": name, "ok": r.returncode == 0, "output": scrub((r.stdout + r.stderr).strip())[-4000:]}
    except subprocess.TimeoutExpired:
        return {"name": name, "ok": False, "output": "Stopped after %d seconds." % timeout}
    except OSError as e:
        return {"name": name, "ok": None, "output": "Not run: " + str(e)[:300]}


def php_text_check(name, text):
    """php -l in the app container, with the text on standard input. An app that does not run gives "not run"."""
    c = check_one(name, app_exec() + ["php", "-l"], REPO, 60, text)
    if c["ok"] is False and "Standard input code" not in c["output"]:
        return {"name": name, "ok": None, "output": "Not run: " + c["output"][:300]}
    return c


def tree_check(tests):
    """Syntax checks of every changed file, then the named test files, in the working copy. The real output is kept."""
    for t in tests:
        if not TREE_TEST.match(t) or ".." in t.split("/"):
            return emit(ok=False, error="A test must be a file under tests/ whose name ends in Test.php: " + t[:200])
    text, files, err = tree_diff()
    if err:
        return emit(ok=False, error=err)
    tree, checks = tree_dir(), []
    has_php = shutil.which(php()[0]) is not None
    for f in files:
        full = os.path.join(tree, f)
        if not os.path.isfile(full):
            continue
        name = "syntax " + f
        if f.endswith(".py"):
            try:
                compile(read(full), f, "exec")
                checks.append({"name": name, "ok": True, "output": ""})
            except (SyntaxError, ValueError) as e:
                checks.append({"name": name, "ok": False, "output": str(e)[:2000]})
        elif f.endswith(".json"):
            try:
                json.loads(read(full))
                checks.append({"name": name, "ok": True, "output": ""})
            except ValueError as e:
                checks.append({"name": name, "ok": False, "output": str(e)[:2000]})
        elif f.endswith(".php"):
            if has_php:
                checks.append(check_one(name, php() + ["-l", f], tree, 60))
            elif shutil.which(app_exec()[0]):
                # PHP runs in the app container, which does not see the working copy. The text of the file is
                # given to it, so a file that PHP cannot read is found before the owner is asked.
                checks.append(php_text_check(name, read(full)))
            else:
                checks.append({"name": name, "ok": None, "output": "Not run: there is no php program on this box."})
    prefix = test_place(tree) if WORK and tests else None
    for t in tests:
        name = "test " + t
        if not os.path.isfile(os.path.join(tree, t)):
            checks.append({"name": name, "ok": False, "output": "This test file is not in the working copy."})
        elif WORK:
            # W-1111: a test is code of the change, and nobody has approved it yet. It runs in a closed place or not at all.
            checks.append(check_one(name, prefix + ["vendor/bin/phpunit", "--no-progress", t], tree, CHECK_S) if prefix else
                          {"name": name, "ok": None, "output": "Not run: this box has no closed place to run the tests of a change."})
        elif not has_php:
            checks.append({"name": name, "ok": None, "output": "Not run: there is no php program on this box."})
        else:
            checks.append(check_one(name, php() + ["vendor/bin/phpunit", t], tree, CHECK_S))
    if prefix:
        put_back(tree)   # the tests may have written files; the change stays as it was read
    ok = all(c["ok"] is not False for c in checks)
    record(kind="lab-tree", result="checked: " + ("passed" if ok else "failed"), hash=sha(text))
    return emit(ok=ok, checks=checks, hash=sha(text))


def agent_argv():
    """The coding agent program the owner set at the box, or None when none is set or it is not installed."""
    try:
        with open(os.path.join(STATE, "agent.json"), encoding="utf-8") as f:
            d = json.load(f)
    except (OSError, ValueError):
        return None
    argv = d.get("argv") if isinstance(d, dict) else None
    if not (isinstance(argv, list) and argv and all(isinstance(x, str) and x for x in argv)):
        return None
    return argv if shutil.which(argv[0]) else None


def agent_set(argv):
    if not shutil.which(argv[0]):
        print("That program is not installed on this box: " + argv[0][:200])
        return 1
    if any(len(a) > 200 or not all(32 <= ord(c) < 127 for c in a) for a in argv):
        print("Each part of the command must be plain text, at most 200 characters.")
        return 1
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    with open(os.path.join(STATE, "agent.json"), "w", encoding="utf-8") as f:
        json.dump({"argv": argv}, f)
    record(kind="lab-agent", result="set: " + os.path.basename(argv[0]))
    print("The coding agent of the lab is set. It runs only in the lab's working copy.")
    return 0


def put_back(tree):
    """W-1111: the working copy is as tree_diff staged it: edits after that are undone and new files removed."""
    git(["checkout-index", "-a", "-f"], tree)
    git(["clean", "-fdq", "-e", "vendor", "-e", "node_modules"], tree)


def test_place(tree):
    """W-1111: the start of the command that runs php on the tests of a change in a closed place, or None. The place
    is a throwaway container of the image the app runs on: no network, no environment file, no storage of the live code,
    no docker socket. It sees the working copy and the installed packages. A box where PHP is installed uses bubblewrap."""
    exe = app_exec()
    if os.path.basename(exe[0]).startswith("docker") and shutil.which(exe[0]) and "exec" in exe:
        image, packages = app_container(exe)
        if image and packages:
            return container_argv(exe[0], image, tree, packages)
    if shutil.which(php()[0]) and shutil.which("bwrap") and os.path.isdir(os.path.join(REPO, "vendor")):
        return contained(php(), tree, network=False)[0] + ["-d", "memory_limit=2G"]
    return None


def app_container(exe):
    """(the image the app runs on, where its installed packages are): a volume of docker or a folder. (None, None) when the app does not run."""
    def said(args):
        try:
            return subprocess.run(args, cwd=REPO, capture_output=True, text=True, timeout=60, stdin=subprocess.DEVNULL).stdout.strip()
        except (OSError, subprocess.TimeoutExpired):
            return ""
    at = exe.index("exec")
    name = said(exe[:at] + ["ps", "-q", exe[-1]]).split() if "compose" in exe[:at] else [exe[-1]]
    try:
        d = json.loads(said([exe[0], "inspect", name[0]]))[0] if name else {}
        image, mounts = d.get("Image") or "", d.get("Mounts") or []
    except (ValueError, IndexError, AttributeError):
        return None, None
    if not re.match(r"^(sha256:)?[0-9a-f]{12,64}$", image):
        return None, None
    for m in mounts:
        if str(m.get("Destination", "")).endswith("/vendor"):
            return image, m.get("Name") if m.get("Type") == "volume" else m.get("Source")
    folder = os.path.join(REPO, "vendor")
    return image, folder if os.path.isfile(os.path.join(folder, "autoload.php")) else None


def container_argv(docker, image, tree, packages):
    w = [docker, "run", "--rm", "-i", "--network", "none", "--cap-drop", "ALL", "--security-opt", "no-new-privileges", "--pids-limit", "512", "--memory", "3g",
         "--entrypoint", "php", "-w", "/work", "-e", "HOME=/tmp", "-e", "APP_ENV=testing",
         "-e", "APP_KEY=base64:" + base64.b64encode(b"a key for tests, it opens nothing"[:32]).decode()]
    if hasattr(os, "getuid"):
        w += ["--user", "%d:%d" % (os.getuid(), os.getgid())]
    # The .git file is read-only: git of the box reads it after the tests, and it must not lead to a folder that a test made.
    w += ["-v", tree + ":/work", "-v", os.path.join(tree, ".git") + ":/work/.git:ro", "-v", packages + ":/work/vendor:ro"]
    return w + [image, "-d", "memory_limit=2G"]


def contained(argv, tree, read_only=False, home=None, network=True):
    """W-1111: the command that runs a program in a contained place, or the plain command when this box has no
    bubblewrap program. In the contained place the system is read-only and the home folder, the live code, the data
    folders and the sockets of the box are not there: no environment file, no key, no docker socket. The program
    writes in its working copy and in the folder of its own sign-in. "home" is an empty folder that takes the place
    of the home folder. The network stays for an agent, because it talks to its own service. Returns (argv, True or False)."""
    if not shutil.which("bwrap"):
        return argv, False
    w = ["bwrap", "--die-with-parent", "--new-session", "--unshare-pid", "--unshare-ipc", "--unshare-uts"] + ([] if network else ["--unshare-net"])
    w += ["--ro-bind", "/", "/", "--dev", "/dev", "--proc", "/proc", "--tmpfs", "/tmp"]
    for d in HIDDEN:
        if os.path.isdir(d):
            w += ["--tmpfs", d]
    names = os.path.realpath("/etc/resolv.conf")
    if names.startswith("/run/") and os.path.isfile(names):
        w += ["--ro-bind", names, names]
    empty = os.path.join(STATE, "empty")
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    open(empty, "w").close()
    w += ["--bind", home, HOME] if home else ["--tmpfs", HOME]
    if home:
        for d in AGENT_PROGRAMS:
            full = os.path.join(HOME, *d.split("/"))
            if os.path.isdir(full):
                w += ["--ro-bind", full, full]
        for d in AGENT_HOMES + tuple(agent_homes()):
            full = os.path.join(HOME, *d.split("/"))
            if not os.path.isdir(full):
                continue
            w += ["--bind", full, full]
            for name, text in sorted(AGENT_FIXED.get(d, {}).items()):
                part = os.path.join(full, name)
                if not os.path.lexists(part):
                    if text:
                        with open(part, "w", encoding="utf-8") as f:
                            f.write(text)
                    else:
                        os.makedirs(part)
                w += ["--ro-bind", part, part]
            for name in AGENT_PAST.get(d, ()):
                part = os.path.join(full, name)
                w += ["--tmpfs", part] if os.path.isdir(part) else ["--ro-bind", empty, part] if os.path.isfile(part) else []
    program = shutil.which(argv[0])
    for p in sorted({os.path.abspath(program), os.path.realpath(program)}) if program else []:
        # A program that stands in a hidden folder is put back alone.
        if any(p.startswith(d.rstrip("/") + "/") for d in HIDDEN + (HOME.replace(os.sep, "/"),)) and not any(p.startswith(os.path.join(HOME, *d.split("/")) + os.sep) for d in AGENT_PROGRAMS):
            w += ["--ro-bind", p, p]
    # The live code is hidden too. Git needs its history, and the checks need the installed packages.
    w += ["--tmpfs", REPO]
    for d in (".git",) + PACKAGES:
        if os.path.exists(os.path.join(REPO, d)):
            w += ["--ro-bind", os.path.join(REPO, d), os.path.join(REPO, d)]
    try:
        if re.search(r"(?i)://[^/\s]+@|extraheader|password|token", read(os.path.join(REPO, ".git", "config"))):
            w += ["--ro-bind", empty, os.path.join(REPO, ".git", "config")]
    except OSError:
        pass
    # The state folder of this program is hidden, and after that the working copy is put back. Its .git file says which
    # repository it is: a program that could write it could make git run a command outside the contained place.
    w += ["--tmpfs", STATE, "--ro-bind" if read_only else "--bind", tree, tree]
    if not read_only:
        w += ["--ro-bind", os.path.join(tree, ".git"), os.path.join(tree, ".git")]
    for d in PACKAGES:
        if os.path.isdir(os.path.join(REPO, d)) and os.path.isdir(os.path.join(tree, d)) and not os.path.islink(os.path.join(tree, d)):
            w += ["--ro-bind", os.path.join(REPO, d), os.path.join(tree, d)]
    return w + ["--setenv", "TMPDIR", "/tmp", "--chdir", tree, "--"] + argv, True


def agent_homes():
    """More folders of the home folder that the agent program of this box needs: "agent_homes" in lab.json. Never a key folder."""
    v = lab_settings().get("agent_homes")
    return [d for d in v if isinstance(d, str) and re.match(r"^\.[A-Za-z0-9][A-Za-z0-9._/-]{0,99}$", d) and ".." not in d.split("/") and "//" not in d
            and d.split("/")[0] not in (".ssh", ".gnupg", ".config", ".local") + AGENT_HOMES] if isinstance(v, list) else []


def may_run_open():
    """True when the owner allowed, at the box, an agent run that is not contained."""
    return lab_settings().get("contain") is False


def agent_flags(argv, review):
    """W-1111: Claude Code with no person at the keyboard. It reports each step as one line of JSON, so that the page
    can show its work, and it gets the tools it needs. A flag the owner set at the box stays as it is."""
    name = os.path.splitext(os.path.basename(argv[0]))[0]
    if name != "claude":
        return argv
    out = list(argv)
    if "-p" not in out and "--print" not in out:
        out.append("-p")
    if "--output-format" not in out:
        out += ["--output-format", "stream-json", "--verbose"]
    if "--allowedTools" not in out and "--dangerously-skip-permissions" not in out:
        out += ["--allowedTools", "Read,Glob,Grep,Bash(git diff:*),Bash(git status:*),Bash(git log:*)" + ("" if review else ",Edit,MultiEdit,Write")]
    return out


def agent_words(raw, live=False):
    """The words in what an agent printed. An agent that reports its work as one JSON event on each line (Claude Code,
    stream-json) gives its texts and, for the live view, the name of each step. Any other output is given back as it is."""
    texts, result, found = [], None, False
    for line in raw.splitlines():
        if line.startswith("{"):
            try:
                d = json.loads(line)
            except ValueError:
                if '"type"' in line[:200]:
                    continue   # an event that is still being written, or was cut
                d = None
            if isinstance(d, dict) and isinstance(d.get("type"), str):
                found = True
                if d["type"] == "result" and isinstance(d.get("result"), str):
                    result = d["result"]
                message = d.get("message") if d["type"] == "assistant" else None
                parts = message.get("content") if isinstance(message, dict) else None
                for c in parts if isinstance(parts, list) else []:
                    if isinstance(c, dict) and c.get("type") == "text" and isinstance(c.get("text"), str):
                        texts.append(c["text"])
                    elif live and isinstance(c, dict) and c.get("type") == "tool_use":
                        given = c.get("input") if isinstance(c.get("input"), dict) else {}
                        what = next((given[k] for k in ("file_path", "path", "pattern", "command") if isinstance(given.get(k), str)), "")
                        texts.append(("%s %s" % (str(c.get("name", ""))[:40], what.replace(tree_dir(), "").lstrip("/\\").replace("\n", " ")[:160])).strip())
                continue
        texts.append(line)
    if not found:
        return raw
    if live or result is None:
        return "\n".join(texts)
    # The last message is the summary. The request lines of the earlier messages count too.
    asked = [t for text in texts for t in text.splitlines() if t.strip().startswith("@@") and t not in result.splitlines()]
    return "\n".join([result] + asked)


def end_group(p):
    """Ends the agent and every program it started."""
    try:
        os.killpg(p.pid, signal.SIGKILL)
    except (AttributeError, OSError):
        p.kill()


def tree_agent(seconds, nbytes, review=False):
    """The coding agent works in the working copy, with the request on its standard input. It changes nothing live.
    A review (W-1111) reads the change; what the reviewing agent edits is put back to the change as it was."""
    argv = agent_argv()
    if not argv:
        return emit(ok=False, reason="no-agent", error="No coding agent program is set on this box.")
    tree = tree_dir()
    if not os.path.exists(os.path.join(tree, ".git")):
        return emit(ok=False, reason="no-tree", error="There is no working copy. Open one first.")
    if WORK and not shutil.which("bwrap") and not may_run_open():
        return emit(ok=False, reason="not-contained", error="This box cannot close the agent in. Install the bubblewrap program on the box.")
    seconds = max(AGENT_MIN_S, min(int(seconds), AGENT_MAX_S))
    nbytes = max(AGENT_MIN_B, min(int(nbytes), AGENT_MAX_B))
    request = sys.stdin.read(REQUEST_MAX)
    # The program gets a short list of plain values. It keeps its own sign-in in the home folder.
    env = {k: os.environ[k] for k in ("PATH", "HOME", "USER", "LOGNAME", "LANG", "LC_ALL", "TERM", "TZ", "TMPDIR",
                                       "XDG_CONFIG_HOME", "XDG_DATA_HOME", "XDG_CACHE_HOME") if k in os.environ}
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    if review:
        # The index keeps the change as it is now. After the review the files are put back from it.
        a = git(["add", "-A", "--", ".", ":(exclude)vendor", ":(exclude)node_modules"], tree)
        if a.returncode:
            return emit(ok=False, reason="no-tree", error="git add failed: " + a.stderr.strip()[:300])
    out_path = work_out() if WORK else os.path.join(STATE, "agent-out-%d" % os.getpid())
    run_argv, kept, home, raw_max = argv, False, None, nbytes
    if WORK:
        run_argv = agent_flags(argv, review)
        raw_max = STREAM_B if "stream-json" in run_argv else nbytes
        if not may_run_open():
            # The program finds a home folder of its own, with a copy of its settings file. The copy goes away after the run.
            home = os.path.join(STATE, "work", WORK + ".home")
            shutil.rmtree(home, ignore_errors=True)
            os.makedirs(home, mode=0o700)
            if os.path.isfile(os.path.join(HOME, ".claude.json")):
                shutil.copyfile(os.path.join(HOME, ".claude.json"), os.path.join(home, ".claude.json"))
            run_argv, kept = contained(run_argv, tree, review, home)
    start, timed_out, cut, p = time.time(), False, False, None
    with open(out_path, "wb") as out:
        try:
            p = subprocess.Popen(run_argv, cwd=tree, stdin=subprocess.PIPE, stdout=out, stderr=subprocess.DEVNULL, env=env, start_new_session=True)
        except OSError as e:
            if home:
                shutil.rmtree(home, ignore_errors=True)
            return emit(ok=False, reason="did-not-start", error=str(e)[:300])
        if WORK:
            with open(work_pid(), "w", encoding="utf-8") as f:
                f.write(str(p.pid))
        try:
            p.stdin.write(request.encode("utf-8"))
            p.stdin.close()
        except OSError:
            pass
        while p.poll() is None:
            if time.time() - start > seconds:
                timed_out = True
                end_group(p)
                break
            if os.path.getsize(out_path) > raw_max:
                cut = True
                end_group(p)
                break
            time.sleep(0.2)
        p.wait()
    size = os.path.getsize(out_path)
    with open(out_path, "rb") as f:
        text = f.read(raw_max).decode("utf-8", errors="replace")
    cut = cut or size > raw_max
    if WORK:
        text = agent_words(text)
        cut = cut or len(text) > nbytes
        text = text[:nbytes]
        try:
            os.unlink(work_pid())
        except OSError:
            pass
        if home:
            shutil.rmtree(home, ignore_errors=True)
    if not WORK:
        os.unlink(out_path)
    if review:
        put_back(tree)
    record(kind="lab-agent", result="exit %s" % p.returncode, timed_out=timed_out, cut=cut, work=WORK, review=review, contained=kept)
    return emit(ok=True, output=scrub(text), timed_out=timed_out, cut=cut,
                exit=p.returncode, seconds=int(time.time() - start), contained=kept)


def work_status():
    """W-1111: what tree-status says, and whether an agent of a change request runs in a contained place on this box."""
    argv = agent_argv()
    try:
        open_ids = sorted(n for n in os.listdir(os.path.join(STATE, "work")) if CHANGE_ID.match(n))
    except OSError:
        open_ids = []
    return emit(ok=True, agent=argv is not None, agent_program=os.path.basename(argv[0]) if argv else None,
                php=shutil.which(php()[0]) is not None, contained=shutil.which("bwrap") is not None and not may_run_open(),
                runs=shutil.which("bwrap") is not None or may_run_open(), open=open_ids[:200],
                base=git(["rev-parse", "HEAD"], REPO).stdout.strip() or None)


def work_progress():
    """W-1111: the end of what the agent of this change request printed so far. A file that is written to is a running agent."""
    try:
        size = os.path.getsize(work_out())
        with open(work_out(), "rb") as f:
            back = PROGRESS_B * 128   # one event line can be long, so more is read than is shown
            f.seek(max(0, size - back))
            data = f.read(back)
        age = time.time() - os.path.getmtime(work_out())
    except OSError:
        return emit(ok=True, text="", bytes=0, quiet_seconds=None)
    text = data.decode("utf-8", errors="replace")
    if size > back and "\n" in text:
        text = text.split("\n", 1)[1]
    text = scrub(agent_words(text, live=True))
    if len(text) > PROGRESS_B:
        text = text[-PROGRESS_B:].split("\n", 1)[-1]
    return emit(ok=True, text=text, bytes=size, quiet_seconds=int(age))


def work_stop():
    """W-1111: ends the agent run of this change request. The run then answers that the program ended with an error."""
    try:
        pid = int(read(work_pid()))
        # The number is used only while it is still the agent this program started: the first of its own group.
        if pid > 1 and os.getpgid(pid) == pid:
            os.killpg(pid, signal.SIGKILL)
    except (AttributeError, OSError, ValueError):
        return emit(ok=True, stopped=False)
    record(kind="lab-agent", result="stopped", work=WORK)
    return emit(ok=True, stopped=True)


def work_close():
    """W-1111: removes the working copy of this change request, its output file and its branch. The live code is not touched."""
    tree = tree_dir()
    branch = git(["rev-parse", "--abbrev-ref", "HEAD"], tree).stdout.strip() if os.path.exists(os.path.join(tree, ".git")) else ""
    if os.path.exists(os.path.join(tree, ".git")):
        git(["worktree", "remove", "--force", tree], REPO)
    shutil.rmtree(tree, ignore_errors=True)
    git(["worktree", "prune"], REPO)
    if WORK_BRANCH.match(branch):
        git(["branch", "-D", branch], REPO)
    shutil.rmtree(os.path.join(STATE, "work", WORK + ".home"), ignore_errors=True)
    for f in (work_out(), work_pid()):
        try:
            os.unlink(f)
        except OSError:
            pass
    record(kind="lab-tree", result="closed", work=WORK)
    return emit(ok=True)


def run_app(args, timeout=DEPLOY_S):
    """One fixed artisan step inside the app. Returns (exit code, the last part of the output)."""
    try:
        r = subprocess.run(app_exec() + ["php", "artisan"] + args, cwd=REPO, capture_output=True, text=True, encoding="utf-8",
                           errors="replace", timeout=timeout, stdin=subprocess.DEVNULL)
        return r.returncode, scrub((r.stdout + r.stderr).strip())[-1500:]
    except subprocess.TimeoutExpired:
        return 124, "Stopped after %d seconds." % timeout
    except OSError as e:
        return 127, str(e)[:300]


def load_stack():
    try:
        with open(os.path.join(applied_dir(), "stack.json"), encoding="utf-8") as f:
            s = json.load(f)
        return [x for x in s if isinstance(x, str)] if isinstance(s, list) else []
    except (OSError, ValueError):
        return []


def save_stack(stack):
    os.makedirs(applied_dir(), mode=0o700, exist_ok=True)
    with open(os.path.join(applied_dir(), "stack.json"), "w", encoding="utf-8") as f:
        json.dump(stack, f)


def reload_app():
    notes = []
    for step in (["optimize:clear"], ["queue:restart"]):
        code, _ = run_app(step, 300)
        notes.append("php artisan %s: exit %d" % (step[0], code))
    return notes


def tree_apply(pid, want):
    """The fixed deploy step. Backup first, then the approved diff goes into the live tree, then the app reloads."""
    if not CHANGE_ID.match(pid) or not HEX64.match(want):
        return emit(ok=False, error="A change id and a hash are needed.")
    patch = sys.stdin.read()
    if sha(patch) != want:
        record(kind="lab-tree", id=pid, result="refused: not the approved diff")
        return emit(ok=False, error="This is not the approved change. Nothing was changed.")
    current, _, err = tree_diff()
    if err or sha(current) != want:
        record(kind="lab-tree", id=pid, result="refused: the working copy changed")
        return emit(ok=False, error=err or "The working copy changed after the approval. Nothing was changed.")
    files = patch_files(patch)
    bad = [f for f in (files or ["(unreadable)"]) if files is None or never_path(f)]
    if bad:
        record(kind="lab-tree", id=pid, result="refused: protected path")
        return emit(ok=False, error="This change touches files the lab may never change: " + ", ".join(bad)[:500])
    head = git(["rev-parse", "HEAD"], REPO).stdout.strip()
    fits = git(["apply", "--check", "--whitespace=nowarn", "-"], REPO, inp=patch)
    if fits.returncode:
        return emit(ok=False, error="The change does not fit the live code. Nothing was changed. " + fits.stderr.strip()[:500])
    new_migrations = [f for f in files if f.startswith("database/migrations/") and not os.path.exists(os.path.join(REPO, f))]
    marker = None
    if any(f.startswith("database/migrations/") for f in files):
        code, out = run_app(["backup:database"])
        marker = {"step": "php artisan backup:database", "exit": code, "at": time.strftime("%Y-%m-%d %H:%M:%S"), "output": out[-500:]}
        if code:
            record(kind="lab-tree", id=pid, result="refused: the database backup failed")
            return emit(ok=False, error="The database backup failed, so nothing was changed.", db_marker=marker)
    os.makedirs(applied_dir(), mode=0o700, exist_ok=True)
    with open(os.path.join(applied_dir(), pid + ".patch"), "w", encoding="utf-8") as f:
        f.write(patch)
    with open(os.path.join(applied_dir(), pid + ".json"), "w", encoding="utf-8") as f:
        json.dump({"id": pid, "base": head, "hash": want, "files": files, "migrations": len(new_migrations), "db_marker": marker,
                   "at": time.strftime("%Y-%m-%d %H:%M:%S")}, f)
    done = git(["apply", "--whitespace=nowarn", "-"], REPO, inp=patch)
    if done.returncode:
        record(kind="lab-tree", id=pid, result="failed: git apply")
        return emit(ok=False, error="git apply failed. " + done.stderr.strip()[:500])
    notes = []
    if new_migrations:
        code, out = run_app(["migrate", "--force"])
        notes.append("php artisan migrate: exit %d" % code)
        if code:
            git(["apply", "-R", "--whitespace=nowarn", "-"], REPO, inp=patch)
            record(kind="lab-tree", id=pid, result="failed: migrate, taken back out")
            return emit(ok=False, error="The database update failed, so the change was taken back out.", output=out)
    notes += reload_app()
    stack = load_stack()
    stack.append(pid)
    save_stack(stack)
    record(kind="lab-tree", id=pid, result="applied", files=files, base=head)
    return emit(ok=True, base=head, files=files, db_marker=marker, rollback=["box_admin.py", "lab", "tree-rollback", pid],
                output="\n".join(notes))


def tree_rollback(pid):
    """Undo the last applied change: the database steps it added first, then its code, then the app reloads."""
    if not CHANGE_ID.match(pid):
        return emit(ok=False, error="A change id is needed.")
    stack = load_stack()
    if not stack or stack[-1] != pid:
        return emit(ok=False, error="Only the last applied change can be rolled back.")
    try:
        with open(os.path.join(applied_dir(), pid + ".json"), encoding="utf-8") as f:
            rec = json.load(f)
        patch = read(os.path.join(applied_dir(), pid + ".patch"))
    except (OSError, ValueError):
        return emit(ok=False, error="The record of that change is missing.")
    fits = git(["apply", "-R", "--check", "--whitespace=nowarn", "-"], REPO, inp=patch)
    if fits.returncode:
        return emit(ok=False, error="The live code changed after this change, so it cannot be taken out cleanly. Nothing was changed.")
    notes = []
    steps = int(rec.get("migrations") or 0)
    if steps > 0:
        code, out = run_app(["migrate:rollback", "--step=%d" % steps, "--force"])
        notes.append("php artisan migrate:rollback: exit %d" % code)
        if code:
            return emit(ok=False, error="The database could not be taken back. Nothing else was changed.", output=out)
    done = git(["apply", "-R", "--whitespace=nowarn", "-"], REPO, inp=patch)
    if done.returncode:
        return emit(ok=False, error="git apply -R failed. " + done.stderr.strip()[:500], output="\n".join(notes))
    notes += reload_app()
    stack.pop()
    save_stack(stack)
    record(kind="lab-tree", id=pid, result="rolled back", base=rec.get("base"))
    return emit(ok=True, base=rec.get("base"), output="\n".join(notes))


def host_agent():
    """The module of the device service that runs the assistant's agent program. Its checks are the ones used here."""
    sys.path.insert(0, os.path.join(REPO, "device-control"))
    import host_agent as h   # noqa: E402
    return h


def assistant_agent_set(folder, argv):
    """The owner names the agent program the assistant may run on this box, and its folder (lane wb-agent)."""
    h = host_agent()
    program = shutil.which(argv[0])
    if not program:
        print("That program is not installed for this account: " + argv[0][:200])
        return 1
    if any(len(a) > 200 or not all(32 <= ord(c) < 127 for c in a) for a in argv):
        print("Each part of the command must be plain text, at most 200 characters.")
        return 1
    why = h.folder_problem(folder)
    if why:
        print(why)
        return 1
    os.makedirs(STATE, mode=0o700, exist_ok=True)
    path = os.path.join(STATE, "assistant-agent.json")
    with open(path, "w", encoding="utf-8") as f:
        # The path as named, not the file the link points to: the program's own updater moves the link to
        # a new version file (seen on Voyager: ~/.local/bin/claude -> .../versions/2.1.352), and the name
        # of the link is what says which program it is.
        json.dump({"argv": [os.path.abspath(program)] + argv[1:], "folder": os.path.realpath(folder)}, f)
    os.chmod(path, 0o600)
    record(kind="assistant-agent", result="set: " + os.path.basename(program))
    ask = "yes" if os.path.basename(program) in h.ASK_FLAGS else "no, only coding requests"
    print("The agent program of the assistant is set: %s, folder %s. It answers plain questions: %s." % (os.path.basename(program), os.path.realpath(folder), ask))
    print("Sign in to it once in a terminal of this account, then switch it on in the node under Coding agent.")
    return 0


def assistant_agent_status():
    h = host_agent()
    conf, why = h.setting()
    if conf is None:
        return emit(ok=False, reason=why)
    return emit(ok=True, program=os.path.basename(conf["argv"][0]), folder=conf["folder"],
                ask=os.path.basename(conf["argv"][0]) in h.ASK_FLAGS)


def main(argv):
    # Lane wb-agent: the agent program of the assistant, set by the owner at the box.
    if argv[:2] == ["assistant", "agent-set"] and len(argv) >= 5 and argv[2] == "--folder":
        return assistant_agent_set(argv[3], argv[4:])
    if argv == ["assistant", "agent-status"]:
        return assistant_agent_status()
    if argv == ["assistant", "agent-clear"]:
        try:
            os.unlink(os.path.join(STATE, "assistant-agent.json"))
        except OSError:
            pass
        print("The agent program of the assistant is removed.")
        return 0
    if len(argv) >= 2 and argv[0] == "run":
        return run(argv[1], argv[3] if len(argv) > 3 and argv[2] == "--why" else "")
    if len(argv) == 2 and argv[0] == "grant" and argv[1].isdigit():
        return grant(argv[1])
    if argv == ["off"]:
        try:
            os.unlink(os.path.join(STATE, "grant"))
        except OSError:
            pass
        print("Admin mode off.")
        return 0
    if argv == ["log"]:
        try:
            print("".join(open(os.path.join(STATE, "log.jsonl")).readlines()[-20:]), end="")
        except OSError:
            print("No entries.")
        return 0
    if argv[:1] == ["lab"] and len(argv) >= 2:
        verb = argv[1]
        if verb == "stage" and len(argv) == 3:
            rel = lab_rel(argv[2])
            if not rel:
                print("Only files under %s can be changed here." % ", ".join(LAB_DIRS))
                return 1
            dst = os.path.join(LAB, rel)
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copy2(os.path.join(REPO, rel), dst)
            print(dst)
            return 0
        if verb == "diff":
            print(diff() or "No changes.")
            return 0
        if verb == "check":
            bad = check()
            print("\n".join(bad) or "Checks passed.")
            return 1 if bad else 0
        if verb == "discard":
            shutil.rmtree(LAB, ignore_errors=True)
            return 0
        if verb == "propose" and len(argv) == 3:
            return propose(argv[2])
        if verb == "undo":
            return undo()
        # The change lab of the website. Each verb takes a fixed list of arguments.
        if verb == "tree-status" and len(argv) == 2:
            return tree_status()
        if verb == "tree-open" and len(argv) == 2:
            return tree_open()
        if verb == "tree-diff" and len(argv) == 2:
            text, files, err = tree_diff()
            return emit(ok=err is None, error=err, diff=text or "", files=files, hash=sha(text or ""))
        if verb == "tree-check":
            return tree_check(argv[2:])
        if verb == "tree-agent" and len(argv) == 6 and argv[2] == "--seconds" and argv[3].isdigit() and argv[4] == "--bytes" and argv[5].isdigit():
            return tree_agent(int(argv[3]), int(argv[5]))
        if verb == "tree-apply" and len(argv) == 5 and argv[3] == "--hash":
            return tree_apply(argv[2], argv[4])
        if verb == "tree-rollback" and len(argv) == 3:
            return tree_rollback(argv[2])
        # W-1111: the same steps in the working copy of one change request.
        if verb == "work-status" and len(argv) == 2:
            return work_status()
        if verb.startswith("work-") and len(argv) >= 3:
            if not CHANGE_ID.match(argv[2]):
                return emit(ok=False, error="A change id is needed.")
            global WORK
            WORK = argv[2]
            rest = argv[3:]
            if verb in ("work-open", "work-take") and len(rest) == 1:
                return tree_open(rest[0], sys.stdin.read() if verb == "work-take" else None)
            if verb == "work-diff" and not rest:
                text, files, err = tree_diff()
                return emit(ok=err is None, error=err, diff=text or "", files=files, hash=sha(text or ""))
            if verb == "work-check":
                return tree_check(rest)
            if verb in ("work-agent", "work-review") and len(rest) == 4 and rest[0] == "--seconds" and rest[1].isdigit() and rest[2] == "--bytes" and rest[3].isdigit():
                return tree_agent(int(rest[1]), int(rest[3]), verb == "work-review")
            if verb == "work-progress" and not rest:
                return work_progress()
            if verb == "work-stop" and not rest:
                return work_stop()
            if verb == "work-join" and len(rest) == 2 and rest[0] == "--hash":
                return tree_apply(argv[2], rest[1])
            if verb == "work-close" and not rest:
                return work_close()
        if verb == "agent-set" and len(argv) >= 3:
            return agent_set(argv[2:])
        # Work row W-0553: the owner allows the node in the container to run the tree verbs through the box service.
        if verb in ("bridge-on", "bridge-off") and len(argv) == 2:
            return lab_bridge(verb == "bridge-on")
        if verb == "bridge-status" and len(argv) == 2:
            print("The lab bridge is %s." % ("on" if lab_settings().get("bridge") is True else "off"))
            return 0
        if verb == "agent-clear" and len(argv) == 2:
            try:
                os.unlink(os.path.join(STATE, "agent.json"))
            except OSError:
                pass
            print("The coding agent of the lab is removed.")
            return 0
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
