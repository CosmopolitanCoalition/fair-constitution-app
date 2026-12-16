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
        self.fail = set(fail)
        self.unreachable = set(unreachable)
        self.release = release or {}
        self.lock = threading.Lock()

    def __call__(self, alias, command, stdin=b"", timeout=None):
        with self.lock:
            self.calls.append((alias, command, stdin))
        name = alias.replace("alias-", "")
        if name in self.unreachable:
            return 255, "", "ssh: Could not resolve hostname"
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


if __name__ == "__main__":
    unittest.main()
