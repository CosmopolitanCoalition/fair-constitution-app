#!/usr/bin/env python3
"""ready-server.py - the small program behind the installer page of the Statecraft stick.

It runs on a PC that was started from the stick, as root, and listens only on this PC
(127.0.0.1). The page (ready-page.html) asks it for the disks, starts the copy
(ready-install.sh) and reads the progress. It has no other function.

  GET  /              the page
  GET  /words         the words of the page, per language (ready-words.json)
  GET  /api/disks     the disks of this PC that can take Statecraft
  GET  /api/state     phase, percent and the reason of a failure
  GET  /api/options   the memory of this PC, the kind it suggests, and what each map choice needs
  POST /api/install   {"disk": "/dev/sda", "language": "en", "kind": "full|light|auto", "map": "here|none"}:
                      erases that disk and copies Statecraft to it
  POST /api/restart   restarts the PC        POST /api/off   switches the PC off

When the copy is done and the USB drive is taken out, it restarts the PC by itself.

A request that changes something needs the header X-Statecraft: 1, so no other page can send it.
"""
import ctypes
import http.server
import json
import os
import re
import subprocess
import sys
import threading
import time

HERE = os.path.dirname(os.path.abspath(__file__))
MEDIUM = os.environ.get("READY_MEDIUM", "/run/live/medium")
STATE = os.environ.get("READY_STATE", "/run/statecraft-install")
TARGET = os.environ.get("READY_TARGET", "/mnt/statecraft-target")
PORT = int(os.environ.get("READY_PORT", "8080"))
RUN = {"proc": None}
TRIGGER = {"fd": -1}


def conf():
    out = {}
    try:
        with open(os.path.join(MEDIUM, "statecraft", "ready.conf"), encoding="utf-8") as f:
            for line in f:
                if "=" in line:
                    k, v = line.strip().split("=", 1)
                    out[k] = v
    except OSError:
        pass
    return out


def total_kb():
    try:
        return max(1, int(conf().get("TOTAL_KB", "0")))
    except ValueError:
        return 1


def number(key):
    try:
        return max(0, int(conf().get(key, "0")))
    except ValueError:
        return 0


def has_nomap():
    return os.path.isfile(os.path.join(MEDIUM, "statecraft", "nomap.00")) and number("SYS_KB") > 0


def kb_for(map_choice):
    if map_choice == "none" and has_nomap():
        return max(1, number("SYS_KB") + number("NOMAP_KB"))
    return total_kb()


def chosen_kb():
    try:
        with open(os.path.join(STATE, "total_kb"), encoding="utf-8") as f:
            return max(1, int(f.read().strip()))
    except (OSError, ValueError):
        return total_kb()


def need_bytes(map_choice="none"):
    # The system, room for the swap area and the start partitions, and room to work.
    # A disk fits when the smallest choice fits; the page shows what each choice needs.
    kb = kb_for(map_choice)
    return kb * 1024 + 6 * 1024 ** 3 + kb * 1024 // 4


def memory_mb():
    try:
        with open("/proc/meminfo", encoding="utf-8") as f:
            for line in f:
                if line.startswith("MemTotal:"):
                    return int(line.split()[1]) // 1024
    except (OSError, ValueError):
        pass
    return 0


def options():
    mb = memory_mb()
    return {"memory_mb": mb, "suggest_kind": "full" if mb >= 6261 else "light",
            "map_none": has_nomap(), "need_here": need_bytes("here"), "need_none": need_bytes("none")}


def text(cmd):
    try:
        return subprocess.run(cmd, capture_output=True, text=True, timeout=20).stdout
    except (OSError, subprocess.SubprocessError):
        return ""


def stick():
    source = text(["findmnt", "-no", "SOURCE", MEDIUM]).strip()
    if not source:
        return ""
    # A stick written as a whole image has no partition: the stick itself is the source.
    parent = text(["lsblk", "-no", "PKNAME", source]).strip().splitlines()
    return parent[0] if parent and parent[0] else os.path.basename(source)


def disks():
    try:
        rows = json.loads(text(["lsblk", "-J", "-b", "-d", "-o", "NAME,SIZE,MODEL,VENDOR,TYPE,RM,RO,TRAN"]) or "{}").get("blockdevices", [])
    except ValueError:
        rows = []
    own = stick()
    out = []
    for r in rows:
        if r.get("type") != "disk" or r.get("ro") in (True, "1", 1) or r.get("name") == own:
            continue
        size = int(r.get("size") or 0)
        if size <= 0:
            continue
        name = " ".join(x for x in [(r.get("vendor") or "").strip(), (r.get("model") or "").strip()] if x) or r["name"]
        out.append({"disk": "/dev/" + r["name"], "name": name, "bytes": size, "fits": size >= need_bytes(),
                    "outside": r.get("tran") == "usb" or r.get("rm") in (True, "1", 1)})
    out.sort(key=lambda d: (not d["fits"], d["outside"], -d["bytes"]))
    return out


def state():
    try:
        with open(os.path.join(STATE, "phase"), encoding="utf-8") as f:
            phase = f.read().strip()
    except OSError:
        phase = "idle"
    percent = 0
    if phase == "copying":
        try:
            s = os.statvfs(TARGET)
            used_kb = (s.f_blocks - s.f_bfree) * s.f_frsize // 1024
            percent = min(99, used_kb * 100 // chosen_kb())
        except OSError:
            percent = 0
    elif phase == "finishing":
        percent = 99
    elif phase == "done":
        percent = 100
    error = ""
    if phase == "failed":
        try:
            with open(os.path.join(STATE, "error"), encoding="utf-8") as f:
                error = f.read().strip()[:80]
        except OSError:
            pass
    return {"phase": phase, "percent": percent, "error": error, "need_bytes": need_bytes()}


def hold():
    """Keep this program whole in the memory of the PC, and open the restart door of the kernel.

    The person takes the USB drive out at the end. From then on nothing more can be read from the
    stick: a part of a program that is not in memory yet cannot be loaded. So every part is loaded
    and held now, while the stick is in.
    """
    try:
        TRIGGER["fd"] = os.open("/proc/sysrq-trigger", os.O_WRONLY)
    except OSError:
        pass
    try:
        ctypes.CDLL(None).mlockall(3)  # the parts loaded now, and the parts loaded later
    except (OSError, AttributeError):
        pass


def leave(how):
    """Restart ("b") or switch off ("o") the PC at once, by the kernel.

    A normal shutdown cannot run with the USB drive out: it hangs on a black screen. Nothing is
    lost here: the stick is read-only, and ready-install.sh has closed the disk of the PC and
    written everything to it before the page says that the copy is done.
    """
    try:
        os.write(TRIGGER["fd"], how.encode())
    except OSError:
        subprocess.Popen(["systemctl", "reboot" if how == "b" else "poweroff", "--force", "--force"])


def stick():
    """The name of the part of the USB drive the PC was started from, for example sdb1."""
    try:
        with open("/proc/mounts", encoding="utf-8") as f:
            for line in f:
                part = line.split()
                if len(part) > 1 and part[1] == MEDIUM and part[0].startswith("/dev/"):
                    return os.path.basename(part[0])
    except OSError:
        pass
    return ""


def phase_now():
    try:
        with open(os.path.join(STATE, "phase"), encoding="utf-8") as f:
            return f.read().strip()
    except OSError:
        return "idle"


def watch():
    """When the copy is done and the person takes the USB drive out, the PC restarts by itself."""
    name = stick()
    if not name:
        return
    here = "/sys/class/block/" + name
    while True:
        time.sleep(1)
        if not os.path.exists(here) and phase_now() == "done":
            time.sleep(2)
            leave("b")
            return


class Page(http.server.BaseHTTPRequestHandler):
    server_version = "Statecraft"

    def log_message(self, *args):
        pass

    def send(self, code, body, kind="application/json"):
        data = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(code)
        self.send_header("Content-Type", kind + "; charset=utf-8")
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(data)

    def file(self, name, kind):
        try:
            with open(os.path.join(HERE, name), "rb") as f:
                self.send(200, f.read(), kind)
        except OSError:
            self.send(404, {"error": "absent"})

    def do_GET(self):
        path = self.path.split("?", 1)[0]
        if path in ("/", "/pair", "/index.html"):
            self.file("ready-page.html", "text/html")
        elif path == "/words":
            self.file("ready-words.json", "application/json")
        elif path == "/api/disks":
            self.send(200, {"disks": disks(), "need_bytes": need_bytes()})
        elif path == "/api/options":
            self.send(200, options())
        elif path == "/api/state":
            self.send(200, state())
        else:
            self.send(404, {"error": "absent"})

    def do_POST(self):
        if self.headers.get("X-Statecraft") != "1":
            return self.send(403, {"error": "refused"})
        path = self.path.split("?", 1)[0]
        try:
            body = json.loads(self.rfile.read(min(int(self.headers.get("Content-Length") or 0), 4096)) or b"{}")
        except ValueError:
            body = {}
        if path == "/api/install":
            if RUN["proc"] is not None and RUN["proc"].poll() is None:
                return self.send(409, {"error": "running"})
            if state()["phase"] == "done":
                return self.send(409, {"error": "done"})
            disk = str(body.get("disk", ""))
            language = str(body.get("language", ""))
            if not re.fullmatch(r"[A-Za-z-]{0,12}", language):
                language = ""
            kind = str(body.get("kind", "auto"))
            if kind not in ("full", "light"):
                kind = "auto"
            where = "none" if body.get("map") == "none" and has_nomap() else "here"
            match = [d for d in disks() if d["disk"] == disk and d["bytes"] >= need_bytes(where)]
            if not match:
                return self.send(422, {"error": "disk"})
            os.makedirs(STATE, exist_ok=True)
            with open(os.path.join(STATE, "total_kb"), "w", encoding="utf-8") as f:
                f.write("%d\n" % kb_for(where))
            with open(os.path.join(STATE, "phase"), "w", encoding="utf-8") as f:
                f.write("disk\n")
            RUN["proc"] = subprocess.Popen(["/bin/sh", os.path.join(HERE, "ready-install.sh"), disk, language, kind, where],
                                           stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
            return self.send(200, {"ok": True})
        if path in ("/api/restart", "/api/off"):
            if RUN["proc"] is not None and RUN["proc"].poll() is None:
                return self.send(409, {"error": "running"})
            self.send(200, {"ok": True})
            leave("b" if path == "/api/restart" else "o")
            return None
        return self.send(404, {"error": "absent"})


if __name__ == "__main__":
    http.server.ThreadingHTTPServer.allow_reuse_address = True
    hold()
    threading.Thread(target=watch, daemon=True).start()
    try:
        http.server.ThreadingHTTPServer(("127.0.0.1", PORT), Page).serve_forever()
    except KeyboardInterrupt:
        sys.exit(0)
