"""python -m unittest scripts/ops/test_backup_drive.py   The drive program with a pretend machine: no mount runs."""
import importlib.util
import json
import os
import shutil
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location("backup_drive", os.path.join(HERE, "backup_drive.py"))
bd = importlib.util.module_from_spec(spec)
spec.loader.exec_module(bd)

BIG = {"path": "/dev/sdb1", "uuid": "1234-ABCD", "label": "Big", "fstype": "exfat", "size": 7 * 10 ** 12, "type": "part", "mountpoints": [None], "maj:min": "8:17"}
SYSTEM = {"path": "/dev/sda", "type": "disk", "mountpoints": [None], "children": [
    {"path": "/dev/sda1", "uuid": "aaaa-1111", "fstype": "ext4", "size": 10, "type": "part", "mountpoints": ["/"], "maj:min": "8:1"},
    {"path": "/dev/sda2", "uuid": "bbbb-2222", "fstype": "ext4", "size": 10, "type": "part", "mountpoints": [None], "maj:min": "8:2"}]}


class Machine:
    """Mounts as a table: point -> list of (device, folder behind it)."""

    def __init__(self, top):
        self.top, self.table, self.calls, self.busy, self.dev = top, {}, [], False, "8:17"
        self.disk = os.path.join(top, "keep", "disk")
        os.makedirs(self.disk)
        self.tree = [SYSTEM, {"path": "/dev/sdb", "type": "disk", "mountpoints": [None], "children": [dict(BIG)]}]

    def run(self, *args, timeout=60):
        self.calls.append(args)
        if args[0] == "lsblk":
            return 0, json.dumps({"blockdevices": self.tree}), ""
        if args[0] == "mount":
            point = args[-1]
            dev = "0:99" if "tmpfs" in args else self.dev
            self.table.setdefault(point, []).append(dev)
            return 0, "", ""
        if args[0] == "umount":
            if self.busy and "--lazy" not in args:
                return 32, "", "target is busy"
            self.table[args[-1]].pop()
            return 0, "", ""
        return 0, "", ""

    def mounted(self, point):
        return (self.table.get(point) or [None])[-1]


class DriveTest(unittest.TestCase):
    def setUp(self):
        self.top = tempfile.mkdtemp()
        self.app = os.path.join(self.top, "app")
        os.makedirs(os.path.join(self.app, "storage", "app", "backup-drive"))
        self.saved = {k: getattr(bd, k) for k in ("VIEW", "HOLD", "run", "mounted", "blank", "ATTACHED")}
        self.m = Machine(self.top)
        bd.VIEW, bd.HOLD = os.path.join(self.top, "view"), self.m.disk
        bd.run, bd.mounted = self.m.run, self.m.mounted
        self.m.table[bd.VIEW + "/box"] = ["0:99"]
        bd.blank = lambda: "0:99"
        # The bind mount of the test: the program reads the mark through the view.
        self.seen = bd.current
        bd.current = lambda want: self.m.mounted(bd.VIEW + "/box") == self.m.dev
        self.room = getattr(os, "statvfs", None)
        os.statvfs = lambda p: type("Room", (), {"f_bavail": 5, "f_blocks": 9, "f_frsize": 100})()

    def tearDown(self):
        for k, v in self.saved.items():
            setattr(bd, k, v)
        bd.current = self.seen
        if self.room is None:
            del os.statvfs
        else:
            os.statvfs = self.room
        shutil.rmtree(self.top, ignore_errors=True)

    def want(self, **w):
        with open(os.path.join(self.app, "storage", "app", "backup-drive", "wish.json"), "w") as f:
            json.dump(w, f)

    def test_the_disk_of_the_box_is_never_offered(self):
        self.assertEqual(["1234-ABCD"], [d["uuid"] for d in bd.drives(self.m.tree)])
        used = json.loads(json.dumps(self.m.tree))
        used[1]["children"][0]["mountpoints"] = ["/srv/data"]
        self.assertEqual([], bd.drives(used))
        used[1]["children"][0]["mountpoints"] = ["/media/ann/Big"]
        self.assertEqual(1, len(bd.drives(used)))

    def test_the_drive_is_mounted_by_id_and_only_one_folder_is_made(self):
        # Private things of the owner are on the drive. The program must not list, read or change them.
        os.makedirs(os.path.join(self.m.disk, "Private"))
        with open(os.path.join(self.m.disk, "Private", "diary.txt"), "w") as f:
            f.write("mine")
        before = os.stat(os.path.join(self.m.disk, "Private", "diary.txt")).st_mtime_ns
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d")
        listed = []
        real = (os.listdir, os.scandir)
        os.listdir = lambda *a: listed.append(a) or []
        os.scandir = lambda *a: listed.append(a) or iter([])
        try:
            state = bd.once(self.app)
        finally:
            os.listdir, os.scandir = real
        self.assertEqual([], listed, "nothing on the drive is listed")
        self.assertEqual("ready", state["chosen"]["state"])
        self.assertEqual(500, state["chosen"]["free"])
        self.assertEqual({"Private", "statecraft-backups-0a1b2c3d"}, set(os.listdir(self.m.disk)))
        self.assertEqual(before, os.stat(os.path.join(self.m.disk, "Private", "diary.txt")).st_mtime_ns)
        self.assertNotIn("Private", json.dumps(state))
        first = next(c for c in self.m.calls if c[0] == "mount" and "exfat" in c)
        self.assertEqual("/dev/sdb1", first[-2])
        options = first[first.index("-o") + 1]
        for word in ("nosuid", "nodev", "noexec", "umask=0077", "uid="):
            self.assertIn(word, options)
        for c in self.m.calls:
            self.assertNotIn(c[0], ("mkfs", "fsck", "mkfs.exfat", "fsck.exfat", "rm"))
        # A second look changes nothing.
        count = len([c for c in self.m.calls if c[0] == "mount"])
        self.assertEqual("ready", bd.once(self.app)["chosen"]["state"])
        self.assertEqual(count, len([c for c in self.m.calls if c[0] == "mount"]))

    def test_a_folder_that_someone_else_made_is_refused(self):
        os.makedirs(os.path.join(self.m.disk, "statecraft-backups-0a1b2c3d"))
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d")
        self.assertEqual("folder_taken", bd.once(self.app)["chosen"]["state"])
        self.assertEqual([], os.listdir(os.path.join(self.m.disk, "statecraft-backups-0a1b2c3d")))
        self.assertIsNone(self.m.mounted(bd.HOLD))
        self.assertEqual("0:99", self.m.mounted(bd.VIEW + "/box"))

    def test_an_absent_drive_is_said_and_the_place_is_empty(self):
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d")
        self.assertEqual("ready", bd.once(self.app)["chosen"]["state"])
        self.m.tree.pop()   # it is pulled out
        state = bd.once(self.app)
        self.assertEqual("absent", state["chosen"]["state"])
        self.assertNotIn("free", state["chosen"])
        self.assertEqual("0:99", self.m.mounted(bd.VIEW + "/box"))
        self.assertIsNone(self.m.mounted(bd.HOLD))

    def test_the_owner_lets_the_drive_go(self):
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d")
        bd.once(self.app)
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d", rest=True)
        self.m.busy = True
        self.assertEqual("letting_go", bd.once(self.app)["chosen"]["state"], "a copy is being written: the drive is not free yet")
        self.m.busy = False
        self.assertEqual("resting", bd.once(self.app)["chosen"]["state"])
        self.assertIsNone(self.m.mounted(bd.HOLD))
        self.want(uuid=None)
        self.assertIsNone(bd.once(self.app)["chosen"])

    def test_a_wish_of_another_form_is_not_taken(self):
        for w in ({"uuid": "../../etc", "folder": "statecraft-backups-0a1b2c3d"}, {"uuid": "1234-ABCD", "folder": "../Private"}, {"uuid": "1234-ABCD", "folder": "Private"}, {"uuid": 5, "folder": "x"}):
            self.want(**w)
            self.assertIsNone(bd.wish(self.app), w)

    def test_only_root_reaches_the_drive(self):
        # exFAT has no owners: the mount gives its top folder to the user of the app. The folder above it is the lock.
        self.assertEqual(bd.KEEP, os.path.dirname(self.saved["HOLD"]))
        self.assertNotEqual(self.saved["VIEW"], bd.KEEP)
        os.chmod(os.path.dirname(bd.HOLD), 0o755)
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d")
        bd.once(self.app)
        if os.name == "posix":
            self.assertEqual(0o700, os.stat(os.path.dirname(bd.HOLD)).st_mode & 0o777)

    def test_a_btrfs_drive_is_not_mounted_again_at_each_look(self):
        # btrfs names a device number of its own, never the one of the partition.
        self.m.tree[1]["children"][0]["fstype"] = "btrfs"
        self.m.dev = "0:55"
        self.want(uuid="1234-ABCD", folder="statecraft-backups-0a1b2c3d")
        real = getattr(os, "chown", None)
        os.chown = lambda *a: None   # the pretend machine has no owners to give
        try:
            self.assertEqual("ready", bd.once(self.app)["chosen"]["state"])
            count = len(self.m.calls)
            self.assertEqual("ready", bd.once(self.app)["chosen"]["state"])
        finally:
            if real is None:
                del os.chown
            else:
                os.chown = real
        self.assertEqual([], [c for c in self.m.calls[count:] if c[0] in ("mount", "umount")])

    def test_the_compose_line(self):
        # A box with an override file keeps it: Docker reads it by itself only while COMPOSE_FILE is not set.
        self.assertEqual("A=b\nCOMPOSE_FILE=docker-compose.yml:docker-compose.override.yml:docker-compose.backup-drive.yml\n", bd.compose_line("A=b\n", True)[0])
        self.assertNotIn("override", bd.compose_line("COMPOSE_FILE=docker-compose.yml\n", True)[0])
        text, parts = bd.compose_line("APP_KEY=x\nCOMPOSE_FILE=docker-compose.yml:docker-compose.livekit-host.yml\n")
        self.assertIn("COMPOSE_FILE=docker-compose.yml:docker-compose.livekit-host.yml:docker-compose.backup-drive.yml\n", text)
        self.assertEqual(["app", "horizon", "scheduler"], parts)
        self.assertEqual(text, bd.compose_line(text)[0], "a second run adds nothing")
        text, parts = bd.compose_line("COMPOSE_FILE=docker-compose.light.yml\nA=b\n")
        self.assertIn("docker-compose.light.yml:docker-compose.backup-drive-light.yml\n", text)
        self.assertEqual(["app", "worker", "scheduler"], parts)
        self.assertEqual("A=b\nCOMPOSE_FILE=docker-compose.yml:docker-compose.backup-drive.yml\n", bd.compose_line("A=b\n")[0])
        for name in ("docker-compose.backup-drive.yml", "docker-compose.backup-drive-light.yml"):
            with open(os.path.join(bd.APP, name), encoding="utf-8") as f:
                self.assertEqual(3, f.read().count("- " + self.saved["VIEW"] + ":/backup-drive:rslave"))


if __name__ == "__main__":
    unittest.main()
