#!/usr/bin/env python3
"""Statecraft room device control. A small HTTP service on the box that owns the speakers, microphone and camera.
Only the Statecraft app server calls it, with a shared token. It binds to one address (the Docker gateway by default),
never to the open network. Actions are fixed: volume, speaker mute, microphone mute, camera on or off. Nothing else runs.
Settings: ~/.config/statecraft-device/settings.json {"bind": "172.21.0.1", "port": 8765}; token in ~/.config/statecraft-device/token.
Lane display-box (W-0741): POST /drives and POST /bluetooth reach USB drives and Bluetooth (removable.py). They need
"display_key" in settings.json, the id of the display's device key, and refuse every call that names another display."""
import hmac
import json
import os
import re
import subprocess
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import removable   # lane display-box (W-0741): USB drives and Bluetooth

CONF = os.path.expanduser("~/.config/statecraft-device")
ENV = dict(os.environ, XDG_RUNTIME_DIR="/run/user/%d" % getattr(os, "getuid", lambda: 0)())   # getuid is absent where tests run off the box


def settings():
    try:
        with open(os.path.join(CONF, "settings.json")) as f:
            s = json.load(f)
    except Exception:
        s = {}
    return {"bind": s.get("bind", "172.21.0.1"), "port": int(s.get("port", 8765))}


def conf():
    """The whole settings file, for the drive and Bluetooth settings (display_key, scan_seconds, list_entries, bt_devices)."""
    try:
        with open(os.path.join(CONF, "settings.json")) as f:
            s = json.load(f)
        return s if isinstance(s, dict) else {}
    except Exception:
        return {}


def token():
    with open(os.path.join(CONF, "token")) as f:
        return f.read().strip()


def run(*args, timeout=6):
    return subprocess.run(args, env=ENV, capture_output=True, text=True, timeout=timeout)


def sink_state():
    out = run("wpctl", "get-volume", "@DEFAULT_AUDIO_SINK@").stdout
    m = re.search(r"Volume:\s*([0-9.]+)", out)
    return {"volume": round(float(m.group(1)) * 100) if m else 0, "muted": "[MUTED]" in out}


def sources():
    """Ids of the real audio sources. The echo-cancelled source the voice loop reads is the default source, handled separately."""
    out = run("wpctl", "status").stdout
    parts = out.split("Sources:")
    block = parts[1].split("Filters:")[0].split("Streams:")[0] if len(parts) > 1 else ""
    return [int(m.group(1)) for m in re.finditer(r"^\D*?(\d+)\.\s", block, re.M)]


def mic_state():
    return {"muted": "[MUTED]" in run("wpctl", "get-volume", "@DEFAULT_AUDIO_SOURCE@").stdout}


def set_mic(mute):
    flag = "1" if mute else "0"
    for i in sources():
        run("wpctl", "set-mute", str(i), flag)
    run("wpctl", "set-mute", "@DEFAULT_AUDIO_SOURCE@", flag)


def video_nodes():
    base = "/sys/class/video4linux"
    out = []
    for n in sorted(os.listdir(base)) if os.path.isdir(base) else []:
        # capture nodes are the even-numbered index-0 nodes; metadata nodes have index 1
        try:
            with open(os.path.join(base, n, "index")) as f:
                if f.read().strip() != "0":
                    continue
        except Exception:
            pass
        out.append("/dev/" + n)
    return out


def camera_state():
    nodes = video_nodes()
    if not nodes:
        return {"present": False, "enabled": False}
    return {"present": True, "enabled": all(os.stat(n).st_mode & 0o060 for n in nodes)}


def set_camera(enable):
    for n in video_nodes():
        if re.fullmatch(r"/dev/video[0-9]{1,2}", n):
            run("sudo", "-n", "/usr/bin/chmod", "660" if enable else "000", n)


def state():
    return {"speaker": sink_state(), "mic": {"muted": mic_state()["muted"]}, "camera": camera_state()}


def lines(*args):
    try:
        return [l for l in run(*args, timeout=10).stdout.splitlines() if l.strip()]
    except Exception:
        return []


def system():
    """Read only. Program names and shares of the processor and memory, never command lines."""
    procs = [dict(zip(("name", "cpu", "mem"), (p[0], p[1], p[2]))) for p in (l.rsplit(None, 2) for l in lines("ps", "-eo", "comm,%cpu,%mem", "--sort=-%cpu", "--no-headers")[:13]) if len(p) == 3 and p[0] != "ps"]
    boxes = [dict(zip(("name", "status"), l.split("\t", 1))) for l in lines("docker", "ps", "-a", "--format", "{{.Names}}\t{{.Status}}")]
    units = [{"name": l.split()[0], "state": l.split()[3]} for l in lines("systemctl", "--user", "list-units", "--type=service", "--no-legend", "--plain", "statecraft-*") if len(l.split()) > 3]
    return {"processes": procs, "containers": boxes, "services": units}


class H(BaseHTTPRequestHandler):
    server_version = "statecraft-device"

    def log_message(self, *a):
        pass

    def _send(self, code, obj):
        b = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)

    def _auth(self):
        given = self.headers.get("X-Device-Token", "")
        if not hmac.compare_digest(given, token()):
            time.sleep(0.5)
            self._send(401, {"error": "token"})
            return False
        return True

    def do_GET(self):
        route = {"/state": state, "/system": system}.get(self.path.split("?")[0])
        if not route:
            self._send(404, {"error": "not found"})
        elif self._auth():
            self._send(200, route())

    def do_POST(self):
        if not self._auth():
            return
        try:
            n = int(self.headers.get("Content-Length", "0"))
            d = json.loads(self.rfile.read(min(n, 2000)) or b"{}")
        except Exception:
            return self._send(400, {"error": "body"})
        # Lane display-box (W-0741): drives and Bluetooth. The settings file is read on each call, so a change needs no restart.
        part = self.path.split("?")[0].strip("/")
        if part in ("drives", "bluetooth"):
            return self._send(*removable.handle(part, d, conf()))
        act = d.get("action")
        if act == "volume" and isinstance(d.get("value"), (int, float)):
            v = max(0, min(100, int(d["value"])))
            run("wpctl", "set-volume", "-l", "1.0", "@DEFAULT_AUDIO_SINK@", "%.2f" % (v / 100))
        elif act == "speaker_mute" and isinstance(d.get("value"), bool):
            run("wpctl", "set-mute", "@DEFAULT_AUDIO_SINK@", "1" if d["value"] else "0")
        elif act == "mic_mute" and isinstance(d.get("value"), bool):
            set_mic(d["value"])
        elif act == "camera" and isinstance(d.get("value"), bool):
            set_camera(d["value"])
        else:
            return self._send(400, {"error": "action"})
        self._send(200, state())


def main():
    s = settings()
    while True:
        try:
            srv = ThreadingHTTPServer((s["bind"], s["port"]), H)
            break
        except OSError:
            time.sleep(3)   # the Docker gateway address appears after Docker starts
    print("device control on %s:%d" % (s["bind"], s["port"]), flush=True)
    srv.serve_forever()


if __name__ == "__main__":
    main()
