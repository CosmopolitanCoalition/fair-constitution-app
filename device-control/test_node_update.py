"""python device-control/test_node_update.py

Update and roll back the node (W-0650, lane node-update). Every outside action is faked: no git, no docker,
no database and no network is touched. Pins: an update runs its steps in order and records each one; a failed
database update rolls back by itself and puts the database copy back; a release whose files do not match its
checksum list is refused before anything changes; two runs cannot start together; a rollback keeps the data
by default and puts the database copy back only when asked; local changes stop an update; a release with no
ready interface files is refused on a box too small to build them; the interface archive cannot write
outside its folder."""
import hashlib
import io
import importlib.util
import json
import os
import shutil
import sys
import tarfile
import tempfile
import unittest

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import node_update  # noqa: E402

OLD, NEW = "a" * 40, "b" * 40
APP = ["docker", "compose", "exec", "-T", "app"]
DB = ["docker", "compose", "exec", "-T", "postgres"]


def oid(content):
    return hashlib.sha1(content).hexdigest()


def release(version, files, assets=None):
    """The files of one commit with its release file and checksum list."""
    files = dict(files)
    files["RELEASE.json"] = json.dumps({"version": version, "assets": assets, "irreversible": ["2027_01_01_000000_drop_old_column.php"]}).encode()
    files["RELEASE.sha256"] = "".join("%s  %s\n" % (hashlib.sha256(c).hexdigest(), p) for p, c in sorted(files.items())).encode()
    return files


class FakeBox:
    def __init__(self, repo):
        self.repo = repo
        self.head = OLD
        self.dirty = False
        self.fail = set()
        self.memory = 8000
        self.calls = []
        self.spawned = []
        base = {"app/A.php": b"<?php return 1;", "composer.lock": b"{}", "resources/js/app.js": b"1"}
        self.commits = {
            OLD: release("2027.1.0", base),
            NEW: release("2027.2.0", dict(base, **{"app/A.php": b"<?php return 2;", "database/migrations/2027_02_01_000000_add_x.php": b"<?php"})),
        }
        self.tags = {"v2027.2.0": NEW}

    def blob_index(self):
        return {oid(c): c for files in self.commits.values() for c in files.values()}

    def run(self, args, cwd, timeout=600, stdin_path=None, stdout_path=None, full=False):
        self.calls.append(list(args))
        if args[:3] == ["git", "-C", self.repo]:
            return self.git(args[3:])
        if args[:len(APP)] == APP:
            rest = args[len(APP):]
            if rest[:2] == ["php", "artisan"]:
                cmd = rest[2]
                if cmd in self.fail:
                    return 1, "%s failed" % cmd
                if cmd == "node:version":
                    return 0, json.dumps({"commit": self.head, "version": None})
                return 0, "ok"
            return (1, "composer failed") if "composer" in self.fail else (0, "ok")
        if args[:len(DB)] == DB:
            tool = args[len(DB)]
            if tool == "psql":
                return 0, "1048576"
            if tool == "pg_dump":
                if "pg_dump" in self.fail:
                    return 1, "dump failed"
                with open(stdout_path, "wb") as f:
                    f.write(b"PGDMP")
                return 0, ""
            if tool == "pg_restore":
                return 0, ""
        if args[:2] == ["docker", "compose"]:
            return 0, ""
        if args[:2] == ["docker", "compose"] or args[0] == "docker":
            return 0, ""
        return 127, "not faked: %s" % args

    def git(self, a):
        if a == ["rev-parse", "HEAD"]:
            return 0, self.head
        if a == ["rev-parse", "--is-shallow-repository"]:
            return 0, "false"
        if a[0] == "rev-parse" and a[1].endswith("^{commit}"):
            c = self.tags.get(a[1][:-9])
            return (0, c) if c else (128, "unknown")
        if a[:2] == ["status", "--porcelain"]:
            return 0, " M app/A.php" if self.dirty else ""
        if a[0] == "fetch":
            return 0, ""
        if a[0] == "show":
            c, _, path = a[1].partition(":")
            f = self.commits.get(c, {}).get(path)
            return (0, f.decode()) if f is not None else (128, "no file")
        if a[0] == "ls-tree":
            files = self.commits[a[-1]]
            return 0, ("\0" if "-z" in a else "\n").join("100644 blob %s\t%s" % (oid(c), p) for p, c in sorted(files.items()))
        if a[:2] == ["diff", "--quiet"]:
            x, y, paths = self.commits[a[2]], self.commits[a[3]], a[5:]
            names = set(x) | set(y)
            hit = [n for n in names if any(n == p or n.startswith(p + "/") for p in paths) and x.get(n) != y.get(n)]
            return (1 if hit else 0), ""
        if a[:2] == ["diff", "--name-only"]:
            x, y = self.commits[a[3]], self.commits[a[4]]
            return 0, "\n".join(n for n in sorted(y) if n not in x and n.startswith("database/migrations/"))
        if "checkout" in a:
            self.head = a[-1]
            return 0, ""
        if a[0] == "remote":
            return 0, "https://github.com/example/app.git"
        if a[0] == "verify-tag":
            return 0, ""
        return 127, "git not faked: %s" % a

    def hash_blobs(self, repo, oids):
        idx = self.blob_index()
        return {o: hashlib.sha256(idx[o]).hexdigest() for o in oids if o in idx}

    def download(self, url, path, timeout=600):
        raise OSError("no network in tests")

    def http_ok(self, url):
        return True

    def mem_available_mb(self):
        return self.memory

    def disk_free_mb(self, path):
        return 100000

    def sleep(self, seconds):
        pass

    def alive(self, pid):
        return pid == os.getpid()

    def spawn(self, run_id):
        self.spawned.append(run_id)


class UpdateCase(unittest.TestCase):
    def setUp(self):
        self.dir = os.path.realpath(tempfile.mkdtemp())
        self.repo = os.path.join(self.dir, "app")
        os.makedirs(os.path.join(self.repo, ".git"))
        os.makedirs(os.path.join(self.repo, "public", "build"))
        with open(os.path.join(self.repo, "artisan"), "w") as f:
            f.write("")
        with open(os.path.join(self.repo, ".env"), "w") as f:
            f.write("DB_USERNAME=fc_user\nDB_DATABASE=fair_constitution\nAPP_KEY=old\n")
        with open(os.path.join(self.repo, "public", "build", "manifest.json"), "w") as f:
            f.write("{\"old\": true}")
        self.sdir = os.path.join(self.dir, "state")
        self.s = {"repo": self.repo, "state": self.sdir, "health_seconds": 10}
        self.box = FakeBox(self.repo)

    def tearDown(self):
        shutil.rmtree(self.dir, ignore_errors=True)

    def start(self, body):
        code, d = node_update.handle(body, self.s, self.box)
        return code, d

    def go(self, body):
        """Starts a run and runs its worker in this process, as the spawned worker would."""
        code, d = self.start(body)
        self.assertEqual(202, code, d)
        node_update.work(d["run_id"], self.s, self.box)
        return node_update.read_json(os.path.join(self.sdir, "state.json"))

    def names(self, st):
        return [x["name"] for x in st["steps"]]

    def git_calls(self, word):
        return [c for c in self.box.calls if c[:3] == ["git", "-C", self.repo] and word in c]

    def test_the_health_address_holds_the_port_when_the_web_port_is_bound_to_one_address(self):
        for value, port in (("127.0.0.1:8181", "8181"), ("8099", "8099"), ("8099 # the web port", "8099"), ("odd", "8080")):
            with open(os.path.join(self.repo, ".env"), "w") as f:
                f.write("NGINX_HOST_PORT=%s\n" % value)
            run = node_update.Run(self.box, self.s, self.repo, self.sdir, "r1", {"kind": "update"})
            self.assertEqual("http://127.0.0.1:%s/up" % port, run.health_url)

    def test_an_update_runs_the_steps_in_order_and_records_them(self):
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("done", st["status"], st)
        self.assertEqual(["check_tree", "record", "fetch", "verify", "backup", "switch", "packages", "interface", "migrate", "restart", "health"], self.names(st))
        self.assertTrue(all(x["started_at"] and x["ended_at"] for x in st["steps"]))
        self.assertEqual("skipped", st["steps"][6]["status"])   # composer.lock did not change
        self.assertEqual("skipped", st["steps"][7]["status"])   # the interface did not change
        self.assertEqual(NEW, self.box.head)
        self.assertEqual({"commit": OLD, "version": "2027.1.0"}, st["from"])
        self.assertEqual({"commit": NEW, "version": "2027.2.0"}, st["to"])
        self.assertEqual(1, st["migrations"])
        # The backup comes before the switch: the database copy, then the checkout.
        dump = next(i for i, c in enumerate(self.box.calls) if "pg_dump" in c)
        checkout = next(i for i, c in enumerate(self.box.calls) if "checkout" in c)
        self.assertLess(dump, checkout)
        # The app restarts first, its caches are cleared, then the queue and the scheduler.
        order = [c[-1] if c[:2] == ["docker", "compose"] and "restart" in c else "clear" for c in self.box.calls
                 if (c[:2] == ["docker", "compose"] and "restart" in c) or "optimize:clear" in c]
        self.assertEqual(["app", "clear", "horizon", "scheduler"], order)
        prev = node_update.read_json(os.path.join(self.sdir, "previous.json"))
        self.assertEqual(OLD, prev["from"]["commit"])
        self.assertEqual("done", node_update.read_history(self.sdir)[0]["status"])
        self.assertFalse(os.path.exists(os.path.join(self.sdir, "lock.json")))
        backup = prev["backup_dir"]
        self.assertTrue(os.path.isfile(os.path.join(backup, "db.dump")))
        self.assertEqual(0o600, os.stat(os.path.join(backup, "env")).st_mode & 0o777 if os.name != "nt" else 0o600)

    def test_a_failed_migration_rolls_back_by_itself(self):
        self.box.fail.add("migrate")
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("rolled_back", st["status"], st)
        self.assertEqual(["check_tree", "record", "fetch", "verify", "backup", "switch", "packages", "interface", "migrate",
                          "back_switch", "back_packages", "back_interface", "back_data", "back_restart", "back_health"], self.names(st))
        self.assertEqual("failed", st["steps"][8]["status"])
        self.assertEqual(OLD, self.box.head)
        restore = [i for i, c in enumerate(self.box.calls) if "pg_restore" in c]
        stops = [i for i, c in enumerate(self.box.calls) if c[:3] == ["docker", "compose", "stop"]]
        self.assertEqual(1, len(restore))
        self.assertTrue(stops and max(stops) < restore[0], "the services stop before the database copy goes back")
        self.assertIn("The old version runs again", st["error"])
        self.assertIsNone(node_update.read_json(os.path.join(self.sdir, "previous.json")))
        self.assertEqual("migrate", node_update.read_history(self.sdir)[0]["failed_step"])

    def test_a_failed_check_with_no_database_change_rolls_back_the_code_only(self):
        files = {k: v for k, v in self.box.commits[NEW].items() if not k.startswith("RELEASE.") and not k.startswith("database/")}
        self.box.commits[NEW] = release("2027.2.0", files)
        answers = iter([NEW[:39] + "c", OLD])   # the new version reports the wrong commit; the old one answers right

        real = self.box.run

        def run(args, cwd, timeout=600, stdin_path=None, stdout_path=None, full=False):
            if "node:version" in args:
                self.box.calls.append(list(args))
                return 0, json.dumps({"commit": next(answers, OLD)})
            return real(args, cwd, timeout, stdin_path, stdout_path, full)
        self.box.run = run
        self.s["health_seconds"] = 5
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("rolled_back", st["status"], st)
        self.assertEqual("health", next(x for x in st["steps"] if x["status"] == "failed")["name"])
        self.assertNotIn("back_data", self.names(st))
        self.assertFalse(any("pg_restore" in c for c in self.box.calls))
        self.assertEqual(OLD, self.box.head)

    def test_a_release_with_a_wrong_checksum_is_refused_before_anything_changes(self):
        files = self.box.commits[NEW]
        files["app/A.php"] = b"<?php return 666;"   # the file no longer matches the list
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("failed", st["status"])
        self.assertEqual("verify", st["steps"][-1]["name"])
        self.assertIn("app/A.php", st["steps"][-1]["detail"])
        self.assertEqual(OLD, self.box.head)
        self.assertEqual([], self.git_calls("checkout"))
        self.assertFalse(any("pg_dump" in c or "migrate" in c for c in self.box.calls))

    def test_a_file_missing_from_the_list_is_refused(self):
        files = self.box.commits[NEW]
        files["app/Extra.php"] = b"<?php"
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("failed", st["status"])
        self.assertIn("app/Extra.php", st["error"])
        self.assertEqual(OLD, self.box.head)

    def test_two_runs_cannot_start_together(self):
        code, first = self.start({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual(202, code)
        code, second = self.start({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual(409, code)
        self.assertIn("running", second["error"])
        self.assertEqual([first["run_id"]], self.box.spawned)
        _, state = self.start({"verb": "state"})
        self.assertTrue(state["busy"])

    def test_a_run_whose_worker_is_gone_is_closed_and_does_not_block_the_next_one(self):
        code, d = self.start({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        path = os.path.join(self.sdir, "state.json")
        st = node_update.read_json(path)
        st["status"], st["steps"] = "running", [{"name": "fetch", "status": "running", "started_at": "x", "ended_at": None}]
        node_update.write_json(path, st)
        # While the worker holds the lock the run is on its way.
        code, d = self.start({"verb": "state"})
        self.assertEqual((True, "running"), (d["busy"], d["state"]["status"]))
        # The box lost power: the lock names a process that is gone.
        lock = node_update.read_json(os.path.join(self.sdir, "lock.json"))
        lock["pid"] = 999999999
        node_update.write_json(os.path.join(self.sdir, "lock.json"), lock)
        code, d = self.start({"verb": "state"})
        self.assertEqual((False, "failed", "failed"), (d["busy"], d["state"]["status"], d["state"]["steps"][0]["status"]))
        self.assertIn("stopped before its end", d["state"]["error"])
        self.assertEqual("done", self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})["status"])

    def test_a_tag_that_is_not_plain_is_refused(self):
        for tag in ["main", "v1;rm -rf /", "../v1", "", None, "v" + "1" * 50]:
            code, _ = self.start({"verb": "start", "kind": "update", "tag": tag})
            self.assertEqual(400, code, tag)
        self.assertEqual([], self.box.spawned)

    def test_local_changes_stop_an_update(self):
        self.box.dirty = True
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("failed", st["status"])
        self.assertEqual(["check_tree"], self.names(st))
        self.assertIn("local changes", st["error"])

    def test_rollback_keeps_the_data_by_default(self):
        self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.box.calls = []
        st = self.go({"verb": "start", "kind": "rollback", "restore_data": False})
        self.assertEqual("done", st["status"], st)
        self.assertEqual(["check_tree", "record", "unmigrate", "switch", "packages", "interface", "restart", "health"], self.names(st))
        self.assertTrue(any(c[-3:] == ["migrate:rollback", "--step=1", "--force"] for c in self.box.calls))
        self.assertFalse(any("pg_restore" in c for c in self.box.calls))
        # The down steps run while the new code is still in place.
        down = next(i for i, c in enumerate(self.box.calls) if "migrate:rollback" in c)
        checkout = next(i for i, c in enumerate(self.box.calls) if "checkout" in c)
        self.assertLess(down, checkout)
        self.assertEqual(OLD, self.box.head)
        self.assertIsNone(node_update.read_json(os.path.join(self.sdir, "previous.json")))
        with open(os.path.join(self.repo, "public", "build", "manifest.json")) as f:
            self.assertIn("old", f.read())

    def test_rollback_with_restore_data_puts_the_database_copy_back(self):
        self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        with open(os.path.join(self.repo, ".env"), "w") as f:
            f.write("APP_KEY=changed\n")
        self.box.calls = []
        st = self.go({"verb": "start", "kind": "rollback", "restore_data": True})
        self.assertEqual("done", st["status"], st)
        self.assertEqual(["check_tree", "record", "unmigrate", "switch", "packages", "interface", "restore_data", "restart", "health"], self.names(st))
        self.assertEqual("skipped", st["steps"][2]["status"])
        self.assertFalse(any("migrate:rollback" in c for c in self.box.calls))
        self.assertEqual(1, len([c for c in self.box.calls if "pg_restore" in c]))
        with open(os.path.join(self.repo, ".env")) as f:
            self.assertIn("APP_KEY=old", f.read())
        self.assertEqual(OLD, self.box.head)

    def test_rollback_with_no_update_is_refused(self):
        code, d = self.start({"verb": "start", "kind": "rollback", "restore_data": False})
        self.assertEqual(409, code)
        code, d = self.start({"verb": "start", "kind": "rollback"})
        self.assertEqual(400, code)

    def test_no_ready_interface_files_on_a_small_box_is_refused_and_rolled_back(self):
        files = {k: v for k, v in self.box.commits[NEW].items() if not k.startswith("RELEASE.")}
        files["resources/js/app.js"] = b"2"
        self.box.commits[NEW] = release("2027.2.0", files)
        self.box.memory = 900
        st = self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})
        self.assertEqual("rolled_back", st["status"], st)
        self.assertEqual("interface", next(x for x in st["steps"] if x["status"] == "failed")["name"])
        self.assertNotIn("back_data", self.names(st))   # no database change was made
        self.assertFalse(any("npm" in c for c in self.box.calls))
        self.assertEqual(OLD, self.box.head)

    def test_the_texts_of_the_interface_come_with_the_release_and_go_back_with_the_rollback(self):
        texts = os.path.join(self.repo, "public", "i18n", "en.json")
        os.makedirs(os.path.dirname(texts))
        with open(texts, "w") as f:
            f.write("old texts")
        # The archive the release script makes: build/ and the texts beside it under i18n/.
        source = os.path.join(self.dir, "desk", "public")
        for name, text in (("build/manifest.json", "new build"), ("i18n/en.json", "new texts")):
            os.makedirs(os.path.dirname(os.path.join(source, name)), exist_ok=True)
            with open(os.path.join(source, name), "w") as f:
                f.write(text)
        spec = importlib.util.spec_from_file_location("make_release", os.path.join(HERE, "..", "scripts", "release", "make_release.py"))
        mk = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mk)
        mk.ROOT = os.path.join(self.dir, "desk")
        name, path, sha = mk.interface_archive(os.path.join(source, "build"), "2027.2.0")
        files = {k: v for k, v in self.box.commits[NEW].items() if not k.startswith("RELEASE.")}
        self.box.commits[NEW] = release("2027.2.0", files, {"name": name, "sha256": sha})
        self.box.download = lambda url, to, timeout=600: shutil.copyfile(path, to)

        def read(rel):
            with open(os.path.join(self.repo, "public", rel)) as f:
                return f.read()
        self.assertEqual("done", self.go({"verb": "start", "kind": "update", "tag": "v2027.2.0"})["status"])
        self.assertEqual(("new build", "new texts"), (read("build/manifest.json"), read("i18n/en.json")))
        self.assertFalse(os.path.exists(os.path.join(self.repo, "public", "build", "i18n")))
        # The download and its unpacked copy are gone after the run. The start record of the run stays.
        self.assertEqual([], [d for d in os.listdir(os.path.join(self.sdir, "runs")) if os.path.isdir(os.path.join(self.sdir, "runs", d))])
        self.assertEqual("done", self.go({"verb": "start", "kind": "rollback", "restore_data": False})["status"])
        self.assertEqual("old texts", read("i18n/en.json"))
        self.assertIn("old", read("build/manifest.json"))

    def test_the_interface_archive_cannot_write_outside_its_folder(self):
        for bad in ["../evil.js", "build/../../evil.js", "/abs.js"]:
            path = os.path.join(self.dir, "a.tar.gz")
            with tarfile.open(path, "w:gz") as t:
                data = b"x"
                info = tarfile.TarInfo(bad)
                info.size = len(data)
                t.addfile(info, io.BytesIO(data))
            with self.assertRaises(node_update.Fail):
                node_update.safe_extract(path, os.path.join(self.dir, "out"))
        path = os.path.join(self.dir, "b.tar.gz")
        with tarfile.open(path, "w:gz") as t:
            info = tarfile.TarInfo("build/link")
            info.type = tarfile.SYMTYPE
            info.linkname = "/etc/passwd"
            t.addfile(info)
        with self.assertRaises(node_update.Fail):
            node_update.safe_extract(path, os.path.join(self.dir, "out"))


@unittest.skipUnless(shutil.which("git"), "needs the git program")
class RealGitCase(unittest.TestCase):
    """The verify step with the real git program on a release of many files. The output of a git read is not cut,
    so a long file list and a long checksum list are read whole."""

    def setUp(self):
        self.dir = os.path.realpath(tempfile.mkdtemp())
        self.repo = os.path.join(self.dir, "app")
        os.makedirs(self.repo)

    def tearDown(self):
        shutil.rmtree(self.dir, ignore_errors=True)

    def git(self, *args):
        import subprocess
        r = subprocess.run(["git", "-C", self.repo, "-c", "user.name=t", "-c", "user.email=t@example.test", "-c", "core.autocrlf=false"] + list(args),
                           capture_output=True)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout.decode().strip()

    def test_a_release_of_many_files_is_read_whole(self):
        self.git("init", "-q")
        files = {"app/F%04d.php" % i: ("<?php return %d;\n" % i).encode() for i in range(400)}
        files["notes dir/space name.txt"] = b"a path with a space\n"
        files["RELEASE.json"] = json.dumps({"version": "2027.2.0", "notes": "x" * 5000}).encode()
        for p, c in files.items():
            os.makedirs(os.path.dirname(os.path.join(self.repo, p)) or self.repo, exist_ok=True)
            with open(os.path.join(self.repo, p), "wb") as f:
                f.write(c)
        with open(os.path.join(self.repo, "RELEASE.sha256"), "w", encoding="utf-8", newline="\n") as f:
            f.write("".join("%s  %s\n" % (hashlib.sha256(c).hexdigest(), p) for p, c in sorted(files.items())))
        self.git("add", "-A")
        self.git("commit", "-q", "-m", "release")
        c = self.git("rev-parse", "HEAD")
        run = node_update.Run(node_update.Box(), {}, self.repo, os.path.join(self.dir, "state"), "c" * 32, {"kind": "update", "tag": "v2027.2.0"})
        run.st["to"] = {"commit": c, "version": None}
        self.assertIn("402 files match", run.verify())
        self.assertEqual("2027.2.0", run.st["to"]["version"])


if __name__ == "__main__":
    unittest.main()
