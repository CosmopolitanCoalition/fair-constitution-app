#!/usr/bin/env python3
"""Tests for bundle_supervisor.py with a pretend runner. No docker and no app are needed.

  python3 scripts/ops/test_bundle_supervisor.py
"""
import json
import os
import subprocess
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import bundle_supervisor as bs  # noqa: E402

PLAN = {"id": "r1", "action": "start", "program": "stream_server", "profile": "broadcast",
        "services": ["mediamtx"], "folders": []}


class Pretend:
    """Records every command and answers from a small table."""

    def __init__(self, claim=None, inspect_ok=True, compose_ok=True):
        self.calls = []
        self.claim = claim
        self.inspect_ok = inspect_ok
        self.compose_ok = compose_ok

    def __call__(self, cmd, check=False, timeout=600):
        self.calls.append(cmd)
        out, code = "", 0
        if cmd[:3] == ["docker", "compose", "exec"]:
            step = cmd[8] if len(cmd) > 8 else ""
            if step == "claim":
                out = json.dumps(self.claim or {})
            elif step == "list":
                out = json.dumps([{k: PLAN[k] for k in ("program", "profile", "services", "folders")}])
            else:
                out = "Stored."
        elif cmd[:2] == ["docker", "compose"]:
            code = 0 if self.compose_ok else 1
        elif cmd[:2] == ["docker", "inspect"]:
            out, code = (json.dumps({"Running": True, "Health": {"Status": "healthy"}}), 0) if self.inspect_ok else ("", 1)
        elif cmd[:2] == ["docker", "stats"]:
            out = "45.1MiB / 7.6GiB\t12"
        return subprocess.CompletedProcess(cmd, code, out, "boom" if code else "")

    def reports(self):
        return [c for c in self.calls if "report" in c]


class BundleSupervisorTest(unittest.TestCase):
    def test_start_runs_the_profile_and_reports_what_it_saw(self):
        r = Pretend(claim=PLAN)
        self.assertTrue(bs.consume_one(runner=r))
        self.assertIn(["docker", "compose", "--profile", "broadcast", "up", "-d", "mediamtx"], r.calls)
        rep = r.reports()[0]
        self.assertIn("r1", rep)
        state = json.loads(next(a for a in rep if a.startswith("--state="))[8:])
        self.assertEqual(state["services"]["mediamtx"], {"running": True, "health": "healthy", "memory": "45.1MiB / 7.6GiB", "processes": 12})
        self.assertNotIn("--failed", rep)

    def test_stop_never_removes(self):
        r = Pretend(claim={**PLAN, "action": "stop"})
        bs.consume_one(runner=r)
        compose = [c for c in r.calls if c[:2] == ["docker", "compose"] and "exec" not in c]
        self.assertEqual(compose, [["docker", "compose", "--profile", "broadcast", "stop", "mediamtx"]])
        for c in r.calls:
            self.assertNotIn("rm", c)
            self.assertNotIn("down", c)
            self.assertNotIn("-v", c)

    def test_a_profile_outside_the_allowed_set_is_refused_and_reported(self):
        r = Pretend(claim={**PLAN, "profile": "dev", "services": ["vite"]})
        bs.consume_one(runner=r)
        self.assertFalse([c for c in r.calls if c[:4] == ["docker", "compose", "--profile", "dev"]])
        self.assertIn("--failed", r.reports()[0])

    def test_a_failed_compose_is_reported_as_failed(self):
        r = Pretend(claim=PLAN, compose_ok=False)
        bs.consume_one(runner=r)
        self.assertIn("--failed", r.reports()[0])

    def test_nothing_waits(self):
        r = Pretend(claim=None)
        self.assertFalse(bs.consume_one(runner=r))
        self.assertEqual(r.reports(), [])

    def test_a_dry_run_takes_no_request(self):
        r = Pretend(claim=PLAN)
        self.assertFalse(bs.consume_one(runner=r, dry_run=True))
        self.assertFalse([c for c in r.calls if "claim" in c])

    def test_the_timer_report_skips_a_program_that_is_not_on_the_host(self):
        r = Pretend(inspect_ok=False)
        bs.report_all(runner=r)
        self.assertEqual(r.reports(), [])
        r = Pretend()
        bs.report_all(runner=r)
        self.assertIn("--program=stream_server", r.reports()[0])


if __name__ == "__main__":
    unittest.main()
