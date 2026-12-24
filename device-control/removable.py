"""USB drives and Bluetooth of the display box (W-0741, lane display-box). Part of the device control
service (device_control.py): the same small HTTP service, the same token, the same local address.

The app server calls it for the display's own session only. Each call names the display (the id of
the display's device key) and the caller's level. The service checks both again here:
  display   must equal "display_key" in the settings file of this box. With no display_key set,
            drives and Bluetooth are off.
  caller    {"level": "manager"} for the display's owner or a household officer;
            {"level": "limited", "guest_pair": true|false} for a guest or another member.
            A limited caller may list, eject a drive, and connect or disconnect a speaker or a
            headset that is already paired. Pairing a new device needs guest_pair (the household
            allowed it). Mounting, reading files and forgetting a device need a manager.

Every command is a fixed list of arguments to a standard tool (lsblk, udisksctl, bluetoothctl).
No shell runs and no input becomes a command line: a drive id and a device address must match a
strict form first. A drive mounts read only unless a manager asks for writing, and no program starts
from it. A drive that the desktop of the box opened by itself is closed and opened again with those rules.
A speaker or a headset that connects becomes the sound output of the box.
Sizes and times (scan seconds, the number of entries listed) are settings with a floor and a ceiling.
"""
import json
import os
import re
import subprocess
import time

import drive_files   # lane box-files (W-0741): paged folders, the copy list and the byte reads of a drive
import pairing       # lane box-files (W-0741): the PIN pairing agent

# A drive id is a kernel block name of a USB stick, a memory card or a disk: sdb1, mmcblk0p1, nvme0n1p2.
DRIVE_ID = re.compile(r"^(sd[a-z]{1,2}[0-9]{0,3}|mmcblk[0-9]{1,2}(p[0-9]{1,3})?|nvme[0-9]{1,2}n[0-9]{1,2}(p[0-9]{1,3})?)$")
# A Bluetooth device address: six pairs of hex digits joined by colons.
BT_ADDRESS = re.compile(r"^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$")

DEFAULTS = {"scan_seconds": 10, "list_entries": 500, "bt_devices": 40,
            # Lane box-files (W-0741): entries on one page of a folder, files in one copy, bytes in one stream answer,
            # seconds a PIN pairing waits, and the network prefix of the node's own address beside the bind address.
            "page_entries": 50, "copy_max_files": 5000, "stream_max_bytes": 8 * 1024 * 1024, "pair_seconds": 60, "local_prefix": 16,
            # Lane display: seconds to wait until the sound session shows a speaker that has just connected.
            "sound_wait_seconds": 8}
LIMITS = {"scan_seconds": (3, 60), "list_entries": (20, 5000), "bt_devices": (5, 200),
          "page_entries": (10, 500), "copy_max_files": (10, 50000), "stream_max_bytes": (256 * 1024, 64 * 1024 * 1024),
          "pair_seconds": (10, 180), "local_prefix": (8, 32), "sound_wait_seconds": (0, 30)}

# The kind of a Bluetooth device, read from the icon name BlueZ gives it.
KINDS = [("audio-headset", "headset"), ("audio-headphones", "headset"), ("audio-card", "speaker"), ("audio", "speaker"),
         ("input-gaming", "gamepad"), ("input-keyboard", "keyboard"), ("input-mouse", "mouse"), ("input-tablet", "tablet"),
         ("phone", "phone"), ("computer", "computer"), ("video-display", "display")]
AUDIO_KINDS = ("speaker", "headset")

# Where udisks mounts a removable drive. A disk with any file system mounted elsewhere (the root, /boot,
# a swap area) belongs to the box itself, for example a box that starts from a USB disk: it is never listed,
# so nobody ejects it, powers it off or reads the box's own files through it.
MOUNT_ROOTS = ("/media/", "/run/media/", "/mnt/")

DRIVE_ACTIONS = ("list", "mount", "eject", "files", "tree")
BT_ACTIONS = ("list", "scan", "pair", "trust", "connect", "disconnect", "forget", "pin_pair", "pin_state", "pin_answer", "pin_stop")


class Refused(Exception):
    def __init__(self, code, message):
        super().__init__(message)
        self.code = code
        self.message = message


def _run(args, timeout=15):
    """Runs one standard tool with a fixed argument list. Never a shell."""
    return subprocess.run(list(args), capture_output=True, text=True, timeout=timeout, check=False)


# The runner. A test puts a fake here.
RUN = _run


def mount_options(device):
    """The options a block device is mounted with, from the kernel's own list. None when that is not known."""
    try:
        with open("/proc/self/mounts", encoding="utf-8", errors="replace") as f:
            for line in f:
                part = line.split()
                if len(part) > 3 and part[0] == device:
                    return part[3].split(",")
    except OSError:
        pass
    return None


# The reader of the mount options. A test puts a fake here.
OPTIONS = mount_options

# The rules every drive opens with. No program on the drive runs and no file on it gets rights.
SAFE = ("nosuid", "nodev", "noexec")
# A drive that is locked with a password. This display has no place to type that password.
LOCKED = ("crypto_LUKS", "BitLocker")


def bounded(conf, name):
    lo, hi = LIMITS[name]
    try:
        v = int(conf.get(name, DEFAULTS[name]))
    except (TypeError, ValueError):
        v = DEFAULTS[name]
    return max(lo, min(hi, v))


def drive_id(value):
    if not isinstance(value, str) or not DRIVE_ID.match(value):
        raise Refused(422, "That is not a drive this display knows.")
    return value


def bt_address(value):
    if not isinstance(value, str) or not BT_ADDRESS.match(value):
        raise Refused(422, "That is not a Bluetooth device address.")
    return value.upper()


def _flag(v):
    return v is True or v in ("1", 1, "true")


# ------------------------------------------------------------------ drives

def _mountpoints(node):
    """Every mount point of a block device and of everything inside it (partitions, encrypted or LVM volumes)."""
    for m in [node.get("mountpoint")] + list(node.get("mountpoints") or []):
        if m:
            yield str(m)
    for child in node.get("children") or []:
        yield from _mountpoints(child)


def _box_disk(disk):
    """True when a part of this disk is mounted outside the places removable drives go: the box's own disk."""
    return any(not m.startswith(MOUNT_ROOTS) for m in _mountpoints(disk))


def list_drives():
    """The removable drives: USB and hot-plugged disks and their partitions that hold a file system."""
    res = RUN(["lsblk", "--json", "--bytes", "--output", "NAME,SIZE,LABEL,FSTYPE,RM,HOTPLUG,MOUNTPOINT,TYPE,TRAN,RO"])
    try:
        tree = json.loads(res.stdout or "{}").get("blockdevices", [])
    except ValueError:
        return []
    out = []
    for disk in tree:
        if disk.get("type") != "disk":
            continue
        removable = _flag(disk.get("rm")) or _flag(disk.get("hotplug")) or disk.get("tran") == "usb"
        if not removable or _box_disk(disk):
            continue
        parts = [p for p in disk.get("children") or [] if p.get("type") == "part"]
        for node in (parts or [disk]):
            name = str(node.get("name") or "")
            if not node.get("fstype") or not DRIVE_ID.match(name):
                continue
            opts = (OPTIONS("/dev/" + name) or []) if node.get("mountpoint") else []
            out.append({"id": name, "disk": str(disk.get("name")), "label": str(node.get("label") or ""),
                        "size": int(node.get("size") or 0), "fstype": str(node.get("fstype")),
                        "mounted": bool(node.get("mountpoint")), "mountpoint": node.get("mountpoint") or None,
                        "read_only": _flag(node.get("ro")) or "ro" in opts,
                        "locked": str(node.get("fstype")) in LOCKED})
    return out


def _find(did):
    for d in list_drives():
        if d["id"] == did:
            return d
    raise Refused(404, "That drive is not plugged in.")


def _unmount(d):
    return RUN(["udisksctl", "unmount", "--no-user-interaction", "--block-device", "/dev/" + d["id"]]).returncode == 0


def mount(did, write=False):
    d = _find(drive_id(did))
    if d["locked"]:
        raise Refused(422, "This drive is locked with a password. Unlock it on a computer first.")
    if d["mounted"]:
        opts = OPTIONS("/dev/" + d["id"]) or []
        if all(o in opts for o in SAFE) and ("rw" if write else "ro") in opts:
            return d
        # The desktop of this box, or a person, opened the drive with other rules, or the owner now asks for writing or for
        # reading only. Close it, then open it with the rules asked for. Rules that are not known count as other rules.
        if not _unmount(d):
            raise Refused(409, "Another program on this box has the drive open. Close it there, then open the drive again.")
    # Read only by default. A drive mounted for writing still runs no program from it.
    opts = ",".join((("rw",) if write else ("ro",)) + SAFE)
    res = RUN(["udisksctl", "mount", "--no-user-interaction", "--block-device", "/dev/" + d["id"], "--options", opts])
    if res.returncode != 0:
        said = (res.stderr or "").lower()
        if "notauthorized" in said.replace(" ", "") or "not authorized" in said:
            raise Refused(502, "This box does not let the display open drives. Run the install of the screen again on the box.")
        raise Refused(502, "The drive did not open. It may use a file system this box cannot read.")
    d = _find(d["id"])
    d["read_only"] = d["read_only"] or not write
    return d


def eject(did):
    """Closes every part of the drive, then stops it. It is safe to pull out only when all its parts are closed."""
    d = _find(drive_id(did))
    parts = [p for p in list_drives() if p["disk"] == d["disk"]]
    for p in parts:
        if p["mounted"] and not _unmount(p):
            raise Refused(409, "The drive is still in use. Close its files and try again.")
    disk = d["disk"] if DRIVE_ID.match(d["disk"]) else d["id"]
    # Power off stops the drive so it can be pulled out. A card reader may not support it; the drive is already safe.
    RUN(["udisksctl", "power-off", "--no-user-interaction", "--block-device", "/dev/" + disk])
    return {"id": d["id"], "ejected": True, "ids": [p["id"] for p in parts]}


def mounted(did):
    """The mount point of a mounted drive. Refused when the drive is not open."""
    d = _find(drive_id(did))
    if not d["mounted"] or not d["mountpoint"]:
        raise Refused(409, "Open the drive first.")
    return d


def _path_call(fn):
    try:
        return fn()
    except drive_files.PathRefused as p:
        raise Refused(p.code, p.message)


def files(did, rel, conf, offset=0):
    """One page of one folder on a mounted drive (lane box-files: paged). The path never leaves the drive."""
    d = mounted(did)
    try:
        offset = max(0, int(offset or 0))
    except (TypeError, ValueError):
        offset = 0
    out = _path_call(lambda: drive_files.page(d["mountpoint"], rel, offset, bounded(conf, "page_entries"), bounded(conf, "list_entries")))
    return dict(out, id=d["id"])


def tree(did, rel, conf):
    """The files to copy at or under one path, with their sizes (lane box-files)."""
    d = mounted(did)
    out = _path_call(lambda: drive_files.tree(d["mountpoint"], rel, bounded(conf, "copy_max_files")))
    return dict(out, id=d["id"], label=d["label"])


def open_read(body, conf, range_header):
    """The checks of one byte read (lane box-files). Returns (status, headers, block iterator)."""
    level = check_caller(body, conf)
    if level != "manager":
        raise Refused(403, "Only the display's owner or a household officer opens the files of a drive.")
    d = mounted(body.get("id"))

    def go():
        fd, size, name = drive_files.open_file(d["mountpoint"], body.get("path", ""))
        try:
            start, end, partial = drive_files.parse_range(range_header, size, bounded(conf, "stream_max_bytes"))
        except drive_files.PathRefused:
            os.close(fd)
            raise
        headers = {"Content-Type": drive_files.mime_of(name), "Content-Length": str(end - start + 1 if size else 0),
                   "Accept-Ranges": "bytes", "X-Content-Type-Options": "nosniff"}
        if partial:
            headers["Content-Range"] = "bytes %d-%d/%d" % (start, end, size)
        return (206 if partial else 200), headers, drive_files.blocks(fd, start, end)
    return _path_call(go)


# --------------------------------------------------------------- bluetooth

def _ctl(*args, timeout=20):
    return RUN(["bluetoothctl", *args], timeout=timeout)


def adapter():
    """The Bluetooth radio of the box: is there one, and is it on."""
    try:
        out = _ctl("show", timeout=8).stdout or ""
    except (OSError, subprocess.TimeoutExpired):
        return {"present": False, "powered": False}
    return {"present": bool(re.search(r"^\s*Controller\s+\S+", out, re.M)), "powered": bool(re.search(r"^\s*Powered:\s*yes", out, re.M))}


def radio_on():
    """Turns the radio on when it is off. Refused in plain words when the box has none."""
    a = adapter()
    if not a["present"]:
        raise Refused(503, "This box has no Bluetooth, or its Bluetooth service does not run.")
    if not a["powered"] and _ctl("power", "on", timeout=10).returncode != 0:
        raise Refused(503, "The Bluetooth of this box is off and did not turn on.")


def sink_of(address):
    """The number of the sound output of a Bluetooth device in the sound session, or None."""
    try:
        objects = json.loads(RUN(["pw-dump"], timeout=8).stdout or "[]")
    except (OSError, ValueError, subprocess.TimeoutExpired):
        return None
    for o in objects if isinstance(objects, list) else []:
        info_ = o.get("info") if isinstance(o, dict) else None
        props = (info_ or {}).get("props") or {}
        if props.get("media.class") == "Audio/Sink" and str(props.get("api.bluez5.address") or "").upper() == address:
            return o.get("id")
    return None


def play_on(address, conf):
    """Makes a connected speaker or headset the sound output of the box. True when it is."""
    wait = bounded(conf, "sound_wait_seconds")
    for i in range(wait + 1):
        node = sink_of(address)
        if isinstance(node, int):
            try:
                return RUN(["wpctl", "set-default", str(node)], timeout=8).returncode == 0
            except (OSError, subprocess.TimeoutExpired):
                return False
        if i < wait:
            SLEEP(1)
    return False


SLEEP = time.sleep


def kind_of(icon):
    icon = str(icon or "")
    for prefix, kind in KINDS:
        if icon.startswith(prefix):
            return kind
    return "other"


def info(address):
    out = _ctl("info", address, timeout=8).stdout or ""
    field = lambda name: (re.search(r"^\s*%s:\s*(.+)$" % name, out, re.M) or [None, ""])[1].strip()
    return {"address": address, "name": field("Name") or field("Alias") or address, "kind": kind_of(field("Icon")),
            "paired": field("Paired") == "yes", "trusted": field("Trusted") == "yes", "connected": field("Connected") == "yes"}


def bt_list(conf):
    seen = []
    for line in (_ctl("devices", timeout=8).stdout or "").splitlines():
        m = re.match(r"^Device\s+(\S+)\s", line + " ")
        if m and BT_ADDRESS.match(m.group(1)) and m.group(1).upper() not in seen:
            seen.append(m.group(1).upper())
    return [info(a) for a in seen[: bounded(conf, "bt_devices")]]


def bt_scan(conf):
    radio_on()
    secs = bounded(conf, "scan_seconds")
    _ctl("--timeout", str(secs), "scan", "on", timeout=secs + 10)
    return bt_list(conf)


VERBS = {"pair": "pair", "trust": "trust", "connect": "connect", "disconnect": "disconnect", "forget": "remove"}


def bt_act(action, address, conf=None):
    if action in ("pair", "connect"):
        radio_on()
    if action == "pair":
        nearby(address, conf or {})
    res = _ctl(VERBS[action], address, timeout=40)
    if res.returncode != 0:
        raise Refused(502, "The device did not answer. Put it in pairing mode and try again." if action == "pair" else "The device did not answer.")
    d = info(address)
    if action == "connect" and d["connected"] and d["kind"] in AUDIO_KINDS:
        d["sound"] = play_on(address, conf or {})
    return d


def nearby(address, conf):
    """Looks again for a device that is to be paired. BlueZ drops a new device about 30 seconds after a search, and a
    person takes longer than that to read a list. Without this the pairing ends with "not available"."""
    if re.search(r"^\s*(Name|Alias):", _ctl("info", address, timeout=8).stdout or "", re.M):
        return
    secs = min(10, bounded(conf, "scan_seconds"))
    _ctl("--timeout", str(secs), "scan", "on", timeout=secs + 10)


def pin(act, body, conf):
    """The PIN pairing (lane box-files): start, read the state, answer, or stop."""
    if act == "pin_pair":
        address = bt_address(body.get("address"))
        radio_on()
        nearby(address, conf)
        return pairing.start(address, bounded(conf, "pair_seconds"))
    s = pairing.find(body.get("session"))
    if s is None:
        raise Refused(404, "That pairing has ended. Start it again.")
    if act == "pin_answer":
        try:
            return s.answer(body.get("answer"))
        except ValueError:
            raise Refused(422, "That answer does not fit the question.")
    if act == "pin_stop":
        s.stop()
    return s.view()


# ------------------------------------------------------------------ access

def check_caller(body, conf):
    """The display check and the caller's level. Returns "manager" or "limited"."""
    key = str(conf.get("display_key") or "")
    if not key:
        raise Refused(403, "Drives and Bluetooth are not set up on this box.")
    if str(body.get("display") or "") != key:
        raise Refused(403, "Only this box's own display can do that.")
    caller = body.get("caller") if isinstance(body.get("caller"), dict) else {}
    level = caller.get("level")
    if level not in ("manager", "limited"):
        raise Refused(403, "You cannot manage this display.")
    return level


def handle(kind, body, conf):
    """One call. Returns (status, answer). kind is "drives" or "bluetooth"."""
    try:
        body = body if isinstance(body, dict) else {}
        level = check_caller(body, conf)
        manager = level == "manager"
        caller = body.get("caller") or {}
        guest_pair = manager or caller.get("guest_pair") is True
        act = body.get("action")
        if kind == "drives":
            if act not in DRIVE_ACTIONS:
                raise Refused(400, "Unknown action.")
            if act == "list":
                return 200, {"drives": list_drives()}
            if act == "eject":
                return 200, eject(body.get("id"))
            if not manager:
                raise Refused(403, "Only the display's owner or a household officer opens a drive.")
            if act == "mount":
                return 200, mount(body.get("id"), write=body.get("write") is True)
            if act == "tree":
                return 200, tree(body.get("id"), body.get("path", ""), conf)
            return 200, files(body.get("id"), body.get("path", ""), conf, body.get("offset", 0))
        if kind == "bluetooth":
            if act not in BT_ACTIONS:
                raise Refused(400, "Unknown action.")
            if act == "list":
                return 200, {"devices": bt_list(conf), "adapter": adapter()}
            if act == "scan":
                if not guest_pair:
                    raise Refused(403, "The household has not allowed guests to pair new devices.")
                return 200, {"devices": bt_scan(conf), "adapter": adapter()}
            # Lane box-files (W-0741): a pairing with a PIN or a yes or no question runs in the pairing agent.
            if act in ("pin_pair", "pin_state", "pin_answer", "pin_stop"):
                if not guest_pair:
                    raise Refused(403, "The household has not allowed guests to pair new devices.")
                return 200, pin(act, body, conf)
            address = bt_address(body.get("address"))
            if act in ("pair", "trust"):
                if not guest_pair:
                    raise Refused(403, "The household has not allowed guests to pair new devices.")
            elif act == "forget":
                if not manager:
                    raise Refused(403, "Only the display's owner or a household officer forgets a device.")
            elif not manager:
                # A guest connects or disconnects a speaker or a headset that is already paired, and nothing else.
                d = info(address)
                if not d["paired"] or d["kind"] not in AUDIO_KINDS:
                    raise Refused(403, "A guest can connect a paired speaker or headset only.")
            return 200, bt_act(act, address, conf)
        raise Refused(404, "not found")
    except Refused as r:
        return r.code, {"error": r.message}
    except subprocess.TimeoutExpired:
        return 504, {"error": "The box took too long to answer."}
    except FileNotFoundError:
        return 503, {"error": "This box does not have the programs for drives and Bluetooth yet. Run the install of the screen again on the box."}
    except (OSError, ValueError):
        return 502, {"error": "The box could not do that."}
