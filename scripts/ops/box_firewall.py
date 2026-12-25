#!/usr/bin/env python3
"""
W-1112 - the host step of the page "What is open" (/node/exposed). RUN THIS ON THE HOST AS ROOT, from
the application folder. It needs nft (the package nftables), ss and docker.

The app never touches the firewall. It writes one file, and this step reads it. This step writes one
file, and the page reads it. Both are in storage/app/firewall:

  plan.json   from the app: watch or closed, the ports that stay open and from where, the number of the
              owner's choice (revision) and the choice the owner kept (kept)
  seen.json   from this step: every port that listens on this box and the program behind it, what the
              rules do now, and which ports were tried from where

THE RULES are one nftables table of our own, "inet statecraft". It judges a packet when it arrives,
before Docker sends it on to a container. So it holds for container ports too, which pass around the
normal firewall of the host. No other table is read or changed: going back to the old rules is removing
or replacing this one table.

THREE STATES
  watch    nothing is blocked. The rules only note which ports were tried, from home or from outside.
  trial    the rules block. The owner has two minutes to say "keep". Without that word this step goes
           back to the rules before. The clock is here, so it runs when the page cannot be reached.
  closed   the owner kept the rules. They come back at each start of the box.

THE WAY OUT, at the box:   sudo python3 scripts/ops/box_firewall.py open

  box_firewall.py              watch the plan and keep the rules (the system service runs this)
  box_firewall.py --once       one pass, then exit
  box_firewall.py rules        print the rules of the plan, change nothing
  box_firewall.py open         stop blocking now
  box_firewall.py settle       end a trial that nobody kept (the service runs this when it stops)
"""
from __future__ import annotations

import argparse
import ipaddress
import json
import os
import re
import secrets
import subprocess
import sys
import time
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
SHARED = REPO_ROOT / "storage/app/firewall"
STATE = Path(os.environ.get("STATECRAFT_FIREWALL_STATE", "/var/lib/statecraft-firewall/state.json"))
TABLE = "statecraft"
TRIAL_SECONDS = 120
POLL_SECONDS = 3
LOOK_SECONDS = 60
REFRESH_SECONDS = 3600
REACHES = ("box", "home", "mesh", "internet")
REVISION = re.compile(r"^[a-z0-9-]{1,40}$")
WORD = re.compile(r"[^A-Za-z0-9_.-]")
# The networks between containers. A packet from one of them stays inside the box.
CONTAINER_LINKS = ("docker0", "br-*")
# The link of the private network between linked boxes (Tailscale client, W-1112).
MESH_LINKS = ("tailscale0",)
PRIVATE4 = ("10.0.0.0/8", "169.254.0.0/16", "172.16.0.0/12", "192.168.0.0/16")
PRIVATE6 = ("fc00::/7", "fe80::/10")
LINK = re.compile(r"^[A-Za-z0-9_.@-]{1,15}$")
LISTEN_MAX = 300


def run(cmd: list[str], stdin: str | None = None, timeout: int = 60) -> subprocess.CompletedProcess:
    """One command in the application folder. A program that is missing or hangs gives a failed result."""
    try:
        return subprocess.run(cmd, cwd=str(REPO_ROOT), capture_output=True, text=True, timeout=timeout, input=stdin)
    except (OSError, subprocess.SubprocessError) as e:
        return subprocess.CompletedProcess(cmd, 127, "", str(e))


# ---------------------------------------------------------------------------------------------- the plan

def checked_plan(raw) -> dict:
    """The plan with values of a known shape only. Anything else raises ValueError, and the rules stay."""
    if not isinstance(raw, dict):
        raise ValueError("the plan is not an object")
    mode = raw.get("mode")
    if mode not in ("watch", "closed"):
        raise ValueError("the plan names no known mode")
    revision = raw.get("revision")
    kept = raw.get("kept")
    if not isinstance(revision, str) or not REVISION.match(revision):
        raise ValueError("the plan has no revision")
    if kept is not None and (not isinstance(kept, str) or not REVISION.match(kept)):
        raise ValueError("the plan has a wrong kept value")
    allow = set()
    rows = raw.get("allow")
    if not isinstance(rows, list) or len(rows) > 500:
        raise ValueError("the plan has no list of ports")
    for row in rows:
        proto, port, reach = (row.get("proto"), row.get("port"), row.get("reach")) if isinstance(row, dict) else (None, None, None)
        if proto not in ("tcp", "udp") or type(port) is not int or not 1 <= port <= 65535 or reach not in REACHES:
            raise ValueError("the plan names a port of an unexpected shape")
        if reach != "box":
            allow.add((proto, port, reach))
    if mode == "closed" and not any(p == "tcp" for p, _, _ in allow):
        # A closed box with no open page could not be opened from the page again.
        raise ValueError("the plan leaves no way to the pages of this box")
    return {"mode": mode, "revision": revision, "kept": kept, "allow": [list(x) for x in sorted(allow)]}


def read_plan(folder: Path = SHARED) -> dict | None:
    """The plan of the app, or None when there is none that can be used."""
    try:
        return checked_plan(json.loads((folder / "plan.json").read_text(encoding="utf-8")))
    except FileNotFoundError:
        return None
    except (OSError, ValueError) as e:
        print(f"[WARN] the plan is not used: {e}", file=sys.stderr)
        return None


# --------------------------------------------------------------------------------------------- the rules

def ports(allow: list, proto: str, *reaches: str) -> str:
    found = sorted({port for p, port, reach in allow if p == proto and reach in reaches})
    return ", ".join(map(str, found))


def rules(plan: dict, net: dict) -> str:
    """The whole table as text for `nft -f`. nft takes it in one step or not at all.

    A reach holds the smaller ones: a port for linked boxes is open at home too. "home" is a private
    address, and an IPv6 address of the same network. "outside" is every other address."""
    allow, closed = plan["allow"], plan["mode"] == "closed"
    outside = [x for x in net.get("outside", []) if LINK.match(x)]
    out_set = "{ " + ", ".join(f'"{x}"' for x in outside) + " }"
    home6 = list(PRIVATE6) + [x for x in net.get("home6", [])]
    lines = [f"table inet {TABLE} {{}}", f"delete table inet {TABLE}", f"table inet {TABLE} {{",
             "  set home4 { type ipv4_addr; flags interval; elements = { " + ", ".join(PRIVATE4) + " } }",
             "  set home6 { type ipv6_addr; flags interval; auto-merge; elements = { " + ", ".join(home6) + " } }"]
    for where in ("home", "outside"):
        for proto in ("tcp", "udp"):
            lines.append(f"  set tried_{where}_{proto} {{ type inet_service; flags dynamic,timeout; timeout 7d; size 65535; }}")
    lines += ["  chain arrive {",
              "    type filter hook prerouting priority -150; policy accept;",
              '    iifname "lo" accept']
    skip = f"iifname != {out_set} " if outside else ""
    lines += [f'    {skip}iifname "{x}" accept' for x in CONTAINER_LINKS]
    # An answer to something this box asked for, and the notes about a connection.
    lines += ["    ct direction reply accept", "    ct state related accept"]
    # A packet that is not for this box goes on its way, except one that names a container directly.
    if closed and outside:
        for family, key in (("ip", "inside4"), ("ip6", "inside6")):
            if net.get(key):
                lines.append(f"    iifname {out_set} {family} daddr {{ {', '.join(net[key])} }} drop")
    lines += ["    fib daddr type != local accept",
              "    meta l4proto { icmp, ipv6-icmp } accept",
              "    udp sport 67 udp dport 68 accept",
              "    ip6 saddr fe80::/10 udp dport 546 accept"]
    # The first packet AND every later one of a connection from outside is judged, so a connection that is
    # already open to a closed port ends at once. The owner then sees the truth during the two minutes.
    mesh = "{ " + ", ".join(f'"{x}"' for x in MESH_LINKS) + " }"
    for proto in ("tcp", "udp"):
        for match, reaches in (("", ("internet",)), (f"iifname {mesh} ", ("mesh", "internet")),
                               ("ip saddr @home4 ", ("home", "mesh")), ("ip6 saddr @home6 ", ("home", "mesh"))):
            found = ports(allow, proto, *reaches)
            if found:
                lines.append(f"    {match}{proto} dport {{ {found} }} accept")
    for proto, first in (("tcp", "tcp flags & (syn | ack) == syn "), ("udp", "")):
        for match, where in (("ip saddr @home4 ", "home"), ("ip6 saddr @home6 ", "home"),
                             ("ip saddr != @home4 ", "outside"), ("ip6 saddr != @home6 ", "outside")):
            lines.append(f"    {match}{first}update @tried_{where}_{proto} {{ {proto} dport }}")
    lines += ["    drop" if closed else "    accept", "  }", "}", ""]
    return "\n".join(lines)


def networks(runner=run) -> dict:
    """The links of this box to the outside, the networks of the containers, and the IPv6 network of the home."""
    outside: set[str] = set()
    for family in ("-4", "-6"):
        for row in as_json(runner(["ip", family, "-j", "route", "show", "default"]).stdout):
            if LINK.match(str(row.get("dev", ""))) and row["dev"] not in MESH_LINKS:
                outside.add(row["dev"])
    addresses, inside4, inside6, home6 = {}, set(), set(), set()
    for link in as_json(runner(["ip", "-j", "addr", "show"]).stdout):
        name = str(link.get("ifname", ""))
        container = name not in outside and (name == "docker0" or name.startswith("br-"))
        infos = link.get("addr_info") or []
        private = any(i.get("family") == "inet" and is_private(i.get("local")) for i in infos)
        for i in infos:
            try:
                iface = ipaddress.ip_interface(f"{i.get('local')}/{i.get('prefixlen')}")
            except ValueError:
                continue
            addresses[str(iface.ip)] = "box" if container or iface.ip.is_loopback else ("mesh" if name in MESH_LINKS else "net")
            if container and not iface.ip.is_link_local:
                (inside4 if iface.version == 4 else inside6).add(str(iface.network))
            elif name in outside and private and iface.version == 6 and iface.ip.is_global and 48 <= iface.network.prefixlen <= 64:
                home6.add(str(iface.network))
    return {"outside": sorted(outside), "inside4": sorted(inside4), "inside6": sorted(inside6), "home6": sorted(home6), "addresses": addresses}


def is_private(value) -> bool:
    try:
        return ipaddress.ip_address(value).is_private
    except ValueError:
        return False


def as_json(text: str) -> list:
    try:
        got = json.loads(text or "[]")
    except ValueError:
        return []
    return [x for x in got if isinstance(x, dict)] if isinstance(got, list) else []


# ------------------------------------------------------------------------------------------- what is open

def split_address(text: str) -> tuple[str, int] | None:
    """An address and a port as ss and docker print them: 127.0.0.53%lo:53, [::]:22, *:80."""
    host, _, port = text.rpartition(":")
    if not port.isdigit() or not 1 <= int(port) <= 65535:
        return None
    host = host.strip("[]").split("%")[0]
    return ("*" if host in ("", "*", "0.0.0.0", "::") else host), int(port)


def reach_of(host: str, addresses: dict) -> str:
    """box: only this box and its containers. mesh: only the private network. net: every network."""
    if host == "*":
        return "net"
    try:
        ip = ipaddress.ip_address(host)
    except ValueError:
        return "net"
    ip = getattr(ip, "ipv4_mapped", None) or ip
    return "box" if ip.is_loopback else addresses.get(str(ip), "net")


def listeners(net: dict, runner=run) -> list[dict] | None:
    """Every port that listens, one row for each port. None when this box could not be asked.

    ss names the programs. docker names the containers, because a container port can listen with no
    program of the host behind it."""
    seen = runner(["ss", "-H", "-lntup"])
    if seen.returncode != 0:
        return None
    found: dict[tuple[str, int], dict] = {}
    wide = {"box": 0, "mesh": 1, "net": 2}

    def add(proto: str, port: int, bind: str, program: str | None = None, service: str | None = None) -> None:
        row = found.setdefault((proto, port), {"proto": proto, "port": port, "bind": bind, "program": None, "service": None})
        if wide[bind] > wide[row["bind"]]:
            row["bind"] = bind
        if program and (row["program"] is None or wide[bind] == 2):
            row["program"] = WORD.sub("", program)[:40] or None
        if service:
            row["service"] = WORD.sub("", service)[:60] or None

    low, high = short_lived()
    for line in seen.stdout.splitlines():
        cells = line.split()
        if len(cells) < 5 or cells[0] not in ("tcp", "udp"):
            continue
        at = split_address(cells[4])
        if at is None:
            continue
        name = re.search(r'users:\(\("([^"]+)"', line)
        add(cells[0], at[1], reach_of(at[0], net.get("addresses", {})), name.group(1) if name else None)
    boxes = runner(["docker", "ps", "--format", '{{.Label "com.docker.compose.service"}}\t{{.Names}}\t{{.Ports}}'])
    for line in boxes.stdout.splitlines() if boxes.returncode == 0 else []:
        service, name, published = (line.split("\t") + ["", "", ""])[:3]
        for part in published.split(","):
            m = re.match(r"^\s*(\S+):(\d+)(?:-(\d+))?->[\d-]+/(tcp|udp)\s*$", part)
            if m is None:
                continue
            first, last = int(m[2]), int(m[3] or m[2])
            host = split_address(f"{m[1]}:{first}")
            for port in range(first, min(last, first + 200) + 1):
                if host is not None:
                    add(m[4], port, reach_of(host[0], net.get("addresses", {})), None, service or name)
    out = []
    for key in sorted(found, key=lambda k: (k[1], k[0])):
        row = found[key]
        # A program that asks something over UDP holds a high port for its answer. That is not a service.
        row["short"] = row["proto"] == "udp" and row["service"] is None and low <= row["port"] <= high
        out.append(row)
    return out[:LISTEN_MAX]


def short_lived(path: Path = Path("/proc/sys/net/ipv4/ip_local_port_range")) -> tuple[int, int]:
    try:
        low, high = path.read_text().split()
        return int(low), int(high)
    except (OSError, ValueError):
        return 32768, 60999


def tried(rows: list[dict], runner=run) -> list[dict]:
    """The listening ports that were tried in the last seven days and that the rules do not let in, and from where."""
    here = {(r["proto"], r["port"]) for r in rows if r["bind"] == "net"}
    out = []
    for where in ("home", "outside"):
        for proto in ("tcp", "udp"):
            try:
                got = json.loads(runner(["nft", "-j", "list", "set", "inet", TABLE, f"tried_{where}_{proto}"]).stdout or "{}")
            except ValueError:
                continue
            for part in got.get("nftables", []):
                for x in (part.get("set") or {}).get("elem") or []:
                    port = (x.get("elem") or {}).get("val") if isinstance(x, dict) else x
                    if (proto, port) in here:
                        out.append({"proto": proto, "port": port, "from": where})
    return out


# ------------------------------------------------------------------------------------------- the step

class Firewall:
    """Holds the rules to the plan. `clock` runs on without jumps; `wall` is the time of day for the page."""

    def __init__(self, runner=run, shared: Path = SHARED, state: Path = STATE, clock=time.monotonic, wall=time.time):
        self.runner, self.shared, self.path, self.clock, self.wall = runner, shared, state, clock, wall
        self.until: float | None = None      # the end of the trial, on `clock`
        self.loaded: str | None = None       # the rules this process loaded last
        self.net: dict = {}
        self.seen: dict = {}
        self.said = ""
        self.last_look: float | None = None
        self.state = self.read_state()

    # -- the memory of this step: the rules the owner kept, a trial, and the choice that was given back

    def read_state(self) -> dict:
        blank = {"kept": None, "trial": None, "returned": None}
        try:
            got = json.loads(self.path.read_text(encoding="utf-8"))
            for part in ("kept", "trial"):
                if got.get(part) is not None:
                    got[part] = checked_plan(got[part] | {"allow": [dict(zip(("proto", "port", "reach"), a)) for a in got[part]["allow"]]})
            back = got.get("returned")
            return {"kept": got.get("kept"), "trial": got.get("trial"), "returned": back if isinstance(back, str) else None}
        except (OSError, ValueError, KeyError, TypeError, AttributeError):
            return blank

    def write_state(self) -> None:
        self.path.parent.mkdir(parents=True, exist_ok=True)
        new = self.path.with_suffix(".new")
        new.write_text(json.dumps(self.state), encoding="utf-8")
        os.replace(new, self.path)

    # -- the rules

    def has_tool(self) -> bool:
        return self.runner(["nft", "--version"]).returncode == 0

    def current(self) -> dict:
        """What must hold now: the trial, else what the owner kept, else only watching."""
        return self.state["trial"] or self.state["kept"] or {"mode": "watch", "revision": "start", "kept": None, "allow": []}

    def load(self, plan: dict, again: bool = False) -> bool:
        """Puts the rules of a plan in place. False when nft refuses them: the rules before then stay."""
        text = rules(plan, self.net)
        if text == self.loaded and not again:
            return True
        r = self.runner(["nft", "-f", "-"], text)
        if r.returncode != 0:
            print(f"[FAIL] nft did not take the rules: {(r.stderr or '').strip()[:300]}", file=sys.stderr)
            return False
        self.loaded = text
        return True

    def give_back(self, why: str) -> None:
        """Ends a trial: the rules before it hold again, and this choice is not tried a second time."""
        trial = self.state["trial"]
        self.state.update(trial=None, returned=trial["revision"] if trial else self.state["returned"])
        self.until, self.said = None, why
        # The rules first: a disk that cannot be written must not keep the box closed.
        self.load(self.current())
        self.write_state()
        print(f"[..] back to the rules before ({why})")

    def settle(self) -> None:
        """After a start or a stop of this step nobody counted the two minutes, so a trial ends."""
        if self.state["trial"] is not None:
            self.give_back("not_kept")

    def follow(self, plan: dict | None) -> None:
        """One pass: compares the plan of the app with the rules that hold."""
        trial = self.state["trial"]
        if trial is not None and self.until is None:
            self.settle()
            trial = None
        if trial is not None:
            if self.clock() >= self.until:
                self.give_back("not_kept")
                trial = None
            elif plan is not None and plan["mode"] == "watch":
                self.until = None
                self.state.update(trial=None)
                trial = None
            elif plan is not None and plan["revision"] == trial["revision"] and plan["kept"] == trial["revision"]:
                self.state.update(kept=trial | {"kept": trial["revision"]}, trial=None, returned=None)
                self.until, self.said = None, ""
                self.write_state()
                print("[ok] the owner keeps the rules")
                return
            elif plan is not None and plan["revision"] != trial["revision"]:
                self.state.update(trial=None)
                self.until = None
                trial = None
        if plan is not None and trial is None:
            kept = self.state["kept"]
            if plan["mode"] == "watch":
                if kept is None or kept["mode"] != "watch" or kept["revision"] != plan["revision"]:
                    self.state.update(kept=plan, trial=None, returned=None)
                    self.said = ""
                    self.write_state()
            elif kept is not None and kept["mode"] == "closed" and kept["revision"] == plan["revision"]:
                # The same choice with other ports: a setting of the box gave a service another port.
                if kept["allow"] != plan["allow"]:
                    self.state["kept"] = plan
                    self.write_state()
            elif plan["revision"] != self.state["returned"]:
                self.begin(plan)
        if not self.load(self.current()):
            self.said = "refused"

    def begin(self, plan: dict) -> None:
        if plan["kept"] == plan["revision"]:
            # The app says "kept", and this box does not know that choice (a new system disk, for example).
            # The owner must see it work on this box first.
            self.state["returned"], self.said = plan["revision"], "ask_again"
            self.write_state()
            return
        self.state["trial"] = plan
        self.write_state()
        if not self.load(plan):
            self.give_back("refused")
            return
        self.until, self.said = self.clock() + TRIAL_SECONDS, ""
        print(f"[..] closed for {TRIAL_SECONDS} seconds; it opens again when the owner does not keep it")

    # -- the look at the box, and the file for the page

    def look(self) -> None:
        self.net = networks(self.runner)
        rows = listeners(self.net, self.runner)
        tool = self.has_tool()
        # Another program can empty every rule of the box. Then the rules are put in place again.
        if tool and self.loaded is not None and self.runner(["nft", "list", "table", "inet", TABLE]).returncode != 0:
            self.loaded = None
        self.seen = {"tool": tool, "listeners": rows, "tried": tried(rows, self.runner) if tool and rows else []}
        self.last_look = self.clock()

    def write_seen(self) -> None:
        now = self.current()
        phase = "none" if self.loaded is None else ("trial" if self.state["trial"] else now["mode"])
        left = max(0, round(self.until - self.clock())) if self.until is not None else None
        data = {"version": 1, "at": int(self.wall()), "phase": phase, "revision": now["revision"], "returned": self.state["returned"],
                "until": int(self.wall()) + left if left is not None else None, "said": self.said, **self.seen}
        write_shared(self.shared, "seen.json", json.dumps(data))

    def tick(self) -> None:
        """One pass of the loop. The file for the page is written when something changed, and with each look."""
        before = (json.dumps(self.state, sort_keys=True), self.loaded, self.said)
        # No look during a trial: docker can answer slowly, and the two minutes must end on time.
        looked = self.last_look is None or (self.until is None and self.clock() - self.last_look >= LOOK_SECONDS)
        if looked:
            self.look()
        if self.seen.get("tool"):
            self.follow(read_plan(self.shared))
        if looked or before != (json.dumps(self.state, sort_keys=True), self.loaded, self.said):
            self.write_seen()


def write_shared(folder: Path, name: str, text: str) -> None:
    """Writes a file into the folder the app can write too. This step runs as root, so it never follows a
    link there: the folder itself must be a real folder, and the file is made new and put in its place."""
    if folder.is_symlink():
        raise OSError(f"{folder} is a link")
    if not folder.is_dir():
        # The app writes its plan here too, so the folder gets the owner of the folder above it.
        folder.mkdir(parents=True, mode=0o775)
        if os.name == "posix":
            above = folder.parent.stat()
            os.chown(folder, above.st_uid, above.st_gid)
            os.chmod(folder, 0o775)
    new = f".{name}.{secrets.token_hex(6)}"
    if os.name != "posix":
        (folder / new).write_text(text, encoding="utf-8")
        os.replace(folder / new, folder / name)
        return
    at = os.open(folder, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        fd = os.open(new, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o644, dir_fd=at)
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            f.write(text)
            os.fchmod(f.fileno(), 0o644)
        os.replace(new, name, src_dir_fd=at, dst_dir_fd=at)
    finally:
        os.close(at)


def refresh_plan(runner=run) -> bool:
    """Asks the app to write the plan again, because the ports of a service come from its settings."""
    return runner(["docker", "compose", "exec", "-T", "app", "php", "artisan", "node:firewall-plan"], timeout=120).returncode == 0


def settings_stamp(root: Path = REPO_ROOT) -> tuple:
    out = []
    for name in (".env", "bootstrap/cache/config.php"):
        try:
            out.append((root / name).stat().st_mtime_ns)
        except OSError:
            out.append(0)
    return tuple(out)


class Lock:
    """One copy of this step at a time changes the rules. "open" waits for a pass that runs, never longer."""

    def __init__(self, path: Path = STATE):
        self.path = path.with_name("lock")

    def __enter__(self):
        self.file = None
        try:
            import fcntl
            self.path.parent.mkdir(parents=True, exist_ok=True)
            self.file = open(self.path, "w")
            fcntl.flock(self.file, fcntl.LOCK_EX)
        except (ImportError, OSError):
            pass
        return self

    def __exit__(self, *_):
        if self.file is not None:
            self.file.close()


def watch() -> int:
    """The service. A pass that fails is written to the log, and the next pass tries again."""
    fw = Firewall()
    with Lock():
        fw.net = networks()
        fw.settle()
    asked, stamp = 0.0, None
    while True:
        try:
            now_stamp = settings_stamp()
            if fw.state["trial"] is None and (stamp != now_stamp or time.monotonic() - asked >= REFRESH_SECONDS):
                # An app that still starts is asked again after a minute.
                done = refresh_plan()
                stamp, asked = now_stamp if done else stamp, time.monotonic() - (0 if done else REFRESH_SECONDS - 60)
                if not done and stamp is None:
                    stamp = now_stamp
            with Lock():
                mine = fw.state
                fw.state = fw.read_state()
                if fw.state["trial"] is None or mine["trial"] is None or fw.state["trial"]["revision"] != mine["trial"]["revision"]:
                    fw.until = None
                fw.tick()
        except Exception as e:  # the service goes on, and the clock of a trial with it
            print(f"[FAIL] {type(e).__name__}: {e}", file=sys.stderr)
        time.sleep(POLL_SECONDS)


def open_now(fw: Firewall) -> None:
    """The way out at the box: nothing is blocked from now on, whatever the app and the memory say."""
    plan = read_plan(fw.shared)
    fw.state = {"kept": None, "trial": None, "returned": plan["revision"] if plan else fw.state["returned"]}
    fw.until, fw.said = None, "opened_at_box"
    fw.runner(["nft", "delete", "table", "inet", TABLE])
    fw.loaded = None
    fw.write_state()


def main() -> int:
    ap = argparse.ArgumentParser(description="The firewall of this box, from the list on the page What is open.")
    ap.add_argument("do", nargs="?", choices=["watch", "rules", "open", "settle"], default="watch")
    ap.add_argument("--once", action="store_true", help="one pass, then exit")
    args = ap.parse_args()
    if args.do == "rules":
        plan = read_plan()
        if plan is None:
            print("There is no plan yet. Open the page /node/exposed once.", file=sys.stderr)
            return 1
        print(rules(plan, networks()))
        return 0
    if hasattr(os, "geteuid") and os.geteuid() != 0:
        print("This step changes the firewall. Run it as root: sudo python3 scripts/ops/box_firewall.py " + args.do, file=sys.stderr)
        return 1
    if args.do == "watch" and not args.once:
        return watch()
    with Lock():
        fw = Firewall()
        if args.do == "open":
            open_now(fw)
            print("Nothing is blocked now. To close the box again, use the page /node/exposed.")
            return 0
        fw.net = networks()
        if fw.state["trial"] is not None or args.do == "settle":
            fw.settle()
        if args.do == "watch":
            fw.tick()
    return 0


if __name__ == "__main__":
    sys.exit(main())
