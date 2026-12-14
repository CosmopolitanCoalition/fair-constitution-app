"""python device-control/test_removable.py

USB drives and Bluetooth of the display box (W-0741, lane display-box). Every system tool is faked:
no drive is mounted and no radio is touched. Pins: a drive is listed, mounted read only and ejected;
a malformed drive id or device address is refused before any tool runs; a call that names another
display is refused; a call without the token is refused; a guest cannot pair unless the household
allowed it, and a guest connects only a paired speaker."""
import contextlib
import io
import json
import os
import shutil
import sys
import tempfile
import threading
import unittest
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import device_control  # noqa: E402
import removable  # noqa: E402

KEY = "11111111-2222-3333-4444-555555555555"
CONF = {"display_key": KEY}
MANAGER = {"display": KEY, "caller": {"level": "manager"}}
GUEST = {"display": KEY, "caller": {"level": "limited", "guest_pair": False}}


class Done:
    def __init__(self, stdout="", code=0):
        self.stdout, self.returncode, self.stderr = stdout, code, ""


class FakeBox:
    """Answers lsblk, udisksctl and bluetoothctl from memory, and records every argument list."""

    def __init__(self, folder):
        self.calls = []
        self.folder = folder
        self.mounted = None
        self.opts = None
        self.paired = {"AA:BB:CC:DD:EE:01": ("Kitchen speaker", "audio-card", True), "AA:BB:CC:DD:EE:02": ("Pad", "input-gaming", True),
                       "AA:BB:CC:DD:EE:03": ("New speaker", "audio-card", False)}

    def __call__(self, args, timeout=15):
        assert isinstance(args, list) and all(isinstance(a, str) for a in args), args
        self.calls.append(args)
        tool = args[0]
        if tool == "lsblk":
            part = {"name": "sdb1", "size": 8000000000, "label": "STICK", "fstype": "vfat", "rm": False, "hotplug": True,
                    "mountpoint": self.mounted, "type": "part", "tran": None, "ro": False}
            fixed = {"name": "nvme0n1", "size": 1, "type": "disk", "rm": False, "hotplug": False, "tran": "nvme",
                     "children": [{"name": "nvme0n1p1", "fstype": "ext4", "type": "part", "mountpoint": "/"}]}
            return Done(json.dumps({"blockdevices": [fixed, {"name": "sdb", "size": 8000000000, "type": "disk", "rm": True, "hotplug": True, "tran": "usb", "children": [part]}]}))
        if tool == "udisksctl":
            if args[1] == "mount":
                self.mounted = self.folder
                self.opts = args[args.index("--options") + 1]
                return Done("Mounted /dev/sdb1 at %s" % self.folder)
            if args[1] == "unmount":
                self.mounted = None
            return Done("")
        if tool == "bluetoothctl":
            if args[1] == "devices":
                return Done("".join("Device %s %s\n" % (a, v[0]) for a, v in self.paired.items()))
            if args[1] == "info":
                name, icon, paired = self.paired.get(args[2], ("?", "", False))
                return Done("Device %s\n\tName: %s\n\tIcon: %s\n\tPaired: %s\n\tTrusted: no\n\tConnected: no\n" % (args[2], name, icon, "yes" if paired else "no"))
            return Done("")
        raise AssertionError("unexpected tool %r" % tool)


class RemovableTest(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp()
        os.makedirs(os.path.join(self.folder, "Photos"))
        with open(os.path.join(self.folder, "notes.txt"), "w") as f:
            f.write("hello")
        self.box = FakeBox(self.folder)
        removable.RUN = self.box
        # The fake drive mounts in a temporary folder, so that folder stands in for /media here.
        self.roots = removable.MOUNT_ROOTS
        removable.MOUNT_ROOTS = self.roots + (self.folder,)

    def tearDown(self):
        removable.RUN = removable._run
        removable.MOUNT_ROOTS = self.roots
        shutil.rmtree(self.folder, ignore_errors=True)

    def call(self, kind, body):
        return removable.handle(kind, body, CONF)

    def test_a_drive_is_listed_mounted_read_only_and_ejected(self):
        code, out = self.call("drives", dict(MANAGER, action="list"))
        self.assertEqual(code, 200)
        self.assertEqual([d["id"] for d in out["drives"]], ["sdb1"])   # the fixed disk is not removable
        self.assertFalse(out["drives"][0]["mounted"])

        code, out = self.call("drives", dict(MANAGER, action="mount", id="sdb1"))
        self.assertEqual(code, 200, out)
        self.assertTrue(out["mounted"])
        self.assertTrue(out["read_only"])
        self.assertIn("ro", self.box.opts.split(","))
        self.assertIn("noexec", self.box.opts.split(","))
        self.assertIn(["udisksctl", "mount", "--no-user-interaction", "--block-device", "/dev/sdb1", "--options", "ro,nosuid,nodev,noexec"], self.box.calls)

        code, out = self.call("drives", dict(MANAGER, action="files", id="sdb1", path=""))
        self.assertEqual(code, 200, out)
        self.assertEqual([(e["name"], e["folder"]) for e in out["entries"]], [("Photos", True), ("notes.txt", False)])
        code, out = self.call("drives", dict(MANAGER, action="files", id="sdb1", path="../.."))
        self.assertEqual(code, 422)

        code, out = self.call("drives", dict(GUEST, action="eject", id="sdb1"))
        self.assertEqual(code, 200, out)
        self.assertTrue(out["ejected"])
        self.assertIn(["udisksctl", "unmount", "--no-user-interaction", "--block-device", "/dev/sdb1"], self.box.calls)
        self.assertIn(["udisksctl", "power-off", "--no-user-interaction", "--block-device", "/dev/sdb"], self.box.calls)

    def test_the_boxs_own_usb_disk_is_never_listed(self):
        # A box that starts from a USB disk: its root and its boot partition are mounted outside /media.
        boot = {"name": "sda", "size": 1, "type": "disk", "rm": False, "hotplug": True, "tran": "usb", "children": [
            {"name": "sda1", "fstype": "vfat", "type": "part", "mountpoint": "/boot/firmware"},
            {"name": "sda2", "fstype": "ext4", "type": "part", "mountpoint": "/"}]}
        real = self.box
        removable.RUN = lambda args, timeout=15: Done(json.dumps({"blockdevices": [boot]})) if args[0] == "lsblk" else real(args, timeout)
        code, out = self.call("drives", dict(MANAGER, action="list"))
        self.assertEqual((code, out["drives"]), (200, []))
        code, _ = self.call("drives", dict(GUEST, action="eject", id="sda1"))
        self.assertEqual(code, 404)
        self.assertFalse(any(c[0] == "udisksctl" for c in real.calls))

    def test_writing_needs_a_manager_who_asks_for_it(self):
        code, _ = self.call("drives", dict(GUEST, action="mount", id="sdb1"))
        self.assertEqual(code, 403)
        code, out = self.call("drives", dict(MANAGER, action="mount", id="sdb1", write=True))
        self.assertEqual(code, 200)
        self.assertNotIn("ro", self.box.opts.split(","))

    def test_a_malformed_drive_id_or_device_address_is_refused_before_any_tool_runs(self):
        for bad in ["sdb1; rm -rf /", "../sda", "sda1 ", "", None, 5, "dm-0"]:
            self.box.calls.clear()
            code, _ = self.call("drives", dict(MANAGER, action="mount", id=bad))
            self.assertEqual(code, 422, bad)
            self.assertEqual(self.box.calls, [], bad)
        for bad in ["AA:BB:CC:DD:EE", "AA:BB:CC:DD:EE:0G", "AA:BB:CC:DD:EE:01; reboot", "aa-bb-cc-dd-ee-01", "", None]:
            self.box.calls.clear()
            code, _ = self.call("bluetooth", dict(MANAGER, action="pair", address=bad))
            self.assertEqual(code, 422, bad)
            self.assertEqual(self.box.calls, [], bad)

    def test_a_call_for_another_display_or_with_no_level_is_refused(self):
        self.assertEqual(self.call("drives", {"display": "other", "caller": {"level": "manager"}, "action": "list"})[0], 403)
        self.assertEqual(self.call("drives", {"display": KEY, "caller": {"level": "owner"}, "action": "list"})[0], 403)
        self.assertEqual(removable.handle("drives", dict(MANAGER, action="list"), {})[0], 403)   # no display_key set
        self.assertEqual(self.box.calls, [])

    def test_a_guest_cannot_pair_unless_the_household_allowed_it(self):
        for act in ("scan", "pair", "trust"):
            code, out = self.call("bluetooth", dict(GUEST, action=act, address="AA:BB:CC:DD:EE:03"))
            self.assertEqual(code, 403, act)
        self.assertFalse(any(c[:2] == ["bluetoothctl", "pair"] for c in self.box.calls))
        allowed = {"display": KEY, "caller": {"level": "limited", "guest_pair": True}}
        code, out = self.call("bluetooth", dict(allowed, action="pair", address="aa:bb:cc:dd:ee:03"))
        self.assertEqual(code, 200, out)
        self.assertIn(["bluetoothctl", "pair", "AA:BB:CC:DD:EE:03"], self.box.calls)
        # Forgetting a device stays with a manager.
        self.assertEqual(self.call("bluetooth", dict(allowed, action="forget", address="AA:BB:CC:DD:EE:01"))[0], 403)

    def test_a_guest_connects_a_paired_speaker_and_nothing_else(self):
        code, out = self.call("bluetooth", dict(GUEST, action="connect", address="AA:BB:CC:DD:EE:01"))
        self.assertEqual(code, 200, out)
        self.assertEqual(out["kind"], "speaker")
        self.assertEqual(self.call("bluetooth", dict(GUEST, action="connect", address="AA:BB:CC:DD:EE:02"))[0], 403)   # a gamepad
        self.assertEqual(self.call("bluetooth", dict(GUEST, action="connect", address="AA:BB:CC:DD:EE:03"))[0], 403)   # not paired

    def test_the_list_gives_each_device_its_kind(self):
        code, out = self.call("bluetooth", dict(GUEST, action="list"))
        self.assertEqual(code, 200)
        self.assertEqual({d["address"]: d["kind"] for d in out["devices"]},
                         {"AA:BB:CC:DD:EE:01": "speaker", "AA:BB:CC:DD:EE:02": "gamepad", "AA:BB:CC:DD:EE:03": "speaker"})

    def test_the_scan_time_is_a_bounded_setting(self):
        removable.handle("bluetooth", dict(MANAGER, action="scan"), dict(CONF, scan_seconds=999))
        self.assertIn(["bluetoothctl", "--timeout", "60", "scan", "on"], self.box.calls)
        removable.handle("bluetooth", dict(MANAGER, action="scan"), dict(CONF, scan_seconds="x"))
        self.assertIn(["bluetoothctl", "--timeout", "10", "scan", "on"], self.box.calls)


class TokenTest(unittest.TestCase):
    """The HTTP service refuses a call that has no token or a wrong one, before any tool runs."""

    def setUp(self):
        self.conf = tempfile.mkdtemp()
        with open(os.path.join(self.conf, "token"), "w") as f:
            f.write("test-token-value")
        with open(os.path.join(self.conf, "settings.json"), "w") as f:
            json.dump(CONF, f)
        self.old = device_control.CONF
        device_control.CONF = self.conf
        self.box = FakeBox(self.conf)
        removable.RUN = self.box
        self.srv = device_control.ThreadingHTTPServer(("127.0.0.1", 0), device_control.H)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def tearDown(self):
        self.srv.shutdown()
        self.srv.server_close()
        device_control.CONF = self.old
        removable.RUN = removable._run
        shutil.rmtree(self.conf, ignore_errors=True)

    def post(self, headers):
        req = urllib.request.Request("http://127.0.0.1:%d/drives" % self.srv.server_address[1], data=json.dumps(dict(MANAGER, action="list")).encode(),
                                     headers=dict({"Content-Type": "application/json"}, **headers), method="POST")
        try:
            with urllib.request.urlopen(req, timeout=10) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read() or b"{}")

    def test_a_call_without_the_token_is_refused(self):
        self.assertEqual(self.post({})[0], 401)
        self.assertEqual(self.post({"X-Device-Token": "wrong"})[0], 401)
        self.assertEqual(self.box.calls, [])
        code, out = self.post({"X-Device-Token": "test-token-value"})
        self.assertEqual(code, 200, out)
        self.assertEqual([d["id"] for d in out["drives"]], ["sdb1"])

    # Lane sec-box (W-0659): an empty or missing token file never lets a call through.
    def test_an_empty_token_file_refuses_a_call_with_no_token(self):
        with open(os.path.join(self.conf, "token"), "w") as f:
            f.write("")
        log = io.StringIO()
        with contextlib.redirect_stdout(log):
            self.assertEqual(self.post({})[0], 401)
            self.assertEqual(self.post({"X-Device-Token": ""})[0], 401)
        self.assertEqual(self.box.calls, [])
        self.assertIn("refused: no valid token", log.getvalue())

    def test_a_missing_token_file_refuses_every_call(self):
        os.unlink(os.path.join(self.conf, "token"))
        with contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(self.post({"X-Device-Token": "test-token-value"})[0], 401)
        self.assertEqual(self.box.calls, [])

    def test_the_refusal_record_never_holds_the_token(self):
        log = io.StringIO()
        with contextlib.redirect_stdout(log):
            self.assertEqual(self.post({"X-Device-Token": "wrong-guess"})[0], 401)
        self.assertNotIn("wrong-guess", log.getvalue())
        self.assertNotIn("test-token-value", log.getvalue())


if __name__ == "__main__":
    unittest.main()
