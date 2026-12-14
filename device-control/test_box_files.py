"""python device-control/test_box_files.py

The files of a USB drive and the PIN pairing of the display box (W-0741, lane box-files). Every system
tool is faked: no drive is mounted and no radio is touched. Pins: a folder is listed in pages; a path that
leaves the mount through a link is refused; a video is streamed in ranges; a file kind outside the list is
refused; a guest reads no file; a caller off this machine reads no file; a PIN pairing shows the PIN and
completes on yes, and stops on no and on time out; a guest pairs only when the household allowed it."""
import json
import os
import queue
import shutil
import sys
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import device_control  # noqa: E402
import drive_files  # noqa: E402
import pairing  # noqa: E402
import removable  # noqa: E402
from test_removable import FakeBox  # noqa: E402

KEY = "11111111-2222-3333-4444-555555555555"
CONF = {"display_key": KEY, "page_entries": 10, "stream_max_bytes": 262144}
MANAGER = {"display": KEY, "caller": {"level": "manager"}}
GUEST = {"display": KEY, "caller": {"level": "limited", "guest_pair": False}}
VIDEO = bytes(range(256)) * 4096   # 1 MiB of known bytes


class DriveCase(unittest.TestCase):
    def setUp(self):
        self.folder = tempfile.mkdtemp()
        self.outside = tempfile.mkdtemp()
        os.makedirs(os.path.join(self.folder, "Many"))
        for i in range(25):
            with open(os.path.join(self.folder, "Many", "pic%02d.jpg" % i), "wb") as f:
                f.write(b"x")
        with open(os.path.join(self.folder, "film.mp4"), "wb") as f:
            f.write(VIDEO)
        with open(os.path.join(self.folder, "run.sh"), "w") as f:
            f.write("echo never\n")
        with open(os.path.join(self.outside, "secret.mp4"), "wb") as f:
            f.write(b"not on the drive")
        self.box = FakeBox(self.folder)
        removable.RUN = self.box
        self.roots = removable.MOUNT_ROOTS
        removable.MOUNT_ROOTS = self.roots + (self.folder,)
        self.assertEqual(removable.handle("drives", dict(MANAGER, action="mount", id="sdb1"), CONF)[0], 200)

    def tearDown(self):
        removable.RUN = removable._run
        removable.MOUNT_ROOTS = self.roots
        shutil.rmtree(self.folder, ignore_errors=True)
        shutil.rmtree(self.outside, ignore_errors=True)

    def link(self, target, name):
        try:
            os.symlink(target, os.path.join(self.folder, name))
        except (OSError, NotImplementedError):
            self.skipTest("This system cannot make a link.")


class FilesTest(DriveCase):
    def test_a_folder_is_listed_in_pages(self):
        code, out = removable.handle("drives", dict(MANAGER, action="files", id="sdb1", path="Many"), CONF)
        self.assertEqual(code, 200, out)
        self.assertEqual((len(out["entries"]), out["total"], out["more"], out["offset"]), (10, 25, True, 0))
        self.assertEqual(out["entries"][0], {"name": "pic00.jpg", "folder": False, "size": 1, "kind": "image"})
        code, out = removable.handle("drives", dict(MANAGER, action="files", id="sdb1", path="Many", offset=20), CONF)
        self.assertEqual([e["name"] for e in out["entries"]], ["pic%02d.jpg" % i for i in range(20, 25)])
        self.assertFalse(out["more"])
        # A folder is read up to the bounded number of entries, and the rest is marked as cut off.
        code, out = removable.handle("drives", dict(MANAGER, action="files", id="sdb1", path="Many"), dict(CONF, list_entries=20))
        self.assertEqual((out["total"], out["cut"]), (20, True))
        # The kinds: a program file is listed as a name only, with the kind "other".
        code, out = removable.handle("drives", dict(MANAGER, action="files", id="sdb1", path=""), CONF)
        self.assertEqual({e["name"]: e["kind"] for e in out["entries"]}, {"Many": "folder", "film.mp4": "video", "run.sh": "other"})

    def test_a_path_that_leaves_the_mount_through_a_link_is_refused(self):
        self.link(self.outside, "away")
        self.link(os.path.join(self.outside, "secret.mp4"), "secret.mp4")
        for body in (dict(MANAGER, action="files", id="sdb1", path="away"), dict(MANAGER, action="tree", id="sdb1", path="away"),
                     dict(MANAGER, action="tree", id="sdb1", path="secret.mp4")):
            self.assertEqual(removable.handle("drives", body, CONF)[0], 422, body)
        with self.assertRaises(removable.Refused) as r:
            removable.open_read(dict(MANAGER, id="sdb1", path="away/secret.mp4"), CONF, "")
        self.assertEqual(r.exception.code, 422)
        # The links do not show in the listing either, and the copy list of the whole drive leaves them out.
        code, out = removable.handle("drives", dict(MANAGER, action="files", id="sdb1", path=""), CONF)
        self.assertNotIn("away", [e["name"] for e in out["entries"]])
        code, out = removable.handle("drives", dict(MANAGER, action="tree", id="sdb1", path=""), CONF)
        self.assertNotIn("secret.mp4", [f["path"] for f in out["files"]])

    def test_a_file_kind_outside_the_list_is_refused(self):
        with self.assertRaises(removable.Refused) as r:
            removable.open_read(dict(MANAGER, id="sdb1", path="run.sh"), CONF, "")
        self.assertEqual(r.exception.code, 415)
        self.assertEqual(removable.handle("drives", dict(MANAGER, action="tree", id="sdb1", path="run.sh"), CONF)[0], 415)
        code, out = removable.handle("drives", dict(MANAGER, action="tree", id="sdb1", path=""), CONF)
        self.assertEqual(code, 200)
        self.assertNotIn("run.sh", [f["path"] for f in out["files"]])
        self.assertEqual(out["bytes"], len(VIDEO) + 25)

    def test_a_guest_reads_no_file_and_lists_no_copy(self):
        with self.assertRaises(removable.Refused) as r:
            removable.open_read(dict(GUEST, id="sdb1", path="film.mp4"), CONF, "")
        self.assertEqual(r.exception.code, 403)
        self.assertEqual(removable.handle("drives", dict(GUEST, action="tree", id="sdb1", path=""), CONF)[0], 403)

    def test_the_copy_list_is_bounded(self):
        self.assertEqual(removable.handle("drives", dict(MANAGER, action="tree", id="sdb1", path=""), dict(CONF, copy_max_files=10))[0], 413)

    def test_a_range_is_parsed_and_capped(self):
        self.assertEqual(drive_files.parse_range("bytes=0-", 1000, 100), (0, 99, True))
        self.assertEqual(drive_files.parse_range("bytes=-10", 1000, 100), (990, 999, True))
        self.assertEqual(drive_files.parse_range("", 1000, 100), (0, 999, False))
        for bad in ("bytes=2000-", "bytes=5-2", "items=0-1", "bytes=-"):
            with self.assertRaises(drive_files.PathRefused, msg=bad):
                drive_files.parse_range(bad, 1000, 100)


class StreamTest(DriveCase):
    """The stream over HTTP, with the token, from this machine."""

    def setUp(self):
        super().setUp()
        self.conf = tempfile.mkdtemp()
        with open(os.path.join(self.conf, "token"), "w") as f:
            f.write("test-token-value")
        with open(os.path.join(self.conf, "settings.json"), "w") as f:
            json.dump(dict(CONF, bind="127.0.0.1"), f)
        self.old = device_control.CONF
        device_control.CONF = self.conf
        self.srv = device_control.ThreadingHTTPServer(("127.0.0.1", 0), device_control.H)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()

    def tearDown(self):
        self.srv.shutdown()
        self.srv.server_close()
        device_control.CONF = self.old
        shutil.rmtree(self.conf, ignore_errors=True)
        super().tearDown()

    def read(self, path, rng=None, token="test-token-value", body=MANAGER):
        headers = {"Content-Type": "application/json", "X-Device-Token": token}
        if rng:
            headers["Range"] = rng
        req = urllib.request.Request("http://127.0.0.1:%d/drives/read" % self.srv.server_address[1],
                                     data=json.dumps(dict(body, id="sdb1", path=path)).encode(), headers=headers, method="POST")
        try:
            with urllib.request.urlopen(req, timeout=10) as r:
                return r.status, dict(r.headers), r.read()
        except urllib.error.HTTPError as e:
            return e.code, dict(e.headers), e.read()

    def test_a_video_is_streamed_in_ranges(self):
        code, head, data = self.read("film.mp4", "bytes=100-199")
        self.assertEqual((code, head["Content-Range"], head["Content-Type"], data), (206, "bytes 100-199/%d" % len(VIDEO), "video/mp4", VIDEO[100:200]))
        # An open range gives at most the bounded number of bytes. The player asks again from where it stopped.
        code, head, data = self.read("film.mp4", "bytes=0-")
        self.assertEqual((code, len(data), head["Content-Range"]), (206, 262144, "bytes 0-262143/%d" % len(VIDEO)))
        code, head, data = self.read("film.mp4", "bytes=%d-" % (len(VIDEO) - 50))
        self.assertEqual(data, VIDEO[-50:])
        self.assertEqual(self.read("film.mp4", "bytes=%d-" % len(VIDEO))[0], 416)

    def test_the_stream_needs_the_token_the_right_and_an_allowed_kind(self):
        self.assertEqual(self.read("film.mp4", token="wrong")[0], 401)
        self.assertEqual(self.read("film.mp4", body=GUEST)[0], 403)
        self.assertEqual(self.read("film.mp4", body={"display": "other", "caller": {"level": "manager"}})[0], 403)
        self.assertEqual(self.read("run.sh")[0], 415)
        self.assertEqual(self.read("../../etc/passwd.mp4")[0], 422)

    def test_a_caller_off_this_machine_is_refused(self):
        self.assertTrue(device_control.local_peer("127.0.0.1", {}))
        with open(os.path.join(self.conf, "settings.json"), "w") as f:
            json.dump(dict(CONF, bind="172.21.0.1"), f)
        self.assertTrue(device_control.local_peer("172.21.0.5", {}))
        self.assertFalse(device_control.local_peer("192.168.1.20", {}))
        self.assertFalse(device_control.local_peer("8.8.8.8", {}))
        self.assertFalse(device_control.local_peer("not an address", {}))


# ----------------------------------------------------------------------------- pairing

class FakeOut:
    def __init__(self):
        self.q = queue.Queue()

    def read1(self, n):
        return self.q.get()


class FakeIn:
    def __init__(self, proc):
        self.proc = proc

    def write(self, b):
        self.proc.lines.append(b.decode().strip())
        self.proc.react(b.decode().strip())

    def flush(self):
        pass


class FakeAgent:
    """bluetoothctl in memory. 'script' maps an input line to the output it writes back."""

    def __init__(self, script):
        self.lines, self.script, self.ended = [], script, False
        self.stdout = FakeOut()
        self.stdin = FakeIn(self)

    def react(self, line):
        if line == "quit":
            self.ended = True
            self.stdout.q.put(b"")
        elif line in self.script:
            self.stdout.q.put(self.script[line])

    def wait(self, timeout=None):
        return 0

    def kill(self):
        self.ended = True


class PairingTest(unittest.TestCase):
    ADDR = "AA:BB:CC:DD:EE:07"

    def setUp(self):
        self.agents = []
        self.script = {}
        self.limits = dict(removable.LIMITS)

        def spawn():
            a = FakeAgent(self.script)
            self.agents.append(a)
            return a
        pairing.SPAWN = spawn
        self.box = FakeBox(tempfile.gettempdir())
        removable.RUN = self.box

    def tearDown(self):
        pairing.SPAWN = pairing._spawn
        removable.RUN = removable._run
        removable.LIMITS.clear()
        removable.LIMITS.update(self.limits)
        if pairing._CURRENT["session"] is not None:
            pairing._CURRENT["session"].stop()
            pairing._CURRENT["session"] = None

    def bt(self, body, conf=CONF):
        return removable.handle("bluetooth", body, conf)

    def until(self, session, states, seconds=5):
        end = time.time() + seconds
        while time.time() < end:
            code, out = self.bt(dict(MANAGER, action="pin_state", session=session))
            if out.get("state") in states:
                return out
            time.sleep(0.02)
        self.fail("state never reached %r" % (states,))

    def test_a_pin_pairing_shows_the_pin_and_completes_on_yes(self):
        self.script.update({"pair " + self.ADDR: b"Attempting to pair with AA:BB:CC:DD:EE:07\n\x1b[0;94m[agent]\x1b[0m Confirm passkey 482913 (yes/no): ",
                            "yes": b"[CHG] Device AA:BB:CC:DD:EE:07 Paired: yes\nPairing successful\n"})
        code, out = self.bt(dict(MANAGER, action="pin_pair", address=self.ADDR.lower()))
        self.assertEqual(code, 200, out)
        out = self.until(out["session"], ("confirm",))
        self.assertEqual((out["pin"], out["question"]), ("482913", True))
        code, out = self.bt(dict(MANAGER, action="pin_answer", session=out["session"], answer="yes"))
        self.assertEqual(code, 200, out)
        out = self.until(out["session"], ("done",))
        self.assertIsNone(out["pin"])
        agent = self.agents[0]
        self.assertEqual(agent.lines[:3], ["agent KeyboardDisplay", "default-agent", "pair " + self.ADDR])
        self.assertIn("yes", agent.lines)
        self.assertIn("trust " + self.ADDR, agent.lines)
        self.assertEqual(agent.lines[-1], "quit")

    def test_a_pin_to_type_on_the_display_goes_back_as_digits_only(self):
        self.script.update({"pair " + self.ADDR: b"[agent] Enter PIN code: ", "0000": b"Pairing successful\n"})
        code, out = self.bt(dict(MANAGER, action="pin_pair", address=self.ADDR))
        out = self.until(out["session"], ("enter",))
        self.assertEqual(self.bt(dict(MANAGER, action="pin_answer", session=out["session"], answer="00; reboot"))[0], 422)
        self.assertEqual(self.bt(dict(MANAGER, action="pin_answer", session=out["session"], answer="0000"))[0], 200)
        self.until(out["session"], ("done",))
        self.assertNotIn("00; reboot", self.agents[0].lines)

    def test_a_pin_pairing_stops_on_no(self):
        self.script.update({"pair " + self.ADDR: b"[agent] Confirm passkey 111222 (yes/no): "})
        code, out = self.bt(dict(MANAGER, action="pin_pair", address=self.ADDR))
        out = self.until(out["session"], ("confirm",))
        code, out = self.bt(dict(MANAGER, action="pin_answer", session=out["session"], answer="no"))
        self.assertEqual((code, out["state"]), (200, "refused"))
        self.assertEqual(self.agents[0].lines[-2:], ["no", "quit"])
        self.assertEqual(self.bt(dict(MANAGER, action="pin_answer", session=out["session"], answer="yes"))[0], 422)

    def test_a_pin_pairing_stops_when_its_time_ends(self):
        removable.LIMITS["pair_seconds"] = (1, 180)
        self.script.update({"pair " + self.ADDR: b"[agent] Confirm passkey 333444 (yes/no): "})
        code, out = self.bt(dict(MANAGER, action="pin_pair", address=self.ADDR), dict(CONF, pair_seconds=1))
        self.assertEqual(code, 200, out)
        out = self.until(out["session"], ("timeout",), seconds=5)
        self.assertIsNone(out["pin"])
        self.assertTrue(self.agents[0].ended)

    def test_a_guest_cannot_pair_with_a_pin_unless_the_household_allowed_it(self):
        self.assertEqual(self.bt(dict(GUEST, action="pin_pair", address=self.ADDR))[0], 403)
        self.assertEqual(self.agents, [])
        allowed = {"display": KEY, "caller": {"level": "limited", "guest_pair": True}}
        self.script.update({"pair " + self.ADDR: b"Pairing successful\n"})
        code, out = self.bt(dict(allowed, action="pin_pair", address=self.ADDR))
        self.assertEqual(code, 200, out)
        self.until(out["session"], ("done",))

    def test_an_unknown_session_is_refused(self):
        self.assertEqual(self.bt(dict(MANAGER, action="pin_state", session="0000000000000000"))[0], 404)


if __name__ == "__main__":
    unittest.main()
