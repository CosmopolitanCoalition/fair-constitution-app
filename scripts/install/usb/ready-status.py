#!/usr/bin/env python3
"""ready-status.py - tells the person at the screen what the first start of this box is doing.

statecraft-ready-status.service runs it from the first seconds of a start, until the first start
is done. It listens only on this box (127.0.0.1:8079). The screen of the box opens its page
(kiosk-start.sh). The page shows the step, how long the step runs, and when the box last showed
a sign of work, so a person sees the difference between a box that works and a box that hangs.

It reads only: the log of the first start (ready-start.sh writes it), and the state of three
services. It changes nothing.
"""
import http.server
import json
import os
import re
import subprocess
import sys
import time

STATE = os.environ.get("READY_STATE_DIR", "/var/lib/statecraft-ready")
LOG = os.path.join(STATE, "start.log")
HERE = os.path.dirname(os.path.abspath(__file__))
PORT = int(os.environ.get("READY_STATUS_PORT", "8079"))
BOOT = time.monotonic()
ANSI = re.compile(r"\x1b\[[0-9;]*[A-Za-z]")
STEP = re.compile(r"^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d \[(\d)/3\]")
SUB = re.compile(r"^\[(\d)/5\] ")


def active(unit):
    try:
        return subprocess.run(["systemctl", "is-active", unit], capture_output=True, text=True, timeout=5).stdout.strip()
    except (OSError, subprocess.SubprocessError):
        return ""


def tail(path, size=6000):
    try:
        with open(path, "rb") as f:
            f.seek(0, 2)
            end = f.tell()
            f.seek(max(0, end - size))
            return f.read().decode("utf-8", "replace")
    except OSError:
        return ""


def read_only():
    """True when the disk of the box is mounted read-only: no part of Statecraft can start then."""
    try:
        with open("/proc/mounts") as f:
            for line in f:
                part = line.split()
                if len(part) > 3 and part[1] == "/":
                    return "ro" in part[3].split(",")
    except OSError:
        pass
    return False


SIGN = {"at": None, "mark": None}


def quiet_for():
    """Seconds since the log last grew, seen by this program. The time in the file cannot say it: the clock of a
    Raspberry Pi jumps when it gets the time from the network."""
    mark = os.path.getsize(LOG)
    if mark != SIGN["mark"]:
        SIGN.update(mark=mark, at=time.monotonic())
    return time.monotonic() - SIGN["at"]


SEEN = {"pos": 0, "step": 0, "sub": 0, "rest": b""}


def steps():
    """The step and the part of step 2 the log has reached. Each call reads only the new lines."""
    try:
        size = os.path.getsize(LOG)
        if size < SEEN["pos"]:
            SEEN.update(pos=0, step=0, sub=0, rest=b"")
        with open(LOG, "rb") as f:
            f.seek(SEEN["pos"])
            new = f.read(4 << 20)
    except OSError:
        return SEEN["step"], SEEN["sub"]
    SEEN["pos"] += len(new)
    whole = (SEEN["rest"] + new).split(b"\n")
    SEEN["rest"] = whole.pop()[-4000:]
    for raw in whole:
        l = ANSI.sub("", raw.decode("utf-8", "replace")).strip()
        m = STEP.match(l)
        if m:
            SEEN["step"], SEEN["sub"] = int(m.group(1)), 0
            continue
        if SEEN["step"] == 2 and len(l) < 300:
            m = SUB.match(l)
            if m:
                SEEN["sub"] = int(m.group(1))
    return SEEN["step"], SEEN["sub"]


def state():
    done = os.path.exists(os.path.join(STATE, "done"))
    out = {"done": done, "step": "system", "sub": 0, "line": "", "since": int(time.monotonic() - BOOT), "quiet": None, "stopped": ""}
    if done:
        out["step"] = "done"
        return out
    if read_only():
        out["step"] = "stopped"
        out["stopped"] = "disk"
        return out
    try:
        age = quiet_for()
    except OSError:
        age = None
    text = ANSI.sub("", tail(LOG))
    lines = [l.strip() for l in text.splitlines() if l.strip()]
    step, sub = steps()
    ready = active("statecraft-ready.service")
    if ready not in ("activating", "active") or age is None or not lines:
        # The first start has not written a line in this start of the box: the box is before it.
        if active("systemd-networkd-wait-online.service") == "activating":
            out["step"] = "network"
        elif active("docker.service") != "active":
            out["step"] = "docker"
        else:
            out["step"] = "system"
        if lines and "STOPPED:" in lines[-1] and ready == "failed":
            out["step"] = "stopped"
            out["stopped"] = "start"
            out["at"] = {1: "database", 2: "parts", 3: "voice"}.get(steps()[0], "")
            out["line"] = lines[-1].split("STOPPED:", 1)[1].strip()[:160]
        return out
    out["quiet"] = int(age)
    out["step"] = {1: "database", 2: "parts", 3: "voice"}.get(step, "docker")
    if step == 2:
        out["sub"] = sub
    last = lines[-1]
    # A line of a program is shown as a sign of work. A line that could hold a secret is not.
    if re.search(r"(?i)password|secret|token|key", last):
        last = ""
    out["line"] = re.sub(r"^#\d+ [0-9.]+ ", "", last)[:110]
    return out


def words():
    """The language chosen in the installer (box.conf), and the words of this page in it."""
    lang = "en"
    try:
        with open(os.path.join(HERE, "box.conf"), encoding="utf-8") as f:
            for line in f:
                if line.startswith("LANGUAGE="):
                    lang = line.split("=", 1)[1].strip()
    except OSError:
        pass
    try:
        with open(os.path.join(HERE, "ready-words.json"), encoding="utf-8") as f:
            book = json.load(f)
    except (OSError, ValueError):
        return {"lang": "en", "dir": "ltr", "words": {}}
    if lang not in book["words"]:
        lang = "en"
    way = next((x.get("dir") for x in book["languages"] if x["code"] == lang), None) or "ltr"
    text = {**book["words"]["en"], **book["words"][lang]}
    return {"lang": lang, "dir": way, "words": {k: v for k, v in text.items() if k.startswith("st_")}}


PAGE = r"""<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Statecraft</title>
<style>
:root{--ground:#f6eef6;--panel:#fff;--ink:#1b0d1b;--soft:#532953;--line:#d4aed4;--accent:#643264;--bar:#ead6ea;--gold:#b9842a}
*{box-sizing:border-box}html{height:100%}body{min-height:100%;margin:0;display:flex;align-items:center;justify-content:center;padding:3vmin;
background:radial-gradient(ellipse at 50% 40%,#b79ab7 0%,#dcc9dc 38%,var(--ground) 78%) fixed,var(--ground);color:var(--ink);
font:400 clamp(18px,1.5vw + 10px,30px)/1.45 "Noto Sans","DejaVu Sans",sans-serif}
main{width:min(100%,46em);background:var(--panel);border:1px solid var(--line);border-radius:.6em;padding:1.4em 1.8em}
.brand{color:var(--soft);font-size:.7em;letter-spacing:.12em;text-transform:uppercase;margin:0 0 .8em}
h1{font-size:1.4em;line-height:1.2;margin:0 0 .6em;font-weight:600}
ol{list-style:none;margin:0 0 1em;padding:0;display:grid;gap:.35em}
li{display:flex;gap:.7em;align-items:baseline;color:var(--soft)}
li i{flex:none;width:1.1em;height:1.1em;border-radius:50%;border:2px solid var(--line);align-self:center}
li.was i{background:var(--accent);border-color:var(--accent)}
li.now{color:var(--ink);font-weight:600}
li.now i{border-color:var(--gold);border-top-color:transparent;animation:t 1s linear infinite}
@keyframes t{to{transform:rotate(360deg)}}
@media (prefers-reduced-motion:reduce){li.now i{animation:none;background:var(--gold)}}
li.halt{color:var(--ink);font-weight:600}li.halt i{border-color:#9b2c1f;background:#9b2c1f}
li small{font-weight:400;color:var(--soft);font-size:.8em}
.facts{display:flex;justify-content:space-between;gap:1em;flex-wrap:wrap;font-variant-numeric:tabular-nums;color:var(--soft);font-size:.85em;border-top:1px solid var(--line);padding-top:.7em}
.line{font:400 .6em/1.4 "DejaVu Sans Mono",monospace;color:var(--soft);margin:.6em 0 0;min-height:1.4em;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.warn{color:#9b2c1f;font-weight:600}
</style></head><body><main>
<p class="brand">Statecraft</p>
<h1 id="h"></h1>
<ol id="steps"></ol>
<p class="warn" id="warn" hidden></p>
<div class="facts"><span id="run"></span><span id="quiet"></span></div>
<p class="line" id="line"></p>
</main><script>
(function(){
var B=/*WORDS*/{"lang":"en","dir":"ltr","words":{}};
document.documentElement.lang=B.lang;document.documentElement.dir=B.dir;
function w(k,m){var s=B.words[k]||"";for(var x in (m||{}))s=s.split("{"+x+"}").join(m[x]);return s;}
document.getElementById("h").textContent=w("st_title");
var STEPS=["network","docker","database","parts","voice","done"].map(function(x){return [x,w("st_"+x),w("st_"+x+"_note")];});
function unit(n,u){return new Intl.NumberFormat(B.lang,{style:"unit",unit:u,unitDisplay:"short"}).format(n);}
var since=performance.now(),last="";
function time(s){s=Math.max(0,Math.round(s));var m=Math.floor(s/60);return m?unit(m,"minute")+" "+unit(s%60,"second"):unit(s,"second");}
function paint(s){
  var at=STEPS.map(function(x){return x[0]}).indexOf(s.step); if(s.step==="system")at=1; var halt=s.step==="stopped"; if(halt)at=STEPS.map(function(x){return x[0]}).indexOf(s.at);
  if(s.step!==last){last=s.step;since=performance.now();}
  var ol=document.getElementById("steps");ol.textContent="";
  STEPS.forEach(function(x,i){var li=document.createElement("li");li.className=i<at?"was":i===at?(halt?"halt":"now"):"";
    var d=document.createElement("i"),t=document.createElement("span");t.textContent=x[1];
    if(i===at&&!halt){var n=x[2];if(x[0]==="parts"&&s.sub)n=w("st_sub",{N:String(s.sub),WHAT:w("st_sub"+s.sub)});if(n){var sm=document.createElement("small");sm.textContent=" "+n;t.appendChild(sm);}}
    li.appendChild(d);li.appendChild(t);ol.appendChild(li);});
  var warn=document.getElementById("warn");
  if(halt){warn.hidden=false;warn.textContent=(s.stopped==="disk"?w("st_disk")+" ":"")+w("st_stopped");}else warn.hidden=true;
  document.getElementById("run").textContent=halt?"":w("st_run",{TIME:time((performance.now()-since)/1000)});
  var q=document.getElementById("quiet");
  if(s.quiet===null||s.quiet===undefined)q.textContent="";
  else{q.textContent=w("st_quiet",{TIME:time(s.quiet)});q.className=s.quiet>300?"warn":"";}
  document.getElementById("line").textContent=s.line||"";
}
function ask(){fetch("/state",{cache:"no-store"}).then(function(r){return r.json()}).then(paint).catch(function(){});}
ask();setInterval(ask,2000);
})();
</script></body></html>"""


class Page(http.server.BaseHTTPRequestHandler):
    server_version = "Statecraft"

    def log_message(self, *args):
        pass

    def do_GET(self):
        if self.path.split("?", 1)[0] == "/state":
            body, kind = json.dumps(state()).encode(), "application/json"
        else:
            book = json.dumps(words(), ensure_ascii=False).replace("</", "<\\/")
            body, kind = re.sub(r"/\*WORDS\*/\{.*?\}\};", lambda _: book + ";", PAGE).encode(), "text/html"
        self.send_response(200)
        self.send_header("Content-Type", kind + "; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)


if __name__ == "__main__":
    if os.path.exists(os.path.join(STATE, "done")):
        sys.exit(0)
    http.server.ThreadingHTTPServer.allow_reuse_address = True
    server = http.server.ThreadingHTTPServer(("127.0.0.1", PORT), Page)
    server.timeout = 5
    # The page stays up for a short time after the end, so the screen sees "done" before it goes.
    end = None
    while True:
        server.handle_request()
        if end is None and os.path.exists(os.path.join(STATE, "done")):
            end = time.time() + 60
        if end is not None and time.time() > end:
            break
