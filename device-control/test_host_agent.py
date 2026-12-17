"""python device-control/test_host_agent.py

The owner's agent program, run on the host for the node (lane wb-agent). No real agent program starts:
the program is this Python with a short script. Pins: the call names only a mode, never a command; with no
program set nothing starts; the code mode runs the owner's own command line in the owner's folder with the
request on standard input; the ask mode runs only the program of the file with the fixed plain-answer
arguments, in an empty folder of its own; a program with no plain-answer mode is refused in the ask mode;
the time limit and the output limit stop the program; a second call while one runs gets "busy"; a folder
of the app, of the system or of keys is refused; the service route needs the token and a caller on this
machine, and box_admin writes the file the service reads."""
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
import host_agent  # noqa: E402

UPPER = "import sys; sys.stdout.write('ANSWER ' + sys.stdin.read().upper())"


class AgentCase(unittest.TestCase):
    def setUp(self):
        self.state = tempfile.mkdtemp()
        self.folder = tempfile.mkdtemp()
        self.old_state = os.environ.get("BOX_ADMIN_STATE")
        os.environ["BOX_ADMIN_STATE"] = self.state

    def tearDown(self):
        if self.old_state is None:
            os.environ.pop("BOX_ADMIN_STATE", None)
        else:
            os.environ["BOX_ADMIN_STATE"] = self.old_state
        shutil.rmtree(self.state, ignore_errors=True)
        shutil.rmtree(self.folder, ignore_errors=True)

    def set_agent(self, argv, folder=None):
        with open(os.path.join(self.state, "assistant-agent.json"), "w", encoding="utf-8") as f:
            json.dump({"argv": argv, "folder": folder or self.folder}, f)


class HandleTest(AgentCase):
    def test_nothing_starts_with_no_program_set(self):
        code, out = host_agent.handle({"mode": "code", "input": "hello", "seconds": 10, "max_bytes": 4096})
        self.assertEqual((code, out["reason"]), (409, "no-agent"))

    def test_the_call_names_a_mode_from_a_fixed_list(self):
        self.set_agent([sys.executable, "-c", UPPER])
        for bad in ({"mode": "shell", "input": "x"}, {"mode": "code", "input": ""}, {"mode": "code", "input": 5},
                    {"mode": "code", "input": "x", "seconds": "soon"}, ["code"]):
            self.assertEqual(host_agent.handle(bad)[0], 400, bad)
        # A command or a folder in the call is not read: the owner's file decides.
        code, out = host_agent.handle({"mode": "code", "input": "hi", "argv": ["rm", "-rf", "/"], "folder": "/", "seconds": 20})
        self.assertEqual(code, 200, out)
        self.assertEqual(out["output"], "ANSWER HI")

    def test_the_code_mode_runs_the_owner_command_in_the_owner_folder(self):
        self.set_agent([sys.executable, "-c", "import os, sys; sys.stdout.write(os.getcwd() + '|' + sys.stdin.read())"])
        code, out = host_agent.handle({"mode": "code", "input": "the request", "seconds": 20, "max_bytes": 4096})
        self.assertEqual(code, 200, out)
        cwd, said = out["output"].split("|")
        self.assertEqual(os.path.realpath(cwd), os.path.realpath(self.folder))
        self.assertEqual(said, "the request")
        self.assertEqual((out["started"], out["exit"], out["timed_out"], out["cut"]), (True, 0, False, False))

    def test_the_ask_mode_refuses_a_program_with_no_plain_answer_mode(self):
        self.set_agent([sys.executable, "-c", UPPER])
        code, out = host_agent.handle({"mode": "ask", "input": "what time is it", "seconds": 20})
        self.assertEqual((code, out["reason"]), (409, "ask-not-supported"))

    def test_the_ask_mode_uses_only_the_program_with_fixed_arguments(self):
        conf = {"argv": ["/home/owner/.local/bin/claude", "--dangerously-skip-permissions", "--add-dir", "/"], "folder": self.folder}
        argv, cwd, why = host_agent.plan("ask", conf)
        self.assertIsNone(why)
        self.assertEqual(argv[0], "/home/owner/.local/bin/claude")
        # The owner's own arguments are not used in the ask mode. The fixed ones are.
        self.assertNotIn("--dangerously-skip-permissions", argv)
        self.assertNotIn("--add-dir", argv)
        self.assertEqual(argv[1:], host_agent.ASK_FLAGS["claude"])
        self.assertEqual(argv[1], "-p")
        self.assertEqual(argv[argv.index("--tools") + 1], "")
        self.assertIn("--strict-mcp-config", argv)
        for tool in ("Bash", "Edit", "Write", "Read", "WebFetch"):
            self.assertIn(tool, argv[argv.index("--disallowedTools") + 1].split(","))
        # It starts in an empty folder of its own, not in the owner's folder.
        self.assertNotEqual(os.path.realpath(cwd), os.path.realpath(self.folder))
        self.assertEqual(os.listdir(cwd), [])
        # The code mode keeps the owner's own command line.
        self.assertEqual(host_agent.plan("code", conf)[0], conf["argv"])

    def test_a_program_that_is_not_installed_is_refused(self):
        self.set_agent([os.path.join(self.folder, "no-such-program")])
        self.assertEqual(host_agent.handle({"mode": "code", "input": "x"})[1]["reason"], "not-installed")

    def test_a_folder_of_the_app_or_of_keys_is_refused(self):
        self.assertIsNotNone(host_agent.folder_problem(host_agent.REPO))
        self.assertIsNotNone(host_agent.folder_problem(os.path.join(host_agent.REPO, "device-control")))
        self.assertIsNotNone(host_agent.folder_problem("relative/folder"))
        self.assertIsNotNone(host_agent.folder_problem(os.path.join(self.folder, "missing")))
        keys = os.path.join(self.folder, ".ssh")
        os.makedirs(keys)
        self.assertIsNotNone(host_agent.folder_problem(keys))
        self.assertIsNone(host_agent.folder_problem(self.folder))
        self.set_agent([sys.executable, "-c", UPPER], folder=keys)
        self.assertEqual(host_agent.handle({"mode": "code", "input": "x"})[1]["reason"], "no-folder")

    def test_a_second_call_while_one_runs_is_busy(self):
        self.set_agent([sys.executable, "-c", UPPER])
        self.assertTrue(host_agent._LOCK.acquire(blocking=False))
        try:
            code, out = host_agent.handle({"mode": "code", "input": "x", "seconds": 10})
        finally:
            host_agent._LOCK.release()
        self.assertEqual((code, out["reason"]), (429, "busy"))


class RunTest(AgentCase):
    def test_the_time_limit_stops_the_program(self):
        out = host_agent.run([sys.executable, "-c", "import time; time.sleep(30)"], self.folder, "x", 1, 4096)
        self.assertTrue(out["started"])
        self.assertTrue(out["timed_out"])

    def test_the_output_limit_stops_the_program(self):
        out = host_agent.run([sys.executable, "-c", "import sys\nwhile True: sys.stdout.write('y' * 1000); sys.stdout.flush()"], self.folder, "x", 20, 4096)
        self.assertTrue(out["cut"])
        self.assertFalse(out["timed_out"])
        self.assertEqual(len(out["output"]), 4096)

    def test_a_program_that_cannot_start_says_so(self):
        out = host_agent.run([os.path.join(self.folder, "missing")], self.folder, "x", 5, 4096)
        self.assertFalse(out["started"])
        self.assertNotEqual(out["errors"], "")

    def test_the_program_gets_a_short_environment(self):
        os.environ["DB_PASSWORD"] = "never-passed"
        try:
            env = host_agent.environment(sys.executable)
        finally:
            os.environ.pop("DB_PASSWORD", None)
        self.assertNotIn("DB_PASSWORD", env)
        self.assertTrue(env["PATH"].startswith(os.path.dirname(sys.executable)))
        self.assertIn("HOME", env)


class RouteTest(AgentCase):
    def setUp(self):
        super().setUp()
        self.conf = tempfile.mkdtemp()
        with open(os.path.join(self.conf, "token"), "w") as f:
            f.write("t0ken")
        self.old_conf = device_control.CONF
        device_control.CONF = self.conf
        self.srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), device_control.H)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        self.set_agent([sys.executable, "-c", UPPER])

    def tearDown(self):
        self.srv.shutdown()
        self.srv.server_close()
        device_control.CONF = self.old_conf
        shutil.rmtree(self.conf, ignore_errors=True)
        super().tearDown()

    def post(self, body, token="t0ken"):
        req = urllib.request.Request("http://127.0.0.1:%d/agent" % self.srv.server_address[1], data=json.dumps(body).encode(),
                                     headers={"Content-Type": "application/json", "X-Device-Token": token}, method="POST")
        try:
            with urllib.request.urlopen(req, timeout=30) as r:
                return r.status, json.loads(r.read())
        except urllib.error.HTTPError as e:
            return e.code, json.loads(e.read() or b"{}")

    def test_the_route_needs_the_token(self):
        self.assertEqual(self.post({"mode": "code", "input": "x"}, token="wrong")[0], 401)

    def test_the_route_answers_with_the_program_output(self):
        # A request longer than the 2000 bytes the other calls read still reaches the program whole.
        long = "word " * 1000
        code, out = self.post({"mode": "code", "input": long, "seconds": 20, "max_bytes": 65536})
        self.assertEqual(code, 200, out)
        self.assertEqual(out["output"], "ANSWER " + long.upper())

    def test_a_caller_off_this_machine_is_refused(self):
        old = device_control.local_peer
        device_control.local_peer = lambda peer, c: False
        try:
            code, out = self.post({"mode": "code", "input": "x"})
        finally:
            device_control.local_peer = old
        self.assertEqual((code, out["reason"]), (403, "not-local"))


class BoxAdminTest(AgentCase):
    def test_agent_set_writes_the_file_the_service_reads(self):
        import box_admin
        old = box_admin.STATE
        box_admin.STATE = self.state
        try:
            with redirect_stdout(io.StringIO()):
                self.assertEqual(box_admin.main(["assistant", "agent-set", "--folder", self.folder, sys.executable, "-c", UPPER]), 0)
            conf, why = host_agent.setting()
            self.assertIsNone(why)
            self.assertEqual(conf["argv"][1:], ["-c", UPPER])
            self.assertEqual(os.path.realpath(conf["folder"]), os.path.realpath(self.folder))
            # A folder of the app is refused and nothing is written over the file.
            with redirect_stdout(io.StringIO()):
                self.assertEqual(box_admin.main(["assistant", "agent-set", "--folder", host_agent.REPO, sys.executable]), 1)
                self.assertEqual(box_admin.main(["assistant", "agent-clear"]), 0)
            self.assertEqual(host_agent.setting()[1], "no-agent")
        finally:
            box_admin.STATE = old


if __name__ == "__main__":
    unittest.main()
