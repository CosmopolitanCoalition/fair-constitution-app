"""python host-admin/test_box_admin.py"""
import contextlib
import io
import json
import os
import shutil
import subprocess
import sys
import unittest

import box_admin as b


class ClassifyTest(unittest.TestCase):
    def test_never(self):
        for cmd in ["cat /srv/wos/app/.env", "cat ~/.ssh/id_ed25519", "printenv", "env | grep x", "sudo rm -rf /", "rm -rf ~",
                    "mkfs.ext4 /dev/sda", "sudo visudo", "sudo useradd x", "docker exec fc_postgres pg_dump x", "swaymsg seat - cursor press button1",
                    "cat ~/.config/statecraft-voice/api_key", "ls\nrm x", "x" * 301, ""]:
            self.assertEqual(b.classify(cmd)[0], "never", cmd)

    def test_individual(self):
        for cmd in ["sudo apt update", "docker ps", "rm file", "systemctl --user restart statecraft-voice", "echo x > y", "curl http://x", "git pull"]:
            self.assertEqual(b.classify(cmd)[0], "individual", cmd)

    def test_ordinary(self):
        for cmd in ["uptime", "df -h", "free -m", "ls /srv/wos/app", "journalctl --user -n 20"]:
            self.assertEqual(b.classify(cmd)[0], "ordinary", cmd)

    def test_scrub(self):
        self.assertNotIn("hunter2", b.scrub("password=hunter2"))

    def test_lab_limits(self):
        self.assertIsNone(b.lab_rel("host-admin/box_admin.py"))
        self.assertIsNone(b.lab_rel("../x.py"))
        self.assertIsNone(b.lab_rel("voice-assistant/../routes/web.php"))
        self.assertEqual(b.lab_rel("device-control/device_control.py"), "device-control/device_control.py")


class TreeLabTest(unittest.TestCase):
    """The change lab of the website, on a throwaway git repository. The app steps run a program that does nothing."""

    def setUp(self):
        import tempfile
        self.tmp = tempfile.mkdtemp()
        self.repo = os.path.join(self.tmp, "repo")
        os.makedirs(os.path.join(self.repo, "app"))
        with open(os.path.join(self.repo, "app", "a.txt"), "w") as f:
            f.write("one\n-- a line that looks like a header\n")
        for args in (["init", "-q"], ["-c", "user.email=t@example.test", "-c", "user.name=t", "add", "-A"],
                     ["-c", "user.email=t@example.test", "-c", "user.name=t", "commit", "-q", "-m", "base"]):
            subprocess.run(["git", "-C", self.repo] + args, check=True, capture_output=True)
        self.old = (b.REPO, b.STATE)
        b.REPO, b.STATE = self.repo, os.path.join(self.tmp, "state")
        os.makedirs(b.STATE)
        with open(os.path.join(b.STATE, "lab.json"), "w") as f:
            json.dump({"app_exec": [sys.executable, "-c", "pass"]}, f)

    def tearDown(self):
        b.REPO, b.STATE = self.old
        shutil.rmtree(self.tmp, ignore_errors=True)

    def call(self, fn, *args, stdin=""):
        out = io.StringIO()
        old_in = sys.stdin
        sys.stdin = io.StringIO(stdin)
        try:
            with contextlib.redirect_stdout(out):
                code = fn(*args)
        finally:
            sys.stdin = old_in
        return code, json.loads(out.getvalue().strip().splitlines()[-1])

    def edit(self, rel, text):
        path = os.path.join(b.tree_dir(), rel)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as f:
            f.write(text)

    def test_never_paths(self):
        for p in ["app/Services/Admin/Lab/ChangeLab.php", "host-admin/box_admin.py", ".env", "config/.env.local", "app/Services/Auth/TwoFactor.php",
                  "app/Services/VoteCountingService.php", "database/schema/pgsql-schema.sql", "../x", "/etc/passwd", "app/services/admin/x.php"]:
            self.assertTrue(b.never_path(p), p)
        for p in ["app/Services/Feed/Posts.php", "resources/js/Pages/Node/Home.vue", "tests/Feature/FooTest.php"]:
            self.assertFalse(b.never_path(p), p)

    def test_patch_files_reads_headers_only(self):
        patch = "diff --git a/x.sql b/x.sql\n--- a/x.sql\n+++ b/x.sql\n@@ -1,2 +1 @@\n--- a removed comment\n+++ an added line\n"
        self.assertEqual(b.patch_files(patch), ["x.sql"])
        self.assertIsNone(b.patch_files("diff --git a/x.png b/x.png\nBinary files a/x.png and b/x.png differ\n"))
        self.assertIsNone(b.patch_files('diff --git "a/x y" "b/x y"\n'))

    def test_open_diff_apply_and_rollback(self):
        code, d = self.call(b.tree_open)
        self.assertEqual(code, 0, d)
        self.edit("app/a.txt", "two\n")
        self.edit("app/new.txt", "new\n")
        text, files, err = b.tree_diff()
        self.assertIsNone(err)
        self.assertEqual(files, ["app/a.txt", "app/new.txt"])
        # The live tree is not touched by an edit in the working copy.
        self.assertIn("one", b.read(os.path.join(self.repo, "app", "a.txt")))
        # A diff that is not the approved one is refused, and nothing changes.
        code, d = self.call(b.tree_apply, "0" * 8 + "-0000-0000-0000-" + "0" * 12, b.sha(text), stdin=text + "x")
        self.assertEqual(code, 1)
        self.assertFalse(os.path.exists(os.path.join(self.repo, "app", "new.txt")))
        code, d = self.call(b.tree_apply, "0" * 8 + "-0000-0000-0000-" + "0" * 12, b.sha(text), stdin=text)
        self.assertEqual(code, 0, d)
        self.assertEqual(b.read(os.path.join(self.repo, "app", "a.txt")), "two\n")
        self.assertEqual(d["rollback"][-1], "0" * 8 + "-0000-0000-0000-" + "0" * 12)
        code, d = self.call(b.tree_rollback, "0" * 8 + "-0000-0000-0000-" + "0" * 12)
        self.assertEqual(code, 0, d)
        self.assertIn("one", b.read(os.path.join(self.repo, "app", "a.txt")))
        self.assertFalse(os.path.exists(os.path.join(self.repo, "app", "new.txt")))
        # Only the last applied change rolls back, once.
        code, d = self.call(b.tree_rollback, "0" * 8 + "-0000-0000-0000-" + "0" * 12)
        self.assertEqual(code, 1)

    def test_a_symbolic_link_or_a_submodule_is_refused(self):
        link = "diff --git a/public/x.txt b/public/x.txt\nnew file mode 120000\nindex 0000000..1111111\n--- /dev/null\n+++ b/public/x.txt\n@@ -0,0 +1 @@\n+../.env\n\\ No newline at end of file\n"
        self.assertIsNone(b.patch_files(link))
        self.assertIsNone(b.patch_files("diff --git a/lib b/lib\nindex 1111111..2222222 160000\n--- a/lib\n+++ b/lib\n@@ -1 +1 @@\n-Subproject commit 1\n+Subproject commit 2\n"))

    def test_a_second_change_starts_from_the_applied_one(self):
        first, second = "3" * 8 + "-0000-0000-0000-" + "0" * 12, "4" * 8 + "-0000-0000-0000-" + "0" * 12
        self.call(b.tree_open)
        self.edit("app/a.txt", "two\n-- a line that looks like a header\n")
        text, _, _ = b.tree_diff()
        code, d = self.call(b.tree_apply, first, b.sha(text), stdin=text)
        self.assertEqual(code, 0, d)
        # A fresh working copy holds the applied change, and its diff holds only the new change.
        code, d = self.call(b.tree_open)
        self.assertEqual(code, 0, d)
        self.assertEqual(b.read(os.path.join(b.tree_dir(), "app", "a.txt")), "two\n-- a line that looks like a header\n")
        self.assertEqual(b.tree_diff()[0], "")
        self.edit("app/a.txt", "three\n-- a line that looks like a header\n")
        text, files, _ = b.tree_diff()
        self.assertIn("-two", text)
        code, d = self.call(b.tree_apply, second, b.sha(text), stdin=text)
        self.assertEqual(code, 0, d)
        self.assertEqual(b.read(os.path.join(self.repo, "app", "a.txt")), "three\n-- a line that looks like a header\n")
        # Rolling back the second change leaves the first one live.
        code, d = self.call(b.tree_rollback, second)
        self.assertEqual(code, 0, d)
        self.assertEqual(b.read(os.path.join(self.repo, "app", "a.txt")), "two\n-- a line that looks like a header\n")

    def test_a_working_copy_that_changed_after_approval_is_refused(self):
        self.call(b.tree_open)
        self.edit("app/a.txt", "two\n")
        text, _, _ = b.tree_diff()
        self.edit("app/a.txt", "three\n")
        code, d = self.call(b.tree_apply, "1" * 8 + "-0000-0000-0000-" + "0" * 12, b.sha(text), stdin=text)
        self.assertEqual(code, 1)
        self.assertIn("one", b.read(os.path.join(self.repo, "app", "a.txt")))

    def test_a_protected_path_is_refused_at_apply(self):
        self.call(b.tree_open)
        self.edit("host-admin/box_admin.py", "print(1)\n")
        text, _, _ = b.tree_diff()
        code, d = self.call(b.tree_apply, "2" * 8 + "-0000-0000-0000-" + "0" * 12, b.sha(text), stdin=text)
        self.assertEqual(code, 1)
        self.assertIn("may never change", d["error"])
        self.assertFalse(os.path.exists(os.path.join(self.repo, "host-admin")))

    def test_php_is_checked_in_the_app_container_when_the_box_has_no_php(self):
        fake = "import sys; t = sys.stdin.read(); assert sys.argv[1:] == ['php', '-l']; bad = 'broken' in t; " \
               "print('Errors parsing Standard input code' if bad else 'No syntax errors detected in Standard input code'); sys.exit(255 if bad else 0)"
        with open(os.path.join(b.STATE, "lab.json"), "w") as f:
            json.dump({"php": ["no-such-php-program"], "app_exec": [sys.executable, "-c", fake]}, f)
        self.call(b.tree_open)
        self.edit("app/Good.php", "<?php return 1;\n")
        code, d = self.call(b.tree_check, [])
        self.assertEqual((code, d["checks"][0]["ok"]), (0, True), d)
        self.edit("app/Good.php", "<?php broken\n")
        code, d = self.call(b.tree_check, [])
        self.assertEqual((code, d["checks"][0]["ok"]), (1, False), d)
        # The app does not run: the check says "not run", it does not blame the change.
        with open(os.path.join(b.STATE, "lab.json"), "w") as f:
            json.dump({"php": ["no-such-php-program"], "app_exec": [sys.executable, "-c", "import sys; sys.exit('service app is not running')"]}, f)
        code, d = self.call(b.tree_check, [])
        self.assertIsNone(d["checks"][0]["ok"])
        self.assertIn("Not run", d["checks"][0]["output"])

    def test_check_and_agent(self):
        self.call(b.tree_open)
        self.edit("tools/x.py", "def f(:\n")
        code, d = self.call(b.tree_check, [])
        self.assertEqual(code, 1)
        self.assertFalse(d["checks"][0]["ok"])
        code, d = self.call(b.tree_check, ["../tests/XTest.php"])
        self.assertEqual(code, 1)
        # No agent is set: the agent verb says so and starts nothing.
        code, d = self.call(b.tree_agent, 60, 8192)
        self.assertEqual(d["reason"], "no-agent")
        with open(os.path.join(b.STATE, "agent.json"), "w") as f:
            json.dump({"argv": [sys.executable, "-c", "import sys; print(sys.stdin.read().upper())"]}, f)
        code, d = self.call(b.tree_agent, 60, 8192, stdin="make it so")
        self.assertEqual(code, 0, d)
        self.assertIn("MAKE IT SO", d["output"])
        self.assertFalse(d["timed_out"])


if __name__ == "__main__":
    unittest.main()
