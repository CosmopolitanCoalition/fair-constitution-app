#!/usr/bin/env python3
"""box_control.py - the helper of this box for remote login, sound and voice (service statecraft-box-control).

The app never touches the system. It writes what the owner chose to ask.json in the folder
storage/app/box-control. This helper runs on the box itself, as root, reads the choice, does it, and
writes what it sees to seen.json. app/Services/Node/BoxControl.php owns both files on the side of the app.

  ask.json   {"id": 7, "remote_login": {"on": true, "password_hash": "$6$...", "public_key": "ssh-ed25519 ..."},
              "sound": {"sink": "<name from seen.json>", "volume": 60, "mute": false},
              "voice": {"on": true, "key": "<the voice key of this box>", "key_id": "<its id>"}}
             Every part is optional. A password comes only as a SHA-512 hash, never as text.
  seen.json  {"at": <time>, "done": 7,
              "remote_login": {"available", "on", "has_password", "has_key", "account", "addresses", "port"},
              "sound": {"available", "sinks": [{"name", "label", "default"}], "volume", "mute"},
              "voice": {"available", "on", "has_key", "key_id", "mic", "mic_silent", "word"},
              "network": {"addresses": ["192.168.1.20"], "gateway": "192.168.1.1"}}
             network is what the box itself sees. The app cannot see it from inside its container.
             The address on the way to the router comes first. gateway is "" when there is none.

Remote login (SSH) is off until the owner turns it on. With it on, the account of the box may log in
with the key or the password that the app made at that moment, and may use sudo. With it off,
the SSH service is stopped and the sudo line is removed.

Sound: an output is a plug of a sound card (HDMI, the headphone plug, a USB speaker). Choosing one
switches the card to that plug and makes it the output of the screen.

First output: until an output is chosen, the helper looks for an HDMI plug that surely has a screen on it,
and chooses it one time. The file sound-chosen in the state folder then holds "auto". A choice by a person
writes "person" there. With the file there, the helper never chooses by itself again.

Voice: with it on, the box listens for its wake word (voice-assistant/, the user service statecraft-voice).
The wake word is heard on the box itself. The words after it go to the app of this box, which writes them
down here or on the main box of the person. The app makes the voice key at that moment. The helper gives it to the
voice program and takes it out of ask.json. With voice off the program stops and the key stays, so on works again.

Settings (environment): BOX_CONTROL_DIR (the folder), BOX_CONTROL_ACCOUNT (the account of the box),
BOX_CONTROL_EVERY (seconds between two looks, default 5), BOX_CONTROL_REST (the longest time between two
full looks while no page reads the answer, default 120).
  python3 box_control.py          run until stopped
  python3 box_control.py once     look one time, write seen.json, and end
"""
import array
import ipaddress
import glob
import json
import os
import pwd
import re
import select
import struct
import subprocess
import sys
import threading
import time

HERE = os.path.dirname(os.path.abspath(__file__))
APP = os.path.dirname(os.path.dirname(HERE))
DIR = os.environ.get("BOX_CONTROL_DIR") or os.path.join(APP, "storage", "app", "box-control")
EVERY = max(2, int(os.environ.get("BOX_CONTROL_EVERY", "5") or 5))
# A full look starts about ten programs. It is done when a new choice waits, while a page of the app reads the
# answer (the app touches the file "wanted"), and else once in REST seconds (Discovery, 2026-12-30: a full look
# every 5 seconds took a Raspberry Pi 3 a third of a processor core and its card, day and night).
REST = max(EVERY, int(os.environ.get("BOX_CONTROL_REST", "120") or 120))
WANTED = 20
STATE = "/var/lib/statecraft-box-control"
SSHD_CONF = "/etc/ssh/sshd_config.d/10-statecraft.conf"
SUDOERS = "/etc/sudoers.d/statecraft-remote-login"
HASH = re.compile(r"^\$6\$(rounds=\d{4,9}\$)?[./0-9A-Za-z]{8,16}\$[./0-9A-Za-z]{86}$")
KEY = re.compile(r"^ssh-ed25519 [A-Za-z0-9+/]{60,80}={0,2}( [A-Za-z0-9_.@-]{1,60})?$")
NAME = re.compile(r"^[A-Za-z0-9_.:+-]{1,200}$")
VOICE_VENV = "/opt/statecraft-voice/venv"
VOICE_UNIT = "statecraft-voice.service"
# The steady level of a microphone in a quiet room is far below this. The scale ends at 32767.
MIC_NOISY = 600
MIC_SECONDS = 4
# A microphone that gives nothing is asked again after this many seconds, so the page is right soon after a repair.
MIC_AGAIN = 60
VOICE_KEY = re.compile(r"^[A-Za-z0-9_|.-]{20,200}$")
VOICE_KEY_ID = re.compile(r"^[A-Za-z0-9-]{1,60}$")
SCREEN_CONF = "/etc/statecraft-kiosk/kiosk.conf"
VOICE_SERVICE = """# Written by scripts/ops/box_control.py when the owner turned voice on.
[Unit]
Description=Statecraft voice (the wake word on this box, the speech through the app of this box)
After=pipewire.service pipewire-pulse.service wireplumber.service
Wants=pipewire-pulse.service

[Service]
WorkingDirectory=%(dir)s
Environment=STATECRAFT_VOICE_MODE=satellite PYTHONDONTWRITEBYTECODE=1
ExecStart=%(python)s -u -m statecraft_voice
Restart=on-failure
RestartSec=10

[Install]
WantedBy=default.target
"""
# Network devices of containers and virtual machines, and the box itself.
INNER = re.compile(r"^(docker|br-|veth|virbr|lo)")


def account():
    name = os.environ.get("BOX_CONTROL_ACCOUNT", "")
    if not name:
        try:
            with open("/opt/statecraft-ready/ready.conf", encoding="utf-8") as f:
                for line in f:
                    if line.startswith("ACCOUNT="):
                        name = line.strip().split("=", 1)[1]
        except OSError:
            pass
    if not name:
        try:
            name = pwd.getpwuid(os.stat(APP).st_uid).pw_name
        except (OSError, KeyError):
            name = ""
    try:
        return pwd.getpwnam(name)
    except KeyError:
        return None


def run(cmd, user=None, timeout=15, stdin=None):
    """The output of a command, or None when it failed."""
    env = dict(os.environ, LC_ALL="C")
    if user is not None:
        env["XDG_RUNTIME_DIR"] = "/run/user/%d" % user.pw_uid
        cmd = ["runuser", "-u", user.pw_name, "--"] + cmd
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, env=env, input=stdin)
    except (OSError, subprocess.SubprocessError):
        return None
    return r.stdout if r.returncode == 0 else None


def read_json(path):
    try:
        with open(path, encoding="utf-8") as f:
            data = json.load(f)
        return data if isinstance(data, dict) else None
    except (OSError, ValueError):
        return None


def write_file(path, text, mode):
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.chmod(tmp, mode)
    os.replace(tmp, path)


# -- remote login ---------------------------------------------------------------------------------

def has_password(user):
    try:
        with open("/etc/shadow", encoding="utf-8") as f:
            for line in f:
                part = line.split(":")
                if part[0] == user.pw_name:
                    return len(part) > 1 and part[1].startswith("$")
    except OSError:
        pass
    return False


def has_key(user):
    try:
        with open(os.path.join(user.pw_dir, ".ssh", "authorized_keys"), encoding="utf-8") as f:
            return any(line.strip() and not line.startswith("#") for line in f)
    except OSError:
        return False


def addresses(first=None):
    """The addresses of the box on its own networks. Those of the device `first` come first."""
    out = run(["ip", "-4", "-o", "addr", "show", "scope", "global"]) or ""
    found = []
    for line in out.splitlines():
        part = line.split()
        if len(part) < 4 or INNER.match(part[1]):
            continue
        found.append((part[1] != first, part[3].split("/")[0]))
    return [ip for _, ip in sorted(found, key=lambda x: x[0])]


def gateway():
    """The router of the box and the network device that leads to it: ("192.168.1.1", "eth0"), or ("", None)."""
    for line in (run(["ip", "-4", "route", "show", "default"]) or "").splitlines():
        part = line.split()
        if part[:1] != ["default"] or "via" not in part[:-1] or "dev" not in part[:-1] or "linkdown" in part:
            continue
        ip, device = part[part.index("via") + 1], part[part.index("dev") + 1]
        if INNER.match(device):
            continue
        try:
            return str(ipaddress.IPv4Address(ip)), device
        except ValueError:
            continue
    return "", None


def network_state():
    router, device = gateway()
    return {"addresses": addresses(device), "gateway": router}


def ssh_program():
    return os.path.exists("/usr/sbin/sshd")


def login_state(user):
    on = (run(["systemctl", "is-active", "ssh.service"]) or "").strip() == "active"
    return {"available": ssh_program() and user is not None, "on": on,
            "has_password": bool(user) and has_password(user), "has_key": bool(user) and has_key(user),
            "account": user.pw_name if user else "", "addresses": addresses(), "port": 22}


def login_apply(user, ask):
    if user is None or not ssh_program():
        return
    new_hash = ask.get("password_hash")
    if isinstance(new_hash, str) and HASH.match(new_hash):
        run(["usermod", "-p", new_hash, user.pw_name])
    new_key = ask.get("public_key")
    if isinstance(new_key, str) and KEY.match(new_key):
        # The new key joins the keys that are there. No key goes away here: the owner decides that (order of 2026-12-30).
        folder = os.path.join(user.pw_dir, ".ssh")
        os.makedirs(folder, mode=0o700, exist_ok=True)
        try:
            with open(os.path.join(folder, "authorized_keys"), encoding="utf-8") as f:
                kept = [line for line in f.read().splitlines() if line.strip() and line.strip() != new_key]
        except OSError:
            kept = []
        write_file(os.path.join(folder, "authorized_keys"), "\n".join(kept + [new_key]) + "\n", 0o600)
        os.chmod(folder, 0o700)
        for path in (folder, os.path.join(folder, "authorized_keys")):
            os.chown(path, user.pw_uid, user.pw_gid)
    if "on" not in ask:
        return
    if ask["on"] is True:
        if not (has_password(user) or has_key(user)):
            return
        os.makedirs(os.path.dirname(SSHD_CONF), exist_ok=True)
        write_file(SSHD_CONF, "PasswordAuthentication %s\nPermitRootLogin no\nAllowUsers %s\n"
                   % ("yes" if has_password(user) else "no", user.pw_name), 0o644)
        # A person who logs in must be able to repair the box. With a key and no password, sudo asks nothing.
        if os.path.isdir("/etc/sudoers.d"):
            write_file(SUDOERS, "%s ALL=(ALL) %sALL\n" % (user.pw_name, "" if has_password(user) else "NOPASSWD: "), 0o440)
        run(["ssh-keygen", "-A"])
        run(["systemctl", "unmask", "ssh.service"])
        run(["systemctl", "enable", "ssh.service"])
        run(["systemctl", "restart", "ssh.service"])
    elif ask["on"] is False:
        run(["systemctl", "disable", "--now", "ssh.service", "ssh.socket"])
        # The keys stay for the next time. With remote login off, nobody can use them.
        try:
            os.remove(SUDOERS)
        except OSError:
            pass


# -- sound ----------------------------------------------------------------------------------------

def pactl(user, *args):
    return run(["pactl"] + list(args), user=user, timeout=8)


def pactl_json(user, what):
    out = pactl(user, "-f", "json", "list", what)
    try:
        data = json.loads(out) if out else None
    except ValueError:
        data = None
    return data if isinstance(data, list) else None


def port_list(value):
    """The ports of a card or a sink: pactl gives a list, or a map by name."""
    if isinstance(value, dict):
        return [dict(v, name=k) for k, v in value.items() if isinstance(v, dict)]
    return [p for p in (value or []) if isinstance(p, dict)]


def sound_state(user):
    none = {"available": False, "sinks": [], "volume": None, "mute": None}
    if user is None:
        return none
    cards = pactl_json(user, "cards")
    sinks = pactl_json(user, "sinks")
    if cards is None or sinks is None:
        return none
    default = (pactl(user, "get-default-sink") or "").strip()
    now = next((s for s in sinks if s.get("name") == default), None)
    now_card = now.get("properties", {}).get("device.name") if now else None
    now_port = now.get("active_port") if now else None
    outs = []
    for card in cards:
        cname = card.get("name", "")
        for port in port_list(card.get("ports")):
            pname = port.get("name", "")
            if not NAME.match(cname) or not NAME.match(pname) or "input" in pname.lower():
                continue
            outs.append({"name": cname + "|" + pname,
                         "label": str(port.get("description") or pname)[:80],
                         "default": cname == now_card and pname == now_port,
                         "plugged": str(port.get("availability", "")).lower() != "not available"})
    plugged = [o for o in outs if o["plugged"] or o["default"]]
    outs = plugged or outs
    # A sound device with no card (a network or virtual output) shows as it is.
    if not outs:
        outs = [{"name": "sink|" + s["name"], "label": str(s.get("description") or s["name"])[:80],
                 "default": s.get("name") == default, "plugged": True}
                for s in sinks if NAME.match(s.get("name", ""))]
    volume = None
    mute = None
    if now:
        mute = bool(now.get("mute"))
        for ch in (now.get("volume") or {}).values():
            m = re.match(r"^\s*(\d+)\s*%", str(ch.get("value_percent", "")))
            if m:
                volume = min(100, int(m.group(1)))
                break
    return {"available": True, "sinks": [{"name": o["name"], "label": o["label"], "default": o["default"]} for o in outs],
            "volume": volume, "mute": mute}


def sound_choose(user, name):
    if not isinstance(name, str) or "|" not in name:
        return
    cname, pname = name.split("|", 1)
    if not NAME.match(pname):
        return
    if cname == "sink":
        pactl(user, "set-default-sink", pname)
        return
    if not NAME.match(cname):
        return
    cards = pactl_json(user, "cards") or []
    card = next((c for c in cards if c.get("name") == cname), None)
    if card is None:
        return
    port = next((p for p in port_list(card.get("ports")) if p.get("name") == pname), None)
    if port is None:
        return
    # The card profile that has this plug. A profile with an input too is kept when the plug allows it.
    profiles = card.get("profiles") or {}
    wanted = [p for p in (port.get("profiles") or []) if isinstance(p, str) and "output:" in p]
    active = card.get("active_profile", "")
    if active not in wanted and wanted:
        def score(p):
            info = profiles.get(p, {}) if isinstance(profiles, dict) else {}
            return (1 if "+input:" in p else 0, int(info.get("priority", 0) or 0))
        pactl(user, "set-card-profile", cname, sorted(wanted, key=score)[-1])
        time.sleep(1)
    for sink in pactl_json(user, "sinks") or []:
        if sink.get("properties", {}).get("device.name") != cname:
            continue
        if pname not in [p.get("name") for p in port_list(sink.get("ports"))]:
            continue
        pactl(user, "set-sink-port", sink["name"], pname)
        pactl(user, "set-default-sink", sink["name"])
        pactl(user, "set-sink-mute", sink["name"], "0")
        for stream in pactl_json(user, "sink-inputs") or []:
            pactl(user, "move-sink-input", str(stream.get("index")), sink["name"])
        return


def sound_apply(user, ask):
    if user is None:
        return
    if "sink" in ask:
        state_write("sound-chosen", "person")
        sound_choose(user, ask["sink"])
    if isinstance(ask.get("volume"), int) and not isinstance(ask.get("volume"), bool):
        pactl(user, "set-sink-volume", "@DEFAULT_SINK@", "%d%%" % max(0, min(100, ask["volume"])))
    if isinstance(ask.get("mute"), bool):
        pactl(user, "set-sink-mute", "@DEFAULT_SINK@", "1" if ask["mute"] else "0")


# -- the volume keys of a remote or a keyboard -----------------------------------------------------
# The screen of a box has no desktop that answers these keys. The helper hears them from the kernel and sets
# the volume of the box itself, so they work on every page. level.json tells the page what to show.
KEY_STEP = {113: 0, 114: -5, 115: 5}  # mute, down, up
KEY_EVENT = struct.Struct("llHHi")

# -- the power and sleep buttons of a remote -------------------------------------------------------
# By default the system shuts down at once when a remote or a keyboard sends its power key. A person at the screen
# gets a small menu in place of that (operator, 2026-12-31). The rule leaves the system only the button on the box
# itself (bus 0019), which works as before.
POWER_KEYS = {116, 142, 205, 356}  # power, sleep, suspend, power2
POWER_RULE = "/etc/udev/rules.d/70-power-switch.rules"
POWER_RULE_TEXT = """# Written by scripts/ops/box_control.py. It takes the place of the file of the system with the same name.
# Only the button on the box itself (bus 0019) shuts down at once. The power key of a remote or a keyboard opens a menu.
ACTION=="remove", GOTO="power_switch_end"
SUBSYSTEM=="input", KERNEL=="event*", ENV{ID_INPUT_SWITCH}=="1", ATTRS{id/bustype}=="0019", TAG+="power-switch"
SUBSYSTEM=="input", KERNEL=="event*", ENV{ID_INPUT_KEY}=="1", ATTRS{id/bustype}=="0019", TAG+="power-switch"
LABEL="power_switch_end"
"""
POWER_DO = {"off": "poweroff", "restart": "reboot", "sleep": "suspend"}
POWER_WAIT = 130  # seconds: a choice counts only this long after a real press
POWER = {"pressed": 0.0, "slept": None}


def power_rule():
    """Keeps the rule on this box and lets the system read it, one time."""
    try:
        with open(POWER_RULE, encoding="utf-8") as f:
            if f.read() == POWER_RULE_TEXT:
                return False
    except OSError:
        pass
    write_file(POWER_RULE, POWER_RULE_TEXT, 0o644)
    run(["udevadm", "control", "--reload"])
    run(["udevadm", "trigger", "--subsystem-match=input", "--action=change"])
    return True


def can_sleep(path="/sys/power/state"):
    try:
        with open(path, encoding="ascii") as f:
            return "mem" in f.read().split()
    except OSError:
        return False


def slept():
    """The seconds this box slept since it started."""
    return time.clock_gettime(time.CLOCK_BOOTTIME) - time.clock_gettime(time.CLOCK_MONOTONIC)


def power_press(asleep):
    """Tells the page that a power key was pressed. The press that woke the box is not a question."""
    before, POWER["slept"] = POWER["slept"], asleep
    if before is not None and asleep - before > 1:
        return False
    POWER["pressed"] = time.time()
    write_file(os.path.join(DIR, "power.json"), json.dumps({"at": POWER["pressed"], "sleep": can_sleep()}), 0o644)
    return True


def power_ask(ask):
    """Does the choice of the menu. One press gives one choice."""
    do = POWER_DO.get((ask or {}).get("do") if isinstance(ask, dict) else None)
    if do is None or not 0 <= time.time() - POWER["pressed"] <= POWER_WAIT or (do == "suspend" and not can_sleep()):
        return False
    POWER["pressed"] = 0.0
    print("box_control: %s, chosen in the power menu of the screen." % do, file=sys.stderr)
    run(["systemctl", do])
    return True


def key_devices(root="/sys/class/input"):
    """The event files of the devices that have a volume key, and of the remotes and keyboards that have a power key."""
    out = []
    for path in glob.glob(os.path.join(root, "event*", "device", "capabilities", "key")):
        try:
            with open(path, encoding="ascii") as f:
                words = f.read().split()
        except OSError:
            continue
        bits = 0
        for word in words:
            bits = (bits << (struct.calcsize("l") * 8)) | int(word, 16)
        try:
            with open(os.path.join(os.path.dirname(os.path.dirname(path)), "id", "bustype"), encoding="ascii") as f:
                own = f.read().strip() == "0019"
        except OSError:
            own = True
        if bits >> 115 & 1 or (not own and any(bits >> k & 1 for k in POWER_KEYS)):
            out.append("/dev/input/" + path.split(os.sep)[-4])
    return out


def key_presses(data):
    """The volume keys in the bytes of an input device: pressed (1) or held (2). A power key counts when it goes down."""
    out = []
    for at in range(0, len(data) - KEY_EVENT.size + 1, KEY_EVENT.size):
        _, _, kind, code, value = KEY_EVENT.unpack_from(data, at)
        if kind == 1 and code in POWER_KEYS and value == 1:
            out.append(code)
        if kind == 1 and code in KEY_STEP and value in (1, 2) and not (code == 113 and value == 2):
            out.append(code)
    return out


def volume_keys(user, codes):
    """Does the presses of one moment in one step, and writes the level that came of them."""
    m = re.search(r"(\d+)%", pactl(user, "get-sink-volume", "@DEFAULT_SINK@") or "")
    if not m:
        return None
    level = int(m.group(1))
    mute = "yes" in (pactl(user, "get-sink-mute", "@DEFAULT_SINK@") or "")
    step = sum(KEY_STEP[c] for c in codes)
    turn = codes.count(113) % 2 == 1
    if step:
        level = max(0, min(100, level + step))
        pactl(user, "set-sink-volume", "@DEFAULT_SINK@", "%d%%" % level)
    if turn or (step and mute):
        mute = not mute
        pactl(user, "set-sink-mute", "@DEFAULT_SINK@", "1" if mute else "0")
    level_write(level, mute, time.time())
    return level, mute


def level_write(level, mute, at):
    write_file(os.path.join(DIR, "level.json"), json.dumps({"volume": level, "mute": mute, "at": at}), 0o644)


def level_ask(user, ask):
    """Sets the level that the volume line of the player asked for. Anything else in the file is left alone."""
    volume, mute = (ask or {}).get("volume"), (ask or {}).get("mute")
    if type(volume) is not int or type(mute) is not bool:
        return False
    volume = max(0, min(100, volume))
    pactl(user, "set-sink-volume", "@DEFAULT_SINK@", "%d%%" % volume)
    pactl(user, "set-sink-mute", "@DEFAULT_SINK@", "1" if mute else "0")
    level_write(volume, mute, time.time())
    return True


def level_seen(sound):
    """The page reads the level from level.json. A level that changed in another way goes there too, with no fresh mark."""
    if sound.get("volume") is None:
        return
    now = read_json(os.path.join(DIR, "level.json")) or {}
    if time.time() - now.get("at", 0) > 2 and (now.get("volume"), now.get("mute")) != (sound["volume"], bool(sound["mute"])):
        level_write(sound["volume"], bool(sound["mute"]), 0)


# -- the corner of the screen: microphone, network, battery ----------------------------------------


def microphones(user):
    return [s for s in pactl_json(user, "sources") or [] if s.get("name") and not str(s["name"]).endswith(".monitor")]


def corner_mic(user):
    """The microphone the box listens with, and whether it is muted. None when the box has none."""
    mics = microphones(user) if user is not None else []
    default = (pactl(user, "get-default-source") or "").strip() if mics else ""
    mic = next((m for m in mics if m["name"] == default), mics[0] if mics else None)
    return None if mic is None else {"name": str(mic.get("description") or mic["name"])[:80], "muted": mic.get("mute") is True}


def corner_network(root="/sys/class/net"):
    """How the box reaches its router: by cable or by Wi-Fi, and the name and strength of the Wi-Fi when the box tells them."""
    router, device = gateway()
    if device is None:
        return {"kind": None, "name": "", "signal": None, "address": ""}
    wifi = os.path.isdir(os.path.join(root, device, "wireless"))
    name, signal = "", None
    if wifi:
        for line in (run(["nmcli", "-t", "-f", "ACTIVE,SIGNAL,SSID", "device", "wifi", "list", "--rescan", "no"]) or "").splitlines():
            part = line.split(":", 2)
            if len(part) == 3 and part[0] == "yes":
                signal, name = int(part[1]) if part[1].isdigit() else None, part[2].replace("\\:", ":")[:64]
                break
    return {"kind": "wifi" if wifi else "cable", "name": name, "signal": signal, "address": (addresses(device) or [""])[0]}


def corner_battery(root="/sys/class/power_supply"):
    """The battery of the box itself, or None. The batteries of a mouse or a remote do not count."""
    def word(path):
        try:
            with open(path, encoding="utf-8") as f:
                return f.read().strip()
        except OSError:
            return ""
    for path in sorted(glob.glob(os.path.join(root, "*"))):
        level = word(os.path.join(path, "capacity"))
        if word(os.path.join(path, "type")) == "Battery" and word(os.path.join(path, "scope")) != "Device" and level.isdigit():
            return {"percent": min(100, int(level)), "charging": word(os.path.join(path, "status")) in ("Charging", "Full", "Not charging")}
    return None


def corner_ask(user, ask):
    """Mutes or opens the microphones when the page asked for it, and writes what the corner shows."""
    mute = ask.get("mic_mute") if isinstance(ask, dict) else None
    if isinstance(mute, bool) and user is not None:
        # The voice program can listen with another one than the default, so muted means all of them.
        for mic in microphones(user):
            pactl(user, "set-source-mute", mic["name"], "1" if mute else "0")
    write_file(os.path.join(DIR, "corner.json"), json.dumps({"at": time.time(), "mic": corner_mic(user), "network": corner_network(),
                                                             "battery": corner_battery(), "zone": zone_now()}), 0o644)


def zone_now():
    """The time zone of this box, such as Europe/Rome."""
    at = os.path.realpath("/etc/localtime")
    return at.split("/zoneinfo/", 1)[1] if "/zoneinfo/" in at else "UTC"


def zone_ask(ask, root="/usr/share/zoneinfo"):
    """Sets the clock of the box to the time zone that the owner chose. Only a zone that the box knows counts."""
    zone = ask.get("zone") if isinstance(ask, dict) else None
    if not isinstance(zone, str) or not re.fullmatch(r"[A-Za-z]+(?:[/_+-][A-Za-z0-9]+)*", zone) or not os.path.isfile(os.path.join(root, zone)):
        return False
    run(["timedatectl", "set-timezone", zone])
    return True


def listen_asks():
    """Hears the volume line of the player, the power menu, the corner and the time zone. One look at the time of four files, four times in a second."""
    last = {}
    while True:
        for name in ("level-ask.json", "power-ask.json", "corner-ask.json", "zone-ask.json"):
            path = os.path.join(DIR, name)
            try:
                try:
                    now = os.stat(path).st_mtime_ns
                except OSError:
                    now = 0
                before, last[name] = last.get(name), now
                if before is None or before == now:
                    continue
                if name == "power-ask.json":
                    power_ask(read_json(path))
                elif name == "corner-ask.json":
                    corner_ask(account(), read_json(path))
                elif name == "zone-ask.json":
                    zone_ask(read_json(path))
                    corner_ask(account(), None)
                elif account() is not None:
                    level_ask(account(), read_json(path))
            except Exception as error:  # the next choice must go on working
                print("box_control: %s: %s" % (name, error), file=sys.stderr)
        time.sleep(0.25)


def listen_keys():
    """Hears the volume and power keys for as long as the helper runs. A remote that is plugged in later is found within 10 seconds."""
    held, looked = {}, 0.0
    while True:
        try:
            now = time.monotonic()
            if now - looked >= 10 or not held:
                looked = now
                for path in key_devices():
                    if path not in held:
                        held[path] = os.open(path, os.O_RDONLY | os.O_NONBLOCK)
            if not held:
                time.sleep(10)
                continue
            codes = []
            for fd in select.select(list(held.values()), [], [], 10)[0]:
                try:
                    codes += key_presses(os.read(fd, KEY_EVENT.size * 64))
                except OSError:  # the remote was unplugged
                    path = next(p for p, f in held.items() if f == fd)
                    os.close(held.pop(path))
            user, asleep = account(), slept()
            if codes and user is not None:
                folder(user)
            if POWER_KEYS & set(codes):
                power_press(asleep)
            POWER["slept"] = asleep
            codes = [c for c in codes if c in KEY_STEP]
            if codes and user is not None:
                volume_keys(user, codes)
        except Exception as error:  # the keys must go on working
            print("box_control: volume keys: %s" % error, file=sys.stderr)
            time.sleep(5)


def sound_first(user):
    """Chooses the HDMI output with a screen on it, one time, on a box where nobody chose an output."""
    if user is None or os.path.exists(os.path.join(STATE, "sound-chosen")):
        return
    # The done file holds only a number, so it does not tell which requests were for sound. A box that did
    # requests before this helper kept the record may hold the choice of a person. The file sound-watched
    # says that the record is complete from the first request on.
    if not os.path.exists(os.path.join(STATE, "sound-watched")):
        if done_id() > 0:
            state_write("sound-chosen", "person")
            return
        state_write("sound-watched", "yes")
    best = None
    for card in pactl_json(user, "cards") or []:
        for port in port_list(card.get("ports")):
            cname, pname = str(card.get("name", "")), str(port.get("name", ""))
            # Only a sure answer counts. "availability unknown" is not one.
            if not pname.startswith("hdmi-output") or port.get("availability") != "available":
                continue
            if not NAME.match(cname) or not NAME.match(pname):
                continue
            priority = int(port.get("priority", 0) or 0)
            if best is None or priority > best[0]:
                best = (priority, cname + "|" + pname)
    if best is None:
        return
    sound_choose(user, best[1])
    if any(s["name"] == best[1] and s["default"] for s in sound_state(user)["sinks"]):
        state_write("sound-chosen", "auto")


# -- voice ----------------------------------------------------------------------------------------

def voice_python(user):
    """The Python with the wake word program: of the image, or of scripts/install/room-headless.sh."""
    for path in (VOICE_VENV, os.path.join(user.pw_dir, "statecraft-voice", "venv")):
        python = os.path.join(path, "bin", "python")
        if os.path.exists(python):
            return python
    return None


def voice_files(user):
    conf = os.path.join(user.pw_dir, ".config", "statecraft-voice")
    return os.path.join(conf, "api_key"), os.path.join(conf, "settings.json"), os.path.join(user.pw_dir, ".config", "systemd", "user", VOICE_UNIT)


def silent_mic():
    """The name of the microphone that gave only silence when the box asked it last, or an empty text."""
    try:
        with open(os.path.join(STATE, "voice-mic-silent"), encoding="utf-8") as f:
            return f.read().strip()
    except OSError:
        return ""


def voice_state(user):
    none = {"available": False, "on": False, "has_key": False, "key_id": "", "mic": "", "mic_silent": False, "word": ""}
    if user is None or voice_python(user) is None or not os.path.isdir(os.path.join(APP, "voice-assistant")):
        return none
    default = (pactl(user, "get-default-source") or "").strip()
    mics = [s for s in pactl_json(user, "sources") or [] if not str(s.get("name", "")).endswith(".monitor")]
    mic = next((s for s in mics if s.get("name") == default), mics[0] if mics else None)
    words = os.path.join(APP, "voice-assistant", "wakewords")
    try:
        with open(os.path.join(STATE, "voice-key-id"), encoding="utf-8") as f:
            key_id = f.read().strip()
    except OSError:
        key_id = ""
    return {"available": True, "on": (run(["systemctl", "--user", "is-active", VOICE_UNIT], user=user) or "").strip() == "active",
            "has_key": os.path.exists(voice_files(user)[0]), "key_id": key_id if VOICE_KEY_ID.match(key_id) else "",
            "mic": str(mic.get("description") or mic.get("name") or "")[:80] if mic else "",
            "mic_silent": bool(mic) and silent_mic() == mic.get("name"),
            "word": "Computer" if os.path.exists(os.path.join(words, "computer.tflite")) else "Hey Jarvis"}


def own_file(user, path, text, mode):
    """Writes a file that belongs to the account, with its folders."""
    missing, folder_ = [], os.path.dirname(path)
    while not os.path.isdir(folder_):
        missing.append(folder_)
        folder_ = os.path.dirname(folder_)
    for made in reversed(missing):
        os.mkdir(made, 0o700)
        os.chown(made, user.pw_uid, user.pw_gid)
    tmp = path + ".tmp"
    with os.fdopen(os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode), "w", encoding="utf-8") as f:
        f.write(text)
    os.chmod(tmp, mode)
    os.chown(tmp, user.pw_uid, user.pw_gid)
    os.replace(tmp, path)


def app_address():
    """The address of the app as the screen of this box opens it."""
    try:
        with open(SCREEN_CONF, encoding="utf-8") as f:
            for line in f:
                m = re.match(r"^\s*NODE_URL\s*=\s*[\"']?(https?://[A-Za-z0-9._-]+(:\d+)?)/?[\"']?\s*$", line)
                if m:
                    return m.group(1)
    except OSError:
        pass
    return "http://localhost:8080"


def voice_apply(user, ask):
    python = voice_python(user) if user is not None else None
    if python is None:
        return
    key_file, settings_file, unit_file = voice_files(user)
    if ask.get("on") is not True:
        run(["systemctl", "--user", "disable", "--now", VOICE_UNIT], user=user, timeout=30)
        return
    if isinstance(ask.get("key"), str) and VOICE_KEY.match(ask["key"]):
        own_file(user, key_file, ask["key"] + "\n", 0o600)
        state_write("voice-key-id", ask["key_id"] if VOICE_KEY_ID.match(str(ask.get("key_id", ""))) else "")
    if not os.path.exists(key_file):
        return
    # Other settings of the voice program stay as they are.
    settings = read_json(settings_file) or {}
    settings.update({"mode": "satellite", "api_url": app_address() + "/api/v1/assistant/voice"})
    own_file(user, settings_file, json.dumps(settings, indent=2, sort_keys=True) + "\n", 0o600)
    own_file(user, unit_file, VOICE_SERVICE % {"dir": os.path.join(APP, "voice-assistant"), "python": python}, 0o644)
    run(["systemctl", "--user", "daemon-reload"], user=user)
    run(["systemctl", "--user", "enable", VOICE_UNIT], user=user)
    run(["systemctl", "--user", "restart", VOICE_UNIT], user=user, timeout=30)


def mic_floor(user, name):
    """The steady level of a microphone while nobody speaks: the quietest tenth of a second of some seconds.
    None when it gives no sound: nothing at all, or only zeros. A room is never that quiet, so the microphone
    is muted or broken. Only this number is kept, never the sound."""
    env = dict(os.environ, LC_ALL="C", XDG_RUNTIME_DIR="/run/user/%d" % user.pw_uid)
    try:
        r = subprocess.run(["runuser", "-u", user.pw_name, "--", "timeout", str(MIC_SECONDS), "parec", "--device=" + name,
                            "--rate=16000", "--channels=1", "--format=s16le", "--raw"], capture_output=True, timeout=MIC_SECONDS + 10, env=env)
    except (OSError, subprocess.SubprocessError):
        return None
    sound = array.array("h")
    sound.frombytes(r.stdout[3200:len(r.stdout) // 2 * 2])  # without the click of the start
    if not any(sound):
        return None
    parts = [sound[i:i + 1600] for i in range(0, len(sound) - 1599, 1600)]
    return min((sum(x * x for x in p) / 1600) ** 0.5 for p in parts) if parts else None


def mic_first(user):
    """One time for each microphone the box listens with. Some microphones start far above their normal
    level. Then their own noise sounds like speech, and the box never hears that a person stopped. Such a
    microphone goes to its normal level. When the microphone gives no sound, the quietest one that does
    takes its place."""
    if user is None or (run(["systemctl", "--user", "is-active", VOICE_UNIT], user=user) or "").strip() != "active":
        return
    chosen = (pactl(user, "get-default-source") or "").strip()
    try:
        with open(os.path.join(STATE, "voice-mic"), encoding="utf-8") as f:
            if f.read().strip() == chosen:
                return
    except OSError:
        pass
    mics = [s for s in pactl_json(user, "sources") or [] if s.get("name") and not str(s["name"]).endswith(".monitor")]
    if chosen not in [m["name"] for m in mics] or any(m["name"] == chosen and m.get("mute") is True for m in mics):
        return  # a microphone that a person muted is not broken: no other one takes its place
    try:
        if silent_mic() == chosen and time.time() - os.path.getmtime(os.path.join(STATE, "voice-mic-silent")) < MIC_AGAIN:
            return
    except OSError:
        pass
    heard = []
    for mic in sorted(mics, key=lambda m: m["name"] != chosen):
        floor = mic_floor(user, mic["name"])
        levels = [v.get("value", 0) for v in (mic.get("volume") or {}).values() if isinstance(v, dict)]
        normal = (mic.get("base_volume") or {}).get("value") or 0
        if floor is not None and floor > MIC_NOISY and levels and 0 < normal < max(levels):
            pactl(user, "set-source-volume", mic["name"], str(int(normal)))
            floor = mic_floor(user, mic["name"])
        if floor is not None:
            heard.append((floor, mic["name"]))
            if mic["name"] == chosen:
                break
    if heard and heard[0][1] != chosen:
        chosen = min(heard)[1]
        pactl(user, "set-default-source", chosen)
    # Nothing gives sound: the page says it, and the box asks again later.
    state_write("voice-mic-silent", "" if heard else chosen)
    if heard:
        state_write("voice-mic", chosen)


# -- the loop -------------------------------------------------------------------------------------

def state_write(name, text):
    os.makedirs(STATE, exist_ok=True)
    write_file(os.path.join(STATE, name), text, 0o600)


def done_id():
    try:
        with open(os.path.join(STATE, "done"), encoding="utf-8") as f:
            return int(f.read().strip() or 0)
    except (OSError, ValueError):
        return 0


def folder(user):
    if not os.path.isdir(DIR):
        os.makedirs(DIR, exist_ok=True)
        parent = os.stat(os.path.dirname(DIR))
        os.chown(DIR, parent.st_uid, parent.st_gid)
        os.chmod(DIR, 0o2775)


def look():
    user = account()
    folder(user)
    done = done_id()
    ask = read_json(os.path.join(DIR, "ask.json"))
    if ask and isinstance(ask.get("id"), int) and ask["id"] != done:
        if isinstance(ask.get("remote_login"), dict):
            login_apply(user, ask["remote_login"])
        if isinstance(ask.get("sound"), dict):
            sound_apply(user, ask["sound"])
        if isinstance(ask.get("voice"), dict):
            try:
                voice_apply(user, ask["voice"])
            except OSError as error:  # a full card: the next choice still arrives
                print("box_control: voice: %s" % error, file=sys.stderr)
        done = ask["id"]
        state_write("done", str(done))
        # The hash of a password and the voice key have done their work. They do not stay in the file.
        # The file is read again first: the app can have written a newer choice in this moment.
        again = read_json(os.path.join(DIR, "ask.json"))
        spent = [(part, word) for part, word in (("remote_login", "password_hash"), ("voice", "key"))
                 if again and again.get("id") == done and isinstance(again.get(part), dict) and word in again[part]]
        if spent:
            ask = again
            for part, word in spent:
                ask[part].pop(word, None)
            try:
                write_file(os.path.join(DIR, "ask.json"), json.dumps(ask), 0o660)
                parent = os.stat(DIR)
                os.chown(os.path.join(DIR, "ask.json"), parent.st_uid, parent.st_gid)
            except OSError:
                pass
    try:
        sound_first(user)
    except Exception as error:  # the app still gets what the helper sees
        print("box_control: first sound output: %s" % error, file=sys.stderr)
    seen = {"at": int(time.time()), "done": done, "remote_login": login_state(user), "sound": sound_state(user),
            "voice": voice_state(user), "network": network_state()}
    write_file(os.path.join(DIR, "seen.json"), json.dumps(seen), 0o644)
    level_seen(seen["sound"])
    try:
        mic_first(user)  # it takes some seconds, so the app gets its answer first
    except Exception as error:
        print("box_control: microphone: %s" % error, file=sys.stderr)


# -- parts that Docker lost -----------------------------------------------------------------------

SCOPES = "/sys/fs/cgroup/system.slice"
LOST = set()


def lost_parts():
    """Ends a container that runs and that Docker does not know any more. On a busy small box Docker lost one while
    it made the clock again. Two clocks then ran, each job was done two times, and a film stood still (Discovery,
    2026-12-31). A container is ended only when two looks one after the other miss it."""
    global LOST
    try:
        here = {m.group(1) for m in (re.match(r"^docker-([0-9a-f]{64})\.scope$", n) for n in os.listdir(SCOPES)) if m}
    except OSError:
        return
    known = set((run(["docker", "ps", "-a", "-q", "--no-trunc"]) or "").split()) if here else set()
    if not known:  # Docker does not answer: nothing is known to be lost
        LOST = set()
        return
    gone = here - known
    for number in gone & LOST:
        try:
            with open(os.path.join(SCOPES, "docker-%s.scope" % number, "cgroup.kill"), "w", encoding="utf-8") as f:
                f.write("1")
            print("box_control: the container %s ran without Docker. It is ended." % number[:12], file=sys.stderr)
        except OSError:
            pass
    LOST = gone


def waits(last, now):
    """True when a full look is due: the first one, a new choice, a page that reads the answer, or the rest is over."""
    ask = read_json(os.path.join(DIR, "ask.json"))
    if last is None or now - last >= REST or now < last or (ask and isinstance(ask.get("id"), int) and ask["id"] != done_id()):
        return True
    try:
        return abs(now - os.stat(os.path.join(DIR, "wanted")).st_mtime) <= WANTED
    except OSError:
        return False


def still_here(now):
    """Tells the app that the helper runs, with the answer of the last full look."""
    seen = read_json(os.path.join(DIR, "seen.json"))
    if not seen:
        return False
    if now - seen.get("at", 0) >= 10:
        seen["at"] = int(now)
        write_file(os.path.join(DIR, "seen.json"), json.dumps(seen), 0o644)
    return True


def main():
    if os.geteuid() != 0:
        print("box_control: run this as root (the service statecraft-box-control does).", file=sys.stderr)
        return 2
    if len(sys.argv) > 1 and sys.argv[1] == "once":
        look()
        return 0
    try:
        power_rule()
    except OSError as error:
        print("box_control: power key of a remote: %s" % error, file=sys.stderr)
    threading.Thread(target=listen_keys, daemon=True).start()
    threading.Thread(target=listen_asks, daemon=True).start()
    last = None
    while True:
        try:
            now = time.time()
            if waits(last, now) or not still_here(now):
                last = now
                look()
                lost_parts()
        except Exception as error:  # the helper must go on: one bad look is not the end
            print("box_control: %s" % error, file=sys.stderr)
        time.sleep(EVERY)


if __name__ == "__main__":
    sys.exit(main())
