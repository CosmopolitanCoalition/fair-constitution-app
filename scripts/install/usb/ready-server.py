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

A request that changes something needs the header X-Statecraft: 1, so no other page can send it.
"""
import ctypes
import http.server
import json
import os
import re
import subprocess
import sys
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
    try:
        http.server.ThreadingHTTPServer(("127.0.0.1", PORT), Page).serve_forever()
    except KeyboardInterrupt:
        sys.exit(0)
