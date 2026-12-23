"""python3 device-control/display_key.py <key id>

Tells the device service of this box which display is its own (W-0741, lane voice). kiosk/kiosk.sh runs it at each
start of the display in TV mode: the node answers the box's own display key with the id of that key, and this
program writes the id as "display_key" into ~/.config/statecraft-device/settings.json. USB drives and Bluetooth
work only for that display (removable.check_caller). Before, a person copied the id into the file by hand, so
drives and Bluetooth were off on every box.

A display that pairs in its own browser (scripts/install-kiosk-display.sh) holds its key in the browser, so its
start program cannot ask the node. For it the box keeps a box code (box_code, a random value only this account
reads). The start program puts the code into the pair address, the node hands it back with the id of the display
that opened in that browser (claim), and the id is written when the code is the code of this box. The code alone
does nothing: claim also needs the token of the device service, which only the node holds.

The id is not a secret: the display page shows it to a manager. The key itself is never given to this program.
The other settings of the file stay. The file is written in one step. Prints one word: set, same, absent
(no device service is set up for this account) or refused (the id has a wrong form).
"""
import hmac
import json
import os
import re
import secrets
import sys

CONF = os.path.expanduser("~/.config/statecraft-device")
KEY_ID = re.compile(r"^[A-Za-z0-9-]{1,60}$")   # the form the node checks (BoxAccess::caller)


def set_key(value, conf_dir=None):
    conf_dir = conf_dir or CONF
    if not isinstance(value, str) or not KEY_ID.match(value):
        return "refused"
    if not os.path.isdir(conf_dir):
        return "absent"
    path = os.path.join(conf_dir, "settings.json")
    try:
        with open(path) as f:
            s = json.load(f)
        if not isinstance(s, dict):
            s = {}
    except FileNotFoundError:
        s = {}
    except (OSError, ValueError):
        return "refused"   # a settings file that cannot be read is left as it is
    if s.get("display_key") == value:
        return "same"
    s["display_key"] = value
    tmp = path + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(s, f, indent=2)
        f.write("\n")
    os.replace(tmp, path)
    return "set"


def box_code(conf_dir=None, make=True):
    """The box code of this box: 32 hex digits in a file only this account reads. Made once. "" when there is none."""
    conf_dir = conf_dir or CONF
    path = os.path.join(conf_dir, "box_code")
    try:
        with open(path) as f:
            code = f.read().strip()
        if re.match(r"^[a-f0-9]{32}$", code):
            return code
    except OSError:
        pass
    if not make or not os.path.isdir(conf_dir):
        return ""
    code = secrets.token_hex(16)
    fd = os.open(path + ".tmp", os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        f.write(code + "\n")
    os.replace(path + ".tmp", path)
    return code


def claim(body, conf_dir=None):
    """The node says: the display with this id opened in the browser that carried this box code. Returns (status, answer).
    The id is written only when the code is the code of this box."""
    body = body if isinstance(body, dict) else {}
    mine = box_code(conf_dir, make=False)
    given = body.get("code")
    if not mine or not isinstance(given, str) or not hmac.compare_digest(mine, given):
        return 403, {"error": "That is not the code of this box."}
    out = set_key(body.get("display"), conf_dir)
    if out not in ("set", "same"):
        return 422, {"error": "That is not a display this box knows."}
    return 200, {"display_key": out}


if __name__ == "__main__":
    out = set_key(sys.argv[1] if len(sys.argv) > 1 else "")
    print(out)
    sys.exit(0 if out in ("set", "same") else 1)
