"""Tests of fleet.py (W-0795, lane fleet). A fake ssh runner stands in for every box. No machine is touched.

Run from the repository:  python -m unittest scripts/ops/fleet/test_fleet.py
"""
import io
import json
import os
import shutil
import sys
import tempfile
import threading
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import fleet  # noqa: E402

OLD = "a" * 40
NEW = "b" * 40


def line(**kw):
    base = {"box": "", "from": OLD, "to": NEW, "state": "updated", "version": "v-test", "commit": NEW,
            "healthy": True, "seconds": 5, "step": "done"}
    base.update(kw)
    return json.dumps(base)


class FakeRunner:
    """Answers like box_update.sh would. A box named in `fail` rolls back when the proof switch is set."""

    def __init__(self, fail=(), unreachable=(), release=None):
        self.calls = []
        self.timeouts = []
        self.fail = set(fail)
        self.unreachable = set(unreachable)
        self.release = release or {}
        self.lock = threading.Lock()

    def __call__(self, alias, command, stdin=b"", timeout=None, on_line=None):
        with self.lock:
            self.calls.append((alias, command, stdin))
            self.timeouts.append(timeout)
        name = alias.replace("alias-", "")
        if on_line:
            on_line("progress of %s" % name)
        if name in self.unreachable:
            return 255, "", "ssh: Could not resolve hostname"
        if command == fleet.UPLOAD_COMMAND:
            return 0, "/tmp/tmp.sent%s\n" % name, ""
        if "python3 -" in command:
            return self.release_answer(name, command)
        if "--state" in command:
            return 0, "progress\n" + line(box=name, state="state", commit=OLD if name in self.fail else NEW, step="state"), ""
        if "BOX_UPDATE_FAIL_STEP=" in command:
            return 1, line(box=name, state="rolled_back", commit=OLD, step="migrate"), "The step migrate failed.\n"
        return 0, line(box=name), "Updated.\n"

    def release_answer(self, name, command):
        if command.rstrip().endswith("state"):
            status = self.release.get(name, "done")
            st = {"run_id": "r" * 32, "status": status, "steps": [{"name": "health"}],
                  "from": {"commit": OLD}, "to": {"commit": NEW}, "error": None}
            return 0, json.dumps({"code": 200, "body": {"state": st}}), ""
        return 0, json.dumps({"code": 202, "body": {"run_id": "r" * 32}}), ""


class FleetTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.list = os.path.join(self.tmp, "boxes.tsv")
        with open(self.list, "w", encoding="utf-8") as f:
            f.write("# name\talias\tfolder\tbranch\n")
            for n in ("one", "two", "three"):
                f.write("%s\talias-%s\t~/app\tmain\n" % (n, n))
        self.logs = os.path.join(self.tmp, "logs")

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def run_fleet(self, args, runner):
        out = io.StringIO()
        code = fleet.main(args + ["--boxes", self.list, "--log-dir", self.logs], runner=runner, out=out,
                          script=b"#!/bin/bash\n", sleep=lambda s: None)
        return code, out.getvalue().splitlines()

    def box_lines(self, lines):
        return [x for x in lines if x.split() and x.split()[0] in ("one", "two", "three")]

    def test_three_boxes_one_failing(self):
        runner = FakeRunner(fail={"two"})
        code, lines = self.run_fleet(["update", "--fail-box", "two", "--fail-step", "migrate"], runner)
        rows = self.box_lines(lines)
        self.assertEqual(code, 1)
        self.assertEqual(len(rows), 3)
        two = [r for r in rows if r.startswith("two")][0]
        self.assertIn("rolled_back", two)
        self.assertIn(OLD[:12], two)        # the failed box reports its former commit
        self.assertNotIn(NEW[:12], two)
        for r in rows:
            if not r.startswith("two"):
                self.assertIn("updated", r)
                self.assertIn("healthy", r)
        # the proof switch reaches only the named box
        switched = [c[0] for c in runner.calls if "BOX_UPDATE_FAIL_STEP=migrate" in c[1]]
        self.assertEqual(switched, ["alias-two"])
        # every line carries an elapsed time
        for r in rows:
            self.assertRegex(r, r"\d+\.\ds")

    def test_failed_box_json_has_former_commit(self):
        runner = FakeRunner(fail={"two"})
        code, lines = self.run_fleet(["update", "--json", "--fail-box", "two", "--fail-step", "migrate"], runner)
        rows = [json.loads(x) for x in lines if x.startswith("{")]
        two = [r for r in rows if r["box"] == "two"][0]
        self.assertEqual(two["state"], "rolled_back")
        self.assertEqual(two["commit"], OLD)
        self.assertEqual(two["from"], OLD)

    def test_all_updated_exit_zero(self):
        code, lines = self.run_fleet(["update"], FakeRunner())
        self.assertEqual(code, 0)
        self.assertEqual(len(self.box_lines(lines)), 3)

    def test_unreachable_box_does_not_stop_others(self):
        runner = FakeRunner(unreachable={"one"})
        code, lines = self.run_fleet(["update"], runner)
        rows = self.box_lines(lines)
        self.assertEqual(code, 1)
        self.assertEqual(len(rows), 3)
        self.assertIn("unreachable", [r for r in rows if r.startswith("one")][0])
        self.assertEqual(sum("updated" in r for r in rows), 2)

    def test_state_reads_each_box(self):
        runner = FakeRunner()
        code, lines = self.run_fleet(["state"], runner)
        self.assertEqual(code, 0)
        self.assertEqual(len(self.box_lines(lines)), 3)
        self.assertTrue(all("--state" in c[1] for c in runner.calls))

    def test_state_line_shows_pending_tree_and_display(self):
        # W-0795: the read-only mode of a box also gives its pending database changes, its tree and its display page.
        r = {"box": "one", "state": "state", "version": "v-test", "commit": NEW, "healthy": True, "step": "state",
             "pending": 2, "tree": "clean", "display": "/workspace/rooms"}
        text = fleet.line_for(r, 1.5)
        self.assertIn("pending 2", text)
        self.assertIn("tree clean", text)
        self.assertIn("display /workspace/rooms", text)
        self.assertIn("pending ?", fleet.line_for(dict(r, pending=-1), 1.5))
        sat = fleet.line_for(dict(r, kind="satellite", services="voice:active,device:active", pending=-1), 1.5)
        self.assertIn("helper box (voice:active,device:active)", sat)
        self.assertNotIn("pending", sat)
        # An update line and an older box script (no such fields) keep the former line.
        self.assertNotIn("pending", fleet.line_for({"box": "one", "state": "state", "commit": NEW, "healthy": True, "step": "state"}, 1.0))
        self.assertNotIn("pending", fleet.line_for(dict(r, state="updated"), 1.0))

    def test_ssh_settings_file_of_the_desk(self):
        # W-0795: the boxes of a desk can be named by address in an untracked ssh settings file.
        self.assertEqual(fleet.ssh_base(config="")[:2], ["ssh", "-o"])
        self.assertEqual(fleet.ssh_base(config="C:/desk/ssh_config")[:3], ["ssh", "-F", "C:/desk/ssh_config"])
        self.assertIn("BatchMode=yes", fleet.ssh_base(config="x"))
        with mock.patch.dict(os.environ, {"FLEET_SSH_CONFIG": "/tmp/other"}):
            self.assertEqual(fleet.ssh_base()[1:3], ["-F", "/tmp/other"])
        with mock.patch.dict(os.environ, {"FLEET_SSH_CONFIG": ""}):
            self.assertEqual(fleet.ssh_base(exists=lambda p: True)[1:3], ["-F", fleet.DEFAULT_SSH_CONFIG])
            self.assertNotIn("-F", fleet.ssh_base(exists=lambda p: False))

    def test_update_command_shape(self):
        runner = FakeRunner()
        self.run_fleet(["update", "--only", "one"], runner)
        alias, cmd, stdin = runner.calls[0]
        self.assertEqual(alias, "alias-one")
        self.assertTrue(cmd.startswith('cd "$HOME"/app && '))
        self.assertIn("--to main --box one", cmd)
        self.assertEqual(stdin, b"#!/bin/bash\n")   # the desk's script travels on standard input
        self.assertNotIn("BOX_UPDATE_FAIL_STEP", cmd)

    def test_release_mode(self):
        runner = FakeRunner(release={"two": "rolled_back"})
        code, lines = self.run_fleet(["update", "--mode", "release", "--tag", "v2027.1.0", "--poll-seconds", "0"], runner)
        rows = self.box_lines(lines)
        self.assertEqual(code, 1)
        self.assertEqual(len(rows), 3)
        self.assertIn("rolled_back", [r for r in rows if r.startswith("two")][0])
        starts = [c for c in runner.calls if "python3 - start v2027.1.0" in c[1]]
        self.assertEqual(len(starts), 3)

    def test_release_needs_tag(self):
        code, _ = self.run_fleet(["update", "--mode", "release", "--tag", "x; rm"], FakeRunner())
        self.assertEqual(code, 2)

    def test_bad_lines_are_refused(self):
        for bad in ("one\tuser@10.0.0.1\t~/app\tmain\n", "one\talias\trelative\tmain\n", "one\talias\t~/app\t--evil\n", "one\talias\t~/app\n"):
            with open(self.list, "w", encoding="utf-8") as f:
                f.write(bad)
            with self.assertRaises(fleet.BoxListError):
                fleet.read_boxes(self.list)

    def test_example_list_parses(self):
        boxes = fleet.read_boxes(os.path.join(os.path.dirname(os.path.abspath(__file__)), "boxes.example.tsv"))
        self.assertGreaterEqual(len(boxes), 1)

    def test_width_from_cores(self):
        self.assertEqual(fleet.lane_width(3, 2), 2)
        self.assertEqual(fleet.lane_width(1, None), 1)
        self.assertLessEqual(fleet.lane_width(1000, None), max(1, os.cpu_count() or 1))

    def test_fail_switch_needs_both(self):
        code, _ = self.run_fleet(["update", "--fail-box", "two"], FakeRunner())
        self.assertEqual(code, 2)

    def test_no_address_or_key_in_code(self):
        with open(fleet.__file__, encoding="utf-8") as f:
            src = f.read()
        self.assertNotRegex(src, r"\b\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3}\b")
        self.assertNotIn("-i ", src.replace("--", ""))
        self.assertNotIn("IdentityFile", src)

    def test_no_real_box_name_in_code_or_docs(self):
        here = os.path.dirname(os.path.abspath(__file__))
        for name in ("fleet.py", "README.md", "boxes.example.tsv"):
            with open(os.path.join(here, name), encoding="utf-8") as f:
                src = f.read().lower()
            for real in ("voyager", "defiant", "discovery", "vinculum", "glendora"):
                self.assertNotIn(real, src, "%s names a real box (%s)" % (name, real))

    # -- streaming ----------------------------------------------------------------------------
    def test_box_lines_stream_with_name_and_elapsed(self):
        code, lines = self.run_fleet(["update"], FakeRunner())
        streamed = [x for x in lines if x.startswith("[")]
        for n in ("one", "two", "three"):
            mine = [x for x in streamed if x.startswith("[%s " % n)]
            self.assertTrue(any("progress of %s" % n in x for x in mine), lines)
            for x in mine:
                self.assertRegex(x, r"^\[%s \d+\.\ds\] " % n)
        # the streamed lines come before the closing table
        first_table = min(i for i, x in enumerate(lines) if x.split() and x.split()[0] in ("one", "two", "three"))
        last_stream = max(i for i, x in enumerate(lines) if x.startswith("["))
        self.assertLess(last_stream, first_table)

    def test_one_box_line_prints_before_a_slow_box_ends(self):
        release = threading.Event()
        printed = threading.Event()

        class Out(io.StringIO):
            def write(self, s):
                r = super().write(s)
                if "progress of fast" in s:
                    printed.set()
                return r

        def runner(alias, command, stdin=b"", timeout=None, on_line=None):
            name = alias.replace("alias-", "")
            if name == "slow":
                # the slow box waits until the fast box's line is on the screen
                self.assertTrue(printed.wait(10), "the fast box's line did not print while the slow box ran")
                release.set()
            else:
                on_line("progress of fast")
            return 0, line(box=name), ""

        with open(self.list, "w", encoding="utf-8") as f:
            f.write("slow\talias-slow\t~/app\tmain\nfast\talias-fast\t~/app\tmain\n")
        out = Out()
        code = fleet.main(["update", "--boxes", self.list, "--log-dir", self.logs, "--width", "2"],
                          runner=runner, out=out, script=b"x", sleep=lambda s: None)
        self.assertTrue(release.is_set())
        self.assertEqual(code, 0)

    # -- time bound and keep-alive ---------------------------------------------------------------
    def test_ssh_has_keep_alive(self):
        self.assertIn("ServerAliveInterval=15", fleet.SSH_BASE)
        self.assertIn("ServerAliveCountMax=8", fleet.SSH_BASE)
        self.assertIn("BatchMode=yes", fleet.SSH_BASE)

    def test_default_timeout_reaches_every_call(self):
        old = os.environ.pop("FLEET_BOX_TIMEOUT", None)
        try:
            runner = FakeRunner()
            self.run_fleet(["update"], runner)
            self.assertEqual(set(runner.timeouts), {fleet.default_box_timeout("update")})
            runner = FakeRunner()
            self.run_fleet(["state"], runner)
            self.assertEqual(set(runner.timeouts), {fleet.default_box_timeout("state")})
            runner = FakeRunner()
            self.run_fleet(["update", "--box-timeout", "0"], runner)
            self.assertEqual(set(runner.timeouts), {None})
            os.environ["FLEET_BOX_TIMEOUT"] = "77"
            runner = FakeRunner()
            self.run_fleet(["update"], runner)
            self.assertEqual(set(runner.timeouts), {77.0})
            code, _ = self.run_fleet(["update", "--box-timeout", "-1"], FakeRunner())
            self.assertEqual(code, 2)
        finally:
            os.environ.pop("FLEET_BOX_TIMEOUT", None)
            if old is not None:
                os.environ["FLEET_BOX_TIMEOUT"] = old

    def test_default_timeout_follows_the_box_script(self):
        """The baseline is box_update.sh: its slow factor and its step limits."""
        with open(fleet.SCRIPT, encoding="utf-8") as f:
            src = f.read()
        self.assertEqual(1 + src.count("SLOW=$((SLOW + 1))"), fleet.BOX_SLOW_MAX)
        bases = {}
        for step, n in __import__("re").findall(r"limit_for (\w+) (\d+)", src):
            bases[step] = max(bases.get(step, 0), int(n))
        self.assertEqual(bases.get("migrate"), fleet.UPDATE_SCALED["migrate"])
        self.assertLessEqual(bases.get("fetch"), fleet.UPDATE_SCALED["fetch"])
        self.assertLessEqual(bases.get("packages") * 2, fleet.UPDATE_SCALED["packages"])
        self.assertLessEqual(bases.get("interface") * 2, fleet.UPDATE_SCALED["interface"])
        self.assertLessEqual(bases.get("restart") * 4, fleet.UPDATE_SCALED["restart"])
        # a full update and a full rollback on the slowest box fit in the bound
        self.assertGreater(fleet.default_box_timeout("update"), fleet.BOX_SLOW_MAX * 2 * bases["migrate"])
        self.assertLess(fleet.default_box_timeout("state"), 3600)

    def fake_ssh(self, body):
        path = os.path.join(self.tmp, "fake_ssh.py")
        with open(path, "w", encoding="utf-8") as f:
            f.write("import sys, time\n" + body)
        return [sys.executable, path]

    def test_ssh_runner_streams_before_the_end(self):
        old = fleet.SSH_BASE
        fleet.SSH_BASE = self.fake_ssh(
            "sys.stdin.read()\n"
            "sys.stderr.write('first line\\n'); sys.stderr.flush()\n"
            "time.sleep(2)\n"
            "sys.stderr.write('second line\\n'); sys.stdout.write('{\"ok\":1}\\n')\n")
        seen = []
        import time as _t
        t0 = _t.monotonic()
        try:
            rc, out, err = fleet.ssh_runner("alias", "cmd", b"script", 30, lambda s: seen.append((s, _t.monotonic() - t0)))
        finally:
            fleet.SSH_BASE = old
        self.assertEqual(rc, 0)
        self.assertEqual([s for s, _ in seen], ["first line", "second line"])
        self.assertLess(seen[0][1] + 1.0, seen[1][1])   # the first line came before the box ended
        self.assertIn('{"ok":1}', out)

    def test_ssh_runner_stops_a_stalled_box(self):
        old = fleet.SSH_BASE
        fleet.SSH_BASE = self.fake_ssh("sys.stdin.read()\ntime.sleep(60)\n")
        import time as _t
        t0 = _t.monotonic()
        try:
            rc, out, err = fleet.ssh_runner("alias", "cmd", b"", 1)
        finally:
            fleet.SSH_BASE = old
        self.assertEqual(rc, 124)
        self.assertLess(_t.monotonic() - t0, 20)
        self.assertIn("did not finish within 1s", err)
        r = fleet.from_script({"name": "one"}, rc, out, err, "update")
        self.assertEqual(r["state"], "timeout")

    # -- the interface built on the desk -----------------------------------------------------
    def make_desk(self, with_build=True):
        """A desk with git: one committed interface file, older than the build."""
        import subprocess
        desk = os.path.join(self.tmp, "desk")
        os.makedirs(os.path.join(desk, "resources", "js"), exist_ok=True)
        app = os.path.join(desk, "resources", "js", "app.js")
        with open(app, "w") as f:
            f.write("// app\n")
        with open(os.path.join(desk, ".gitignore"), "w") as f:
            f.write("public/\n")
        git = ["git", "-C", desk, "-c", "user.name=t", "-c", "user.email=t@example.invalid", "-c", "commit.gpgsign=false"]
        subprocess.run(git[:3] + ["init", "-q"], check=True)
        subprocess.run(git + ["add", "-A"], check=True)
        subprocess.run(git + ["commit", "-q", "-m", "t"], check=True)
        old = os.path.getmtime(app) - 600
        os.utime(app, (old, old))
        os.makedirs(os.path.join(desk, "public", "i18n"), exist_ok=True)
        if with_build:
            os.makedirs(os.path.join(desk, "public", "build"), exist_ok=True)
            with open(os.path.join(desk, "public", "build", "manifest.json"), "w") as f:
                f.write("{}")
        with open(os.path.join(desk, "public", "i18n", "en.json"), "w") as f:
            f.write("{}")
        return desk

    def test_interface_from_desk(self):
        import tarfile
        desk = self.make_desk()
        old = fleet.desk_commit
        fleet.desk_commit = lambda repo: NEW
        try:
            runner = FakeRunner()
            out = io.StringIO()
            code = fleet.main(["update", "--only", "one", "--interface-from-desk", "--boxes", self.list,
                               "--log-dir", self.logs], runner=runner, out=out, script=b"x",
                              sleep=lambda s: None, desk_repo=desk)
        finally:
            fleet.desk_commit = old
        self.assertEqual(code, 0)
        upload, update = runner.calls[0], runner.calls[1]
        self.assertEqual(upload[1], fleet.UPLOAD_COMMAND)
        with tarfile.open(fileobj=io.BytesIO(upload[2]), mode="r:gz") as tar:
            names = tar.getnames()
            self.assertIn("build/manifest.json", names)
            self.assertIn("i18n/en.json", names)
            self.assertEqual(tar.extractfile("fleet-build-commit").read().decode().strip(), NEW)
            self.assertTrue(all(m.uid == 0 and m.uname == "" for m in tar.getmembers()))
        self.assertIn("--build-archive /tmp/tmp.sentone", update[1])
        self.assertIn('rm -f "$t" /tmp/tmp.sentone', update[1])

    def test_interface_from_desk_needs_a_build(self):
        desk = self.make_desk(with_build=False)
        old = fleet.desk_commit
        fleet.desk_commit = lambda repo: NEW
        try:
            code = fleet.main(["update", "--interface-from-desk", "--boxes", self.list, "--log-dir", self.logs],
                              runner=FakeRunner(), out=io.StringIO(), script=b"x", desk_repo=desk)
        finally:
            fleet.desk_commit = old
        self.assertEqual(code, 2)

    def run_desk(self, desk):
        old = fleet.desk_commit
        fleet.desk_commit = lambda repo: NEW
        runner = FakeRunner()
        import contextlib
        out, err = io.StringIO(), io.StringIO()
        try:
            with contextlib.redirect_stderr(err):
                code = fleet.main(["update", "--only", "one", "--interface-from-desk", "--boxes", self.list,
                                   "--log-dir", self.logs], runner=runner, out=out, script=b"x",
                                  sleep=lambda s: None, desk_repo=desk)
        finally:
            fleet.desk_commit = old
        return code, out.getvalue() + err.getvalue(), runner

    def test_interface_from_desk_refuses_a_build_older_than_the_code(self):
        desk = self.make_desk()
        app = os.path.join(desk, "resources", "js", "app.js")
        later = os.path.getmtime(os.path.join(desk, "public", "build", "manifest.json")) + 60
        os.utime(app, (later, later))   # a checkout after the build touched the file
        code, out, runner = self.run_desk(desk)
        self.assertEqual(code, 2)
        self.assertIn("older than its interface files", out)
        self.assertEqual(runner.calls, [])

    def test_interface_from_desk_refuses_local_interface_changes(self):
        desk = self.make_desk()
        with open(os.path.join(desk, "resources", "js", "app.js"), "a") as f:
            f.write("// local change\n")
        old = os.path.getmtime(os.path.join(desk, "public", "build", "manifest.json")) - 60
        os.utime(os.path.join(desk, "resources", "js", "app.js"), (old, old))
        code, out, runner = self.run_desk(desk)
        self.assertEqual(code, 2)
        self.assertIn("local changes", out)
        with open(os.path.join(desk, "resources", "js", "new.vue"), "w") as f:
            f.write("<template/>\n")
        import subprocess
        subprocess.run(["git", "-C", desk, "checkout", "-q", "--", "resources/js/app.js"], check=True)
        os.utime(os.path.join(desk, "resources", "js", "app.js"), (old, old))
        code, out, runner = self.run_desk(desk)
        self.assertEqual(code, 2)            # a new file the build reads but the commit lacks
        self.assertIn("local changes", out)

    def test_interface_upload_failure_changes_nothing(self):
        desk = self.make_desk()

        def runner(alias, command, stdin=b"", timeout=None, on_line=None):
            if command == fleet.UPLOAD_COMMAND:
                return 1, "", "No space left on device\n"
            raise AssertionError("the update must not run when the upload failed")

        old = fleet.desk_commit
        fleet.desk_commit = lambda repo: NEW
        try:
            out = io.StringIO()
            code = fleet.main(["update", "--only", "one", "--interface-from-desk", "--boxes", self.list,
                               "--log-dir", self.logs], runner=runner, out=out, script=b"x", desk_repo=desk)
        finally:
            fleet.desk_commit = old
        self.assertEqual(code, 1)
        self.assertIn("could not be sent", out.getvalue())

    # -- the box of this machine (alias "local", box_five.ps1) ---------------------------------
    def add_local(self, folder="."):
        with open(self.list, "a", encoding="utf-8") as f:
            f.write("five\tlocal\t%s\tmain\n" % folder)

    def run_with_local(self, args, answer, rc=0):
        calls, runner, out = [], FakeRunner(), io.StringIO()

        def here(command, timeout=None, on_line=None):
            calls.append(command)
            on_line("[five 1s] docker: checking")
            return rc, "[five 1s] docker: checking\n" + answer + "\n", ""

        code = fleet.main(args + ["--boxes", self.list, "--log-dir", self.logs], runner=runner, out=out,
                          script=b"x", sleep=lambda s: None, here_runner=here)
        return code, out.getvalue(), calls, runner

    def test_local_box_is_updated_with_the_others(self):
        self.add_local()
        answer = line(box="box-five", parts="8/8", off="", sizes="current", image="current", interface="current",
                      pending=0, proof="passed")
        code, text, calls, runner = self.run_with_local(["update", "--proof"], answer)
        self.assertEqual(code, 0, text)
        self.assertEqual(len(calls), 1)
        self.assertEqual(sorted({c[0] for c in runner.calls}), ["alias-one", "alias-three", "alias-two"])
        cmd = calls[0]
        self.assertEqual(cmd[cmd.index("-File") + 1], fleet.BOX_FIVE)
        self.assertEqual(cmd[cmd.index("-Action") + 1], "update")
        self.assertEqual(cmd[cmd.index("-Folder") + 1], os.path.normpath(fleet.REPO))
        self.assertIn("-Proof", cmd)
        last = [x for x in text.splitlines() if x.startswith("five")][0]
        for want in ("updated", "healthy", "parts 8/8", "sizes current", "proof passed"):
            self.assertIn(want, last)
        self.assertIn("4 of 4 box(es) healthy", text)
        self.assertRegex(text, r"\[five \d+\.\ds\] docker: checking")   # one name and one time in front

    def test_local_box_that_is_behind_is_not_healthy(self):
        self.add_local("D:/statecraft")
        answer = line(box="five", state="state", healthy=False, parts="7/8", off="horizon", sizes="old", pending=2)
        code, text, calls, _ = self.run_with_local(["state"], answer, rc=1)
        self.assertEqual(code, 1)
        self.assertNotIn("-Proof", calls[0])
        self.assertIn(os.path.normpath("D:/statecraft"), calls[0])
        last = [x for x in text.splitlines() if x.startswith("five")][0]
        self.assertIn("NOT HEALTHY", last)
        self.assertIn("OFF: horizon", last)

    def test_local_box_usage(self):
        for args in (["update", "--proof"], ["state", "--proof"]):   # no local box in the list
            self.assertEqual(self.run_with_local(args, "{}")[0], 2)
        self.add_local()
        for args in (["state", "--proof"], ["update", "--fail-box", "five", "--fail-step", "migrate"],
                     ["update", "--mode", "release", "--tag", "v2027.1.0"]):
            code, _, calls, runner = self.run_with_local(args, "{}")
            self.assertEqual(code, 2, args)
            self.assertEqual((calls, runner.calls), ([], []))

    def test_local_folder_must_be_plain(self):
        for bad in ("~/app", "D:/a/../b", "D:/a;b", "/srv/app"):
            with open(self.list, "w", encoding="utf-8") as f:
                f.write("five\tlocal\t%s\tmain\n" % bad)
            with self.assertRaises(fleet.BoxListError, msg=bad):
                fleet.read_boxes(self.list)

    def test_local_runner_shows_the_lines_and_keeps_the_answer(self):
        code = "print('step one'); print('{\"state\": \"state\"}')"
        seen = []
        rc, out, _ = fleet.local_runner([sys.executable, "-c", code], 60, seen.append)
        self.assertEqual((rc, seen), (0, ["step one"]))
        self.assertEqual(fleet.last_json(out), {"state": "state"})


if __name__ == "__main__":
    unittest.main()
