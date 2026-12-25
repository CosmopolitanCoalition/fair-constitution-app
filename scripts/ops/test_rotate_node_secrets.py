#!/usr/bin/env python3
"""Tests for rotate_node_secrets.py with made-up files and small pretend programs (W-0489). No docker is needed.

  python3 scripts/ops/test_rotate_node_secrets.py
"""
from __future__ import annotations

import io
import os
import re
import shutil
import stat
import subprocess
import sys
import tempfile
import threading
import unittest
from contextlib import redirect_stderr, redirect_stdout
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
import rotate_node_secrets as rot  # noqa: E402

REPO = HERE.parent.parent


class Case(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="rot-"))
        self.addCleanup(shutil.rmtree, self.tmp, True)
        self.root = self.tmp / "node"
        self.token = self.tmp / "home" / "token"
        self.root.mkdir()
        # The config files come from the tracked templates, filled by the script a fresh box uses.
        for name in ("livekit", "registration", "synapse_mas", "synapse_db", "mas"):
            dst = self.root / (rot.FILES[name] + ".example")
            dst.parent.mkdir(parents=True, exist_ok=True)
            shutil.copy(REPO / (rot.FILES[name] + ".example"), dst)
        (self.root / ".env").write_text("APP_NAME=Node\nAPP_KEY=base64:made-up\nDB_USERNAME=fc_user\nREDIS_PASSWORD=null\n", newline="\n")
        subprocess.run([sys.executable, str(HERE / "seed_node_config.py"), "--root", str(self.root)], check=True, capture_output=True)

    def full(self):
        with open(self.root / ".env", "a", newline="\n") as fh:
            fh.write("STREAM_SERVER_SECRET=made-up-stream-secret-1  # a note\nDEVICE_CONTROL_TOKEN=made-up-device-token-1\n")
        self.token.parent.mkdir()
        self.token.write_text("made-up-device-token-1")
        mail = self.root / rot.FILES["mail"]
        mail.parent.mkdir(parents=True)
        mail.write_text("made-up-mail-secret-1\n")

    def run_it(self, *args, code=0):
        out = io.StringIO()
        with redirect_stdout(out), redirect_stderr(out):
            got = rot.main(["--root", str(self.root), "--device-token-file", str(self.token), *args])
        self.assertEqual(code, got, out.getvalue())
        return out.getvalue()

    def files(self):
        return {str(p.relative_to(self.tmp)): p.read_bytes() for p in sorted(self.tmp.rglob("*")) if p.is_file()}

    def box(self, root=None):
        root = root or self.root
        return rot.Box(str(root), str(self.token if root == self.root else Path(root) / rot.DEVICE_BACKUP))

    def values(self, box):
        out = {label: box.value(label, name) for label, name, *_ in rot.PAIRS}
        return {k: v for k, v in out.items() if v}

    def assert_no_value(self, text, *boxes):
        for box in boxes:
            for line in box.env.splitlines():
                name = line.partition("=")[0]
                if re.search("SECRET|TOKEN|PASSWORD|KEY|ENCRYPTION", name) and len(rot.env_get(box.env, name)) > 6:
                    self.assertNotIn(rot.env_get(box.env, name), text, name)

    def backup(self):
        found = sorted(self.tmp.glob("secrets-backup-*"))
        self.assertEqual(1, len(found))
        return found[0]


class RollTest(Case):
    def test_the_roll_changes_both_sides_of_every_pair_and_prints_no_value(self):
        self.full()
        before = self.box()
        if os.name == "posix":
            os.chmod(self.root / ".env", 0o640)
        out = self.run_it()
        after = self.box()
        old, new = self.values(before), self.values(after)
        self.assertEqual({p[0] for p in rot.PAIRS}, set(new))
        for label in new:
            self.assertNotEqual(old[label], new[label], label)
            self.assertIn(f"rolled {label}\n", out)
        for label, name, _, files, _ in rot.PAIRS:
            for f in files:
                self.assertRegex(after.texts[f], rot.whole(new[label]), label)
                self.assertNotIn(old[label], after.texts[f], label)
        # The value that matrix:setup and seed_node_config.py read stays in step with the config files.
        self.assertEqual(rot.env_get(after.env, "MATRIX_MAS_SYNAPSE_SECRET"), re.search(r"^  secret: (\S+)$", after.texts["mas"], re.M).group(1))
        # What this run does not roll stays: the database password, the MAS keys, and every other line.
        for name in ("DB_PASSWORD", "APP_KEY", "APP_NAME", "MATRIX_MAS_ENCRYPTION"):
            self.assertEqual(rot.env_get(before.env, name), rot.env_get(after.env, name))
        self.assertEqual(before.texts["synapse_db"], after.texts["synapse_db"])
        self.assert_no_value(out, before, after)
        folder = self.backup()
        self.assertEqual(old, self.values(self.box(folder)))
        if os.name == "posix":
            self.assertEqual(0o700, stat.S_IMODE(folder.stat().st_mode))
            self.assertEqual(0o640, stat.S_IMODE((self.root / ".env").stat().st_mode))
        self.assertIn("app, horizon, scheduler, matrix, livekit, stream_ingress, mas, mediamtx, mail", out)

    def test_a_dry_run_and_a_list_change_nothing(self):
        self.full()
        before = self.files()
        for args in ([], ["--db-only"], ["--mas-keys"]):
            self.assertIn("would roll", self.run_it("--dry-run", *args))
        out = self.run_it("--list")
        self.assertIn("mas-synapse secret: set, rolled by the plain run", out)
        self.assertIn("redis password: not set", out)
        self.assertIn("folders with old secrets beside the repo: 0", out)
        self.assert_no_value(out, self.box())
        self.assertEqual(before, self.files())

    def test_a_box_without_the_chat_server_rolls_what_it_has(self):
        self.full()
        for name in ("registration", "synapse_mas", "synapse_db", "mas", "livekit"):
            (self.root / rot.FILES[name]).unlink()
        before = self.values(self.box())
        out = self.run_it()
        after = self.values(self.box())
        self.assertIn("left out appservice as_token: its program is not set up on this box", out)
        self.assertEqual({"stream server secret", "mail server secret", "device control token"}, {k for k in after if after[k] != before[k]})
        self.assertIn("left out the MAS keys", self.run_it("--mas-keys"))
        self.assertIn("its program is not set up", self.run_it("--list"))

    def test_a_pair_that_does_not_agree_stops_the_run_before_any_change(self):
        self.full()
        self.token.write_text("another-token")
        before = self.files()
        self.assertIn("device control token: not present in the token file", self.run_it(code=1))
        self.assertEqual(before, self.files())

    def test_a_short_value_is_changed_only_as_a_word_of_its_own(self):
        env = self.root / ".env"
        lk = self.root / rot.FILES["livekit"]
        key, secret = (rot.env_get(env.read_text(), n) for n in ("LIVEKIT_API_KEY", "LIVEKIT_API_SECRET"))
        env.write_text(env.read_text().replace(key, "level").replace(secret, "secret"), newline="\n")
        lk.write_text("# secrets of the levels\n" + lk.read_text().replace(key, "level", 1).replace(secret, "secret").replace("  level: info", "  leveled: info"), newline="\n")
        self.run_it()
        text = lk.read_text()
        self.assertTrue(text.startswith("# secrets of the levels\n"))
        self.assertIn(f"  {rot.env_get(env.read_text(), 'LIVEKIT_API_KEY')}: {rot.env_get(env.read_text(), 'LIVEKIT_API_SECRET')}\n", text)
        self.assertIn("  leveled: info", text)

    def test_the_database_roll_changes_the_role_first_and_a_refusal_leaves_the_files(self):
        with open(self.root / ".env", "a", newline="\n") as fh:
            fh.write("REPL_PASSWORD=made-up-replication-1\n")
        before = self.box()
        files = {k: v for k, v in self.files().items() if "secrets-backup" not in k}
        sent = []

        def no(argv, **kw):
            return SimpleNamespace(returncode=1, stdout="", stderr="")

        def yes(argv, **kw):
            sent.append((argv, kw["input"]))
            return SimpleNamespace(returncode=0, stdout="", stderr="")

        out = io.StringIO()
        with redirect_stdout(out), redirect_stderr(out):
            self.assertEqual(1, rot.roll_db(self.box(), False, "pg", no))
            self.assertEqual(files, {k: v for k, v in self.files().items() if "secrets-backup" not in k})
            self.assertEqual(0, rot.roll_db(self.box(), False, "pg", yes))
        after = self.box()
        new = rot.env_get(after.env, "DB_PASSWORD")
        self.assertNotEqual(rot.env_get(before.env, "DB_PASSWORD"), new)
        self.assertIn(f"password: {new}\n", after.texts["synapse_db"])
        self.assertIn(f"fc_user:{new}@postgres", after.texts["mas"])
        argv, sql = sent[0]
        self.assertEqual(f"ALTER ROLE fc_user PASSWORD '{new}';\nALTER ROLE replicator PASSWORD '{rot.env_get(after.env, 'REPL_PASSWORD')}';\n", sql)
        self.assertNotIn(new, " ".join(argv))
        self.assert_no_value(out.getvalue(), before, after)

    @unittest.skipUnless(shutil.which("openssl"), "no openssl here")
    def test_the_mas_keys_are_new_and_the_env_line_stays_in_step(self):
        before = self.box()
        out = self.run_it("--mas-keys")
        after = self.box()
        enc = rot.env_get(after.env, "MATRIX_MAS_ENCRYPTION")
        self.assertNotEqual(rot.env_get(before.env, "MATRIX_MAS_ENCRYPTION"), enc)
        self.assertIn(f"\n  encryption: {enc}\n", after.texts["mas"])
        old, new = rot.rsa_modulus(before.texts["mas"]), rot.rsa_modulus(after.texts["mas"])
        self.assertTrue(old and new and old != new)
        self.assertEqual(2, after.texts["mas"].count("  - key: |"))
        # All that stands around the keys is as it was.
        cut = lambda t: re.sub(r"  encryption: .*|      .*KEY-----\n(      .*\n)*", "", t)  # noqa: E731
        self.assertEqual(cut(before.texts["mas"]).split("passwords:")[1], cut(after.texts["mas"]).split("passwords:")[1])
        self.assert_no_value(out, before, after)


class CheckTest(Case):
    """The pretend programs of the box take the values that `self.live` holds."""

    def setUp(self):
        super().setUp()
        self.full()
        case = self

        class Programs(BaseHTTPRequestHandler):
            def answer(self):
                box, path = case.live, self.path.split("?")[0]
                body = self.rfile.read(int(self.headers.get("Content-Length") or 0)).decode()
                have = {label: box.value(label, name) for label, name, *_ in rot.PAIRS}
                bearer = (self.headers.get("Authorization") or "").replace("Bearer ", "")
                code, text = {
                    "/_matrix/client/v3/account/whoami": (200 if bearer == have["appservice as_token"] else 401, "{}"),
                    "/_matrix/app/v1/users/@secret-check:none": (200 if bearer == have["appservice hs_token"] else 403, "{}"),
                    "/oauth/token": (400, "unsupported_grant_type") if have["oidc client secret"] in body else (401, "invalid_client"),
                    "/_synapse/mas/query_user": (404, "M_NOT_FOUND") if bearer == have["mas-synapse secret"] else (403, "M_FORBIDDEN"),
                    "/internal/broadcast/jobs": (200 if self.headers.get("X-Broadcast-Secret") == have["stream server secret"] else 403, ""),
                    "/internal/mail/check": (200 if self.headers.get("X-Node-Mail-Secret") == have["mail server secret"] else 403, ""),
                    "/system": (200 if self.headers.get("X-Device-Token") == have["device control token"] else 401, ""),
                    "/oauth2/keys.json": (200, rot.rsa_modulus(box.texts["mas"])),
                    "/twirp/livekit.RoomService/ListRooms": (200 if case.signed(bearer, have) else 401, "{}"),
                }.get(path, (404, "M_UNRECOGNIZED"))
                self.send_response(code)
                self.send_header("Content-Length", str(len(text)))
                self.end_headers()
                self.wfile.write(text.encode())

            do_GET = do_POST = answer

            def log_message(self, *a):
                pass

        self.server = ThreadingHTTPServer(("127.0.0.1", 0), Programs)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        url = f"http://127.0.0.1:{self.server.server_port}"
        self.urls = [w for n in ("app", "chat", "mas", "call", "device") for w in (f"--{n}-url", url)]

    @staticmethod
    def signed(token, have):
        if token.count(".") != 2:
            return False
        with mock.patch.object(rot.time, "time", return_value=CheckTest.now(token)):
            return token == rot.livekit_token(have["livekit api key"], have["livekit api secret"])

    @staticmethod
    def now(token):
        import base64
        import json
        part = token.split(".")[1]
        return json.loads(base64.urlsafe_b64decode(part + "=" * (-len(part) % 4)))["nbf"] + 10

    def database(self, argv, **kw):
        ok = kw.get("input", "").strip() == rot.env_get(self.live.env, "DB_PASSWORD")
        return SimpleNamespace(returncode=0 if ok else 2, stdout="1", stderr="" if ok else "FATAL:  password authentication failed for user")

    def check(self, *args, code=0):
        real = subprocess.run
        with mock.patch.object(rot.check, "__defaults__", (lambda argv, **kw: self.database(argv, **kw) if argv[0] == "docker" else real(argv, **kw),)):
            return self.run_it("--check", *self.urls, *args, code=code)

    @unittest.skipUnless(shutil.which("openssl"), "no openssl here")
    def test_the_check_says_that_each_new_value_is_taken_and_each_old_one_is_refused(self):
        before = self.box()
        self.run_it()
        old = self.backup()
        self.live = self.box()
        out = self.check("--old", str(old))
        self.assertEqual(8, out.count("the value of now is taken, the value of before is refused"), out)
        self.assertIn("database password: the value of now is taken, not rolled since that backup", out)
        self.assertIn("MAS signing keys: the value of now is taken, not rolled since that backup", out)
        self.assertIn("check passed", out)
        self.assert_no_value(out, before, self.live)

        # Programs that still run with the old values are named, and the check fails.
        self.live = before
        out = self.check("--old", str(old), code=1)
        self.assertEqual(8, out.count("the value of now is REFUSED, the value of before is STILL TAKEN"), out)
        self.assertIn("check failed: 16", out)

    def test_a_program_that_does_not_answer_fails_the_check(self):
        self.live = self.box()
        self.urls = ["--chat-url", "http://127.0.0.1:9", *self.urls[4:], "--app-url", self.urls[1]]
        self.assertIn("appservice as_token: the value of now is NO ANSWER", self.check(code=1))


if __name__ == "__main__":
    unittest.main()
