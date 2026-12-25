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

Setup flow S7.4 (W-0781, FoldersAddressTest): a start of the home file share first copies the saved
home address into .env as FOLDERS_PAGE_BIND_ADDRESS, in place, keeping the other lines, the owner
and the mode; a bad address, a stop and another profile change nothing.

  python3 scripts/ops/test_bundle_supervisor.py
"""
from __future__ import annotations

import io
import json
import os
import re
import subprocess
import sys
import tempfile
import unittest
from contextlib import redirect_stderr, redirect_stdout
from datetime import datetime
from pathlib import Path

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import bundle_supervisor as bs  # noqa: E402

# Work row W-0543: a start of the stream server writes a secret into .env of the application folder. The tests
# here never write the .env of this checkout: only StreamSecretTest calls the real step, on its own folder.
ENSURE_STREAM_SECRET = bs.ensure_stream_secret


def setUpModule():
    bs.ensure_stream_secret = lambda *a, **k: None


def tearDownModule():
    bs.ensure_stream_secret = ENSURE_STREAM_SECRET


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

    def test_the_claim_names_how_long_this_step_holds_the_request(self):
        # W-0526: a second copy of the step leaves a held program alone, so the lease is always sent.
        r = Pretend(claim=PLAN)
        bs.consume_one(runner=r)
        claim = next(c for c in r.calls if "claim" in c)
        lease = [a for a in claim if a.startswith("--lease=")]
        self.assertEqual(lease, [f"--lease={bs.claim_lease()}"])
        # The lease covers the longest request: the longest prepare step plus the compose command, each under the command limit.
        self.assertGreaterEqual(bs.claim_lease(), bs.COMMAND_SECONDS * (max(len(v) for v in bs.PREPARE.values()) + 1))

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


BRIDGE = {"id": "req-9", "program": "bridge_signal", "action": "start", "profile": "bridges",
          "services": ["bridge-signal"], "folders": ["storage/app/bridge-signal"], "prepare": "bridge_signal"}


class BridgeRunner(FakeRunner):
    """W-1118: a box where the chat server and the bridge run since a fixed time."""

    def __init__(self, started="2026-12-24T10:00:00.5Z", **kw):
        super().__init__(**kw)
        self.started = started

    def __call__(self, cmd, check=False, timeout=600):
        done = super().__call__(cmd, check, timeout)
        if cmd[:2] == ["docker", "inspect"] and "StartedAt" in " ".join(cmd):
            return subprocess.CompletedProcess(cmd, 0, stdout=f"true {self.started}\n", stderr="")
        return done


class BridgeTest(unittest.TestCase):
    """W-1118: the bridges to outside chats. The chat server and a bridge read their files only at a start."""

    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.root = bs.REPO_ROOT
        bs.REPO_ROOT = Path(self.tmp.name)
        self.conf = bs.REPO_ROOT / bs.BRIDGE_CONF / "bridges"
        self.conf.mkdir(parents=True)

    def tearDown(self):
        bs.REPO_ROOT = self.root
        self.tmp.cleanup()

    def files(self, when):
        for p in (self.conf.parent / "40-bridges.yaml", self.conf / "signal.yaml", self.conf / "signal.stamp"):
            p.write_text("x", encoding="utf-8")
            t = datetime.fromisoformat(when + "+00:00").timestamp()
            os.utime(p, (t, t))

    def test_each_setup_step_names_one_bridge_and_is_fixed_words(self):
        for name in ("whatsapp", "signal", "telegram", "discord"):
            steps = bs.PREPARE["bridge_" + name]
            self.assertEqual(steps[0], ["docker", "compose", "exec", "-T", "app", "php", "artisan", "matrix:setup", "--bridge=" + name])
            self.assertEqual(steps[1][-1], "config:cache")

    def test_new_files_start_the_chat_server_again_before_the_bridge_and_the_bridge_after(self):
        self.files("2026-12-24T11:00:00")
        runner = BridgeRunner()
        quiet(bs.carry_out, dict(BRIDGE), runner)
        cmds = runner.joined()
        order = [cmds.index("docker compose exec -T app php artisan matrix:setup --bridge=signal"),
                 cmds.index("docker compose --profile voice restart matrix"),
                 cmds.index("docker compose --profile bridges up -d bridge-signal"),
                 cmds.index("docker compose --profile bridges restart bridge-signal")]
        self.assertEqual(order, sorted(order))

    def test_old_files_start_nothing_again(self):
        self.files("2026-12-24T09:00:00")
        runner = BridgeRunner()
        quiet(bs.carry_out, dict(BRIDGE), runner)
        self.assertFalse(any(" restart " in c for c in runner.joined()))

    def test_a_chat_server_that_does_not_run_is_left_alone_and_a_stop_never_restarts(self):
        self.files("2026-12-24T11:00:00")
        for plan, runner in ((dict(BRIDGE), FakeRunner()), (dict(BRIDGE, action="stop"), BridgeRunner())):
            quiet(bs.carry_out, plan, runner)
            self.assertFalse(any(" restart " in c for c in runner.joined()))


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
        named = re.search(r"public const PREPARE = \[([^\]]*)\];", php)
        self.assertIsNotNone(named)
        self.assertLessEqual(set(re.findall(r"'([a-z_]+)'", named.group(1))), set(bs.PREPARE))
        self.assertIn("'chat_calls' => [", php)
        self.assertIn("voice", bs.ALLOWED_PROFILES)
        # Row W-1115: every profile of the app list is one this step starts and stops, the signing program too.
        profiles = set(re.findall(r"'profile' => '([a-z]+)'", php))
        self.assertIn("signing", profiles)
        self.assertLessEqual(profiles, bs.ALLOWED_PROFILES)

    def test_the_signing_program_starts_and_stops_with_its_own_profile(self):
        plan = bs.checked_plan({"profile": "signing", "services": ["signing"], "folders": ["storage/app/signing"]})
        self.assertEqual(["docker", "compose", "--profile", "signing", "up", "-d", "signing"], bs.compose_command("start", plan))
        self.assertEqual(["docker", "compose", "--profile", "signing", "stop", "signing"], bs.compose_command("stop", plan))


# Lane mapserve (W-0794): the fixed host action baseline_load.
LOAD_ID = "0b6f8c1e-2a4d-4f7e-9c3b-1d2e3f4a5b6c"


class BaselineRunner:
    """Answers baseline:host claim and status from a small table and records every command."""

    def __init__(self, claim=None, stop=False):
        self.calls: list[list[str]] = []
        self.claim = claim
        self.stop = stop

    def __call__(self, cmd, check=False, timeout=600):
        self.calls.append(list(cmd))
        out = "Stored."
        if "baseline:host" in cmd:
            step = cmd[cmd.index("baseline:host") + 1]
            if step == "claim":
                out = json.dumps(self.claim or {})
            elif step == "status":
                out = json.dumps({"stop": self.stop})
        return subprocess.CompletedProcess(cmd, 0, stdout=out, stderr="")

    def reports(self) -> list[list[str]]:
        return [c for c in self.calls if "baseline:host" in c and "report" in c]


class FakeProc:
    def __init__(self, rc_after: int | None, rc: int = 0):
        self.pid = 4242
        self.ticks = 0
        self.rc_after = rc_after
        self.rc = rc
        self.killed = False

    def poll(self):
        if self.killed:
            return -15
        self.ticks += 1
        if self.rc_after is not None and self.ticks > self.rc_after:
            return self.rc
        return None

    def wait(self):
        return self.poll()

    def terminate(self):
        self.killed = True


class Spawner:
    def __init__(self, proc):
        self.proc = proc
        self.calls = []

    def __call__(self, cmd, env):
        self.calls.append((list(cmd), dict(env)))
        return self.proc


def kill(proc):
    proc.killed = True


class BaselineLoadTest(unittest.TestCase):
    def make(self, runner, proc, live=None, found=None):
        spawn = Spawner(proc)
        clock = iter(range(0, 100000, 20))
        return bs.BaselineLoad(runner=runner, spawn=spawn, kill=kill, clock=lambda: next(clock), poll_seconds=10,
                               find_live=lambda: live, found=found or (lambda pid: proc)), spawn

    def test_the_claim_says_that_this_step_follows_no_load(self):
        runner = BaselineRunner(claim=None)
        load, _ = self.make(runner, FakeProc(rc_after=0))
        quiet(load.start)
        claim = [c for c in runner.calls if "claim" in c][0]
        self.assertEqual(claim[claim.index("baseline:host"):], ["baseline:host", "claim", "--no-load"])

    def test_a_run_left_in_loading_with_no_load_program_starts_the_load_again(self):
        # The supervisor started again: it follows no load, and no load program is alive.
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load", "reclaimed": True})
        load, spawn = self.make(runner, FakeProc(rc_after=1), live=None)
        self.assertTrue(quiet(load.start)[0])
        self.assertEqual([c for c, _ in spawn.calls], [["bash", "scripts/baseline/load_baseline.sh"]])
        quiet(load.run_to_end, lambda s: None)
        rep = runner.reports()
        self.assertEqual(len(rep), 1)
        self.assertNotIn("--failed", rep[0])

    def test_a_load_program_that_still_runs_is_followed_and_never_started_twice(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load", "reclaimed": True})
        proc = FakeProc(rc_after=2)
        seen = []
        load, spawn = self.make(runner, proc, live=777, found=lambda pid: seen.append(pid) or proc)
        self.assertTrue(quiet(load.start)[0])
        self.assertEqual(seen, [777])
        self.assertEqual(spawn.calls, [], "a second load program was started")
        self.assertTrue(load.current["found"])
        # One load at a time: no new claim while the found program runs.
        self.assertFalse(quiet(load.start)[0])
        quiet(load.run_to_end, lambda s: None)
        # Its exit code is not known, so nothing is reported. The run stays in loading.
        self.assertEqual(runner.reports(), [])
        self.assertIsNone(load.current)
        # The next pass takes the run again. No program is alive now: the load runs to read the result.
        load.find_live = lambda: None
        self.assertTrue(quiet(load.start)[0])
        self.assertEqual(len(spawn.calls), 1)

    def test_a_stop_ends_a_load_program_that_was_found(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load", "reclaimed": True}, stop=True)
        proc = FakeProc(rc_after=None)
        load, spawn = self.make(runner, proc, live=777)
        quiet(load.start)
        quiet(load.run_to_end, lambda s: None)
        self.assertTrue(proc.killed)
        self.assertEqual(spawn.calls, [])
        self.assertIn("--message=Stopped by the operator.", runner.reports()[0])

    def test_the_live_load_program_is_found_by_its_fixed_words_and_its_folder(self):
        import tempfile
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)

            def process(pid, words, cwd=None):
                (root / str(pid)).mkdir()
                (root / str(pid) / "cmdline").write_bytes("\0".join(words).encode() + b"\0")
                if cwd is not None and hasattr(os, "symlink"):
                    try:
                        os.symlink(cwd, root / str(pid) / "cwd", target_is_directory=True)
                    except OSError:
                        pass
            (root / "self").mkdir()
            process(10, ["python3", "scripts/ops/bundle_supervisor.py"], bs.REPO_ROOT)
            process(11, ["psql", "-U", "fc_user"], bs.REPO_ROOT)
            self.assertIsNone(bs.live_load_pid(root))
            process(31, ["bash", "scripts/baseline/load_baseline.sh"], bs.REPO_ROOT)
            process(30, ["bash", "scripts/baseline/load_baseline.sh"], bs.REPO_ROOT)
            self.assertEqual(bs.live_load_pid(root), 30)
            # A load of another application folder is not this box's load.
            process(5, ["bash", "scripts/baseline/load_baseline.sh"], tmp)
            if (root / "5" / "cwd").exists():
                self.assertEqual(bs.live_load_pid(root), 30)
        self.assertIsNone(bs.live_load_pid(Path("/no/such/folder")))

    def test_a_found_load_is_alive_until_its_process_ends(self):
        alive = {"v": True}
        found = bs.FoundLoad(777, alive=lambda pid: alive["v"])
        self.assertIsNone(found.poll())
        alive["v"] = False
        self.assertEqual(found.poll(), 0)
        self.assertEqual(found.wait(), 0)

    def test_the_action_is_fixed_words(self):
        self.assertEqual(bs.BASELINE_ACTIONS["baseline_load"], ["bash", "scripts/baseline/load_baseline.sh"])
        for word in bs.BASELINE_ACTIONS["baseline_load"]:
            self.assertRegex(word, r"^[A-Za-z0-9/._-]+$")

    def test_a_claim_runs_the_fixed_load_with_a_fixed_environment(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load", "cmd": "rm -rf /", "B": "/etc"})
        load, spawn = self.make(runner, FakeProc(rc_after=2))
        quiet(load.start)
        cmd, env = spawn.calls[0]
        self.assertEqual(cmd, ["bash", "scripts/baseline/load_baseline.sh"])
        self.assertEqual(env["FRESH"], "1")
        self.assertTrue(Path(env["B"]).as_posix().endswith("storage/app/baseline"))
        self.assertNotIn("/etc", env["B"])
        self.assertEqual(set(env), {"FRESH", "B", "PG_CONTAINER", "APP_CONTAINER"})
        quiet(load.run_to_end, lambda s: None)
        rep = runner.reports()
        self.assertEqual(len(rep), 1)
        self.assertIn(LOAD_ID, rep[0])
        self.assertNotIn("--failed", rep[0])

    def test_an_unknown_action_is_refused_and_nothing_runs(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load; reboot"})
        load, spawn = self.make(runner, FakeProc(rc_after=0))
        quiet(load.start)
        self.assertEqual(spawn.calls, [])
        self.assertIn("--failed", runner.reports()[0])

    def test_a_claim_with_a_bad_id_runs_nothing(self):
        runner = BaselineRunner(claim={"id": "x; reboot", "action": "baseline_load"})
        load, spawn = self.make(runner, FakeProc(rc_after=0))
        quiet(load.start)
        self.assertEqual(spawn.calls, [])
        self.assertEqual(runner.reports(), [])

    def test_a_failed_load_is_reported_failed(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load"})
        load, _ = self.make(runner, FakeProc(rc_after=1, rc=5))
        quiet(load.start)
        quiet(load.run_to_end, lambda s: None)
        rep = runner.reports()[0]
        self.assertIn("--failed", rep)
        self.assertTrue(any(a.startswith("--message=exit 5") for a in rep))

    def test_a_stop_ends_the_program_whatever_it_does(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load"}, stop=True)
        proc = FakeProc(rc_after=None)
        load, _ = self.make(runner, proc)
        quiet(load.start)
        quiet(load.run_to_end, lambda s: None)
        self.assertTrue(proc.killed)
        self.assertTrue(any(c[-2:] == ["status", LOAD_ID] for c in runner.calls))
        rep = runner.reports()[0]
        self.assertIn("--failed", rep)
        self.assertIn("--message=Stopped by the operator.", rep)
        self.assertIsNone(load.current)

    def test_nothing_waits_and_one_load_at_a_time(self):
        runner = BaselineRunner(claim=None)
        load, spawn = self.make(runner, FakeProc(rc_after=None))
        self.assertFalse(quiet(load.start)[0])
        runner.claim = {"id": LOAD_ID, "action": "baseline_load"}
        self.assertTrue(quiet(load.start)[0])
        self.assertFalse(quiet(load.start)[0])
        self.assertEqual(len(spawn.calls), 1)

    def test_a_dry_run_claims_nothing(self):
        runner = BaselineRunner(claim={"id": LOAD_ID, "action": "baseline_load"})
        load, spawn = self.make(runner, FakeProc(rc_after=0))
        _, out, _ = quiet(load.start, True)
        self.assertEqual(runner.calls, [])
        self.assertEqual(spawn.calls, [])
        self.assertIn("scripts/baseline/load_baseline.sh", out)

    def test_the_folder_must_be_under_storage_app(self):
        old = os.environ.get("CGA_BASELINE_DIR")
        try:
            # The same rule as config/cga/baseline.php; a value not taken is named on stderr.
            for bad in ("/etc", "/srv/wos/baseline", "../x", "storage/app/../../etc", "storage/app/a b", "storage/app/x;rm", "storage/app/a/b"):
                os.environ["CGA_BASELINE_DIR"] = bad
                folder, _, err = quiet(bs.baseline_folder)
                self.assertEqual(folder, "storage/app/baseline", bad)
                self.assertIn("[WARN] CGA_BASELINE_DIR", err, bad)
            os.environ["CGA_BASELINE_DIR"] = "storage/app/map-baseline"
            folder, _, err = quiet(bs.baseline_folder)
            self.assertEqual(folder, "storage/app/map-baseline")
            self.assertEqual(err, "")
        finally:
            if old is None:
                os.environ.pop("CGA_BASELINE_DIR", None)
            else:
                os.environ["CGA_BASELINE_DIR"] = old


FOLDERS = {"id": "req-f", "action": "start", "program": "file_share", "profile": "folders",
           "services": ["folders"], "folders": []}


class FoldersAddressTest(unittest.TestCase):
    def setUp(self):
        import tempfile
        self.dir = tempfile.TemporaryDirectory()
        self.root = Path(self.dir.name)
        (self.root / "storage" / "app").mkdir(parents=True)
        self.env = self.root / ".env"
        self.env.write_bytes(b"APP_NAME=Statecraft\r\nFOLDERS_GROUP_ID=33\r\n# a note\r\nLAST=1")
        self.old_root = bs.REPO_ROOT
        bs.REPO_ROOT = self.root

    def tearDown(self):
        bs.REPO_ROOT = self.old_root
        self.dir.cleanup()

    def saved(self, value):
        (self.root / bs.FOLDERS_NETWORK_FILE).write_text(json.dumps({"bind_address": value, "home_network": "192.168.1.0/24"}))

    def test_a_start_copies_the_saved_address_into_env_in_place(self):
        self.saved("192.168.1.20")
        if hasattr(os, "chmod"):
            os.chmod(self.env, 0o640)
        mode = os.stat(self.env).st_mode
        inode = os.stat(self.env).st_ino
        r = FakeRunner()
        quiet(bs.carry_out, dict(FOLDERS), runner=r)
        text = self.env.read_bytes()
        self.assertTrue(text.startswith(b"APP_NAME=Statecraft\r\nFOLDERS_GROUP_ID=33\r\n# a note\r\nLAST=1\n"))
        self.assertTrue(text.endswith(b"FOLDERS_PAGE_BIND_ADDRESS=192.168.1.20\n"))
        # Written in place: the same file, so the owner and the mode stay.
        self.assertEqual(os.stat(self.env).st_mode, mode)
        self.assertEqual(os.stat(self.env).st_ino, inode)
        # The copy is made before docker compose starts the service.
        self.assertIn(["docker", "compose", "--profile", "folders", "up", "-d", "folders"], r.calls)
        # A new address replaces the line; the same address leaves the file as it is.
        self.saved("10.0.0.7")
        quiet(bs.carry_out, dict(FOLDERS), runner=FakeRunner())
        self.assertEqual(self.env.read_bytes().count(b"FOLDERS_PAGE_BIND_ADDRESS="), 1)
        self.assertIn(b"FOLDERS_PAGE_BIND_ADDRESS=10.0.0.7\n", self.env.read_bytes())
        self.assertFalse(bs.set_env_value(self.env, bs.FOLDERS_PAGE_KEY, "10.0.0.7"))

    def test_a_bad_address_a_stop_and_another_profile_change_nothing(self):
        before = self.env.read_bytes()
        for value in ("999.1.1.1", "192.168.1.020", "192.168.1.1\nX=1", "", None, 7):
            self.saved(value)
            quiet(bs.carry_out, dict(FOLDERS), runner=FakeRunner())
            self.assertEqual(self.env.read_bytes(), before, repr(value))
        self.saved("192.168.1.20")
        quiet(bs.carry_out, {**FOLDERS, "action": "stop"}, runner=FakeRunner())
        quiet(bs.carry_out, {**FOLDERS, "action": "check"}, runner=FakeRunner())
        quiet(bs.carry_out, dict(PLAN), runner=FakeRunner())
        quiet(bs.carry_out, dict(FOLDERS), runner=FakeRunner(), dry_run=True)
        self.assertEqual(self.env.read_bytes(), before)

    def test_no_env_file_is_made(self):
        self.env.unlink()
        self.saved("192.168.1.20")
        quiet(bs.carry_out, dict(FOLDERS), runner=FakeRunner())
        self.assertFalse(self.env.exists())

    def test_compose_reads_the_page_address_after_the_env_value(self):
        compose = (self.old_root / "docker-compose.yml").read_text(encoding="utf-8")
        self.assertIn('"${FOLDERS_BIND_ADDRESS:-${FOLDERS_PAGE_BIND_ADDRESS:-127.0.0.1}}:445:445"', compose)


class StreamSecretTest(unittest.TestCase):
    """W-0543: a person who starts the stream server from the page needs no terminal and no edit of .env."""

    def setUp(self):
        import tempfile
        self.folder = tempfile.TemporaryDirectory()
        self.root = Path(self.folder.name)
        self.env = self.root / ".env"
        self.env.write_bytes(b"APP_NAME=x\nSTREAM_SERVER_SECRET=\nLAST=1")

    def tearDown(self):
        self.folder.cleanup()

    def ensure(self, action="start", runner=None, dry_run=False, **plan):
        return quiet(ENSURE_STREAM_SECRET, action, {**PLAN, **plan}, runner or FakeRunner(), dry_run, self.root)

    def held(self):
        return [ln.split("=", 1)[1] for ln in self.env.read_text().splitlines() if ln.startswith("STREAM_SERVER_SECRET=")]

    def test_a_start_makes_the_secret_once_and_never_prints_it(self):
        runner = FakeRunner()
        _, out, err = self.ensure(runner=runner)
        first = self.held()
        self.assertEqual(len(first), 1)
        self.assertRegex(first[0], r"^[0-9a-f]{48}$")
        self.assertNotIn(first[0], out + err)
        self.assertEqual(runner.joined(), [])
        self.assertIn("LAST=1", self.env.read_text())
        self.ensure()
        self.assertEqual(self.held(), first)

    def test_a_secret_the_box_has_is_kept(self):
        self.env.write_text('STREAM_SERVER_SECRET="kept"\n')
        self.ensure()
        self.assertEqual(self.held(), ['"kept"'])

    def test_other_requests_change_nothing(self):
        before = self.env.read_bytes()
        self.ensure(action="stop")
        self.ensure(action="check")
        self.ensure(profile="voice")
        self.ensure(dry_run=True)
        self.assertEqual(self.env.read_bytes(), before)
        self.env.unlink()
        self.ensure()
        self.assertFalse(self.env.exists())

    def test_a_cached_app_reads_its_settings_again(self):
        cache = self.root / "bootstrap" / "cache"
        cache.mkdir(parents=True)
        (cache / "config.php").write_text("x")
        runner = FakeRunner()
        self.ensure(runner=runner)
        self.assertEqual(runner.joined(), ["docker compose exec -T app php artisan config:cache"])


class MeetingKeyTest(unittest.TestCase):
    """W-1112: the app gets the key of the meeting point through its standard input. No output names it."""

    KEY = "sample-admin-key-for-tests"
    MEETING = {**PLAN, "profile": "meeting", "services": ["meeting"]}

    def give(self, answers, action="start", plan=None):
        """answers: what each `headscale apikeys create` returns, in order, as (code, output)."""
        calls, waits = [], []
        left = list(answers)

        def runner(cmd, check=False, timeout=0, given=None):
            calls.append((" ".join(cmd), given))
            if cmd[-1] == "key-needed":
                return subprocess.CompletedProcess(cmd, 0, "yes\n", "")
            if "apikeys" in cmd:
                code, out = left.pop(0)
                return subprocess.CompletedProcess(cmd, code, out, "")
            return subprocess.CompletedProcess(cmd, 0, "Kept.\n", "")

        try:
            _, out, err = quiet(bs.give_meeting_key, action, plan or self.MEETING, runner, waits.append, 3)
        except RuntimeError as e:
            return calls, waits, str(e)
        return calls, waits, out + err

    def test_the_key_goes_by_standard_input_and_is_never_printed(self):
        calls, waits, said = self.give([(1, ""), (0, self.KEY + "\n")])
        self.assertEqual(waits, [2])
        self.assertEqual(calls[-1], ("docker compose exec -T app php artisan node:private-network key", self.KEY))
        self.assertNotIn(self.KEY, said)
        self.assertFalse([c for c, _ in calls if self.KEY in c])

    def test_a_program_that_makes_no_key_ends_with_a_plain_word(self):
        calls, _, said = self.give([(1, self.KEY)] * 3)
        self.assertEqual(said, "the meeting point did not make a key")
        self.assertFalse([c for c, g in calls if g is not None])

    def test_other_requests_ask_for_no_key(self):
        self.assertEqual(self.give([], action="stop")[0], [])
        self.assertEqual(self.give([], plan={**PLAN, "profile": "private-net"})[0], [])
        self.assertEqual(self.give([], plan={**PLAN, "profile": "entry"})[0], [])

    def test_the_settings_are_written_before_the_program_starts(self):
        steps = [" ".join(c) for c in bs.PREPARE["meeting_files"]]
        self.assertEqual(steps, ["docker compose exec -T app php artisan node:private-network files", "docker compose --profile meeting stop meeting"])


class StreamsInTest(unittest.TestCase):
    """W-1119: the program "Streams into calls" is started and stopped from the page, with no edit of .env by hand."""

    PLAN = {"program": "streams_in", "profile": "streams-in", "services": ["stream_ingress"], "folders": []}

    def setUp(self):
        import tempfile
        self.folder = tempfile.TemporaryDirectory()
        self.root = Path(self.folder.name)
        (self.root / ".env").write_text("APP_NAME=x\nSTREAM_SERVER_SECRET=\n")
        (self.root / "bootstrap" / "cache").mkdir(parents=True)
        (self.root / "bootstrap" / "cache" / "config.php").write_text("x")

    def tearDown(self):
        self.folder.cleanup()

    def switch(self, action, runner=None, dry_run=False, **plan):
        quiet(bs.switch_streams_in, action, {**self.PLAN, **plan}, runner or FakeRunner(), dry_run, self.root)
        return (self.root / ".env").read_text()

    def test_a_start_turns_it_on_and_a_stop_turns_it_off(self):
        runner = FakeRunner()
        started = self.switch("start", runner)
        self.assertIn("\nSTREAMS_IN=on\n", started)
        self.assertIn("\nLIVEKIT_REDIS_HOST=redis_queue:6379\n", started)
        self.assertEqual(runner.joined(), ["docker compose exec -T app php artisan config:cache"])
        again = FakeRunner()
        self.switch("start", again)
        self.assertEqual(again.joined(), [])
        stopped = self.switch("stop")
        self.assertIn("\nSTREAMS_IN=\n", stopped)
        self.assertIn("\nLIVEKIT_REDIS_HOST=redis_queue:6379\n", stopped, "the telephone may use the same queue")

    def test_other_requests_change_nothing(self):
        before = (self.root / ".env").read_text()
        self.assertEqual(self.switch("check"), before)
        self.assertEqual(self.switch("start", dry_run=True), before)
        self.assertEqual(self.switch("start", profile="broadcast"), before)

    def test_the_plan_is_allowed_and_the_stream_server_gets_its_secret(self):
        plan = bs.checked_plan(self.PLAN)
        self.assertEqual(bs.compose_command("start", plan), ["docker", "compose", "--profile", "streams-in", "--profile", "voice", "--profile", "broadcast", "up", "-d", "stream_ingress"])
        quiet(ENSURE_STREAM_SECRET, "start", plan, FakeRunner(), False, self.root)
        self.assertRegex((self.root / ".env").read_text(), r"STREAM_SERVER_SECRET=[0-9a-f]{48}\n")


if __name__ == "__main__":
    unittest.main()
