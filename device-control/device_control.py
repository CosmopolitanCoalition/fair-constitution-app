#!/usr/bin/env python3
"""Statecraft room device control. A small HTTP service on the box that owns the speakers, microphone and camera.
Only the Statecraft app server calls it, with a shared token. It binds to one address (the Docker gateway by default),
never to the open network. Actions are fixed: volume, speaker mute, microphone mute, camera on or off. Nothing else runs.
Settings: ~/.config/statecraft-device/settings.json {"bind": "172.21.0.1", "port": 8765}; token in ~/.config/statecraft-device/token.
Lane display-box (W-0741): POST /drives and POST /bluetooth reach USB drives and Bluetooth (removable.py). They need
"display_key" in settings.json, the id of the display's device key, and refuse every call that names another display.
Lane box-files (W-0741): POST /drives/read gives the bytes of one file of a mounted drive, in one range, to the node
on this machine only (a loopback address, or the node's own network beside the bind address).
Lane node-update (W-0650): POST /update starts an update or a rollback of the node and reads its state (node_update.py),
for the node on this machine only.
Lane wb-agent: POST /agent runs the owner's agent program for one turn (host_agent.py), for the node on this
machine only. The program and its folder come from the owner's file on this box, never from the call."""
import hmac
import ipaddress
import json
import os
import re
import subprocess
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import removable   # lane display-box (W-0741): USB drives and Bluetooth
import display_key  # W-0741: which display is this box's own (the box code and the claim of the node)
import node_update   # lane node-update (W-0650): update and roll back the node
import host_agent   # lane wb-agent: the owner's agent program answers a turn
import host_lab     # work row W-0553: the change lab runs its verbs on this machine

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


READ_SECONDS = 2   # W-0994: a healthy sound server answers a read in well under a second


def sink_state():
    out = run("wpctl", "get-volume", "@DEFAULT_AUDIO_SINK@", timeout=READ_SECONDS).stdout
    m = re.search(r"Volume:\s*([0-9.]+)", out)
    return {"volume": round(float(m.group(1)) * 100) if m else 0, "muted": "[MUTED]" in out}


def sources():
    """Ids of the real audio sources. The echo-cancelled source the voice loop reads is the default source, handled separately."""
    out = run("wpctl", "status").stdout
    parts = out.split("Sources:")
    block = parts[1].split("Filters:")[0].split("Streams:")[0] if len(parts) > 1 else ""
    return [int(m.group(1)) for m in re.finditer(r"^\D*?(\d+)\.\s", block, re.M)]


def mic_state():
    return {"muted": "[MUTED]" in run("wpctl", "get-volume", "@DEFAULT_AUDIO_SOURCE@", timeout=READ_SECONDS).stdout}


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


# W-0994: on 2026-12-19 the sound server of a box stopped answering the volume read for seconds at a time.
# Each read then waited the whole time limit, raised, and the connection closed with no answer. Each screen
# asked again every 6 seconds, so the reads piled up. Now one read runs at a time, its answer is kept for
# STATE_KEEP seconds for the callers that come next, a failed read is remembered for STATE_DOWN seconds, and
# the caller gets a plain 503 at once in that time.
STATE_KEEP = 2.0
STATE_DOWN = 10.0
_state_lock = threading.Lock()
_state_kept = {"at": 0.0, "value": None, "failed_at": 0.0}


def forget_state():
    """After an action the next read asks the sound server again."""
    _state_kept.update(at=0.0, value=None, failed_at=0.0)


def polled_state(now=time.monotonic):
    """(200, state) or (503, error). Never raises and never starts a second read while one runs."""
    with _state_lock:
        t = now()
        if _state_kept["value"] is not None and t - _state_kept["at"] < STATE_KEEP:
            return 200, _state_kept["value"]
        if _state_kept["failed_at"] and t - _state_kept["failed_at"] < STATE_DOWN:
            return 503, {"error": "audio", "retry_seconds": int(STATE_DOWN)}
        try:
            value = state()
        except Exception as e:   # the sound server gave no answer in time, or the program is absent
            _state_kept.update(value=None, failed_at=now())
            print("state: the sound server gave no answer (%s)" % type(e).__name__, flush=True)
            return 503, {"error": "audio", "retry_seconds": int(STATE_DOWN)}
        _state_kept.update(at=now(), value=value, failed_at=0.0)
        return 200, value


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
        # Lane sec-box (W-0659): an empty or missing token file refuses every call. Before, an empty
        # file matched a call that sent no token at all.
        try:
            want = token()
        except (OSError, ValueError):  # ValueError: a token file that is not text
            want = ""
        if not want or not hmac.compare_digest(given.encode("utf-8", "replace"), want.encode("utf-8", "replace")):
            time.sleep(0.5)
            # The refusal is written to the service log (the journal); the token is never written.
            print("refused: no valid token from %s %s" % (self.client_address[0], self.path.split("?")[0][:80]), flush=True)
            self._send(401, {"error": "token"})
            return False
        return True

    def do_GET(self):
        route = {"/state": state, "/system": system}.get(self.path.split("?")[0])
        if not route:
            self._send(404, {"error": "not found"})
        elif self._auth():
            if route is state:
                return self._send(*polled_state())
            try:
                self._send(200, route())
            except Exception:
                self._send(503, {"error": "unavailable"})

    def do_POST(self):
        if not self._auth():
            return
        # Lane wb-agent: the owner's agent program answers one turn. Only the node on this machine asks.
        # The body carries the request text, so it may be longer than the other calls.
        if self.path.split("?")[0].strip("/") == "agent":
            return self._agent()
        # Work row W-0553: one verb of the change lab, run on this machine for the node (host_lab.py).
        if self.path.split("?")[0].strip("/") == "lab":
            return self._lab()
        try:
            n = int(self.headers.get("Content-Length", "0"))
            d = json.loads(self.rfile.read(min(n, 2000)) or b"{}")
        except Exception:
            return self._send(400, {"error": "body"})
        # Lane display-box (W-0741): drives and Bluetooth. The settings file is read on each call, so a change needs no restart.
        part = self.path.split("?")[0].strip("/")
        if part == "drives/read":
            return self._read_file(d)
        # Lane node-update (W-0650): update and roll back the node. Only the node on this machine asks.
        if part == "update":
            if not local_peer(self.client_address[0], conf()):
                return self._send(403, {"error": "Only the node on this machine updates it."})
            try:
                return self._send(*node_update.handle(d))
            except Exception as e:   # a full disk or an unreadable state folder: the page gets a plain answer, not a cut connection
                return self._send(500, {"error": "The update service failed: %s" % str(e)[:200]})
        if part in ("drives", "bluetooth"):
            return self._send(*removable.handle(part, d, conf()))
        # W-0741: the node names the display that opened in the browser of this box (display_key.claim).
        if part == "display":
            return self._send(*display_key.claim(d, CONF))
        act = d.get("action")
        try:
            return self._act(act, d)
        except Exception as e:   # W-0994: a sound server that gives no answer gets a plain answer, not a cut connection
            print("act: the sound server gave no answer (%s)" % type(e).__name__, flush=True)
            return self._send(503, {"error": "audio"})

    def _act(self, act, d):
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
        forget_state()
        self._send(*polled_state())


def local_peer(peer, conf_now):
    """Lane box-files (W-0741): True when the caller is on this machine: a loopback address, or an address in
    the private network of the bind address (the Docker network of the node). Every other address is refused."""
    try:
        ip = ipaddress.ip_address(peer)
        if ip.is_loopback:
            return True
        bind = ipaddress.ip_address(settings()["bind"])
        if not bind.is_private or bind.version != ip.version:
            return False
        prefix = removable.bounded(conf_now, "local_prefix")
        return ip in ipaddress.ip_network("%s/%d" % (bind, min(prefix, bind.max_prefixlen)), strict=False)
    except ValueError:
        return False


def _read_file(self, body):
    """Lane box-files (W-0741): the bytes of one file of a drive, streamed in blocks. Never run, only read."""
    c = conf()
    if not local_peer(self.client_address[0], c):
        return self._send(403, {"error": "Only the node on this machine reads the files of a drive."})
    try:
        status, headers, it = removable.open_read(body if isinstance(body, dict) else {}, c, self.headers.get("Range", ""))
    except removable.Refused as r:
        return self._send(r.code, {"error": r.message})
    except (OSError, ValueError):
        return self._send(502, {"error": "The box could not read that file."})
    try:
        self.send_response(status)
        for k, v in headers.items():
            self.send_header(k, v)
        self.end_headers()
        for b in it:
            self.wfile.write(b)
    except (BrokenPipeError, ConnectionResetError):
        pass
    finally:
        if hasattr(it, "close"):
            it.close()


H._read_file = _read_file


def _agent(self):
    """Lane wb-agent: one turn of the owner's agent program (host_agent.py). The node sends a mode, the
    request text and the limits. The program, its arguments and its folder come from the owner's file
    on this box, never from the call."""
    if not local_peer(self.client_address[0], conf()):
        return self._send(403, {"error": "Only the node on this machine asks the agent program.", "reason": "not-local"})
    try:
        n = int(self.headers.get("Content-Length", "0"))
        if n > 2 * host_agent.REQUEST_MAX:
            return self._send(413, {"error": "The request is too long.", "reason": "too-long"})
        d = json.loads(self.rfile.read(n) or b"{}")
    except Exception:
        return self._send(400, {"error": "body", "reason": "bad-body"})
    try:
        return self._send(*host_agent.handle(d))
    except Exception as e:   # the page gets a plain answer, not a cut connection
        return self._send(500, {"error": "The agent service failed: %s" % str(e)[:200], "reason": "service-error"})


H._agent = _agent


def _lab(self):
    """Work row W-0553: one verb of the change lab (host_lab.py). The node sends a verb from a fixed list, its
    values, the text for standard input and the limits. The command line is built here, never sent."""
    if not local_peer(self.client_address[0], conf()):
        return self._send(403, {"error": "Only the node on this machine runs the lab.", "reason": "not-local"})
    try:
        n = int(self.headers.get("Content-Length", "0"))
        if n > 8 * host_lab.INPUT_MAX:   # JSON writes some characters of a diff as six
            return self._send(413, {"error": "The request is too long.", "reason": "too-long"})
        d = json.loads(self.rfile.read(n) or b"{}")
    except Exception:
        return self._send(400, {"error": "body", "reason": "bad-body"})
    try:
        return self._send(*host_lab.handle(d))
    except Exception as e:   # the page gets a plain answer, not a cut connection
        return self._send(500, {"error": "The lab service failed: %s" % str(e)[:200], "reason": "service-error"})


H._lab = _lab


def main():
    try:
        display_key.box_code(CONF)   # W-0741: made once, read by the start program of a display that pairs in its browser
    except OSError:
        pass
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
