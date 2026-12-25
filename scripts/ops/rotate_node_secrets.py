#!/usr/bin/env python3
"""Roll the shared secrets of one box, list them by name, and check that the old ones are refused (W-0489).

The plain run rolls each of these that the box has. Both sides of a pair change together:
  appservice as_token and hs_token   (.env, registration.yaml)
  LiveKit api key and secret         (.env, livekit.yaml)
  OIDC client secret game <-> MAS    (.env, mas/config.yaml)
  MAS <-> Synapse shared secret      (.env, conf.d/20-mas.yaml, mas/config.yaml)
  stream server secret               (.env)
  mail server secret                 (.env, or storage/app/mail/inbound.secret)
  device control token               (.env, ~/.config/statecraft-device/token)
--db-only   rolls the database password, and the replication password of a two-database setup.
--mas-keys  rolls the MAS encryption key and the signing keys. People sign in to chat again.
The bridges to outside chats have `php artisan matrix:setup --bridge=<name> --rotate-bridges`. Then the chat server
and each bridge start again.
APP_KEY has its own command, `php artisan security:rotate-app-key`, because stored data must be sealed again.

A part whose program is not set up on this box is left out. A pair that does not agree stops the run
before anything is changed. The old files go to a folder beside the repo that only its owner can open.
--list      names each secret of this box and how it is rolled. It changes nothing.
--check     asks each running program whether it takes the value of now, and, with --old <backup
            folder>, whether it refuses the value of before. Run it after the restart.
No run prints a value, only names and counts.

Usage: python3 scripts/ops/rotate_node_secrets.py [--root <repo>] [--dry-run | --list | --check [--old <folder>]]
"""
import argparse
import base64
import glob
import hashlib
import hmac
import json
import os
import re
import secrets
import shutil
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

FILES = {
    "livekit": "docker/livekit/livekit.yaml",
    "registration": "docker/matrix/appservice/registration.yaml",
    "synapse_mas": "docker/matrix/conf.d/20-mas.yaml",
    "synapse_db": "docker/matrix/conf.d/10-cga.yaml",
    "mas": "docker/matrix/mas/config.yaml",
    "mail": "storage/app/mail/inbound.secret",
}
DEVICE_BACKUP = "device-control-token"

# (label, .env name, maker of a new value, files that hold it too, containers that read it)
PAIRS = [
    ("appservice as_token", "MATRIX_AS_TOKEN", lambda: "cga_as_" + secrets.token_hex(32), ["registration"], ["matrix"]),
    ("appservice hs_token", "MATRIX_HS_TOKEN", lambda: "cga_hs_" + secrets.token_hex(32), ["registration"], ["matrix"]),
    ("livekit api key", "LIVEKIT_API_KEY", lambda: "cga_" + secrets.token_hex(6), ["livekit"], ["livekit", "stream_ingress"]),
    ("livekit api secret", "LIVEKIT_API_SECRET", lambda: secrets.token_hex(24), ["livekit"], ["livekit", "stream_ingress"]),
    ("oidc client secret", "OIDC_MAS_CLIENT_SECRET", lambda: secrets.token_hex(32), ["mas"], ["mas"]),
    ("mas-synapse secret", "MATRIX_MAS_SYNAPSE_SECRET", lambda: secrets.token_hex(16), ["synapse_mas", "mas"], ["matrix", "mas"]),
    ("stream server secret", "STREAM_SERVER_SECRET", lambda: secrets.token_hex(32), [], ["mediamtx"]),
    ("mail server secret", "NODE_MAIL_INBOUND_SECRET", lambda: secrets.token_hex(24), ["mail"], ["mail"]),
    ("device control token", "DEVICE_CONTROL_TOKEN", lambda: secrets.token_hex(48), ["device"], []),
]
APP_CONTAINERS = ["app", "horizon", "scheduler"]


def env_get(text, name):
    m = re.search(rf"^{re.escape(name)}=(.*)$", text, re.M)
    if not m:
        return ""
    value = m.group(1).strip()
    if value[:1] in ("'", '"'):
        end = value.find(value[0], 1)
        return value[1:end] if end > 0 else value[1:]
    value = re.sub(r"(^|\s)#.*$", "", value).strip()
    return "" if value == "null" else value


def env_set(text, name, value):
    if re.search(rf"^{re.escape(name)}=", text, re.M):
        return re.sub(rf"^{re.escape(name)}=.*$", lambda _: f"{name}={value}", text, count=1, flags=re.M)
    return text.rstrip("\n") + f"\n{name}={value}\n"


def whole(value):
    """The value as a word of its own, so a short one never matches inside another."""
    return re.compile(r"(?<![\w-])" + re.escape(value) + r"(?![\w-])")


def read(path):
    with open(path, encoding="utf-8") as fh:
        return fh.read()


def write(path, text):
    # In place: the owner, the mode and the single-file mounts of the containers stay as they are.
    with open(path, "w", encoding="utf-8", newline="\n") as fh:
        fh.write(text)


class Box:
    """The files of one box, or of a backup folder made by this script."""

    def __init__(self, root, device_token):
        self.root = root
        self.env_path = os.path.join(root, ".env")
        self.env = read(self.env_path)
        self.paths = {k: os.path.join(root, v) for k, v in FILES.items()}
        self.paths["device"] = device_token
        self.texts = {k: read(p) for k, p in self.paths.items() if os.path.isfile(p)}

    def value(self, label, name):
        """The value of now. A box made before the .env line existed has it in the config file only."""
        found = env_get(self.env, name)
        if not found and label == "mas-synapse secret":
            m = re.search(r"^  secret: (\S+)$", self.texts.get("synapse_mas", ""), re.M)
            found = m.group(1) if m else ""
        if not found and label == "mail server secret":
            found = self.texts.get("mail", "").strip()
        return found

    def pairs(self):
        """Returns (rows to roll, labels left out, problems)."""
        rows, left, problems = [], [], []
        for label, name, make, files, containers in PAIRS:
            old = self.value(label, name)
            if label == "mail server secret":
                # The app takes the .env value first. The mail container reads the file only.
                in_env = env_get(self.env, name)
                there = ["mail"] if "mail" in self.texts else []
                if in_env and there and self.texts["mail"].strip() != in_env:
                    problems.append(f"{label}: .env and {FILES['mail']} do not agree")
                    continue
            else:
                there = [f for f in files if f in self.texts]
            if files and not there and label != "mail server secret":
                left.append((label, "its program is not set up on this box"))
                continue
            if not old:
                if there and label != "device control token":
                    problems.append(f"{label}: old value not found")
                else:
                    left.append((label, "not set"))
                continue
            wrong = [f for f in there if not whole(old).search(self.texts[f])]
            if wrong or (label != "mail server secret" and len(there) != len(files)):
                missing = wrong + [f for f in files if f not in there]
                problems += [f"{label}: not present in {FILES.get(f, 'the token file')}" for f in missing]
                continue
            keep_env = bool(env_get(self.env, name)) or label != "mail server secret"
            rows.append({"label": label, "name": name if keep_env else None, "old": old, "new": make(), "files": there, "containers": containers})
        return rows, left, problems


def make_backup(box):
    base = os.path.join(os.path.dirname(os.path.abspath(box.root)), "secrets-backup-" + time.strftime("%Y%m%d-%H%M%S"))
    folder, n = base, 1
    while os.path.exists(folder):
        n += 1
        folder = f"{base}-{n}"
    os.makedirs(folder, mode=0o700)
    os.chmod(folder, 0o700)
    for rel in [".env"] + list(FILES.values()):
        src = os.path.join(box.root, rel)
        if os.path.isfile(src):
            dst = os.path.join(folder, rel)
            os.makedirs(os.path.dirname(dst), exist_ok=True)
            shutil.copy2(src, dst)
    if "device" in box.texts:
        shutil.copy2(box.paths["device"], os.path.join(folder, DEVICE_BACKUP))
    return folder


def not_writable(box, files):
    return [p for p in [box.env_path] + [box.paths[f] for f in files] if not os.access(p, os.W_OK)]


def refuse(problems):
    print("refused, nothing changed:\n  " + "\n  ".join(problems), file=sys.stderr)
    return 1


def finish(folder, containers, device=False):
    print(f"backup of the old files: {folder} (delete it once everything is verified)")
    print("now build the config cache again (php artisan config:cache) and make these containers new: "
          + ", ".join(APP_CONTAINERS + [c for c in dict.fromkeys(containers)]))
    if device:
        print("and restart the device control service of the person at the screen")
    print("then run: --check --old <the backup folder>")
    return 0


def roll_pairs(box, dry):
    rows, left, problems = box.pairs()
    if not problems and not dry:
        problems = [f"no right to write {p}" for p in not_writable(box, {f for r in rows for f in r["files"]})]
    if problems:
        return refuse(problems)
    for label, why in left:
        print(f"left out {label}: {why}")
    if dry:
        for r in rows:
            places = [FILES.get(f, "the token file") for f in r["files"]] + ([f".env {r['name']}"] if r["name"] else [])
            print(f"would roll {r['label']} in {' and '.join(places)}")
        return 0
    if not rows:
        print("nothing to roll")
        return 0
    folder = make_backup(box)
    for r in rows:
        for f in r["files"]:
            box.texts[f] = whole(r["old"]).sub(lambda _: r["new"], box.texts[f])
        if r["name"]:
            box.env = env_set(box.env, r["name"], r["new"])
    for f in {f for r in rows for f in r["files"]}:
        write(box.paths[f], box.texts[f])
    write(box.env_path, box.env)
    for r in rows:
        print(f"rolled {r['label']}")
    return finish(folder, [c for r in rows for c in r["containers"]], any(r["label"] == "device control token" for r in rows))


def psql(container, user, sql, run=subprocess.run):
    return run(["docker", "exec", "-i", container, "psql", "-U", user, "-d", "postgres", "-v", "ON_ERROR_STOP=1", "--single-transaction"],
               input=sql, capture_output=True, text=True)


def roll_db(box, dry, container, run=subprocess.run):
    user = env_get(box.env, "DB_USERNAME") or "fc_user"
    repl_user = env_get(box.env, "PG_REPL_USER") or "replicator"
    old, repl = env_get(box.env, "DB_PASSWORD"), env_get(box.env, "REPL_PASSWORD")
    files = [f for f in ("synapse_db", "mas") if f in box.texts]
    problems = [] if old else ["database password: old value not found"]
    problems += [f"database password: not present in {FILES[f]}" for f in files if old and not whole(old).search(box.texts[f])]
    if not all(re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]*", u) for u in (user, repl_user)):
        problems.append("database password: the name of the database role is not a plain name")
    if not problems and not dry:
        problems = [f"no right to write {p}" for p in not_writable(box, files)]
    if problems:
        return refuse(problems)
    names = "database password" + (" and the replication password" if repl else "")
    if dry:
        print(f"would roll the {names} in " + " and ".join([FILES[f] for f in files] + ["the database role", ".env"]))
        return 0
    folder = make_backup(box)
    new, new_repl = secrets.token_hex(24), secrets.token_hex(24)
    # The role changes first. Open connections stay valid; new logins need the new value.
    sql = f"ALTER ROLE {user} PASSWORD '{new}';\n" + (f"ALTER ROLE {repl_user} PASSWORD '{new_repl}';\n" if repl else "")
    if psql(container, user, sql, run).returncode != 0:
        return refuse(["the database did not take the new password", f"the folder {folder} holds a copy of the files as they are"])
    for f in files:
        write(box.paths[f], whole(old).sub(lambda _: new, box.texts[f]))
    box.env = env_set(box.env, "DB_PASSWORD", new)
    if repl:
        box.env = env_set(box.env, "REPL_PASSWORD", new_repl)
    write(box.env_path, box.env)
    print(f"rolled the {names}")
    return finish(folder, (["matrix"] if "synapse_db" in files else []) + (["mas"] if "mas" in files else []) + ["etl"] + (["every database container"] if repl else []))


def roll_mas_keys(box, dry):
    text = box.texts.get("mas")
    if text is None:
        print("left out the MAS keys: the program is not set up on this box")
        return 0
    if not re.search(r"^  encryption: \S+$", text, re.M) or "\n  keys:\n" not in text:
        return refuse(["the MAS config has no encryption or keys block"])
    if dry:
        print("would roll the MAS encryption key and signing keys")
        return 0
    problems = [f"no right to write {p}" for p in not_writable(box, ["mas"])]
    if problems:
        return refuse(problems)
    rsa = subprocess.run(["openssl", "genrsa", "2048"], capture_output=True, text=True, check=True).stdout.strip().splitlines()
    ec = subprocess.run(["openssl", "ecparam", "-name", "prime256v1", "-genkey", "-noout"], capture_output=True, text=True, check=True).stdout.strip().splitlines()
    block = []
    for pem in (rsa, ec):
        block.append("  - key: |")
        block.extend("      " + line for line in pem)
    folder = make_backup(box)
    encryption = secrets.token_hex(32)
    text = re.sub(r"^  encryption: \S+$", lambda _: "  encryption: " + encryption, text, count=1, flags=re.M)
    text = re.sub(r"(\n  keys:\n)(?:(?:  - |    ).*\n)+", lambda m: m.group(1) + "\n".join(block) + "\n", text, count=1)
    write(box.paths["mas"], text)
    # matrix:setup and seed_node_config.py read this line, so it stays in step with the config file.
    write(box.env_path, env_set(box.env, "MATRIX_MAS_ENCRYPTION", encryption))
    print("rolled MAS encryption key and signing keys")
    return finish(folder, ["mas"])


def show_list(box):
    rows, left, problems = box.pairs()
    ready = {r["label"] for r in rows}
    why = dict(left)
    for label, *_ in PAIRS:
        print(f"{label}: " + ("set, rolled by the plain run" if label in ready else why.get(label, "set, but its two places do not agree")))
    print("database password: " + ("set, rolled with --db-only" if env_get(box.env, "DB_PASSWORD") else "not set"))
    print("replication password: " + ("set, rolled with --db-only" if env_get(box.env, "REPL_PASSWORD") else "not set"))
    print("MAS encryption key and signing keys: " + ("set, rolled with --mas-keys" if "mas" in box.texts else "its program is not set up on this box"))
    print("APP_KEY: " + ("set, rolled with php artisan security:rotate-app-key" if env_get(box.env, "APP_KEY") else "not set"))
    print("redis password: " + ("set, changed by hand: the redis of the bundle has no password" if env_get(box.env, "REDIS_PASSWORD") else "not set"))
    print("chat admin token: " + ("set, changed by hand: the chat server gives it out" if env_get(box.env, "MATRIX_ADMIN_TOKEN") else "not set"))
    bridges = len(re.findall(r"^MATRIX_BRIDGE_[A-Z]+_(?:AS_TOKEN|HS_TOKEN|API_SECRET|DB_PASSWORD)=\S", box.env, re.M))
    print("secrets of the bridges to outside chats: " + ("set, rolled with php artisan matrix:setup --bridge=<name> --rotate-bridges" if bridges else "not set"))
    folders = glob.glob(os.path.join(glob.escape(os.path.dirname(os.path.abspath(box.root))), "secrets-backup-*"))
    print(f"folders with old secrets beside the repo: {len(folders)}")
    return 1 if problems else 0


# ── The check ────────────────────────────────────────────────────────────────

def call(url, headers=None, data=None, method=None):
    """The status and the text of one answer. Status 0: no answer."""
    req = urllib.request.Request(url, data=data, headers=headers or {}, method=method)
    try:
        with urllib.request.urlopen(req, timeout=20) as r:
            return r.status, r.read(200000).decode("utf-8", "replace")
    except urllib.error.HTTPError as e:
        return e.code, e.read(200000).decode("utf-8", "replace")
    except (OSError, ValueError):
        return 0, ""


def taken(status, refusals, body="", ok=None):
    """True: the value is taken. False: refused. None: the program gave no clear answer."""
    if status in refusals:
        return False
    if status == 0 or status >= 500 or (ok is not None and not ok(status, body)):
        return None
    return True


def livekit_token(key, secret):
    part = lambda d: base64.urlsafe_b64encode(json.dumps(d).encode()).rstrip(b"=")  # noqa: E731
    now = int(time.time())
    head = part({"alg": "HS256", "typ": "JWT"}) + b"." + part({"iss": key, "nbf": now - 10, "exp": now + 60, "video": {"roomList": True}})
    return (head + b"." + base64.urlsafe_b64encode(hmac.new(secret.encode(), head, hashlib.sha256).digest()).rstrip(b"=")).decode()


def rsa_modulus(config):
    m = re.search(r"((?:^      .*\n)+)", config[config.find("\n  keys:\n"):], re.M) if "\n  keys:\n" in config else None
    if not m:
        return ""
    r = subprocess.run(["openssl", "rsa", "-noout", "-modulus"], input=re.sub(r"^      ", "", m.group(1), flags=re.M), capture_output=True, text=True)
    hexa = r.stdout.strip().partition("=")[2]
    return base64.urlsafe_b64encode(bytes.fromhex(hexa)).rstrip(b"=").decode() if r.returncode == 0 and hexa else ""


def probes(a, run=subprocess.run):
    """label -> a question to the running program: does it take the value that this Box holds?"""
    bearer = lambda v: {"Authorization": f"Bearer {v}"}  # noqa: E731

    def value(label):
        name = next(p[1] for p in PAIRS if p[0] == label)
        return lambda box: box.value(label, name)

    def database(name, user_name, user_default):
        def ask(box):
            word = env_get(box.env, name)
            user = env_get(box.env, user_name) or user_default
            # By the address of the container, because the server trusts its own local socket.
            sh = 'read -r PGPASSWORD; export PGPASSWORD; exec psql -h "$(hostname -i | cut -d" " -f1)" -U "$1" -d postgres -Atc "SELECT 1"'
            r = run(["docker", "exec", "-i", a.pg_container, "sh", "-c", sh, "sh", user], input=word + "\n", capture_output=True, text=True)
            return True if r.returncode == 0 else (False if "password authentication failed" in r.stderr else None)
        return ask

    def as_token(box):
        s, b = call(a.chat_url + "/_matrix/client/v3/account/whoami", bearer(value("appservice as_token")(box)))
        return taken(s, (401, 403), b, lambda s, _: s == 200)

    def hs_token(box):
        s, b = call(a.app_url + "/_matrix/app/v1/users/@secret-check:none", bearer(value("appservice hs_token")(box)))
        return taken(s, (401, 403), b, lambda s, b: s == 200 or "errcode" in b)

    def livekit(box):
        word = livekit_token(value("livekit api key")(box), value("livekit api secret")(box))
        s, _ = call(a.call_url + "/twirp/livekit.RoomService/ListRooms", {**bearer(word), "Content-Type": "application/json"}, b"{}")
        return taken(s, (401, 403), ok=lambda s, _: s == 200)

    def oidc(box):
        form = urllib.parse.urlencode({"client_id": env_get(box.env, "OIDC_MAS_CLIENT_ID") or "mas-upstream", "client_secret": value("oidc client secret")(box)}).encode()
        s, b = call(a.app_url + "/oauth/token", data=form)
        return taken(s, (401,), b, lambda _, b: "unsupported_grant_type" in b)

    def mas_synapse(box):
        s, b = call(a.chat_url + "/_synapse/mas/query_user?localpart=secret-check", bearer(value("mas-synapse secret")(box)))
        return taken(s, (401, 403), b, lambda _, b: "M_UNRECOGNIZED" not in b)

    def stream(box):
        s, _ = call(a.app_url + "/internal/broadcast/jobs", {"X-Broadcast-Secret": value("stream server secret")(box)})
        return taken(s, (401, 403), ok=lambda s, _: s == 200)

    def mail(box):
        s, _ = call(a.app_url + "/internal/mail/check", {"X-Node-Mail-Secret": value("mail server secret")(box)}, b"")
        return taken(s, (401, 403), ok=lambda s, _: s == 200)

    def device(box):
        url = a.device_url or env_get(box.env, "DEVICE_CONTROL_URL")
        s, _ = call(url + "/system", {"X-Device-Token": value("device control token")(box)}) if url else (0, "")
        return taken(s, (401, 403), ok=lambda s, _: s == 200)

    def mas_keys(box):
        s, b = call(a.mas_url + "/oauth2/keys.json")
        mine = rsa_modulus(box.texts.get("mas", ""))
        return (mine in b) if s == 200 and mine else None

    return {
        "appservice as_token": (as_token, value("appservice as_token")),
        "appservice hs_token": (hs_token, value("appservice hs_token")),
        "livekit api key and secret": (livekit, lambda b: value("livekit api key")(b) + value("livekit api secret")(b)),
        "oidc client secret": (oidc, value("oidc client secret")),
        "mas-synapse secret": (mas_synapse, value("mas-synapse secret")),
        "stream server secret": (stream, value("stream server secret")),
        "mail server secret": (mail, value("mail server secret")),
        "device control token": (device, value("device control token")),
        "database password": (database("DB_PASSWORD", "DB_USERNAME", "fc_user"), lambda b: env_get(b.env, "DB_PASSWORD")),
        "replication password": (database("REPL_PASSWORD", "PG_REPL_USER", "replicator"), lambda b: env_get(b.env, "REPL_PASSWORD")),
        "MAS signing keys": (mas_keys, lambda b: rsa_modulus(b.texts.get("mas", ""))),
    }


def check(box, old, a, run=subprocess.run):
    """One line per secret of this box. Returns 1 when a value of now is not taken or one of before still is."""
    rows, left, _ = box.pairs()
    absent = {label for label, _ in left}
    if {"livekit api key", "livekit api secret"} & absent:
        absent.add("livekit api key and secret")
    bad = 0
    words = {True: "taken", False: "REFUSED", None: "NO ANSWER"}
    for label, (ask, value) in probes(a, run).items():
        now = value(box)
        if label in absent or not now:
            continue
        got = ask(box)
        line = f"{label}: the value of now is {words[got]}"
        bad += got is not True
        before = value(old) if old else ""
        if before and before != now:
            was = ask(old)
            line += ", the value of before is " + {True: "STILL TAKEN", False: "refused", None: "NOT ANSWERED"}[was]
            bad += was is not False
        elif old:
            line += ", not rolled since that backup"
        print(line)
    print("check passed" if not bad else f"check failed: {bad} answers are not as they must be")
    return 1 if bad else 0


def main(argv=None):
    home = os.path.expanduser("~" + os.environ.get("SUDO_USER", ""))
    ap = argparse.ArgumentParser(description="Roll the shared secrets of one box.")
    ap.add_argument("--root", default=os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..")))
    ap.add_argument("--dry-run", action="store_true")
    what = ap.add_mutually_exclusive_group()
    what.add_argument("--db-only", action="store_true", help="roll only the database passwords")
    what.add_argument("--mas-keys", action="store_true", help="roll only the MAS encryption key and signing keys (people sign in to chat again)")
    what.add_argument("--list", action="store_true", help="name each secret and how it is rolled; change nothing")
    what.add_argument("--check", action="store_true", help="ask the running programs whether they take the values of now")
    ap.add_argument("--old", help="with --check: a backup folder of an earlier roll, whose values must be refused")
    ap.add_argument("--device-token-file", default=os.path.join(home, ".config", "statecraft-device", "token"))
    ap.add_argument("--pg-container", default="fc_postgres")
    ap.add_argument("--app-url", default="http://127.0.0.1:8080")
    ap.add_argument("--chat-url", default="http://127.0.0.1:8008")
    ap.add_argument("--mas-url", default="http://127.0.0.1:8090")
    ap.add_argument("--call-url", default="http://127.0.0.1:7880")
    ap.add_argument("--device-url", default="", help="default: DEVICE_CONTROL_URL of .env")
    a = ap.parse_args(argv)
    if not os.path.isfile(os.path.join(a.root, ".env")):
        return refuse(["there is no .env in " + a.root])
    box = Box(a.root, a.device_token_file)
    if a.list:
        return show_list(box)
    if a.check:
        old = Box(a.old, os.path.join(a.old, DEVICE_BACKUP)) if a.old else None
        return check(box, old, a)
    if a.mas_keys:
        return roll_mas_keys(box, a.dry_run)
    if a.db_only:
        return roll_db(box, a.dry_run, a.pg_container)
    return roll_pairs(box, a.dry_run)


if __name__ == "__main__":
    sys.exit(main())
