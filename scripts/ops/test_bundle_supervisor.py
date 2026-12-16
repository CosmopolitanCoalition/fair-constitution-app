#!/usr/bin/env python3
"""Tests for bundle_supervisor.py with a pretend runner. No docker and no app are needed.

Setup flow W-0771 adds the chat and calls program (the classes from PrepareTest on):
  - its start runs matrix:setup and config:cache, from fixed words, before docker compose starts
    the services
  - a prepare name the runner does not know, a profile outside the allowed set and a service name
    of an unexpected shape are refused, and nothing runs
  - a stop and a check never prepare
  - --dry-run runs nothing and reports nothing
  - a failed prepare step closes the request as failed and never prints its standard output

  python3 scripts/ops/test_bundle_supervisor.py
"""
from __future__ import annotations

import io
import json
import os
import subprocess
import sys
import unittest
from contextlib import redirect_stderr, redirect_stdout
from pathlib import Path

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


CHAT = {
    "id": "req-1",
    "action": "start",
    "program": "chat_calls",
    "profile": "voice",
    "services": ["matrix", "mas", "livekit"],
    "folders": [],
    "prepare": "matrix_setup",
}


class FakeRunner:
    """Records each command. A command that holds one of the fail words returns exit 1."""

    def __init__(self, fail_on: str | None = None, stdout: str = ""):
        self.calls: list[list[str]] = []
        self.fail_on = fail_on
        self.stdout = stdout

    def __call__(self, cmd, check=False, timeout=600):
        self.calls.append(list(cmd))
        if self.fail_on and self.fail_on in cmd:
            return subprocess.CompletedProcess(cmd, 1, stdout="SECRET-IN-STDOUT", stderr="setup failed")
        if cmd[:2] == ["docker", "inspect"]:
            return subprocess.CompletedProcess(cmd, 1, stdout="", stderr="no such container")
        return subprocess.CompletedProcess(cmd, 0, stdout=self.stdout, stderr="")

    def joined(self) -> list[str]:
        return [" ".join(c) for c in self.calls]


def quiet(fn, *args, **kwargs):
    out, err = io.StringIO(), io.StringIO()
    with redirect_stdout(out), redirect_stderr(err):
        result = fn(*args, **kwargs)
    return result, out.getvalue(), err.getvalue()


class PrepareTest(unittest.TestCase):
    def test_the_matrix_setup_step_is_fixed_words(self):
        steps = bs.PREPARE["matrix_setup"]
        self.assertEqual(steps[0], ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup"])
        self.assertEqual(steps[1], ["docker", "compose", "exec", "-T", "app", "php", "artisan", "config:cache"])
        for step in steps:
            for word in step:
                self.assertRegex(word, r"^[A-Za-z0-9:_-]+$")

    def test_a_start_prepares_then_starts(self):
        runner = FakeRunner()
        quiet(bs.carry_out, dict(CHAT), runner)
        cmds = runner.joined()
        setup = cmds.index("docker compose exec -T app php artisan matrix:setup")
        cache = cmds.index("docker compose exec -T app php artisan config:cache")
        up = cmds.index("docker compose --profile voice up -d matrix mas livekit")
        self.assertLess(setup, cache)
        self.assertLess(cache, up)
        self.assertTrue(any("node:bundle-host report req-1" in c and "--failed" not in c for c in cmds))

    def test_a_stop_and_a_check_never_prepare(self):
        for action in ("stop", "check"):
            runner = FakeRunner()
            quiet(bs.carry_out, dict(CHAT, action=action), runner)
            self.assertFalse(any("matrix:setup" in c for c in runner.joined()), action)
        self.assertEqual(bs.prepare_commands("stop", bs.checked_plan(dict(CHAT))), [])

    def test_the_plan_comes_from_the_app_list_unchanged(self):
        plan = bs.checked_plan(dict(CHAT))
        self.assertEqual(plan["prepare"], "matrix_setup")
        self.assertEqual(bs.prepare_commands("start", plan), bs.PREPARE["matrix_setup"])
        # A plan with no prepare step has none.
        plain = bs.checked_plan({"program": "call_server", "profile": "voice", "services": ["livekit"], "folders": []})
        self.assertNotIn("prepare", plain)
        self.assertEqual(bs.prepare_commands("start", plain), [])


class GuardTest(unittest.TestCase):
    def test_an_unknown_prepare_name_is_refused(self):
        for bad in ("rm -rf /", "matrix_setup; reboot", "other", "../x"):
            with self.assertRaises(ValueError):
                bs.checked_plan(dict(CHAT, prepare=bad))

    def test_a_refused_plan_runs_nothing_and_is_reported_failed(self):
        runner = FakeRunner()
        quiet(bs.carry_out, dict(CHAT, prepare="matrix_setup && reboot"), runner)
        cmds = runner.joined()
        self.assertFalse(any(c.startswith("docker compose --profile") for c in cmds))
        self.assertFalse(any("matrix:setup" in c for c in cmds))
        self.assertTrue(any("node:bundle-host report req-1" in c and "--failed" in c for c in cmds))

    def test_a_bad_profile_or_name_is_refused(self):
        with self.assertRaises(ValueError):
            bs.checked_plan(dict(CHAT, profile="dev"))
        with self.assertRaises(ValueError):
            bs.checked_plan(dict(CHAT, services=["matrix", "mas; reboot"]))
        with self.assertRaises(ValueError):
            bs.checked_plan(dict(CHAT, services=["Matrix"]))

    def test_a_failed_prepare_step_stops_the_start_and_hides_its_output(self):
        runner = FakeRunner(fail_on="matrix:setup")
        _, out, err = quiet(bs.carry_out, dict(CHAT), runner)
        cmds = runner.joined()
        self.assertFalse(any(c.startswith("docker compose --profile voice up") for c in cmds))
        failed = [c for c in cmds if "--failed" in c]
        self.assertEqual(len(failed), 1)
        self.assertNotIn("SECRET-IN-STDOUT", failed[0])
        self.assertNotIn("SECRET-IN-STDOUT", out + err)


class DryRunTest(unittest.TestCase):
    def test_dry_run_carry_out_runs_nothing(self):
        runner = FakeRunner()
        _, out, _ = quiet(bs.carry_out, dict(CHAT), runner, True)
        cmds = runner.joined()
        # Only the read-only container inspection runs; no prepare, no compose, no report.
        self.assertFalse(any("matrix:setup" in c or "config:cache" in c for c in cmds))
        self.assertFalse(any(c.startswith("docker compose --profile") for c in cmds))
        self.assertFalse(any("node:bundle-host" in c for c in cmds))
        self.assertIn("[dry-run] would run: docker compose exec -T app php artisan matrix:setup", out)
        self.assertIn("[dry-run] would run: docker compose --profile voice up -d matrix mas livekit", out)

    def test_dry_run_consume_claims_nothing(self):
        plans = [dict(CHAT)]
        plans[0].pop("id")
        plans[0].pop("action")
        runner = FakeRunner(stdout=json.dumps(plans))
        _, out, _ = quiet(bs.consume_one, runner, True)
        cmds = runner.joined()
        self.assertEqual(cmds, ["docker compose exec -T app php artisan node:bundle-host list"])
        self.assertIn("chat_calls start first: docker compose exec -T app php artisan matrix:setup", out)
        self.assertNotIn("stop first", out)


class AllowedSetTest(unittest.TestCase):
    def test_the_app_list_stays_inside_the_allowed_sets(self):
        php = (Path(__file__).resolve().parents[2] / "app/Services/Node/BundlePrograms.php").read_text(encoding="utf-8")
        self.assertIn("public const PREPARE = ['matrix_setup'];", php)
        self.assertIn("'chat_calls' => [", php)
        self.assertIn("voice", bs.ALLOWED_PROFILES)

if __name__ == "__main__":
    unittest.main()
