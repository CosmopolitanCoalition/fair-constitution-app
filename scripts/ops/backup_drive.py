#!/usr/bin/env python3
"""The backup drive of a box (W-0511, W-0513). Runs on the machine, as root, not in a container.

The owner picks an attached drive on the Backups page. This program does the part a web page cannot:

  1. It lists the drives that are attached (name, size, format, unique id). It asks the system for
     that. It never opens a drive to list files. A disk that holds the box itself is left out.
  2. It mounts the chosen drive by its unique id, below a folder only root can enter.
  3. It makes ONE folder on the drive, "statecraft-backups-<id>", with a mark file in it. When the name
     is taken by something without the mark, it stops and says so. It never lists, reads, renames
     or removes anything else on the drive, and it never formats or repairs a drive.
  4. It shows only that folder to the app, at /var/lib/statecraft-backup/box. With the drive gone, a tiny
     read-only place stands there, so no backup is ever written to the disk of the box by mistake.

exFAT and FAT32 have no owners and no file rights. There the mount gives every file to the user of the
app and to nobody else. On ext4, xfs or btrfs the one folder is given to that user.

Usage, on the box:
  sudo python3 scripts/ops/backup_drive.py install     set it up once: a system timer that runs "once" each half minute
  sudo python3 scripts/ops/backup_drive.py once        look at the drives and at the wish of the owner, and act
       python3 scripts/ops/backup_drive.py state       print what the app reads
  sudo python3 scripts/ops/backup_drive.py remove      let the drive go and take the timer away. The backups stay.

The wish of the owner is storage/app/backup-drive/wish.json. The app writes it, so it is not trusted:
only a drive id that is in the list of step 1 and a folder name of the one fixed form are taken.
"""
import json
import os
import re
import stat
import subprocess
import sys
import time

VIEW = "/var/lib/statecraft-backup"            # what the containers see
# Where the drive itself is mounted. An exFAT mount gives its top folder to the user of the app, so the
# folder above it is the lock: only root enters KEEP, and so only root reaches the drive.
KEEP = "/var/lib/statecraft-backup-drive"
HOLD = KEEP + "/drive"
UNITS = "/etc/systemd/system"
MARK = ".statecraft-backup.json"
APP = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
UUID = re.compile(r"^[A-Za-z0-9-]{4,40}$")
FOLDER = re.compile(r"^statecraft-backups-[a-z0-9]{3,16}$")
# Formats this program mounts, with the name the system knows each by.
FORMATS = {"exfat": "exfat", "vfat": "vfat", "ntfs": "ntfs3", "ext4": "ext4", "ext3": "ext3", "ext2": "ext2", "xfs": "xfs", "btrfs": "btrfs"}
NO_OWNERS = ("exfat", "vfat", "ntfs")
# A disk with a mount elsewhere belongs to the box: its system, its data or its swap.
ATTACHED = ("/media/", "/run/media/", "/mnt/", HOLD, VIEW)


def run(*args, timeout=60):
    """One program with fixed arguments. No shell."""
    p = subprocess.run(args, capture_output=True, text=True, timeout=timeout)
    return p.returncode, p.stdout, p.stderr


def lsblk():
    code, out, err = run("lsblk", "--json", "--bytes", "--output", "PATH,UUID,LABEL,FSTYPE,SIZE,TYPE,MOUNTPOINTS,MAJ:MIN")
    if code != 0:
        raise RuntimeError("lsblk: " + err.strip()[:200])
    return json.loads(out).get("blockdevices") or []


def drives(tree):
    """The partitions an owner can choose. Every part of a disk that the box itself uses is left out."""
    out = []

    def parts(node):
        found = [node]
        for child in node.get("children") or []:
            found += parts(child)
        return found

    def of_the_box(node):
        points = [m for m in (node.get("mountpoints") or []) if m]
        return any(not (m + "/").startswith(ATTACHED) for m in points) or node.get("fstype") in ("swap", "LVM2_member", "linux_raid_member", "crypto_LUKS")

    for disk in tree:
        nodes = parts(disk)
        if disk.get("type") not in ("disk", "part") or any(of_the_box(n) for n in nodes):
            continue
        for n in nodes:
            if n.get("fstype") in FORMATS and UUID.match(n.get("uuid") or ""):
                out.append({"uuid": n["uuid"], "label": (n.get("label") or "")[:60], "format": n["fstype"], "bytes": int(n.get("size") or 0),
                            "path": n["path"], "dev": n.get("maj:min") or ""})
    return out


def wish(app):
    """The wish of the owner, or None. A link, a large file and any other form are refused."""
    path = os.path.join(app, "storage", "app", "backup-drive", "wish.json")
    try:
        fd = os.open(path, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0) | getattr(os, "O_NONBLOCK", 0))
    except OSError:
        return None
    with os.fdopen(fd, "rb") as f:
        if not stat.S_ISREG(os.fstat(f.fileno()).st_mode):
            return None
        raw = f.read(4096)
    try:
        w = json.loads(raw)
        if UUID.match(w["uuid"]) and FOLDER.match(w["folder"]):
            return {"uuid": w["uuid"], "folder": w["folder"], "rest": w.get("rest") is True}
    except (ValueError, KeyError, TypeError):
        pass
    return None


def mounted(point):
    """The device number of what is mounted at a point now, or None. The last line of a point is the one on top."""
    found = None
    with open("/proc/self/mountinfo", encoding="utf-8", errors="replace") as f:
        for line in f:
            part = line.split(" ")
            if part[4].replace("\\040", " ") == point:
                found = part[2]
    return found


def mounts(*args):
    code, _, err = run("mount", *args)
    return None if code == 0 else (err.strip() or "mount ended with code %d" % code)


def let_go(lazy):
    """Takes the folder away from the app and the drive out of its place. lazy: the drive is gone already.

    Returns False when a copy is being written. Then the drive stays, and the next look tries again: an
    owner who unplugs a drive that this program calls free loses nothing."""
    flags = ["--lazy"] if lazy else []
    if mounted(VIEW + "/box") != blank() and run("umount", *flags, VIEW + "/box", timeout=600)[0] != 0:
        return False
    return mounted(HOLD) is None or run("umount", *flags, HOLD, timeout=600)[0] == 0


_blank = {}


def blank():
    """The read-only place that stands at the folder while no drive is there. Returns its device number."""
    if "dev" not in _blank:
        _blank["dev"] = None
        first = None
        with open("/proc/self/mountinfo", encoding="utf-8", errors="replace") as f:
            for line in f:
                part = line.split(" ")
                if part[4] == VIEW + "/box" and " - tmpfs " in line:
                    first = part[2]
        if first is None:
            mounts("-t", "tmpfs", "-o", "ro,size=4k,mode=0555,nosuid,nodev,noexec", "statecraft-no-drive", VIEW + "/box")
            first = mounted(VIEW + "/box")
        _blank["dev"] = first
    return _blank["dev"]


def own_folder(root, name, uuid, uid, gid, fmt):
    """Makes or takes the one folder. Returns None, or the state that says why not. Nothing else is looked at."""
    path = os.path.join(root, name)
    mark = os.path.join(path, MARK)
    try:
        there = os.lstat(path)
    except FileNotFoundError:
        there = None
    try:
        if there is None:
            os.mkdir(path, 0o700)
            with open(mark, "x", encoding="utf-8") as f:
                json.dump({"uuid": uuid, "folder": name, "made": int(time.time()), "about": "Backups of a Statecraft box. They are sealed: only the key of that box opens them."}, f)
                f.flush()
                os.fsync(f.fileno())
        elif not stat.S_ISDIR(there.st_mode):
            return "folder_taken"
        else:
            with open(mark, encoding="utf-8") as f:
                m = json.loads(f.read(4096))
            if m.get("folder") != name or m.get("uuid") != uuid:
                return "folder_taken"
        if fmt not in NO_OWNERS:
            for p in (path, mark):
                os.chown(p, uid, gid)
    except (FileNotFoundError, ValueError):
        return "folder_taken"
    except OSError as e:
        return "read_only" if e.errno in (30, 13) else "mount_failed"
    return None


def connect(drive, folder, uid, gid):
    """Mounts the drive and shows the one folder. Returns (state, detail)."""
    fmt = drive["format"]
    options = "rw,nosuid,nodev,noexec,noatime"
    if fmt in NO_OWNERS:
        options += ",uid=%d,gid=%d,umask=0077" % (uid, gid)
    problem = mounts("-t", FORMATS[fmt], "-o", options, drive["path"], HOLD)
    if problem:
        return "mount_failed", problem[-200:]
    state = own_folder(HOLD, folder, drive["uuid"], uid, gid, fmt)
    if state is None:
        problem = mounts("--bind", os.path.join(HOLD, folder), VIEW + "/box")
        if problem is None:
            return "ready", None
        state = "mount_failed"
    let_go(False)
    return state, problem[-200:] if problem else None


def once(app):
    os.makedirs(VIEW + "/box", mode=0o755, exist_ok=True)
    os.makedirs(HOLD, mode=0o700, exist_ok=True)
    os.chmod(os.path.dirname(HOLD), 0o700)
    blank()
    found = drives(lsblk())
    want = wish(app)
    owner = os.stat(os.path.join(app, "storage", "app"))
    chosen = None
    now = mounted(HOLD)
    if want is None:
        if now is not None:
            let_go(False)
    else:
        chosen = {"uuid": want["uuid"], "folder": want["folder"], "state": "absent"}
        drive = next((d for d in found if d["uuid"] == want["uuid"]), None)
        if want["rest"]:
            chosen["state"] = "resting" if now is None or let_go(False) else "letting_go"
        elif drive is None:
            if now is not None:
                let_go(True)
        else:
            shown = current(want)
            # btrfs shows a device number of its own ("0:n"), never the one of the partition. There the mark decides.
            other = now is not None and now != drive["dev"] and not now.startswith("0:")
            if now is not None and (other or not shown):
                # Another drive, or the same one after it was pulled out and came back.
                let_go(other)
                now = None
            state, detail = ("ready", None) if now is not None else connect(drive, want["folder"], owner.st_uid, owner.st_gid)
            chosen["state"] = state
            if detail:
                chosen["detail"] = detail
            if state == "ready":
                room = os.statvfs(VIEW + "/box")
                chosen["free"] = room.f_bavail * room.f_frsize
                chosen["bytes"] = room.f_blocks * room.f_frsize
    state = {"at": int(time.time()), "drives": [{k: d[k] for k in ("uuid", "label", "format", "bytes")} for d in found], "chosen": chosen}
    put(os.path.join(VIEW, "state.json"), json.dumps(state), 0o644)
    return state


def current(want):
    """True when the folder the app sees is the one the owner chose."""
    try:
        with open(os.path.join(VIEW, "box", MARK), encoding="utf-8") as f:
            m = json.loads(f.read(4096))
        return m.get("folder") == want["folder"] and m.get("uuid") == want["uuid"]
    except (OSError, ValueError):
        return False


def put(path, text, mode):
    with open(path + ".part", "w", encoding="utf-8") as f:
        f.write(text)
    os.chmod(path + ".part", mode)
    os.replace(path + ".part", path)


def units(app):
    """The text of the two system units."""
    return {
        "statecraft-backup-drive.service": "[Unit]\nDescription=Statecraft backup drive: mounts the drive the owner chose and shows one folder of it to the app\n\n"
        "[Service]\nType=oneshot\nExecStart=/usr/bin/python3 \"%s/scripts/ops/backup_drive.py\" once\n" % app,
        "statecraft-backup-drive.timer": "[Unit]\nDescription=Looks for the Statecraft backup drive each half minute\n\n"
        "[Timer]\nOnBootSec=20\nOnUnitActiveSec=30\nAccuracySec=5\n\n[Install]\nWantedBy=timers.target\n",
    }


def compose_line(text, override=False):
    """The .env text with the drive file in COMPOSE_FILE, and the services to start again.

    override: the box has a docker-compose.override.yml. Docker reads that file by itself only while
    COMPOSE_FILE is not set, so a new COMPOSE_FILE line names it too."""
    lines = text.split("\n")
    at = max((i for i, l in enumerate(lines) if l.startswith("COMPOSE_FILE=")), default=None)
    files = (lines[at].split("=", 1)[1].strip().strip("\"'") if at is not None else "") or ("docker-compose.yml:docker-compose.override.yml" if override else "docker-compose.yml")
    light = "docker-compose.light.yml" in files.split(":")
    own = "docker-compose.backup-drive-light.yml" if light else "docker-compose.backup-drive.yml"
    if own not in files.split(":"):
        files += ":" + own
    if at is None:
        if lines and lines[-1] == "":
            lines.insert(len(lines) - 1, "COMPOSE_FILE=" + files)
        else:
            lines.append("COMPOSE_FILE=" + files)
    else:
        lines[at] = "COMPOSE_FILE=" + files
    return "\n".join(lines), ["app", "worker" if light else "horizon", "scheduler"]


def install(app):
    for name, text in units(app).items():
        put(os.path.join(UNITS, name), text, 0o644)
    state = once(app)
    env = os.path.join(app, ".env")
    with open(env, encoding="utf-8", newline="") as f:
        old = f.read()
    new, services = compose_line(old, os.path.exists(os.path.join(app, "docker-compose.override.yml")))
    if new != old:
        # Written in place: the file keeps its owner, its rights and its place in the containers.
        with open(env, "r+", encoding="utf-8", newline="") as f:
            f.write(new)
            f.truncate()
    for args in (["daemon-reload"], ["enable", "--now", "statecraft-backup-drive.timer"]):
        code, _, err = run("systemctl", *args)
        if code != 0:
            raise RuntimeError("systemctl %s: %s" % (args[0], err.strip()[:200]))
    print("The drive program is set up. Attached drives it can use: %d." % len(state["drives"]))
    print("The app parts that write backups start again now, so they can see the drive.")
    p = subprocess.run(["docker", "compose", "up", "-d", "--no-deps", *services], cwd=app)
    if p.returncode != 0:
        print("They did not start again. Run in %s: docker compose up -d %s" % (app, " ".join(services)), file=sys.stderr)
        return 1
    print("Now open the Backups page and choose the drive.")
    return 0


def remove():
    run("systemctl", "disable", "--now", "statecraft-backup-drive.timer")
    let_go(False)
    for name in units(APP):
        try:
            os.unlink(os.path.join(UNITS, name))
        except FileNotFoundError:
            pass
    run("systemctl", "daemon-reload")
    try:
        os.unlink(os.path.join(VIEW, "state.json"))
    except FileNotFoundError:
        pass
    print("The drive is let go. The backups on it stay.")
    return 0


def main(argv):
    what = argv[1] if len(argv) > 1 else ""
    if what == "state":
        try:
            with open(os.path.join(VIEW, "state.json"), encoding="utf-8") as f:
                print(json.dumps(json.load(f), indent=2))
            return 0
        except OSError:
            print("The drive program is not set up on this machine.", file=sys.stderr)
            return 1
    if what not in ("install", "once", "remove"):
        print(__doc__)
        return 2
    if not hasattr(os, "geteuid") or os.geteuid() != 0:
        print("Run it with sudo on the box (Linux).", file=sys.stderr)
        return 1
    try:
        if what == "install":
            return install(APP)
        if what == "remove":
            return remove()
        once(APP)
        return 0
    except (RuntimeError, OSError, subprocess.TimeoutExpired) as e:
        print("backup drive: %s" % e, file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
