"""python device-control/test_host_lab.py

The change lab, run on the host for the node (work row W-0553). The real box_admin.py does not run
here: BOX_ADMIN_PROGRAM names a stand-in that prints the arguments and the standard input it got.
Pins: with the bridge off nothing starts; the call names a verb from a fixed list and only values of
the fixed grammar of that verb; a command or a folder in the call is not read; the diff reaches the
program on standard input; the time limit stops the program; a second call while one runs gets
"busy"; the service route needs the token and a caller on this machine; box_admin writes the switch
the service reads and keeps the other settings of the file."""
import http.server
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
from contextlib import redirect_stdout

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
sys.path.insert(0, os.path.join(os.path.dirname(HERE), "host-admin"))

import device_control  # noqa: E402
import host_lab  # noqa: E402

ECHO = "import json, sys\nprint(json.dumps({'ok': True, 'argv': sys.argv[1:], 'stdin': sys.stdin.read()}))\n"
SLOW = "import time\ntime.sleep(30)\n"
ID = "0b6a3f0e-1c2d-4e5f-8a9b-0c1d2e3f4a5b"
HASH = "a" * 64


class LabCase(unittest.TestCase):
    def setUp(self):
        self.state = tempfile.mkdtemp()
        self.work = tempfile.mkdtemp()
        self.old = {k: os.environ.get(k) for k in ("BOX_ADMIN_STATE", "BOX_ADMIN_PROGRAM")}
        os.environ["BOX_ADMIN_STATE"] = self.state
        self.program(ECHO)

    def tearDown(self):
        for k, v in self.old.items():
            if v is None:
                os.environ.pop(k, None)
            else:
                os.environ[k] = v
        shutil.rmtree(self.state, ignore_errors=True)
        shutil.rmtree(self.work, ignore_errors=True)

    def program(self, source):
        path = os.path.join(self.work, "stand_in.py")
        with open(path, "w", encoding="utf-8") as f:
            f.write(source)
        os.environ["BOX_ADMIN_PROGRAM"] = path

    def bridge(self, on=True, more=None):
        with open(os.path.join(self.state, "lab.json"), "w", encoding="utf-8") as f:
            json.dump(dict(more or {}, bridge=on), f)

    def said(self, out):
        return json.loads(out["output"].strip().splitlines()[-1])


class HandleTest(LabCase):
    def test_nothing_starts_while_the_bridge_is_off(self):
        code, out = host_lab.handle({"verb": "tree-status"})
        self.assertEqual((code, out["reason"]), (409, "lab-off"))
        self.bridge(False)
        self.assertEqual(host_lab.handle({"verb": "tree-status"})[1]["reason"], "lab-off")
        # The word true as text is not the switch.
        self.bridge("true")
        self.assertEqual(host_lab.handle({"verb": "tree-status"})[1]["reason"], "lab-off")

    def test_each_verb_runs_with_its_checked_values(self):
        self.bridge()
        for verb, args in (("tree-status", []), ("tree-open", []), ("tree-diff", []),
                           ("tree-check", ["tests/Feature/ChangeLabTest.php", "tests/Unit/Small_Test.php"]),
                           ("tree-agent", ["--seconds", "600", "--bytes", "262144"]),
                           ("tree-apply", [ID, "--hash", HASH]), ("tree-rollback", [ID])):
            code, out = host_lab.handle({"verb": verb, "args": args, "seconds": 30, "max_bytes": 65536})
            self.assertEqual(code, 200, (verb, out))
            self.assertEqual((out["started"], out["exit"]), (True, 0), (verb, out))
            self.assertEqual(self.said(out)["argv"], ["lab", verb] + args)

    def test_a_value_outside_the_grammar_of_its_verb_is_refused(self):
        self.bridge()
        bad = (
            {"verb": "run"}, {"verb": "agent-set", "args": ["sh"]}, {"verb": "bridge-on"}, {"verb": "stage", "args": ["x"]}, ["tree-status"],
            {"verb": "tree-status", "args": ["--help"]}, {"verb": "tree-diff", "args": "x"}, {"verb": "tree-open", "args": [5]},
            {"verb": "tree-check", "args": ["tests/../.env"]}, {"verb": "tree-check", "args": ["app/Models/User.php"]},
            {"verb": "tree-check", "args": ["tests/A Test.php"]}, {"verb": "tree-check", "args": ["tests/XTest.php; rm -rf /"]},
            {"verb": "tree-check", "args": ["tests/ATest.php"] * 51},
            {"verb": "tree-agent", "args": ["--seconds", "ten", "--bytes", "4096"]}, {"verb": "tree-agent", "args": ["--seconds", "10"]},
            {"verb": "tree-apply", "args": [ID, "--hash", "abc"]}, {"verb": "tree-apply", "args": ["not-an-id", "--hash", HASH]},
            {"verb": "tree-apply", "args": [ID, HASH]}, {"verb": "tree-rollback", "args": []}, {"verb": "tree-rollback", "args": [ID, "--force"]},
            {"verb": "tree-diff", "input": 5}, {"verb": "tree-diff", "seconds": "soon"},
        )
        for body in bad:
            self.assertEqual(host_lab.handle(body)[0], 400, body)

    def test_a_command_or_a_folder_in_the_call_is_not_read(self):
        self.bridge()
        code, out = host_lab.handle({"verb": "tree-diff", "argv": ["rm", "-rf", "/"], "program": "/bin/sh", "folder": "/", "cwd": "/"})
        self.assertEqual(code, 200, out)
        self.assertEqual(self.said(out)["argv"], ["lab", "tree-diff"])

    def test_the_diff_reaches_the_program_on_standard_input(self):
        self.bridge()
        diff = "diff --git a/x b/x\n" + "+line\n" * 5000
        code, out = host_lab.handle({"verb": "tree-apply", "args": [ID, "--hash", HASH], "input": diff, "seconds": 30, "max_bytes": 1048576})
        self.assertEqual(code, 200, out)
        self.assertEqual(self.said(out)["stdin"], diff)

    def test_the_time_limit_stops_the_program(self):
        self.bridge()
        self.program(SLOW)
        code, out = host_lab.handle({"verb": "tree-status", "seconds": 1})   # raised to the smallest limit, 5 seconds
        self.assertEqual(code, 200, out)
        self.assertTrue(out["timed_out"])

    def test_a_second_call_while_one_runs_gets_busy(self):
        self.bridge()
        self.assertTrue(host_lab._LOCK.acquire(blocking=False))
        try:
            code, out = host_lab.handle({"verb": "tree-diff"})
            # The open page reads the state every few seconds. That read never waits and never holds up a step.
            seen, _ = host_lab.handle({"verb": "tree-status"})
        finally:
            host_lab._LOCK.release()
        self.assertEqual((code, out["reason"]), (429, "busy"))
        self.assertEqual(seen, 200)
        self.assertFalse(host_lab._LOCK.locked())

    def test_the_work_verbs_carry_the_id_of_the_change_request_and_only_values_of_their_grammar(self):
        """W-1111: a working copy for each change request."""
        self.bridge()
        branch = "change/builder/0b6a3f0e"
        for verb, args in (("work-status", []), ("work-open", [ID, branch]), ("work-take", [ID, branch]), ("work-diff", [ID]),
                           ("work-check", [ID, "tests/Feature/CodeWorkTest.php"]), ("work-agent", [ID, "--seconds", "600", "--bytes", "262144"]),
                           ("work-review", [ID, "--seconds", "600", "--bytes", "262144"]), ("work-progress", [ID]), ("work-stop", [ID]),
                           ("work-join", [ID, "--hash", HASH]), ("work-close", [ID])):
            code, out = host_lab.handle({"verb": verb, "args": args, "seconds": 30, "max_bytes": 65536})
            self.assertEqual(code, 200, (verb, out))
            self.assertEqual(self.said(out)["argv"], ["lab", verb] + args)
        bad = (
            {"verb": "work-open", "args": [ID]}, {"verb": "work-open", "args": [ID, "main"]}, {"verb": "work-open", "args": ["../x", branch]},
            {"verb": "work-open", "args": [ID, "change/builder/0b6a3f0e/../../x"]}, {"verb": "work-diff", "args": []}, {"verb": "work-diff", "args": [ID, "x"]},
            {"verb": "work-check", "args": [ID, "tests/../.env"]}, {"verb": "work-agent", "args": [ID, "--seconds", "ten", "--bytes", "1"]},
            {"verb": "work-join", "args": [ID, "--hash", "abc"]}, {"verb": "work-join", "args": [ID, HASH]}, {"verb": "work-status", "args": ["x"]},
            {"verb": "work-run", "args": [ID]}, {"verb": "work-close", "args": [ID, "--force"]},
        )
        for body in bad:
            self.assertEqual(host_lab.handle(body)[0], 400, body)

    def test_two_agents_work_at_one_time_and_a_deploy_runs_alone(self):
        """W-1111: a step holds its own change request only. A step that changes the live code holds the lock of the lab."""
        self.bridge()
        other = "1c7b4a1f-2d3e-4f5a-9b0c-1d2e3f4a5b6c"
        held = host_lab.take("work-agent", [ID, "--seconds", "600", "--bytes", "4096"])
        try:
            self.assertEqual(held, (ID,))
            # A second step on the same change request waits. The progress read and another change request do not.
            self.assertEqual(host_lab.handle({"verb": "work-diff", "args": [ID]})[1]["reason"], "busy")
            self.assertEqual(host_lab.handle({"verb": "work-join", "args": [ID, "--hash", HASH]})[1]["reason"], "busy")
            self.assertEqual(host_lab.handle({"verb": "work-progress", "args": [ID]})[0], 200)
            # The step that ends the run never waits for the run.
            self.assertEqual(host_lab.handle({"verb": "work-stop", "args": [ID]})[0], 200)
            self.assertEqual(host_lab.handle({"verb": "work-diff", "args": [other]})[0], 200)
            # The join of another change request does not wait for this agent.
            self.assertEqual(host_lab.handle({"verb": "work-join", "args": [other, "--hash", HASH]})[0], 200)
        finally:
            host_lab.free(held)
        deploy = host_lab.take("work-join", [ID, "--hash", HASH])
        try:
            # While the live code changes, no working copy is opened and no second deploy starts.
            self.assertEqual(host_lab.handle({"verb": "work-open", "args": [other, "change/builder/1c7b4a1f"]})[1]["reason"], "busy")
            self.assertEqual(host_lab.handle({"verb": "tree-apply", "args": [other, "--hash", HASH]})[1]["reason"], "busy")
            self.assertEqual(host_lab.handle({"verb": "work-status"})[0], 200)
        finally:
            host_lab.free(deploy)
        self.assertFalse(host_lab._LOCK.locked())
        self.assertEqual(host_lab._BUSY, set())

    def test_a_box_with_no_lab_program_says_so(self):
        self.bridge()
        os.environ["BOX_ADMIN_PROGRAM"] = os.path.join(self.work, "absent.py")
        code, out = host_lab.handle({"verb": "tree-status"})
        self.assertEqual((code, out["reason"]), (409, "no-program"))

    def test_the_real_program_is_box_admin_of_this_repository(self):
        os.environ.pop("BOX_ADMIN_PROGRAM", None)
        self.assertEqual(os.path.realpath(host_lab.program()), os.path.realpath(os.path.join(os.path.dirname(HERE), "host-admin", "box_admin.py")))
        self.assertTrue(os.path.isfile(host_lab.program()))


class RouteTest(LabCase):
    def setUp(self):
        super().setUp()
        self.conf = tempfile.mkdtemp()
        with open(os.path.join(self.conf, "token"), "w") as f:
            f.write("t0ken")
        self.old_conf = device_control.CONF
        device_control.CONF = self.conf
        self.srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), device_control.H)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        self.bridge()

    def tearDown(self):
        self.srv.shutdown()
        self.srv.server_close()
        device_control.CONF = self.old_conf
        shutil.rmtree(self.conf, ignore_errors=True)
        super().tearDown()

    def post(self, body, token="t0ken"):
        req = urllib.request.Request("http://127.0.0.1:%d/lab" % self.srv.server_address[1], data=json.dumps(body).encode(),
                                     headers={"Content-Type": "application/json", "X-Device-Token": token}, method="POST")
        try:
            with urllib.request.urlopen(req, timeout=30) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read() or b"{}")

    def test_the_route_needs_the_token(self):
        self.assertEqual(self.post({"verb": "tree-status"}, token="wrong")[0], 401)

    def test_the_route_runs_the_verb_and_carries_a_long_diff(self):
        diff = "diff --git a/x b/x\n" + "+a line of the change\n" * 3000
        code, out = self.post({"verb": "tree-apply", "args": [ID, "--hash", HASH], "input": diff, "seconds": 30, "max_bytes": 1048576})
        self.assertEqual(code, 200, out)
        said = self.said(out)
        self.assertEqual(said["argv"], ["lab", "tree-apply", ID, "--hash", HASH])
        self.assertEqual(said["stdin"], diff)

    def test_a_caller_off_this_machine_is_refused(self):
        old = device_control.local_peer
        device_control.local_peer = lambda peer, c: False
        try:
            code, out = self.post({"verb": "tree-status"})
        finally:
            device_control.local_peer = old
        self.assertEqual((code, out["reason"]), (403, "not-local"))


class BoxAdminTest(LabCase):
    def test_bridge_on_writes_the_switch_the_service_reads_and_keeps_the_other_settings(self):
        import box_admin
        old = box_admin.STATE
        box_admin.STATE = self.state
        try:
            self.bridge(False, {"php": ["php8.4"]})
            self.assertFalse(host_lab.allowed())
            with redirect_stdout(io.StringIO()) as said:
                self.assertEqual(box_admin.main(["lab", "bridge-on"]), 0)
                self.assertEqual(box_admin.main(["lab", "bridge-status"]), 0)
            self.assertIn("The lab bridge is on.", said.getvalue())
            self.assertTrue(host_lab.allowed())
            self.assertEqual(box_admin.lab_settings()["php"], ["php8.4"])
            with redirect_stdout(io.StringIO()):
                self.assertEqual(box_admin.main(["lab", "bridge-off"]), 0)
            self.assertFalse(host_lab.allowed())
            # Each change of the switch is in the log of box_admin.
            with open(os.path.join(self.state, "log.jsonl"), encoding="utf-8") as f:
                kinds = [json.loads(line)["kind"] for line in f]
            self.assertEqual(kinds, ["lab-bridge", "lab-bridge"])
        finally:
            box_admin.STATE = old


if __name__ == "__main__":
    unittest.main()
