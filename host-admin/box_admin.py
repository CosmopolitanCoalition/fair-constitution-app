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

There is no network listener and no web route. Approval is a click on the box's own display (swaynag).
Limit, stated plainly: a program already running as this user can get around any check made by this user.
The checks stop mistakes, and stop an assistant that is only given this command. They are not a sandbox.
Based on the admin mode and the lab of the Voyager assistant.
"""
import difflib
import json
import os
import re
import shutil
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


def main(argv):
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
    print(__doc__)
    return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
