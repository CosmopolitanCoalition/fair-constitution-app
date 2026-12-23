#!/usr/bin/env python3
"""Update and roll back the node from its update page (W-0650, lane node-update).

The box service (device_control.py) answers POST /update for the node on this machine only, with the same
token as its other calls. The body names one verb:

  {"verb": "state"}                                   the current or last run, the history, the running version
  {"verb": "start", "kind": "update", "tag": "v..."}  start an update to that released version
  {"verb": "start", "kind": "rollback", "restore_data": false}   go back to the version before the last update

There is no command text. Each step is a fixed list of arguments. The caller gives only the release tag, which
must match a plain pattern, and the yes or no of "also restore data". A start writes the run and starts a worker
process of this file ("node_update.py work <run id>"), so a restart of the app or of the box service does not
stop it. The worker writes every step with its time to a small state file. The page reads that file through the
box service. One run at a time: a lock file is made with exclusive create, and a lock of a process that ended is
cleared.

The steps of an update:
  check_tree  the live code has no local change (a change of the change lab, or an edit by hand)
  record      the running commit and version
  fetch       the tag of the release from the code source of the installer
  verify      a signed tag when the box asks for one, and always the checksum list of the release (RELEASE.sha256):
              every file of the release has the listed SHA-256, and no file is missing or extra. Nothing on the
              box has changed before this step passes.
  backup      the environment file, a full copy of the database (pg_dump), and the interface files
  switch      the code of the release
  packages    the PHP packages, only when composer.lock changed
  interface   the prebuilt interface files of the release (checksum checked), or a build only when the box has
              the memory for it (build_min_mb), or nothing when the interface did not change
  migrate     the database changes
  restart     the app, then its caches are cleared, then the queue and the scheduler, in that order
  health      the node answers on its health address and reports the new commit
A failed step stops the update. When the code was already switched, the worker rolls back by itself: the old
code, its packages and interface files, the database copy when the migrate step had started, a restart and a check.

Roll back from the page: the database changes of the update are taken back with their own down steps (the
default, the data is kept), or the database copy made before the update is put back when the owner chose
"also restore data". Then the old code, packages and interface files, a restart and a check.

Settings, all optional: ~/.config/statecraft-device/update.json
  repo                the folder of the node's code (default: the folder above this file, when it holds artisan)
  state               the folder of the state file, the history and the backups (~/.local/state/statecraft-update)
  remote              the git remote of the code source (origin)
  assets_url          the address the release files are downloaded from (from the remote, for a GitHub address)
  require_signed_tag  true: refuse a tag that git verify-tag does not accept (needs the release key on the box)
  app_exec, db_exec   how to run a command in the app and in the database container (docker compose exec -T ...)
  compose             how to run docker compose ([docker, compose])
  build_exec          how to run npm for a build (docker compose exec -T vite)
  build_min_mb        the free memory a build of the interface needs (3072)
  restart_services    the services to restart, in order; the first one is the app (app, horizon, scheduler)
  health_url          the address that answers 200 when the node is up (http://127.0.0.1:<NGINX_HOST_PORT>/up)
  health_seconds      how long the check waits (180)
  backup_room         the share of the database size the copy needs free on disk (0.6)
  keep_backups        how many update backups stay (2)
"""
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tarfile
import threading
import time
import urllib.request
import uuid

CONF = os.path.expanduser("~/.config/statecraft-device")
HERE = os.path.dirname(os.path.abspath(__file__))
TAG = re.compile(r"^v[0-9][0-9A-Za-z.-]{0,39}$")
RUN_ID = re.compile(r"^[0-9a-f]{32}$")
COMMIT = re.compile(r"^[0-9a-f]{40,64}$")
NAME = re.compile(r"^[A-Za-z0-9_]{1,63}$")
REMOTE = re.compile(r"^[A-Za-z0-9_.-]{1,40}$")
SERVICE = re.compile(r"^[a-z0-9][a-z0-9_-]{0,39}$")
ASSET = re.compile(r"^[A-Za-z0-9._-]{1,100}\.tar\.gz$")
SUM_LINE = re.compile(r"^([0-9a-f]{64})  (.+)$")
INTERFACE_PATHS = ["resources/js", "resources/css", "package.json", "package-lock.json", "vite.config.js"]
HISTORY_ROWS = 20
STALE_LOCK_S = 120


class Fail(Exception):
    """A step failed. The text is shown to the owner."""


class Skip(Exception):
    """A step had nothing to do. The text says why."""


# ---------------------------------------------------------------- settings
def settings():
    try:
        with open(os.path.join(CONF, "update.json"), encoding="utf-8") as f:
            s = json.load(f)
        return s if isinstance(s, dict) else {}
    except (OSError, ValueError):
        return {}


def argv(s, name, default):
    v = s.get(name)
    return list(v) if isinstance(v, list) and v and all(isinstance(x, str) and x for x in v) else list(default)


def number(s, name, default, low, high):
    v = s.get(name)
    return max(low, min(high, v)) if isinstance(v, (int, float)) and not isinstance(v, bool) else default


def repo_dir(s):
    """The folder of the node's code, or None when it is not a git copy of the app."""
    r = s.get("repo")
    path = os.path.realpath(os.path.expanduser(r)) if isinstance(r, str) and r else os.path.realpath(os.path.join(HERE, ".."))
    return path if os.path.isfile(os.path.join(path, "artisan")) and os.path.exists(os.path.join(path, ".git")) else None


def state_dir(s):
    d = s.get("state")
    return os.path.realpath(os.path.expanduser(d)) if isinstance(d, str) and d else os.path.expanduser("~/.local/state/statecraft-update")


def env_values(repo):
    """The plain KEY=value lines of the node's .env file. Values are read, never printed."""
    out = {}
    try:
        with open(os.path.join(repo, ".env"), encoding="utf-8", errors="replace") as f:
            for line in f:
                m = re.match(r"^([A-Z0-9_]+)=(.*)$", line.strip())
                if m:
                    out[m.group(1)] = m.group(2).strip().strip('"').strip("'")
    except OSError:
        pass
    return out


# ---------------------------------------------------------------- the box: every outside action goes through here
class Box:
    """The real actions on this machine. The tests give a fake with the same methods."""

    def run(self, args, cwd, timeout=600, stdin_path=None, stdout_path=None, full=False):
        """Runs one fixed argument list without a shell. Returns (exit code, the output). The output is cut to its
        last part, unless full is true: the git reads of a release (its file list, its checksum list, its release
        file) need the whole output."""
        try:
            fin = open(stdin_path, "rb") if stdin_path else subprocess.DEVNULL
            fout = open(stdout_path, "wb") if stdout_path else subprocess.PIPE
            try:
                r = subprocess.run(args, cwd=cwd, stdin=fin, stdout=fout, stderr=subprocess.PIPE, timeout=timeout)
            finally:
                if stdin_path:
                    fin.close()
                if stdout_path:
                    fout.close()
            text = (r.stdout or b"").decode("utf-8", "replace") if not stdout_path else ""
            out = (text + (r.stderr or b"").decode("utf-8", "replace")).strip()
            return r.returncode, out if full else out[-2000:]
        except subprocess.TimeoutExpired:
            return 124, "Stopped after %d seconds." % timeout
        except OSError as e:
            return 127, str(e)[:300]

    def hash_blobs(self, repo, oids):
        """The SHA-256 of each git object named, read in one git cat-file process."""
        p = subprocess.Popen(["git", "-C", repo, "cat-file", "--batch"], stdin=subprocess.PIPE, stdout=subprocess.PIPE)

        def feed():
            try:
                for o in oids:
                    p.stdin.write((o + "\n").encode())
                p.stdin.close()
            except OSError:
                pass
        t = threading.Thread(target=feed, daemon=True)
        t.start()
        out = {}
        for _ in oids:
            head = p.stdout.readline().decode().split()
            if len(head) != 3:
                break
            left, h = int(head[2]), hashlib.sha256()
            while left > 0:
                chunk = p.stdout.read(min(left, 1 << 20))
                if not chunk:
                    break
                h.update(chunk)
                left -= len(chunk)
            p.stdout.read(1)
            out[head[0]] = h.hexdigest()
        p.stdout.close()
        p.wait()
        return out

    def download(self, url, path, timeout=600):
        req = urllib.request.Request(url, headers={"User-Agent": "statecraft-node-update"})
        with urllib.request.urlopen(req, timeout=timeout) as r, open(path, "wb") as f:
            shutil.copyfileobj(r, f)

    def http_ok(self, url):
        try:
            with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "statecraft-node-update"}), timeout=10) as r:
                return r.status == 200
        except Exception:
            return False

    def mem_available_mb(self):
        try:
            with open("/proc/meminfo") as f:
                for line in f:
                    if line.startswith("MemAvailable:"):
                        return int(line.split()[1]) // 1024
        except (OSError, ValueError):
            pass
        return 0

    def disk_free_mb(self, path):
        try:
            return shutil.disk_usage(path).free // (1024 * 1024)
        except OSError:
            return 0

    def sleep(self, seconds):
        time.sleep(seconds)

    def alive(self, pid):
        try:
            os.kill(pid, 0)
            return True
        except (OSError, TypeError, ValueError):
            return False

    def spawn(self, run_id):
        """Starts the worker. In its own systemd unit when it can, so a restart of the box service does not end it."""
        me = os.path.abspath(__file__)
        if shutil.which("systemd-run"):
            r = subprocess.run(["systemd-run", "--user", "--collect", "--quiet", "--unit", "statecraft-update-" + run_id[:12],
                                sys.executable, me, "work", run_id], capture_output=True, timeout=30)
            if r.returncode == 0:
                return True
        subprocess.Popen([sys.executable, me, "work", run_id], start_new_session=True,
                         stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        return True


# ---------------------------------------------------------------- files of the state folder
def write_json(path, data):
    os.makedirs(os.path.dirname(path), mode=0o700, exist_ok=True)
    tmp = "%s.%d.tmp" % (path, os.getpid())
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f)
    os.replace(tmp, path)


def read_json(path):
    try:
        with open(path, encoding="utf-8") as f:
            d = json.load(f)
        return d if isinstance(d, dict) else None
    except (OSError, ValueError):
        return None


def now():
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())


def lock_held(sdir, box):
    """The run id of a live lock, or None. A lock of an ended process, or an unclaimed one that is old, is cleared."""
    path = os.path.join(sdir, "lock.json")
    d = read_json(path)
    if d is None:
        if os.path.exists(path):
            try:
                if time.time() - os.path.getmtime(path) > STALE_LOCK_S:
                    os.unlink(path)
                    return None
            except OSError:
                return None
            return "unknown"
        return None
    pid = d.get("pid")
    if isinstance(pid, int) and box.alive(pid):
        return d.get("run_id") or "unknown"
    if pid is None and time.time() - float(d.get("at") or 0) < STALE_LOCK_S:
        return d.get("run_id") or "unknown"
    try:
        os.unlink(path)
    except OSError:
        pass
    return None


def take_lock(sdir, run_id):
    """Exclusive create of the lock file. False when another run holds it."""
    os.makedirs(sdir, mode=0o700, exist_ok=True)
    try:
        fd = os.open(os.path.join(sdir, "lock.json"), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    except FileExistsError:
        return False
    with os.fdopen(fd, "w") as f:
        json.dump({"run_id": run_id, "pid": None, "at": time.time()}, f)
    return True


def drop_lock(sdir, run_id):
    path = os.path.join(sdir, "lock.json")
    d = read_json(path)
    if d is not None and d.get("run_id") == run_id:
        try:
            os.unlink(path)
        except OSError:
            pass


# ---------------------------------------------------------------- one run
class Run:
    def __init__(self, box, s, repo, sdir, run_id, spec):
        self.box, self.s, self.repo, self.sdir, self.id, self.spec = box, s, repo, sdir, run_id, spec
        self.app = argv(s, "app_exec", ["docker", "compose", "exec", "-T", "app"])
        self.db = argv(s, "db_exec", ["docker", "compose", "exec", "-T", "postgres"])
        self.compose = argv(s, "compose", ["docker", "compose"])
        self.build = argv(s, "build_exec", ["docker", "compose", "exec", "-T", "vite"])
        self.services = [x for x in argv(s, "restart_services", ["app", "horizon", "scheduler"]) if SERVICE.match(x)]
        self.remote = s["remote"] if isinstance(s.get("remote"), str) and REMOTE.match(s["remote"]) else "origin"
        env = env_values(repo)
        self.db_user = env.get("DB_USERNAME") if NAME.match(env.get("DB_USERNAME", "")) else "fc_user"
        self.db_name = env.get("DB_DATABASE") if NAME.match(env.get("DB_DATABASE", "")) else "fair_constitution"
        port = env.get("NGINX_HOST_PORT", "8080").split("#")[0].strip().rsplit(":", 1)[-1]   # the value may be 127.0.0.1:8181
        self.health_url = s.get("health_url") if isinstance(s.get("health_url"), str) and re.match(r"^https?://(127\.0\.0\.1|localhost|\[::1\])[:/]", s.get("health_url", "")) \
            else "http://127.0.0.1:%s/up" % (port if port.isdigit() else "8080")
        self.backup = os.path.join(sdir, "backups", run_id)
        self.st = {"run_id": run_id, "kind": spec["kind"], "status": "running", "tag": spec.get("tag"), "restore_data": bool(spec.get("restore_data")),
                   "from": None, "to": None, "steps": [], "error": None, "irreversible": [], "migrations": 0,
                   "started_at": now(), "finished_at": None}
        self.migrate_started = False

    # ---- the record
    def save(self):
        write_json(os.path.join(self.sdir, "state.json"), self.st)

    def step(self, name, fn):
        row = {"name": name, "status": "running", "started_at": now(), "ended_at": None, "detail": ""}
        self.st["steps"].append(row)
        self.save()
        try:
            row["detail"] = str(fn() or "")[:1000]
            row["status"] = "done"
        except Skip as e:
            row["status"], row["detail"] = "skipped", str(e)[:1000]
        except Fail as e:
            row["status"], row["detail"] = "failed", str(e)[:1000]
            row["ended_at"] = now()
            self.save()
            raise
        except Exception as e:   # an unexpected error is a failed step, with its text
            row["status"], row["detail"] = "failed", ("Unexpected error: %s" % e)[:1000]
            row["ended_at"] = now()
            self.save()
            raise Fail(row["detail"])
        row["ended_at"] = now()
        self.save()

    def finish(self, status, error=None):
        self.st["status"], self.st["error"], self.st["finished_at"] = status, error, now()
        self.save()
        os.makedirs(self.sdir, mode=0o700, exist_ok=True)
        with open(os.path.join(self.sdir, "history.jsonl"), "a", encoding="utf-8") as f:
            f.write(json.dumps({k: self.st[k] for k in ("run_id", "kind", "status", "tag", "restore_data", "from", "to", "error", "started_at", "finished_at")}
                               | {"failed_step": next((x["name"] for x in self.st["steps"] if x["status"] == "failed"), None)}) + "\n")

    # ---- small helpers
    def git(self, args, timeout=600):
        return self.box.run(["git", "-C", self.repo] + args, self.repo, timeout, full=True)

    def head(self):
        code, out = self.git(["rev-parse", "HEAD"], 60)
        c = out.strip().splitlines()[-1] if out.strip() else ""
        if code or not COMMIT.match(c):
            raise Fail("The running commit could not be read.")
        return c

    def version_at(self, commit):
        code, out = self.git(["show", "%s:RELEASE.json" % commit], 60)
        try:
            v = json.loads(out).get("version") if code == 0 else None
        except (ValueError, AttributeError):
            v = None
        return v if isinstance(v, str) and len(v) <= 40 else None

    def artisan(self, args, timeout=600):
        return self.box.run(self.app + ["php", "artisan"] + args, self.repo, timeout)

    def changed(self, a, b, paths):
        code, _ = self.git(["diff", "--quiet", a, b, "--"] + paths, 120)
        return code != 0

    # ---- steps shared by update and rollback
    def check_tree(self):
        code, out = self.git(["status", "--porcelain", "--untracked-files=no"], 120)
        if code:
            raise Fail("git status failed: " + out[-300:])
        if out.strip():
            raise Fail("The code on this box has local changes, for example from the change lab. Roll those back first. Nothing was changed.")
        return "No local changes."

    def switch(self, commit):
        code, out = self.git(["-c", "advice.detachedHead=false", "checkout", "-q", "--detach", commit])
        if code:
            raise Fail("The code could not be switched: " + out[-300:])
        return "Now at %s." % commit[:12]

    def packages(self, a, b):
        if not self.changed(a, b, ["composer.lock"]):
            raise Skip("The PHP packages did not change.")
        code, out = self.box.run(self.app + ["composer", "install", "--no-interaction", "--prefer-dist", "--optimize-autoloader"], self.repo, 1800)
        if code:
            raise Fail("The PHP packages could not be installed: " + out[-500:])
        return "PHP packages installed."

    def put_build(self, source_dir, name="build"):
        """Puts a folder of interface files in place of public/build, or of the texts in public/i18n.
        The old folder is removed after the swap."""
        live = os.path.join(self.repo, "public", name)
        new, old = live + ".new-" + self.id, live + ".old-" + self.id
        shutil.rmtree(new, ignore_errors=True)
        shutil.copytree(source_dir, new, symlinks=False)
        if os.path.exists(live):
            os.replace(live, old)
        os.replace(new, live)
        shutil.rmtree(old, ignore_errors=True)

    def restore_build(self):
        kept = self.backup if self.spec["kind"] == "update" else self.spec["backup_dir"]
        saved, texts = os.path.join(kept, "build"), os.path.join(kept, "i18n")
        if not os.path.isdir(saved):
            raise Skip("No copy of the interface files was kept.")
        self.put_build(saved)
        if os.path.isdir(texts):
            self.put_build(texts, "i18n")
        return "The interface files of the old version are back."

    def stop_services(self):
        for svc in reversed(self.services):
            code, out = self.box.run(self.compose + ["stop", svc], self.repo, 300)
            if code:
                raise Fail("The service %s could not be stopped: %s" % (svc, out[-300:]))

    def restore_db(self, backup_dir):
        dump = os.path.join(backup_dir, "db.dump")
        if not os.path.isfile(dump) or os.path.getsize(dump) == 0:
            raise Fail("The database copy of the update is missing.")
        self.stop_services()
        code, out = self.box.run(self.db + ["pg_restore", "--clean", "--if-exists", "--single-transaction", "--no-owner",
                                            "-U", self.db_user, "-d", self.db_name], self.repo, int(number(self.s, "restore_seconds", 21600, 60, 172800)),
                                 stdin_path=dump)
        if code:
            raise Fail("The database copy could not be put back: " + out[-500:])
        return "The database is back as it was at %s." % (read_json(os.path.join(backup_dir, "backup.json")) or {}).get("at", "the backup")

    def restart(self):
        done = []
        for i, svc in enumerate(self.services):
            code, out = self.box.run(self.compose + ["restart", svc], self.repo, 600)
            if code:
                raise Fail("The service %s did not restart: %s" % (svc, out[-300:]))
            done.append(svc)
            if i == 0:
                # The app is up again: its cached settings and routes are cleared before the queue starts.
                code, out = self.artisan(["optimize:clear"], 300)
                if code:
                    raise Fail("The caches of the app could not be cleared: " + out[-300:])
                done.append("caches cleared")
        return ", ".join(done)

    def health(self, commit):
        tries = max(1, int(number(self.s, "health_seconds", 180, 10, 3600)) // 5)
        seen = None
        for i in range(tries):
            if i:
                self.box.sleep(5)
            if not self.box.http_ok(self.health_url):
                continue
            code, out = self.artisan(["node:version", "--json"], 120)
            try:
                seen = json.loads(out.strip().splitlines()[-1]).get("commit") if code == 0 and out.strip() else None
            except (ValueError, AttributeError):
                seen = None
            if seen == commit:
                return "The node answers and runs %s." % commit[:12]
            if code != 0 and self.head() == commit:
                # A version older than the node:version command: the app answers, and the code folder it serves is at the commit.
                return "The node answers. The code folder is at %s." % commit[:12]
        if seen:
            raise Fail("The node answers, but it runs %s and not %s." % (seen[:12], commit[:12]))
        raise Fail("The node did not answer on its health address in time.")

    # ---- the update
    def record(self):
        c = self.head()
        self.st["from"] = {"commit": c, "version": self.version_at(c)}
        return "Running %s (%s)." % (self.st["from"]["version"] or "no version name", c[:12])

    def fetch(self):
        tag = self.spec["tag"]
        code, out = self.git(["rev-parse", "--is-shallow-repository"], 60)
        depth = ["--depth", "1"] if code == 0 and out.strip().endswith("true") else []
        code, out = self.git(["fetch", "-q", "--no-tags"] + depth + [self.remote, "+refs/tags/%s:refs/tags/%s" % (tag, tag)], 1800)
        if code:
            raise Fail("The release %s could not be downloaded: %s" % (tag, out[-300:]))
        code, out = self.git(["rev-parse", "%s^{commit}" % tag], 60)
        c = out.strip().splitlines()[-1] if out.strip() else ""
        if code or not COMMIT.match(c):
            raise Fail("The release %s has no commit." % tag)
        if c == self.st["from"]["commit"]:
            raise Fail("This box already runs %s. Nothing was changed." % tag)
        self.st["to"] = {"commit": c, "version": None}
        return "Downloaded %s (%s)." % (tag, c[:12])

    def verify(self):
        tag, c = self.spec["tag"], self.st["to"]["commit"]
        notes = []
        if self.s.get("require_signed_tag") is True:
            code, out = self.git(["verify-tag", tag], 120)
            if code:
                raise Fail("The release tag has no valid signature. Nothing was changed. " + out[-200:])
            notes.append("signed tag")
        code, out = self.git(["show", "%s:RELEASE.json" % c], 60)
        try:
            manifest = json.loads(out) if code == 0 else None
        except ValueError:
            manifest = None
        if not isinstance(manifest, dict) or manifest.get("version") != tag[1:]:
            raise Fail("The release has no release file for %s. Nothing was changed." % tag)
        code, out = self.git(["show", "%s:RELEASE.sha256" % c], 60)
        if code:
            raise Fail("The release has no checksum list. Nothing was changed.")
        want = {}
        for line in out.splitlines():
            m = SUM_LINE.match(line)
            if m:
                want[m.group(2)] = m.group(1)
        # -z: each path exactly as git stores it, never quoted, the same text make_release.py wrote in the list.
        code, out = self.git(["ls-tree", "-r", "-z", "--full-tree", c], 600)
        if code:
            raise Fail("The files of the release could not be listed.")
        have = {}
        for line in out.split("\0"):
            if not line:
                continue
            meta, _, path = line.partition("\t")
            parts = meta.split()
            if len(parts) != 3:
                continue
            if parts[1] != "blob":
                raise Fail("The release holds a part that is not a file: %s. Nothing was changed." % path[:200])
            if path != "RELEASE.sha256":
                have[path] = parts[2]
        sums = self.box.hash_blobs(self.repo, sorted(set(have.values())))
        bad = sorted(p for p in set(have) | set(want) if p not in have or p not in want or sums.get(have[p]) != want[p])
        if bad or not want:
            raise Fail("The release does not match its checksum list (%s). Nothing was changed." % (", ".join(bad[:5]) or "the list is empty"))
        self.st["to"]["version"] = manifest["version"]
        self.manifest = manifest
        irr = manifest.get("irreversible")
        self.st["irreversible"] = [x for x in irr if isinstance(x, str)][:50] if isinstance(irr, list) else []
        return "%d files match the checksum list%s." % (len(have), (", " + ", ".join(notes)) if notes else "")

    def take_backup(self):
        os.makedirs(self.backup, mode=0o700, exist_ok=True)
        notes = []
        env = os.path.join(self.repo, ".env")
        if os.path.isfile(env):
            shutil.copyfile(env, os.path.join(self.backup, "env"))
            os.chmod(os.path.join(self.backup, "env"), 0o600)
            notes.append("environment file")
        code, out = self.box.run(self.db + ["psql", "-U", self.db_user, "-d", self.db_name, "-At", "-c", "SELECT pg_database_size(current_database())"], self.repo, 120)
        size = int(out.strip().splitlines()[-1]) if code == 0 and out.strip() and out.strip().splitlines()[-1].isdigit() else None
        if size is None:
            raise Fail("The size of the database could not be read, so no copy was made. Nothing was changed.")
        need = int(size / (1024 * 1024) * number(self.s, "backup_room", 0.6, 0.05, 2.0)) + 512
        free = self.box.disk_free_mb(self.backup)
        if free < need:
            raise Fail("There is not enough free disk for the database copy: about %d MB needed, %d MB free. Nothing was changed." % (need, free))
        dump = os.path.join(self.backup, "db.dump")
        code, out = self.box.run(self.db + ["pg_dump", "-Fc", "-U", self.db_user, self.db_name], self.repo,
                                 int(number(self.s, "backup_seconds", 21600, 60, 172800)), stdout_path=dump)
        if code or not os.path.isfile(dump) or os.path.getsize(dump) == 0:
            raise Fail("The database copy failed, so nothing was changed. " + out[-300:])
        notes.append("database (%d MB)" % (os.path.getsize(dump) // (1024 * 1024)))
        build = os.path.join(self.repo, "public", "build")
        if os.path.isdir(build):
            shutil.copytree(build, os.path.join(self.backup, "build"), symlinks=False)
            texts = os.path.join(self.repo, "public", "i18n")
            if os.path.isdir(texts):
                shutil.copytree(texts, os.path.join(self.backup, "i18n"), symlinks=False)
            notes.append("interface files")
        write_json(os.path.join(self.backup, "backup.json"), {"run_id": self.id, "at": now(), "commit": self.st["from"]["commit"]})
        return "Copied: " + ", ".join(notes) + "."

    def interface(self):
        a, b = self.st["from"]["commit"], self.st["to"]["commit"]
        assets = self.manifest.get("assets") if isinstance(self.manifest.get("assets"), dict) else None
        if assets and ASSET.match(str(assets.get("name", ""))) and re.match(r"^[0-9a-f]{64}$", str(assets.get("sha256", ""))):
            base = self.s.get("assets_url") if isinstance(self.s.get("assets_url"), str) else self.assets_base()
            if not base:
                raise Fail("The address of the release files is not known. Set assets_url in update.json.")
            work = os.path.join(self.sdir, "runs", self.id)
            os.makedirs(work, mode=0o700, exist_ok=True)
            path = os.path.join(work, assets["name"])
            try:
                self.box.download("%s/%s/%s" % (base.rstrip("/"), self.spec["tag"], assets["name"]), path)
            except Exception as e:
                raise Fail("The interface files of the release could not be downloaded: %s" % str(e)[:200])
            if file_sha(path) != assets["sha256"]:
                raise Fail("The interface files of the release do not match their checksum.")
            out = os.path.join(work, "build")
            safe_extract(path, out)
            # The texts of the interface (public/i18n) belong to the same build. With the old texts
            # a new page shows the names of its texts in place of the words.
            texts = os.path.join(work, "i18n")
            shutil.rmtree(texts, ignore_errors=True)
            if os.path.isdir(os.path.join(out, "i18n")):
                os.replace(os.path.join(out, "i18n"), texts)
            self.put_build(out)
            if os.path.isdir(texts):
                self.put_build(texts, "i18n")
            return "The prebuilt interface files are in place."
        if not self.changed(a, b, INTERFACE_PATHS):
            raise Skip("The interface did not change.")
        need, free = int(number(self.s, "build_min_mb", 3072, 256, 65536)), self.box.mem_available_mb()
        if free < need:
            raise Fail("This release has no ready interface files, and this box has too little free memory to make them (%d MB free, %d MB needed)." % (free, need))
        for args in (["npm", "ci", "--no-audit", "--no-fund"], ["npm", "run", "build"]):
            code, out = self.box.run(self.build + args, self.repo, 3600)
            if code:
                raise Fail("The interface build failed: " + out[-500:])
        return "The interface files were built on this box."

    def assets_base(self):
        code, out = self.git(["remote", "get-url", self.remote], 60)
        m = re.match(r"^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+?)(\.git)?$", out.strip()) if code == 0 else None
        return "https://github.com/%s/releases/download" % m.group(1) if m else None

    def migrate(self):
        a, b = self.st["from"]["commit"], self.st["to"]["commit"]
        code, out = self.git(["diff", "--name-only", "--diff-filter=A", a, b, "--", "database/migrations"], 120)
        count = len([x for x in out.splitlines() if x.endswith(".php")]) if code == 0 else 0
        # The database copy goes back on a failure only when this update had database changes to make.
        # When the list cannot be read, it is taken as yes.
        self.migrate_started = code != 0 or count > 0
        code, out = self.artisan(["migrate", "--force"], int(number(self.s, "migrate_seconds", 21600, 60, 172800)))
        if code:
            raise Fail("The database update failed: " + out[-500:])
        self.st["migrations"] = count
        return "%d database changes." % count if count else "No database changes."

    def update(self):
        self.manifest = {}
        try:
            self.step("check_tree", self.check_tree)
            self.step("record", self.record)
            self.step("fetch", self.fetch)
            self.step("verify", self.verify)
            self.step("backup", self.take_backup)
        except Fail as e:
            return self.finish("failed", str(e))
        a, b = self.st["from"]["commit"], self.st["to"]["commit"]
        try:
            self.step("switch", lambda: self.switch(b))
            self.step("packages", lambda: self.packages(a, b))
            self.step("interface", self.interface)
            self.step("migrate", self.migrate)
            self.step("restart", self.restart)
            self.step("health", lambda: self.health(b))
        except Fail as e:
            return self.roll_back_after(str(e))
        write_json(os.path.join(self.sdir, "previous.json"), {"run_id": self.id, "tag": self.spec["tag"], "from": self.st["from"], "to": self.st["to"],
                                                              "backup_dir": self.backup, "migrations": self.st["migrations"], "at": now()})
        self.prune_backups()
        self.finish("done")

    def roll_back_after(self, error):
        """A step failed after the code was switched. The old version goes back by itself."""
        a, b = self.st["from"]["commit"], self.st["to"]["commit"]
        try:
            self.step("back_switch", lambda: self.switch(a))
            self.step("back_packages", lambda: self.packages(b, a))
            self.step("back_interface", self.restore_build)
            if self.migrate_started:
                self.step("back_data", lambda: self.restore_db(self.backup))
            self.step("back_restart", self.restart)
            self.step("back_health", lambda: self.health(a))
        except Fail as e:
            return self.finish("failed", "The update failed: %s Then the automatic rollback failed too: %s" % (error, e))
        self.finish("rolled_back", "The update failed: %s The old version runs again." % error)

    def prune_backups(self):
        root = os.path.join(self.sdir, "backups")
        keep = int(number(self.s, "keep_backups", 2, 1, 20))
        try:
            dirs = sorted((d for d in os.listdir(root) if RUN_ID.match(d)), key=lambda d: os.path.getmtime(os.path.join(root, d)))
        except OSError:
            return
        for d in dirs[:-keep]:
            if d != self.id:
                shutil.rmtree(os.path.join(root, d), ignore_errors=True)

    # ---- the rollback the owner asks for
    def rollback_record(self, prev):
        """Reads the record of the last update and checks that the box still runs its version."""
        if not prev or not isinstance(prev.get("from"), dict) or not isinstance(prev.get("to"), dict):
            raise Fail("There is no update to roll back.")
        a, b = str(prev["from"].get("commit")), str(prev["to"].get("commit"))
        if not COMMIT.match(a) or not COMMIT.match(b):
            raise Fail("The record of the last update is damaged. Nothing was changed.")
        if self.head() != b:
            raise Fail("This box no longer runs the version of the last update. Nothing was changed.")
        self.spec["backup_dir"] = str(prev.get("backup_dir") or "")
        self.st["from"], self.st["to"], self.st["tag"] = prev["to"], prev["from"], prev.get("tag")
        self.back = (a, b, int(prev.get("migrations") or 0))
        return "Running %s. Going back to %s." % (b[:12], a[:12])

    def unmigrate(self, steps):
        if self.spec.get("restore_data"):
            raise Skip("The database copy is put back instead.")
        if steps <= 0:
            raise Skip("The update made no database changes.")
        code, out = self.artisan(["migrate:rollback", "--step=%d" % steps, "--force"], int(number(self.s, "migrate_seconds", 21600, 60, 172800)))
        if code:
            raise Fail("The database changes could not be taken back: " + out[-500:])
        return "%d database changes taken back. The data is kept." % steps

    def restore_data(self):
        text = self.restore_db(self.spec["backup_dir"])
        env = os.path.join(self.spec["backup_dir"], "env")
        if os.path.isfile(env):
            shutil.copyfile(env, os.path.join(self.repo, ".env"))
            text += " The environment file is back too."
        return text

    def rollback(self):
        prev = read_json(os.path.join(self.sdir, "previous.json"))
        try:
            self.step("check_tree", self.check_tree)
            self.step("record", lambda: self.rollback_record(prev))
            a, b, steps = self.back
            # The down steps of the update's database changes live in the new code, so they run before the switch.
            self.step("unmigrate", lambda: self.unmigrate(steps))
            self.step("switch", lambda: self.switch(a))
            self.step("packages", lambda: self.packages(b, a))
            self.step("interface", self.restore_build)
            if self.spec.get("restore_data"):
                self.step("restore_data", self.restore_data)
            self.step("restart", self.restart)
            self.step("health", lambda: self.health(a))
        except Fail as e:
            return self.finish("failed", str(e))
        try:
            os.unlink(os.path.join(self.sdir, "previous.json"))
        except OSError:
            pass
        self.finish("done")


def file_sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def safe_extract(archive, out):
    """Unpacks the interface files. Only plain files and folders, each inside the target folder; a leading build/ is dropped."""
    shutil.rmtree(out, ignore_errors=True)
    os.makedirs(out)
    root = os.path.realpath(out)
    with tarfile.open(archive, "r:gz") as t:
        for m in t.getmembers():
            name = m.name[6:] if m.name.startswith("build/") else ("" if m.name in ("build", ".", "./") else m.name)
            if not name:
                continue
            target = os.path.realpath(os.path.join(out, name))
            if not (m.isfile() or m.isdir()) or name.startswith("/") or ".." in name.split("/") or not target.startswith(root + os.sep):
                raise Fail("The interface files of the release hold a part that is not allowed: %s" % m.name[:200])
            if m.isdir():
                os.makedirs(target, exist_ok=True)
            else:
                os.makedirs(os.path.dirname(target), exist_ok=True)
                with t.extractfile(m) as src, open(target, "wb") as dst:
                    shutil.copyfileobj(src, dst)


# ---------------------------------------------------------------- the box service calls
def read_history(sdir):
    try:
        with open(os.path.join(sdir, "history.jsonl"), encoding="utf-8") as f:
            rows = f.readlines()[-HISTORY_ROWS:]
    except OSError:
        return []
    out = []
    for r in rows:
        try:
            d = json.loads(r)
            if isinstance(d, dict):
                out.append(d)
        except ValueError:
            pass
    return out[::-1]


def close_lost_run(sdir):
    """A run that is not at its end while no worker holds the lock has stopped, for example in a power cut.
    It is closed as failed, so the page says so and the next update can start."""
    st = read_json(os.path.join(sdir, "state.json"))
    if st is None or st.get("status") not in ("starting", "running"):
        return st
    st["status"], st["finished_at"] = "failed", now()
    st["error"] = "The run stopped before its end. The box may have restarted. Look at the version above, then start again."
    for step in st.get("steps") or []:
        if isinstance(step, dict) and step.get("status") == "running":
            step["status"], step["ended_at"] = "failed", st["finished_at"]
    write_json(os.path.join(sdir, "state.json"), st)
    return st


def handle(body, s=None, box=None):
    """One call of the box service. Returns (HTTP status, answer)."""
    s = settings() if s is None else s
    box = box or Box()
    repo = repo_dir(s)
    sdir = state_dir(s)
    body = body if isinstance(body, dict) else {}
    verb = body.get("verb")
    if repo is None:
        return 503, {"error": "The update service does not know where the node's code is. Set \"repo\" in update.json."}
    if verb == "state":
        code, out = box.run(["git", "-C", repo, "rev-parse", "HEAD"], repo, 60)
        commit = out.strip().splitlines()[-1] if code == 0 and out.strip() else None
        prev = read_json(os.path.join(sdir, "previous.json"))
        # The lock is read before the state: a worker writes its end first and frees the lock after it.
        busy = lock_held(sdir, box) is not None
        state = read_json(os.path.join(sdir, "state.json")) if busy else close_lost_run(sdir)
        return 200, {"state": state, "history": read_history(sdir), "busy": busy,
                     "commit": commit if commit and COMMIT.match(commit) else None,
                     "previous": {k: prev.get(k) for k in ("tag", "from", "to", "migrations", "at")} if prev else None,
                     "memory_mb": box.mem_available_mb(), "build_min_mb": int(number(s, "build_min_mb", 3072, 256, 65536)),
                     "signed_tags": s.get("require_signed_tag") is True}
    if verb != "start":
        return 400, {"error": "Unknown verb."}
    kind = body.get("kind")
    if kind == "update":
        tag = body.get("tag")
        if not isinstance(tag, str) or not TAG.match(tag):
            return 400, {"error": "A release tag such as v2027.1.0 is needed."}
        spec = {"kind": "update", "tag": tag}
    elif kind == "rollback":
        if not isinstance(body.get("restore_data"), bool):
            return 400, {"error": "Say whether the data is restored too."}
        if read_json(os.path.join(sdir, "previous.json")) is None:
            return 409, {"error": "There is no update to roll back."}
        spec = {"kind": "rollback", "restore_data": body["restore_data"]}
    else:
        return 400, {"error": "Unknown kind."}
    lock_held(sdir, box)   # clears a lock left by a process that ended
    run_id = uuid.uuid4().hex
    if not take_lock(sdir, run_id):
        return 409, {"error": "Another update or rollback is running."}
    write_json(os.path.join(sdir, "runs", run_id + ".json"), spec)
    write_json(os.path.join(sdir, "state.json"), {"run_id": run_id, "kind": kind, "status": "starting", "tag": spec.get("tag"),
                                                  "restore_data": bool(spec.get("restore_data")), "steps": [], "error": None,
                                                  "started_at": now(), "finished_at": None, "from": None, "to": None})
    try:
        box.spawn(run_id)
    except Exception as e:
        drop_lock(sdir, run_id)
        return 500, {"error": "The update worker did not start: %s" % str(e)[:200]}
    return 202, {"run_id": run_id}


def work(run_id, s=None, box=None):
    """The worker: one run, then the lock is freed."""
    s = settings() if s is None else s
    box = box or Box()
    repo, sdir = repo_dir(s), state_dir(s)
    if not RUN_ID.match(run_id) or repo is None:
        return 2
    spec = read_json(os.path.join(sdir, "runs", run_id + ".json"))
    lock = read_json(os.path.join(sdir, "lock.json"))
    if not spec or not lock or lock.get("run_id") != run_id:
        return 2
    lock["pid"] = os.getpid()
    write_json(os.path.join(sdir, "lock.json"), lock)
    try:
        r = Run(box, s, repo, sdir, run_id, spec)
        r.update() if spec.get("kind") == "update" else r.rollback()
        return 0 if r.st["status"] == "done" else 1
    finally:
        # The downloaded interface file and its unpacked copy, about 200 MB, have no use after the run.
        shutil.rmtree(os.path.join(sdir, "runs", run_id), ignore_errors=True)
        drop_lock(sdir, run_id)


if __name__ == "__main__":
    if len(sys.argv) == 3 and sys.argv[1] == "work":
        sys.exit(work(sys.argv[2]))
    print(__doc__)
    sys.exit(2)
