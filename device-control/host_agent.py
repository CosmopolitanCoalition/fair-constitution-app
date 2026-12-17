"""The owner's agent program, run on the host for the node (lane wb-agent).

The node runs in a container. The owner installs an agent program (Claude Code: the command
`claude`) on the host, in the account that runs this service, and signs in to it there one time.
The sign-in stays in that account. The node asks this service to run the program for one turn.

What the node sends is one mode from a fixed list, the request text, a time limit and an output limit.
It never sends a command, an argument or a folder. The program and its folder are the ones the owner
set at the box:

    python3 host-admin/box_admin.py assistant agent-set --folder <folder> <program> [args...]

That writes assistant-agent.json in the state folder of box_admin (BOX_ADMIN_STATE, default
~/.local/state/statecraft-admin). This service reads it on every call, so a change needs no restart.

The two modes:
  ask   a plain answer to a question. Only the program of the file is used. Its arguments are fixed
        here: print mode, plain text, no tools, no extra tool servers. It starts in an empty folder of
        its own. Only the program `claude` has a fixed argument list, so any other program is refused.
  code  the owner's own command line from the file, in the owner's folder from the file.

No shell reads anything. The program gets a short list of plain environment values. One run at a time:
a second call while a run is going gets "busy". The program is started for the turn and exits; nothing
stays running.
"""
import json
import os
import shutil
import subprocess
import threading
import time

HOME = os.path.expanduser("~")
REPO = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), ".."))

MODES = ("ask", "code")
SECONDS_MIN, SECONDS_MAX = 10, 1800
BYTES_MIN, BYTES_MAX = 4096, 524288
REQUEST_MAX = 262144

# The fixed arguments of the ask mode for Claude Code. Print mode reads the request on standard input
# and prints the answer. --tools "" offers the program no built-in tool, so it reads no file and runs
# nothing. --disallowedTools names the tools again, so a version that reads --tools differently still
# has none. --strict-mcp-config with no server list starts no extra tool server.
ASK_FLAGS = {
    "claude": ["-p", "--output-format", "text", "--tools", "",
               "--disallowedTools", "Bash,Edit,MultiEdit,Write,NotebookEdit,Read,Glob,Grep,LS,WebFetch,WebSearch,Task,TodoWrite",
               "--strict-mcp-config"],
}

# The only environment values the program gets. It keeps its own sign-in in the home folder.
KEEP_ENV = ("PATH", "HOME", "USER", "LOGNAME", "LANG", "LC_ALL", "TERM", "TZ", "TMPDIR",
            "XDG_CONFIG_HOME", "XDG_DATA_HOME", "XDG_CACHE_HOME", "XDG_RUNTIME_DIR")

# A folder for the program never is, or is inside, one of these.
NEVER_ROOTS = ("/etc", "/boot", "/dev", "/proc", "/sys", "/root", "/bin", "/sbin", "/lib", "/lib64", "/usr",
               "/var/lib", "/var/run", "/var/spool", "/run")
NEVER_NAMES = (".ssh", ".gnupg", ".aws", ".kube", ".docker", ".git", ".claude", ".config", "credentials")

_LOCK = threading.Lock()


def state_dir():
    return os.environ.get("BOX_ADMIN_STATE") or os.path.join(HOME, ".local/state/statecraft-admin")


def inside(path, root):
    p, r = path.rstrip("/"), root.rstrip("/")
    return r != "" and (p == r or p.startswith(r + "/"))


def folder_problem(folder):
    """Why this folder cannot be the program's folder, or None when it can."""
    if not isinstance(folder, str) or not os.path.isabs(folder):
        return "The folder must be a full path."
    real = os.path.realpath(folder).replace("\\", "/")
    if not os.path.isdir(real):
        return "The folder does not exist."
    repo = REPO.replace("\\", "/")
    if real in ("/", os.path.realpath(HOME).replace("\\", "/")) or (len(real) <= 3 and real[1:2] == ":"):
        return "Choose one folder, not the whole disk or the whole home folder."
    if inside(real, repo) or inside(repo, real):
        return "The folder of the app holds its settings and keys. Choose a folder outside it."
    if any(inside(real, r) for r in NEVER_ROOTS):
        return "System folders cannot be used. Choose a folder of your own."
    if any(part.lower() in NEVER_NAMES for part in real.split("/")):
        return "A folder that holds keys or sign-in files cannot be used."
    return None


def setting():
    """The owner's program and folder, or (None, reason) when none is set or it cannot be used."""
    try:
        with open(os.path.join(state_dir(), "assistant-agent.json"), encoding="utf-8") as f:
            d = json.load(f)
    except (OSError, ValueError):
        return None, "no-agent"
    argv = d.get("argv") if isinstance(d, dict) else None
    if not (isinstance(argv, list) and argv and all(isinstance(x, str) and x for x in argv)):
        return None, "no-agent"
    if not (os.path.isabs(argv[0]) and os.path.isfile(argv[0]) and os.access(argv[0], os.X_OK)):
        return None, "not-installed"
    folder = d.get("folder")
    if folder_problem(folder) is not None:
        return None, "no-folder"
    return {"argv": argv, "folder": os.path.realpath(folder)}, None


def ask_folder():
    """The empty folder the ask mode starts in. Only this account can read it."""
    path = os.path.join(state_dir(), "ask")
    os.makedirs(path, mode=0o700, exist_ok=True)
    return path


def plan(mode, conf):
    """The argument list and the folder for one mode, or (None, None, reason)."""
    if mode == "code":
        return list(conf["argv"]), conf["folder"], None
    flags = ASK_FLAGS.get(os.path.basename(conf["argv"][0]))
    if flags is None:
        return None, None, "ask-not-supported"
    return [conf["argv"][0]] + flags, ask_folder(), None


def environment(program):
    env = {k: os.environ[k] for k in KEEP_ENV if k in os.environ}
    env.setdefault("HOME", HOME)
    # A user service has a short PATH. The program's own folder is added, so a program it starts is found.
    env["PATH"] = os.path.dirname(program) + os.pathsep + env.get("PATH", "/usr/local/bin:/usr/bin:/bin")
    return env


def run(argv, cwd, request, seconds, nbytes, env=None):
    """Starts the program, gives it the request on standard input and waits. It is stopped at the
    time limit and once it has written more than the output limit. Returns what the node reads."""
    out = {"started": False, "exit": None, "output": "", "errors": "", "timed_out": False, "cut": False}
    try:
        p = subprocess.Popen(argv, cwd=cwd, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, env=env)
    except OSError as e:
        out["errors"] = str(e)[:300]
        return out
    out["started"] = True
    data, errors = bytearray(), bytearray()

    def drain(stream, buf, limit):
        while True:
            chunk = stream.read(4096)
            if not chunk:
                break
            if len(buf) <= limit:
                buf.extend(chunk[: limit + 1 - len(buf)])

    readers = [threading.Thread(target=drain, args=(p.stdout, data, nbytes), daemon=True),
               threading.Thread(target=drain, args=(p.stderr, errors, 2000), daemon=True)]
    for t in readers:
        t.start()
    try:
        p.stdin.write(request.encode("utf-8"))
        p.stdin.close()
    except OSError:
        pass
    start = time.time()
    while p.poll() is None:
        if time.time() - start > seconds:
            out["timed_out"] = True
            p.kill()
            break
        if len(data) > nbytes:
            out["cut"] = True
            p.kill()
            break
        time.sleep(0.1)
    p.wait()
    for t in readers:
        t.join(2)
    for stream in (p.stdout, p.stderr):
        try:
            stream.close()
        except OSError:
            pass
    out["cut"] = out["cut"] or len(data) > nbytes
    out["exit"] = p.returncode
    out["output"] = bytes(data[:nbytes]).decode("utf-8", errors="replace")
    out["errors"] = bytes(errors[:500]).decode("utf-8", errors="replace")
    return out


def handle(body):
    """One call of the node: {"mode": "ask"|"code", "input": "...", "seconds": N, "max_bytes": M}.
    Returns (status, answer)."""
    if not isinstance(body, dict) or body.get("mode") not in MODES:
        return 400, {"error": "mode", "reason": "bad-mode"}
    request = body.get("input")
    if not isinstance(request, str) or request.strip() == "" or len(request) > REQUEST_MAX:
        return 400, {"error": "input", "reason": "bad-input"}
    try:
        seconds = max(SECONDS_MIN, min(int(body.get("seconds", 60)), SECONDS_MAX))
        nbytes = max(BYTES_MIN, min(int(body.get("max_bytes", 65536)), BYTES_MAX))
    except (TypeError, ValueError):
        return 400, {"error": "limits", "reason": "bad-limits"}
    conf, why = setting()
    if conf is None:
        return 409, {"error": "The owner has not set an agent program on this box.", "reason": why}
    argv, cwd, why = plan(body["mode"], conf)
    if argv is None:
        return 409, {"error": "This program has no plain answer mode here.", "reason": why}
    if not _LOCK.acquire(blocking=False):
        return 429, {"error": "The agent program is already answering another request.", "reason": "busy"}
    try:
        out = run(argv, cwd, request, seconds, nbytes, environment(argv[0]))
    finally:
        _LOCK.release()
    print("agent %s: exit %s, timed out %s, cut %s" % (body["mode"], out["exit"], out["timed_out"], out["cut"]), flush=True)
    return 200, out
