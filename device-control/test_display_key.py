"""python device-control/test_display_key.py

The box learns which display is its own (W-0741): the id of its display key is written into the settings of the
device service at each start of the display, and the other settings stay."""
import json
import os
import shutil
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import display_key  # noqa: E402
import removable  # noqa: E402

KEY = "11111111-2222-3333-4444-555555555555"


class DisplayKey(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.dir, True)
        self.path = os.path.join(self.dir, "settings.json")

    def read(self):
        with open(self.path) as f:
            return json.load(f)

    def test_the_id_is_written_and_the_other_settings_stay(self):
        with open(self.path, "w") as f:
            json.dump({"bind": "172.21.0.1", "port": 8765, "scan_seconds": 12}, f)
        self.assertEqual(display_key.set_key(KEY, self.dir), "set")
        self.assertEqual(self.read(), {"bind": "172.21.0.1", "port": 8765, "scan_seconds": 12, "display_key": KEY})
        self.assertEqual(display_key.set_key(KEY, self.dir), "same")
        self.assertFalse(os.path.exists(self.path + ".tmp"))
        # The device service now takes a call of this display and refuses another display.
        manager = {"display": KEY, "caller": {"level": "manager"}}
        self.assertEqual(removable.check_caller(manager, self.read()), "manager")
        with self.assertRaises(removable.Refused):
            removable.check_caller(dict(manager, display="another-display"), self.read())

    def test_a_box_that_was_paired_again_takes_the_new_id(self):
        with open(self.path, "w") as f:
            json.dump({"display_key": "old-key-id"}, f)
        self.assertEqual(display_key.set_key(KEY, self.dir), "set")
        self.assertEqual(self.read()["display_key"], KEY)

    def test_with_no_settings_file_one_is_made_and_with_no_device_service_nothing_is_made(self):
        self.assertEqual(display_key.set_key(KEY, self.dir), "set")
        self.assertEqual(self.read(), {"display_key": KEY})
        absent = os.path.join(self.dir, "none")
        self.assertEqual(display_key.set_key(KEY, absent), "absent")
        self.assertFalse(os.path.exists(absent))

    def test_a_wrong_form_and_a_broken_file_change_nothing(self):
        for bad in ("", "a b", "../x", "x" * 61, '"; rm', None):
            self.assertEqual(display_key.set_key(bad, self.dir), "refused")
        self.assertFalse(os.path.exists(self.path))
        with open(self.path, "w") as f:
            f.write("{ not json")
        self.assertEqual(display_key.set_key(KEY, self.dir), "refused")
        with open(self.path) as f:
            self.assertEqual(f.read(), "{ not json")

    def test_the_box_code_is_made_once_and_only_this_account_reads_it(self):
        code = display_key.box_code(self.dir)
        self.assertRegex(code, r"^[a-f0-9]{32}$")
        self.assertEqual(display_key.box_code(self.dir), code)
        if os.name == "posix":
            self.assertEqual(os.stat(os.path.join(self.dir, "box_code")).st_mode & 0o777, 0o600)
        self.assertEqual(display_key.box_code(os.path.join(self.dir, "none")), "")
        other = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, other, True)
        self.assertEqual(display_key.box_code(other, make=False), "")
        self.assertNotEqual(display_key.box_code(other), code)

    def test_the_node_names_the_display_and_the_box_takes_it_only_with_its_own_code(self):
        self.assertEqual(display_key.claim({"code": "0" * 32, "display": KEY}, self.dir)[0], 403)   # no code on this box yet
        code = display_key.box_code(self.dir)
        for bad in ({"display": KEY}, {"code": "f" * 32, "display": KEY}, {"code": None, "display": KEY}, {"code": code[:31], "display": KEY}, "x"):
            self.assertEqual(display_key.claim(bad, self.dir)[0], 403)
        self.assertFalse(os.path.exists(self.path))
        self.assertEqual(display_key.claim({"code": code, "display": "a b"}, self.dir)[0], 422)
        self.assertEqual(display_key.claim({"code": code, "display": KEY}, self.dir), (200, {"display_key": "set"}))
        self.assertEqual(display_key.claim({"code": code, "display": KEY}, self.dir), (200, {"display_key": "same"}))
        self.assertEqual(self.read()["display_key"], KEY)

    def test_the_device_service_takes_the_claim_only_with_its_token(self):
        import threading
        import urllib.error
        import urllib.request
        import device_control
        code = display_key.box_code(self.dir)
        old_conf, old_token = device_control.CONF, device_control.token
        device_control.CONF, device_control.token = self.dir, lambda: "test-token"
        srv = device_control.ThreadingHTTPServer(("127.0.0.1", 0), device_control.H)
        threading.Thread(target=srv.serve_forever, daemon=True).start()

        def post(body, token):
            req = urllib.request.Request("http://127.0.0.1:%d/display" % srv.server_address[1], json.dumps(body).encode(),
                                         {"Content-Type": "application/json", "X-Device-Token": token})
            try:
                with urllib.request.urlopen(req, timeout=5) as r:
                    return r.status, json.loads(r.read())
            except urllib.error.HTTPError as e:
                return e.code, {}
        try:
            self.assertEqual(post({"code": code, "display": KEY}, "wrong")[0], 401)
            self.assertFalse(os.path.exists(self.path))
            self.assertEqual(post({"code": "f" * 32, "display": KEY}, "test-token")[0], 403)
            self.assertEqual(post({"code": code, "display": KEY}, "test-token"), (200, {"display_key": "set"}))
            self.assertEqual(self.read()["display_key"], KEY)
        finally:
            srv.shutdown()
            srv.server_close()
            device_control.CONF, device_control.token = old_conf, old_token

    def test_the_start_program_of_a_browser_display_carries_the_box_code(self):
        with open(os.path.join(HERE, "..", "scripts", "install-kiosk-display.sh"), encoding="utf-8") as f:
            sh = f.read()
        self.assertIn('statecraft-device/box_code"', sh)
        self.assertIn('SCREEN_URL="$SCREEN_URL&box=$box"', sh)

    def test_the_display_start_program_hands_the_id_over(self):
        with open(os.path.join(HERE, "..", "kiosk", "kiosk.sh"), encoding="utf-8") as f:
            sh = f.read()
        self.assertIn('device-control/display_key.py" "$display"', sh)
        self.assertIn('"display":"\\([A-Za-z0-9-]*\\)"', sh)
        with open(os.path.join(HERE, "..", "app", "Http", "Controllers", "Personal", "Api", "KioskTicketApiController.php"), encoding="utf-8") as f:
            self.assertIn("'display' => $keyId", f.read())


if __name__ == "__main__":
    unittest.main()
