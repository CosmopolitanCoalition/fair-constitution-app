#!/usr/bin/env python3
"""box_control.py - the helper of this box for remote login and sound (service statecraft-box-control).

The app never touches the system. It writes what the owner chose to ask.json in the folder
storage/app/box-control. This helper runs on the box itself, as root, reads the choice, does it, and
writes what it sees to seen.json. app/Services/Node/BoxControl.php owns both files on the side of the app.

  ask.json   {"id": 7, "remote_login": {"on": true, "password_hash": "$6$...", "public_key": "ssh-ed25519 ..."},
              "sound": {"sink": "<name from seen.json>", "volume": 60, "mute": false}}
             Every part is optional. A password comes only as a SHA-512 hash, never as text.
  seen.json  {"at": <time>, "done": 7,
              "remote_login": {"available", "on", "has_password", "has_key", "account", "addresses", "port"},
              "sound": {"available", "sinks": [{"name", "label", "default"}], "volume", "mute"},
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

Settings (environment): BOX_CONTROL_DIR (the folder), BOX_CONTROL_ACCOUNT (the account of the box),
BOX_CONTROL_EVERY (seconds between two looks, default 5).
  python3 box_control.py          run until stopped
  python3 box_control.py once     look one time, write seen.json, and end
"""
import ipaddress
import json
import os
import pwd
import re
import subprocess
import sys
import time

HERE = os.path.dirname(os.path.abspath(__file__))
APP = os.path.dirname(os.path.dirname(HERE))
DIR = os.environ.get("BOX_CONTROL_DIR") or os.path.join(APP, "storage", "app", "box-control")
EVERY = max(2, int(os.environ.get("BOX_CONTROL_EVERY", "5") or 5))
STATE = "/var/lib/statecraft-box-control"
SSHD_CONF = "/etc/ssh/sshd_config.d/10-statecraft.conf"
SUDOERS = "/etc/sudoers.d/statecraft-remote-login"
HASH = re.compile(r"^\$6\$(rounds=\d{4,9}\$)?[./0-9A-Za-z]{8,16}\$[./0-9A-Za-z]{86}$")
KEY = re.compile(r"^ssh-ed25519 [A-Za-z0-9+/]{60,80}={0,2}( [A-Za-z0-9_.@-]{1,60})?$")
NAME = re.compile(r"^[A-Za-z0-9_.:+-]{1,200}$")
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
        done = ask["id"]
        state_write("done", str(done))
        # The hash of a password has done its work. It does not stay in the file.
        # The file is read again first: the app can have written a newer choice in this moment.
        again = read_json(os.path.join(DIR, "ask.json"))
        if again and again.get("id") == done and isinstance(again.get("remote_login"), dict) and "password_hash" in again["remote_login"]:
            ask = again
            ask["remote_login"].pop("password_hash", None)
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
            "network": network_state()}
    write_file(os.path.join(DIR, "seen.json"), json.dumps(seen), 0o644)


def main():
    if os.geteuid() != 0:
        print("box_control: run this as root (the service statecraft-box-control does).", file=sys.stderr)
        return 2
    if len(sys.argv) > 1 and sys.argv[1] == "once":
        look()
        return 0
    while True:
        try:
            look()
        except Exception as error:  # the helper must go on: one bad look is not the end
            print("box_control: %s" % error, file=sys.stderr)
        time.sleep(EVERY)


if __name__ == "__main__":
    sys.exit(main())
