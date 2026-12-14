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
strict form first. A drive mounts read only unless a manager asks for writing.
Sizes and times (scan seconds, the number of entries listed) are settings with a floor and a ceiling.
"""
import json
import os
import re
import subprocess

# A drive id is a kernel block name of a USB stick, a memory card or a disk: sdb1, mmcblk0p1, nvme0n1p2.
DRIVE_ID = re.compile(r"^(sd[a-z]{1,2}[0-9]{0,3}|mmcblk[0-9]{1,2}(p[0-9]{1,3})?|nvme[0-9]{1,2}n[0-9]{1,2}(p[0-9]{1,3})?)$")
# A Bluetooth device address: six pairs of hex digits joined by colons.
BT_ADDRESS = re.compile(r"^[0-9A-Fa-f]{2}(:[0-9A-Fa-f]{2}){5}$")

DEFAULTS = {"scan_seconds": 10, "list_entries": 500, "bt_devices": 40}
LIMITS = {"scan_seconds": (3, 60), "list_entries": (20, 5000), "bt_devices": (5, 200)}

# The kind of a Bluetooth device, read from the icon name BlueZ gives it.
KINDS = [("audio-headset", "headset"), ("audio-headphones", "headset"), ("audio-card", "speaker"), ("audio", "speaker"),
         ("input-gaming", "gamepad"), ("input-keyboard", "keyboard"), ("input-mouse", "mouse"), ("input-tablet", "tablet"),
         ("phone", "phone"), ("computer", "computer"), ("video-display", "display")]
AUDIO_KINDS = ("speaker", "headset")

# Where udisks mounts a removable drive. A disk with any file system mounted elsewhere (the root, /boot,
# a swap area) belongs to the box itself, for example a box that starts from a USB disk: it is never listed,
# so nobody ejects it, powers it off or reads the box's own files through it.
MOUNT_ROOTS = ("/media/", "/run/media/", "/mnt/")

DRIVE_ACTIONS = ("list", "mount", "eject", "files")
BT_ACTIONS = ("list", "scan", "pair", "trust", "connect", "disconnect", "forget")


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
            out.append({"id": name, "disk": str(disk.get("name")), "label": str(node.get("label") or ""),
                        "size": int(node.get("size") or 0), "fstype": str(node.get("fstype")),
                        "mounted": bool(node.get("mountpoint")), "mountpoint": node.get("mountpoint") or None,
                        "read_only": _flag(node.get("ro"))})
    return out


def _find(did):
    for d in list_drives():
        if d["id"] == did:
            return d
    raise Refused(404, "That drive is not plugged in.")


def mount(did, write=False):
    d = _find(drive_id(did))
    if d["mounted"]:
        return d
    # Read only by default. A drive mounted for writing still runs no program from it.
    opts = "nosuid,nodev,noexec" if write else "ro,nosuid,nodev,noexec"
    res = RUN(["udisksctl", "mount", "--no-user-interaction", "--block-device", "/dev/" + d["id"], "--options", opts])
    if res.returncode != 0:
        raise Refused(502, "The drive did not open. It may use a file system this box cannot read.")
    d = _find(d["id"])
    d["read_only"] = d["read_only"] or not write
    return d


def eject(did):
    d = _find(drive_id(did))
    if d["mounted"]:
        res = RUN(["udisksctl", "unmount", "--no-user-interaction", "--block-device", "/dev/" + d["id"]])
        if res.returncode != 0:
            raise Refused(409, "The drive is still in use. Close its files and try again.")
    disk = d["disk"] if DRIVE_ID.match(d["disk"]) else d["id"]
    # Power off stops the drive so it can be pulled out. A card reader may not support it; the drive is already safe.
    RUN(["udisksctl", "power-off", "--no-user-interaction", "--block-device", "/dev/" + disk])
    return {"id": d["id"], "ejected": True}


def files(did, rel, conf):
    """The entries of one folder on a mounted drive. The path never leaves the drive."""
    d = _find(drive_id(did))
    if not d["mounted"] or not d["mountpoint"]:
        raise Refused(409, "Open the drive first.")
    rel = rel if isinstance(rel, str) else ""
    if len(rel) > 1000 or "\x00" in rel:
        raise Refused(422, "That folder name is too long.")
    base = os.path.realpath(d["mountpoint"])
    target = os.path.realpath(os.path.join(base, rel.lstrip("/")))
    if target != base and not target.startswith(base + os.sep):
        raise Refused(422, "That folder is not on the drive.")
    if not os.path.isdir(target):
        raise Refused(404, "That folder is not on the drive.")
    limit = bounded(conf, "list_entries")
    entries, more = [], False
    with os.scandir(target) as it:
        for i, e in enumerate(it):
            if i >= limit:
                more = True
                break
            try:
                is_dir = e.is_dir(follow_symlinks=False)
                size = 0 if is_dir else e.stat(follow_symlinks=False).st_size
            except OSError:
                continue
            entries.append({"name": e.name, "folder": is_dir, "size": size})
    entries.sort(key=lambda x: (not x["folder"], x["name"].lower()))
    path = os.path.relpath(target, base)
    return {"id": d["id"], "path": "" if path == "." else path.replace(os.sep, "/"), "entries": entries, "more": more}


# --------------------------------------------------------------- bluetooth

def _ctl(*args, timeout=20):
    return RUN(["bluetoothctl", *args], timeout=timeout)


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
    secs = bounded(conf, "scan_seconds")
    _ctl("--timeout", str(secs), "scan", "on", timeout=secs + 10)
    return bt_list(conf)


VERBS = {"pair": "pair", "trust": "trust", "connect": "connect", "disconnect": "disconnect", "forget": "remove"}


def bt_act(action, address):
    res = _ctl(VERBS[action], address, timeout=40)
    if res.returncode != 0:
        raise Refused(502, "The device did not answer. Put it in pairing mode and try again." if action == "pair" else "The device did not answer.")
    return info(address)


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
            return 200, files(body.get("id"), body.get("path", ""), conf)
        if kind == "bluetooth":
            if act not in BT_ACTIONS:
                raise Refused(400, "Unknown action.")
            if act == "list":
                return 200, {"devices": bt_list(conf)}
            if act == "scan":
                if not guest_pair:
                    raise Refused(403, "The household has not allowed guests to pair new devices.")
                return 200, {"devices": bt_scan(conf)}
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
            return 200, bt_act(act, address)
        raise Refused(404, "not found")
    except Refused as r:
        return r.code, {"error": r.message}
    except subprocess.TimeoutExpired:
        return 504, {"error": "The box took too long to answer."}
    except (OSError, ValueError):
        return 502, {"error": "The box could not do that."}
