#!/usr/bin/env python3
"""
W-0526 - the host step for bundle programs. RUN THIS ON THE HOST, from the application folder.
It needs the docker CLI. The web process never runs docker: the Tools to add page only records a
request. This script carries the request out and writes the result back.

It is the sibling of scripts/ops/infra_supervisor.py and uses the same shape (--once, a watch loop,
--dry-run). It talks to the app only through `php artisan node:bundle-host` inside the app container:

  claim   takes the oldest waiting request (start, stop or check a program) and gives its plan.
          It names how long this step holds the request (claim_lease), so a second copy of this
          step leaves that program alone and never closes the first copy's request.
  report  closes the request with what the host did and saw
  list    every program with its compose profile, services and data folders

For each request:
  start   the fixed prepare step of the program, when it has one (see PREPARE), then
          docker compose --profile <profile> up -d <services>, then for the meeting point its key
          (give_meeting_key)
  stop    docker compose --profile <profile> stop <services>      (never rm, never -v: the data stays)
  check   nothing is changed

Then it reads, for each service: whether the container runs, its own health check, its memory and
process count (docker inspect, docker stats), and the size of the program's data folders (du).
That is reported back, so the page shows measured figures.

With --report-every N (minutes) the watch loop also reports on every program on its own, so the
page shows fresh health and figures without a request. Use it from a timer or a user service:

  python3 scripts/ops/bundle_supervisor.py --once                  # one request, then exit
  python3 scripts/ops/bundle_supervisor.py --report-every 60       # watch, and report every hour
  python3 scripts/ops/bundle_supervisor.py --dry-run --once        # print what would run

Guards: only the compose profiles in ALLOWED_PROFILES are ever started or stopped, and every name
is checked against a plain pattern before it reaches a command line. A prepare step is a name the
app sends; the commands it runs are fixed words in PREPARE, and an unknown name is refused.

Setup flow W-0771: get-started.sh installs this script as the system service
cga-bundle-supervisor.service (--report-every 60), after one Y/n question.

Lane mapserve (W-0794) adds one fixed host action, baseline_load. The map data page records a
fetched map baseline; this step takes it through `php artisan baseline:host claim`, runs
scripts/baseline/load_baseline.sh with FRESH=1 on the baseline folder (CGA_BASELINE_DIR, a folder
under storage/app), asks `baseline:host status <id>` while the load runs and ends the program when
the operator stopped it, then closes the run with `baseline:host report <id>`. The claim answer is
an id and the fixed action name; the command line and its environment are fixed words, the folder
from the host's own .env, and the container prefix. The load runs beside the watch loop, so
bundle requests are still carried out while it runs.

Setup flow S7.4 (W-0781): before a start of the home file share (profile "folders"), the address
the owner saved on the server tools page (storage/app/folders-network.json, bind_address) is copied
into .env as FOLDERS_PAGE_BIND_ADDRESS. docker-compose.yml publishes port 445 on
FOLDERS_BIND_ADDRESS when .env sets it, else on FOLDERS_PAGE_BIND_ADDRESS, else on 127.0.0.1: the
same order as config/folders.php. The app never reads FOLDERS_PAGE_BIND_ADDRESS. Only a plain IPv4
address is copied. .env is written in place, so it keeps its owner and its mode.

Work row W-0543: before a start of the stream server (profile "broadcast"), a box that has no
STREAM_SERVER_SECRET gets one, made here from random bytes and written to .env the same way. The app
and the stream server both read it there. A secret the box has is kept. It is never printed.
"""
from __future__ import annotations

import argparse
import ipaddress
import json
import os
import re
import secrets
import signal
import subprocess
import sys
import time
from datetime import datetime
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
POLL_SECONDS = 5
# The only compose profiles this step starts or stops. The app's own list must stay inside this set.
# Lane node-mail (W-0501): "mail" is the node mail server.
# Lane home-shares (W-0729): "folders" is the home file share.
# W-1112: "meeting" is the meeting point of the private network, "private-net" its client, "entry" the way
# in for linked boxes.
# Row W-1115: "signing" is DocuSeal, the signing program.
# W-1118: "bridges" holds the bridges to outside chats, "phone" the calls by telephone.
# W-1119: "streams-in" shows a stream of another tool in a call.
ALLOWED_PROFILES = {"broadcast", "voice", "tunnel", "relay", "mail", "folders", "tls", "meeting", "private-net", "entry", "signing", "bridges", "phone", "streams-in"}
NAME = re.compile(r"^[a-z0-9][a-z0-9_-]{0,39}$")
# The fixed steps a start may run first, by name. Each is a list of commands made of fixed words
# only: nothing from the app reaches these command lines. The app's list (BundlePrograms::PREPARE)
# must stay inside this set.
# matrix_setup (setup flow W-0771): the chat and calls program. matrix:setup keeps every secret the
# box already has and fills only the missing ones; config:cache then gives the app the new .env.
# Its output names secrets, so it is never printed or logged.
# tunnel_token (W-0616): the tunnel. node:tunnel-token writes the token the owner saved on the page
# "Reach from outside" into the owner-only file the tunnel service reads. The owner then needs no
# terminal: Save on the page asks for this start. The command prints no token.
# meeting_files, private_net_files (W-1112): the app writes the settings of the program first. The
# meeting point reads its settings only at its start, so it is stopped before the start.
# bridge_<service> (W-1118): a bridge to an outside chat service. matrix:setup --bridge makes its
# registration, its settings and its database, and keeps every secret the box has.
# phone_calls (W-1118): calls by telephone. node:phone-calls writes the addresses of the sound bridge and of the
# telephone part of the call server into .env. It writes no secret.
PREPARE = {
    "matrix_setup": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup"],
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"],
    ],
    "tunnel_token": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:tunnel-token", "--keep-file"],
    ],
    "meeting_files": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:private-network", "files"],
        ["docker", "compose", "--profile", "meeting", "stop", "meeting"],
    ],
    "private_net_files": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:private-network", "files"],
    ],
    "bridge_whatsapp": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup", "--bridge=whatsapp"],
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"],
    ],
    "bridge_signal": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup", "--bridge=signal"],
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"],
    ],
    "bridge_telegram": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup", "--bridge=telegram"],
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"],
    ],
    "bridge_discord": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup", "--bridge=discord"],
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"],
    ],
    "phone_calls": [
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:phone-calls"],
        ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"],
    ],
}
# W-1118: where matrix:setup writes the registrations of the bridges, and one stamp file per bridge.
BRIDGE_CONF = "docker/matrix/conf.d"
FOLDER = re.compile(r"^storage/app/[a-z0-9_-]{1,40}$")
# Lane mapserve (W-0794): the fixed host actions for the map baseline, by name. Fixed words only.
BASELINE_ACTIONS = {
    "baseline_load": ["bash", "scripts/baseline/load_baseline.sh"],
}
BASELINE_DEFAULT_FOLDER = "storage/app/baseline"
# Setup flow S7.4 (W-0781): the file the server tools page writes, and the .env name the host copies it to.
FOLDERS_NETWORK_FILE = "storage/app/folders-network.json"
FOLDERS_PAGE_KEY = "FOLDERS_PAGE_BIND_ADDRESS"
# Work row W-0543: the secret the app and the stream server share.
STREAM_SECRET_KEY = "STREAM_SERVER_SECRET"
# Profiles docker compose must know too, because the service of the program needs services of theirs. Fixed words.
WITH_PROFILES = {"streams-in": ["voice", "broadcast"]}
CALL_QUEUE_KEY, CALL_QUEUE = "LIVEKIT_REDIS_HOST", "redis_queue:6379"  # the one queue of the call server; node:phone-calls writes the same
STREAMS_IN_KEY = "STREAMS_IN"  # W-1119: the word that turns streams into calls on, for the app and the call server
UUID = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")
BASELINE_POLL_SECONDS = 10
ADDRESS_SECONDS = 600  # how often a light box looks at its home network address (W-0813)


# The longest time one command of this step may run. Every command runs under it.
COMMAND_SECONDS = 600


def claim_lease() -> int:
    """The seconds this step holds a request it takes. It is the longest a request can take here:
    the longest prepare step, the compose command, and the commands that observe the containers and
    folders of the largest program this step allows, each under COMMAND_SECONDS. A second copy of
    this step leaves that program alone until the time runs out, so two copies never close each
    other's request."""
    prepare = max((len(v) for v in PREPARE.values()), default=0)
    # compose (1), observe: inspect + stats per service and du per folder, bounded by NAME/FOLDER
    # checks to a few each; the report (1). Four services and four folders cover every program.
    observe = 4 * 2 + 4
    # After a start of the meeting point: is a key needed, make it, hand it over (give_meeting_key).
    after = 3
    # W-1118: the chat server and the bridge are each looked at, and started again when they are older than their settings.
    again = 2 * 2
    return COMMAND_SECONDS * (prepare + 1 + after + again + observe + 1)


def run(cmd: list[str], check: bool = False, timeout: int = COMMAND_SECONDS, given: str | None = None) -> subprocess.CompletedProcess:
    """Runs one command in the application folder and returns its result. "given" is its standard input."""
    more = {} if given is None else {"input": given}
    return subprocess.run(cmd, cwd=str(REPO_ROOT), capture_output=True, text=True, timeout=timeout, check=check, **more)


def artisan(args: list[str], runner=run) -> str:
    """Runs `php artisan` inside the app container and returns what it printed."""
    r = runner(["docker", "compose", "exec", "-T", "app", "php", "artisan", *args])
    if r.returncode != 0:
        raise RuntimeError((r.stderr or r.stdout or "artisan failed").strip()[-300:])
    return r.stdout.strip()


def env_value(name: str) -> str:
    """One setting: from the environment, then from the host's .env, else empty."""
    value = os.environ.get(name, "")
    env = REPO_ROOT / ".env"
    if not value and env.is_file():
        for line in env.read_text(errors="replace").splitlines():
            if line.startswith(name + "="):
                value = line.split("=", 1)[1].strip().strip('"').strip("'")
    return value


def prefix() -> str:
    """The container name prefix: from the environment, then from .env, then the default."""
    return env_value("CONTAINER_PREFIX") or "fc"


def baseline_folder() -> str:
    """The baseline folder, relative to the application folder. Only a folder under storage/app is
    taken from the settings; any other value gives the default. config/cga/baseline.php applies
    the same rule, so the app and this step read the same folder. A value that is not taken is
    named on stderr."""
    value = env_value("CGA_BASELINE_DIR").strip().rstrip("/")
    if FOLDER.match(value):
        return value
    if value:
        print(f"[WARN] CGA_BASELINE_DIR {value[:80]!r} is not one folder under storage/app; "
              f"the app and this step both use {BASELINE_DEFAULT_FOLDER}", file=sys.stderr)
    return BASELINE_DEFAULT_FOLDER


def baseline_environment() -> dict:
    """The fixed environment of the load: a fresh-box load of the baseline folder into the
    database of this box, with the container names of this box."""
    p = prefix()
    if not NAME.match(p):
        p = "fc"
    return {
        "FRESH": "1",
        "B": str(REPO_ROOT / baseline_folder()),
        "PG_CONTAINER": f"{p}_postgres",
        "APP_CONTAINER": f"{p}_app",
    }


def baseline_command(action: str) -> list[str]:
    """The fixed command of one baseline action. An unknown name is refused."""
    if action not in BASELINE_ACTIONS:
        raise ValueError(f"the baseline action {str(action)[:40]!r} is not known on this host")
    return list(BASELINE_ACTIONS[action])


def last_log_line(folder: Path) -> str:
    """The last line of the load log, without its date, for the report."""
    log = folder / "load.log"
    if not log.is_file():
        return ""
    lines = [ln.strip() for ln in log.read_text(errors="replace").splitlines() if ln.strip()]
    if not lines:
        return ""
    line = lines[-1]
    return re.sub(r"^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2} ", "", line)[:200]


def kill_group(proc) -> None:
    """Ends the load program and every program it started."""
    try:
        os.killpg(proc.pid, signal.SIGTERM)
    except (AttributeError, OSError):
        proc.terminate()


def live_load_pid(proc_root: Path = Path("/proc")) -> int | None:
    """The process id of a load program of this application folder that runs on this host now, or
    None. The load program is started in its own session, so it goes on when this step ends. After
    a restart this step finds it here by its fixed command words and its folder. A process whose
    folder cannot be read counts as a load of this folder: two loads never run together."""
    words = BASELINE_ACTIONS["baseline_load"]
    found = []
    try:
        entries = [p for p in proc_root.iterdir() if p.name.isdigit()]
    except OSError:
        return None
    for entry in entries:
        try:
            cmdline = [w for w in (entry / "cmdline").read_bytes().decode(errors="replace").split("\0") if w]
        except OSError:
            continue
        if cmdline[-len(words):] != words and cmdline[:len(words)] != words:
            continue
        try:
            if Path(os.readlink(entry / "cwd")).resolve() != REPO_ROOT.resolve():
                continue
        except OSError:
            pass
        found.append(int(entry.name))
    # The first process of the load is the leader of its group; the others are its own parts.
    leaders = []
    for pid in found:
        try:
            if os.getpgid(pid) == pid:
                leaders.append(pid)
        except (AttributeError, OSError):
            pass
    found = leaders or found
    return min(found) if found else None


class FoundLoad:
    """A load program this step did not start itself (it ran before this step started again).
    It can be watched and ended, but its exit code cannot be read."""

    def __init__(self, pid: int, alive=None):
        self.pid = pid
        self._alive = alive or self._process_alive

    @staticmethod
    def _process_alive(pid: int) -> bool:
        try:
            os.kill(pid, 0)
        except ProcessLookupError:
            return False
        except OSError:
            return True
        return True

    def poll(self):
        return None if self._alive(self.pid) else 0

    def wait(self):
        while self._alive(self.pid):
            time.sleep(0.5)
        return 0

    def terminate(self):
        try:
            os.kill(self.pid, signal.SIGTERM)
        except OSError:
            pass


class BaselineLoad:
    """Carries out the fixed baseline_load action beside the watch loop. One load at a time.

    A run left in `loading` with no load that this step follows is taken again (claim --no-load).
    That happens after this step started again. The rule follows one fact only: is a load program
    alive on this host. If one is alive, this step follows it to its end and then runs the load
    again to read a result (the load skips the tables that hold their rows already). If none is
    alive, this step starts the load again at once."""

    def __init__(self, runner=run, spawn=None, kill=kill_group, clock=time.time, poll_seconds: float = BASELINE_POLL_SECONDS,
                 find_live=live_load_pid, found=FoundLoad):
        self.runner = runner
        self.spawn = spawn or self._spawn
        self.kill = kill
        self.clock = clock
        self.poll_seconds = poll_seconds
        self.find_live = find_live
        self.found = found
        self.current = None  # {"id", "proc", "stopped", "polled", "found"}

    @staticmethod
    def _spawn(cmd: list[str], env: dict):
        return subprocess.Popen(cmd, cwd=str(REPO_ROOT), env={**os.environ, **env}, stdin=subprocess.DEVNULL,
                                stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True)

    def report(self, request_id: str, ok: bool, message: str) -> None:
        args = ["baseline:host", "report", request_id, f"--message={message[:300]}"]
        if not ok:
            args.append("--failed")
        try:
            artisan(args, self.runner)
        except Exception as e:
            print(f"[FAIL] the baseline report could not be stored: {e}", file=sys.stderr)

    def start(self, dry_run: bool = False) -> bool:
        """Takes one fetched baseline and starts its load. False when none waits or one runs."""
        if self.current is not None:
            return False
        if dry_run:
            print("[dry-run] baseline_load:", " ".join(f"{k}={v}" for k, v in baseline_environment().items()), " ".join(baseline_command("baseline_load")))
            return False
        # This step follows no load now (self.current is None). A run left in `loading` is handed
        # out again; a fetched run is handed out as before.
        out = artisan(["baseline:host", "claim", "--no-load"], self.runner)
        try:
            plan = json.loads(out.splitlines()[-1] if out else "{}")
        except ValueError:
            plan = {}
        if not plan:
            return False
        request_id = str(plan.get("id", ""))
        if not UUID.match(request_id):
            print("[FAIL] the baseline claim named no valid id", file=sys.stderr)
            return True
        try:
            cmd = baseline_command(str(plan.get("action", "")))
        except ValueError as e:
            print(f"[FAIL] {e}", file=sys.stderr)
            self.report(request_id, False, str(e))
            return True
        env = baseline_environment()
        if plan.get("reclaimed") is True:
            pid = self.find_live()
            if pid is not None:
                # The load program of this run still runs. It is followed, not started twice.
                print(f"[..] baseline_load: a load program still runs (process {pid}); this step follows it")
                self.current = {"id": request_id, "proc": self.found(pid), "stopped": False, "polled": self.clock(), "found": True}
                return True
            print("[..] baseline_load: a run was left in loading and no load program runs; the load starts again")
        print("[..] baseline_load:", " ".join(cmd))
        try:
            proc = self.spawn(cmd, env)
        except Exception as e:
            self.report(request_id, False, f"the load did not start: {e}")
            return True
        self.current = {"id": request_id, "proc": proc, "stopped": False, "polled": self.clock(), "found": False}
        return True

    def tick(self) -> bool:
        """Checks the running load. True while it runs."""
        cur = self.current
        if cur is None:
            return False
        rc = cur["proc"].poll()
        if rc is None and not cur["stopped"] and self.clock() - cur["polled"] >= self.poll_seconds:
            cur["polled"] = self.clock()
            try:
                status = json.loads(artisan(["baseline:host", "status", cur["id"]], self.runner).splitlines()[-1])
            except Exception:
                status = {}
            if status.get("stop") is True:
                print("[..] baseline_load: stopped by the operator")
                cur["stopped"] = True
                self.kill(cur["proc"])
                cur["proc"].wait()
                rc = cur["proc"].poll()
        if rc is None:
            return True
        self.current = None
        if cur["stopped"]:
            self.report(cur["id"], False, "Stopped by the operator.")
        elif cur.get("found"):
            # The exit code of a load this step did not start cannot be read. Nothing is reported:
            # the run stays in loading, and the next pass takes it again and runs the load to its
            # end, which reads the result from the marks of the tables.
            print("[..] baseline_load: the load program that was followed ended; the next pass checks its result")
            return False
        elif rc == 0:
            self.report(cur["id"], True, "Loaded.")
        else:
            line = last_log_line(Path(baseline_environment()["B"]))
            self.report(cur["id"], False, f"exit {rc}: {line}" if line else f"exit {rc}")
        print(f"[{'ok' if rc == 0 and not cur['stopped'] else 'FAIL'}] baseline_load ended, exit {rc}")
        return False

    def run_to_end(self, sleep=time.sleep) -> None:
        while self.tick():
            sleep(1)


def page_bind_address(root: Path | None = None) -> str | None:
    """The home address of this box that the owner saved on the server tools page, or None.
    Only a plain IPv4 address (four numbers from 0 to 255, no leading zeros) is taken."""
    path = (root or REPO_ROOT) / FOLDERS_NETWORK_FILE
    if not path.is_file():
        return None
    try:
        value = json.loads(path.read_text(encoding="utf-8")).get("bind_address")
    except (OSError, ValueError, AttributeError):
        return None
    if not isinstance(value, str) or not re.fullmatch(r"\d{1,3}(\.\d{1,3}){3}", value):
        return None
    try:
        return str(ipaddress.IPv4Address(value))
    except ValueError:
        return None


def set_env_value(env_path: Path, name: str, value: str) -> bool:
    """Sets one NAME=value line in .env. The file is written in place, so its owner and its mode do
    not change. A missing .env is not made. True when the file changed."""
    if not env_path.is_file():
        return False
    raw = env_path.read_bytes().decode("utf-8", "surrogateescape")
    lines = raw.splitlines(keepends=True)
    wanted = f"{name}={value}"
    found = False
    for i, line in enumerate(lines):
        if line.startswith(name + "="):
            found = True
            if line.rstrip("\r\n") == wanted:
                return False
            ending = line[len(line.rstrip("\r\n")):] or "\n"
            lines[i] = wanted + ending
    if not found:
        if lines and not lines[-1].endswith(("\n", "\r")):
            lines[-1] += "\n"
        lines.append(wanted + "\n")
    with open(env_path, "r+b") as f:
        f.seek(0)
        f.write("".join(lines).encode("utf-8", "surrogateescape"))
        f.truncate()
    return True


def sync_folders_address(action: str, plan: dict, dry_run: bool = False, root: Path | None = None) -> None:
    """Before a start of the home file share, copies the saved home address into .env, so docker
    compose publishes the port on it. Any other request changes nothing."""
    if action != "start" or plan.get("profile") != "folders":
        return
    value = page_bind_address(root)
    if value is None:
        return
    if dry_run:
        print(f"[dry-run] would set {FOLDERS_PAGE_KEY}={value} in .env")
        return
    try:
        if set_env_value((root or REPO_ROOT) / ".env", FOLDERS_PAGE_KEY, value):
            print(f"[..] {FOLDERS_PAGE_KEY}={value} in .env")
    except OSError as e:
        # The start goes on: the file share then answers on the address .env held before.
        print(f"[WARN] .env could not be written, the file share keeps its old address: {e}", file=sys.stderr)


def ensure_stream_secret(action: str, plan: dict, runner=run, dry_run: bool = False, root: Path | None = None) -> None:
    """Before a start of the stream server, gives the box the secret the app and the stream server
    share, when it has none. Any other request changes nothing. The value is never printed."""
    if action != "start" or plan.get("profile") not in ("broadcast", "streams-in"):
        return
    base = root or REPO_ROOT
    env = base / ".env"
    if not env.is_file():
        return
    held = [ln.split("=", 1)[1].strip().strip('"').strip("'") for ln in env.read_text(errors="replace").splitlines()
            if ln.startswith(STREAM_SECRET_KEY + "=")]
    if held and held[-1]:
        return
    if dry_run:
        print(f"[dry-run] would make {STREAM_SECRET_KEY} in .env")
        return
    set_env_value(env, STREAM_SECRET_KEY, secrets.token_hex(24))
    print(f"[..] {STREAM_SECRET_KEY} made in .env")
    read_settings_again(base, runner)


def read_settings_again(base: Path, runner=run) -> None:
    """The app reads its settings from a cache on this box: after a change of .env the cache is written again."""
    if (base / "bootstrap" / "cache" / "config.php").is_file():
        r = runner(["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"])
        if r.returncode != 0:
            raise RuntimeError("the settings of the app could not be read again")


def give_meeting_key(action: str, plan: dict, runner=run, sleep=time.sleep, tries: int = 15) -> None:
    """After a start of the meeting point (W-1112): when the app has no key to direct it with, or one
    that ends soon, the program makes a new one and the app takes it from its standard input. The key
    is on no command line, in no file and in no output of this step."""
    if action != "start" or plan.get("profile") != "meeting":
        return
    app = ["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:private-network"]
    if artisan(["node:private-network", "key-needed"], runner).splitlines()[-1:] != ["yes"]:
        return
    make = ["docker", "compose", "exec", "-T", "meeting", "headscale", "apikeys", "create", "--expiration", "8760h"]
    for left in range(tries - 1, -1, -1):
        r = runner(make)
        words = (r.stdout or "").split()
        if r.returncode == 0 and words:
            if runner([*app, "key"], given=words[-1]).returncode != 0:
                raise RuntimeError("the app did not take the key of the meeting point")
            print("[..] the app has the key of the meeting point")
            return
        if left:
            sleep(2)
    # The output is not named: it could hold a key.
    raise RuntimeError("the meeting point did not make a key")


def started_at(container: str, runner=run) -> float | None:
    """When a running container started, in seconds, or None when it does not run."""
    r = runner(["docker", "inspect", "--format", "{{.State.Running}} {{.State.StartedAt}}", container])
    m = re.match(r"^true (\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)", r.stdout.strip()) if r.returncode == 0 else None
    return datetime.fromisoformat(m.group(1) + "+00:00").timestamp() if m else None


def newest(paths) -> float | None:
    """The time of the newest of these files, or None when none can be read."""
    times = []
    for p in paths:
        try:
            times.append(p.stat().st_mtime)
        except OSError:
            pass
    return max(times, default=None)


def start_again_when_older(service: str, profile: str, files, runner=run, dry_run: bool = False) -> bool:
    """W-1118: a program reads its settings when it starts. When it runs and one of these files is newer
    than its start, it is started again. A program that does not run is left alone."""
    written = newest(files)
    if written is None or dry_run:
        return False
    began = started_at(f"{prefix()}_{service}", runner)
    if began is None or began > written:
        return False
    cmd = ["docker", "compose", "--profile", profile, "restart", service]
    print("[..]", " ".join(cmd))
    r = runner(cmd)
    if r.returncode != 0:
        raise RuntimeError(f"{service} could not be started again: " + (r.stderr or "").strip()[-200:])
    return True


def bridge_registrations(root: Path | None = None) -> list[Path]:
    """The files of the bridges that the chat server reads when it starts."""
    conf = (root or REPO_ROOT) / BRIDGE_CONF
    return [conf / "40-bridges.yaml", *sorted((conf / "bridges").glob("*.yaml"))]


def switch_streams_in(action: str, plan: dict, runner=run, dry_run: bool = False, root: Path | None = None) -> None:
    """W-1119: a start of the streams into calls turns the word STREAMS_IN on in .env, and a stop turns it off.
    The app then offers a send address or not. A start also names the queue of the call server (LIVEKIT_REDIS_HOST),
    which calls by telephone (W-1118) use too. A stop keeps that name, so it never takes the queue from the telephone."""
    if action not in ("start", "stop") or plan.get("profile") != "streams-in":
        return
    base = root or REPO_ROOT
    value = "on" if action == "start" else ""
    if dry_run:
        print(f"[dry-run] would set {STREAMS_IN_KEY}={value} in .env")
        return
    changed = set_env_value(base / ".env", STREAMS_IN_KEY, value)
    if action == "start":
        changed = set_env_value(base / ".env", CALL_QUEUE_KEY, CALL_QUEUE) or changed
    if changed:
        print(f"[..] {STREAMS_IN_KEY}={value} in .env")
        read_settings_again(base, runner)


def checked_plan(plan: dict) -> dict:
    """Refuses a plan with a profile outside ALLOWED_PROFILES or a name of an unexpected shape."""
    profile = str(plan.get("profile", ""))
    if profile not in ALLOWED_PROFILES:
        raise ValueError(f"the profile {profile!r} is not allowed on this host")
    services = [str(s) for s in plan.get("services", [])]
    if not services or not all(NAME.match(s) for s in services):
        raise ValueError("the plan names no service, or a service of an unexpected shape")
    folders = [str(f) for f in plan.get("folders", [])]
    if not all(FOLDER.match(f) for f in folders):
        raise ValueError("the plan names a folder of an unexpected shape")
    out = {**plan, "profile": profile, "services": services, "folders": folders}
    prepare = plan.get("prepare")
    if prepare is None or prepare == "":
        out.pop("prepare", None)
    elif str(prepare) not in PREPARE:
        raise ValueError(f"the prepare step {str(prepare)[:40]!r} is not known on this host")
    else:
        out["prepare"] = str(prepare)
    return out


def prepare_commands(action: str, plan: dict) -> list[list[str]]:
    """The fixed commands that run before a start. Only a start prepares; a stop or a check never does."""
    if action != "start" or "prepare" not in plan:
        return []
    return [list(cmd) for cmd in PREPARE[plan["prepare"]]]


def compose_command(action: str, plan: dict) -> list[str] | None:
    """The one docker compose command for a request. A check changes nothing."""
    base = ["docker", "compose", "--profile", plan["profile"]]
    for other in WITH_PROFILES.get(plan["profile"], []):
        base += ["--profile", other]
    if action == "start":
        return base + ["up", "-d", *plan["services"]]
    if action == "stop":
        # stop, not down and not rm: the containers, volumes and data folders stay.
        return base + ["stop", *plan["services"]]
    if action == "check":
        return None
    raise ValueError(f"unknown action {action!r}")


def observe(plan: dict, runner=run) -> dict:
    """What the host sees now: each container's state, health, memory, processes, and the size of each data folder."""
    p = prefix()
    services = {}
    for service in plan["services"]:
        name = f"{p}_{service}"
        r = runner(["docker", "inspect", "--format", "{{json .State}}", name])
        if r.returncode != 0:
            services[service] = {"running": False, "health": "missing"}
            continue
        try:
            state = json.loads(r.stdout.strip() or "{}")
        except ValueError:
            state = {}
        running = bool(state.get("Running"))
        health = str((state.get("Health") or {}).get("Status") or "none")
        seen = {"running": running, "health": health if health in {"healthy", "unhealthy", "starting"} else "none"}
        if running:
            s = runner(["docker", "stats", "--no-stream", "--format", "{{.MemUsage}}\t{{.PIDs}}", name])
            if s.returncode == 0 and s.stdout.strip():
                cells = s.stdout.strip().splitlines()[0].split("\t")
                seen["memory"] = cells[0].strip()
                if len(cells) > 1 and cells[1].strip().isdigit():
                    seen["processes"] = int(cells[1].strip())
        services[service] = seen
    folders = {}
    for folder in plan["folders"]:
        path = REPO_ROOT / folder
        if not path.is_dir():
            continue
        d = runner(["du", "-sb", str(path)])
        if d.returncode == 0 and d.stdout.split():
            first = d.stdout.split()[0]
            if first.isdigit():
                folders[folder] = int(first)
    return {"services": services, "folders": folders}


def report(state: dict, ok: bool, message: str, request_id: str | None = None, program: str | None = None, runner=run, dry_run: bool = False) -> None:
    args = ["node:bundle-host", "report"]
    args += [request_id] if request_id else [f"--program={program}"]
    args += [f"--state={json.dumps(state, separators=(',', ':'))}", f"--message={message[:300]}"]
    if not ok:
        args.append("--failed")
    if dry_run:
        print("[dry-run] would report:", " ".join(args))
        return
    artisan(args, runner)


def carry_out(plan: dict, runner=run, dry_run: bool = False) -> None:
    """Carries out one claimed request and reports the result. A failure is reported, never raised."""
    request_id = str(plan.get("id", ""))
    action = str(plan.get("action", ""))
    try:
        plan = checked_plan(plan)
        cmd = compose_command(action, plan)
        sync_folders_address(action, plan, dry_run)
        ensure_stream_secret(action, plan, runner, dry_run)
        switch_streams_in(action, plan, runner, dry_run)
        for step in prepare_commands(action, plan):
            if dry_run:
                print("[dry-run] would run:", " ".join(step))
                continue
            print("[..]", " ".join(step))
            r = runner(step)
            if r.returncode != 0:
                # stdout of a prepare step can name secrets: only the end of stderr is kept.
                raise RuntimeError(f"the step {' '.join(step[-2:])} failed: " + ((r.stderr or "").strip()[-200:] or f"exit {r.returncode}"))
        bridge = action == "start" and plan["profile"] == "bridges"
        if bridge:
            # The chat server learns of the bridges only when it starts. This runs once, at the first bridge.
            start_again_when_older("matrix", "voice", bridge_registrations(), runner, dry_run)
        if cmd is not None:
            if dry_run:
                print("[dry-run] would run:", " ".join(cmd))
            else:
                print("[..]", " ".join(cmd))
                r = runner(cmd)
                if r.returncode != 0:
                    raise RuntimeError((r.stderr or r.stdout or "docker compose failed").strip()[-300:])
                give_meeting_key(action, plan, runner)
        if bridge:
            for service in plan["services"]:
                stamp = REPO_ROOT / BRIDGE_CONF / "bridges" / (service.removeprefix("bridge-") + ".stamp")
                start_again_when_older(service, "bridges", [stamp], runner, dry_run)
        state = observe(plan, runner)
        done = {"start": "Started.", "stop": "Stopped. The data is kept.", "check": "Checked."}[action]
        report(state, True, done, request_id=request_id, runner=runner, dry_run=dry_run)
        print(f"[ok] {plan['program']}: {done}")
    except Exception as e:  # the request is closed as failed, so it never waits forever
        print(f"[FAIL] {e}", file=sys.stderr)
        try:
            report({}, False, str(e), request_id=request_id, runner=runner, dry_run=dry_run)
        except Exception as again:
            print(f"[FAIL] the failure could not be reported: {again}", file=sys.stderr)


def consume_one(runner=run, dry_run: bool = False) -> bool:
    """Takes one waiting request and carries it out. False when nothing waits.
    A dry run takes no request, because taking one marks it as being carried out. It prints the commands instead."""
    if dry_run:
        for plan in json.loads(artisan(["node:bundle-host", "list"], runner).splitlines()[-1]):
            plan = checked_plan(plan)
            for action in ("start", "stop"):
                for step in prepare_commands(action, plan):
                    print(f"[dry-run] {plan['program']} {action} first:", " ".join(step))
                print(f"[dry-run] {plan['program']} {action}:", " ".join(compose_command(action, plan)))
        return False
    out = artisan(["node:bundle-host", "claim", f"--lease={claim_lease()}"], runner)
    plan = json.loads(out.splitlines()[-1] if out else "{}")
    if not plan:
        return False
    carry_out(plan, runner, dry_run)
    return True


def report_all(runner=run, dry_run: bool = False) -> None:
    """Reports on every program whose containers exist on this host, without a request."""
    plans = json.loads(artisan(["node:bundle-host", "list"], runner).splitlines()[-1])
    for plan in plans:
        try:
            plan = checked_plan(plan)
        except ValueError as e:
            print(f"[skip] {plan.get('program')}: {e}", file=sys.stderr)
            continue
        state = observe(plan, runner)
        if all(s.get("health") == "missing" for s in state["services"].values()):
            continue  # never installed on this host: nothing to report
        report(state, True, "Report from the host timer.", program=str(plan["program"]), runner=runner, dry_run=dry_run)


def refresh_address(runner=run) -> str:
    """W-0813: a light box takes the address it has now on the home network. A fixed script of this
    folder; it does nothing on a full install. Returns what the script said."""
    script = REPO_ROOT / "scripts/install/light_address.sh"
    if os.name != "posix" or not script.is_file():
        return ""
    said = (runner(["bash", "scripts/install/light_address.sh"]).stdout or "").strip()[:200]
    if said:
        print(f"[bundle-supervisor] {said}")
    return said


def main() -> int:
    ap = argparse.ArgumentParser(description="Host step for bundle programs (start, stop, check).")
    ap.add_argument("--once", action="store_true", help="carry out one waiting request, then exit")
    ap.add_argument("--dry-run", action="store_true", help="print the docker commands, run none, report nothing")
    ap.add_argument("--report-every", type=float, default=0, help="minutes between reports on every program (0 = never)")
    args = ap.parse_args()

    print(f"[bundle-supervisor] repo={REPO_ROOT} dry_run={args.dry_run}")
    baseline = BaselineLoad()
    if args.once:
        if not consume_one(dry_run=args.dry_run):
            print("[bundle-supervisor] nothing waits")
        try:
            if baseline.start(dry_run=args.dry_run):
                baseline.run_to_end()
        except Exception as e:
            print(f"[FAIL] {e}", file=sys.stderr)
        if args.report_every > 0:
            report_all(dry_run=args.dry_run)
        return 0

    last_report = 0.0
    last_address = 0.0
    print("[bundle-supervisor] watching for requests (Ctrl-C to stop)")
    try:
        while True:
            try:
                while consume_one(dry_run=args.dry_run):
                    pass
                # The map baseline load runs beside the loop; a running load is only checked.
                if not baseline.tick() and not args.dry_run:
                    baseline.start()
                if not args.dry_run and time.time() - last_address >= ADDRESS_SECONDS:
                    said = refresh_address()
                    # An app that still starts is asked again after a minute.
                    last_address = time.time() - (ADDRESS_SECONDS - 60 if "waits" in said else 0)
                if args.report_every > 0 and time.time() - last_report >= args.report_every * 60:
                    report_all(dry_run=args.dry_run)
                    last_report = time.time()
            except Exception as e:  # one bad pass never ends the loop
                print(f"[FAIL] {e}", file=sys.stderr)
            time.sleep(POLL_SECONDS)
    except KeyboardInterrupt:
        print("\n[bundle-supervisor] stopped")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
