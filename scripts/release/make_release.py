#!/usr/bin/env python3
"""Make the release files of one version of the node (W-0650, lane node-update).

  python3 scripts/release/make_release.py 2027.1.0 --notes notes.txt [--since v2026.12.0] [--assets public/build]
  python3 scripts/release/make_release.py --check            check RELEASE.sha256 against the staged files

It writes and stages two files at the top of the repository:
  RELEASE.json    the version, the release notes, the database changes since the last release and the ones
                  that cannot be taken back (a down step that is missing or empty), and the prebuilt interface
                  archive with its SHA-256 when --assets is given
  RELEASE.sha256  the SHA-256 of every file of the release, as git stores it, one "hash  path" line each
The update page of a node reads RELEASE.json, and the box checks every file of the tag against RELEASE.sha256
before it changes anything (device-control/node_update.py).

It changes nothing else, commits nothing and pushes nothing. The steps after it are printed at the end:
commit the two files, make the tag v<version> (a signed tag when you have a signing key), push the branch and
the tag, and make the release on the code source with the notes and the interface archive.
"""
import argparse
import gzip
import hashlib
import io
import json
import os
import re
import subprocess
import sys
import tarfile
import threading

ROOT = os.path.realpath(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", ".."))
VERSION = re.compile(r"^[0-9][0-9A-Za-z.-]{0,38}$")
DOWN = re.compile(r"function\s+down\s*\([^)]*\)\s*(?::\s*void\s*)?\{(?P<body>(?:[^{}]|\{[^{}]*\})*)\}", re.S)
OWN = ("RELEASE.json", "RELEASE.sha256")


def git(args, inp=None):
    r = subprocess.run(["git", "-C", ROOT] + args, input=inp, capture_output=True)
    if r.returncode:
        raise SystemExit("git %s failed: %s" % (args[0], r.stderr.decode("utf-8", "replace").strip()[:300]))
    return r.stdout.decode("utf-8", "replace")


def staged_files():
    """(path, object id) of every staged file. A submodule or a link to another repository stops the release."""
    out = []
    for line in git(["ls-files", "-s", "-z"]).split("\0"):
        if not line:
            continue
        meta, _, path = line.partition("\t")
        mode, oid, stage = meta.split()
        if mode == "160000" or stage != "0":
            raise SystemExit("The release cannot hold a submodule or an unmerged file: %s" % path)
        out.append((path, oid))
    return out


def hash_objects(oids):
    """The SHA-256 of each git object, read in one git cat-file process."""
    p = subprocess.Popen(["git", "-C", ROOT, "cat-file", "--batch"], stdin=subprocess.PIPE, stdout=subprocess.PIPE)

    def feed():
        for o in oids:
            p.stdin.write((o + "\n").encode())
        p.stdin.close()
    threading.Thread(target=feed, daemon=True).start()
    out = {}
    for _ in oids:
        head = p.stdout.readline().decode().split()
        left, h = int(head[2]), hashlib.sha256()
        while left > 0:
            chunk = p.stdout.read(min(left, 1 << 20))
            h.update(chunk)
            left -= len(chunk)
        p.stdout.read(1)
        out[head[0]] = h.hexdigest()
    p.wait()
    return out


def sums_text():
    files = [(p, o) for p, o in staged_files() if p != "RELEASE.sha256"]
    sums = hash_objects(sorted({o for _, o in files}))
    return "".join("%s  %s\n" % (sums[o], p) for p, o in sorted(files))


def irreversible(path):
    """True when a migration has no down step, or one that does nothing."""
    try:
        with open(os.path.join(ROOT, path), encoding="utf-8") as f:
            text = f.read()
    except OSError:
        return False
    m = DOWN.search(text)
    if not m:
        return True
    body = re.sub(r"//[^\n]*|/\*.*?\*/|#[^\n]*", "", m.group("body"), flags=re.S).strip()
    return body in ("", "return;")


def interface_archive(source, version, folder=None):
    """A gzip tar of the built interface files under build/ and of the texts beside them (public/i18n)
    under i18n/, the same bytes for the same files. folder: where the file goes (default
    storage/app/releases; scripts/release/release_set.py gives the folder of the release set)."""
    # storage/app is outside git, so the archive is never part of the release files themselves.
    folder = folder or os.path.join(ROOT, "storage", "app", "releases")
    os.makedirs(folder, exist_ok=True)
    name = "interface-build-%s.tar.gz" % version
    target = os.path.join(folder, name)
    raw = io.BytesIO()
    with tarfile.open(fileobj=raw, mode="w") as t:
        for part, start in (("build/", source), ("i18n/", os.path.join(os.path.dirname(source), "i18n"))):
            for top, dirs, files in os.walk(start):
                dirs.sort()
                for f in sorted(files):
                    full = os.path.join(top, f)
                    if os.path.islink(full):
                        continue
                    info = tarfile.TarInfo(part + os.path.relpath(full, start).replace(os.sep, "/"))
                    info.size, info.mtime, info.mode = os.path.getsize(full), 0, 0o644
                    with open(full, "rb") as fh:
                        t.addfile(info, fh)
    with open(target, "wb") as out:
        with gzip.GzipFile(fileobj=out, mode="wb", mtime=0) as gz:
            gz.write(raw.getvalue())
    with open(target, "rb") as f:
        return name, target, hashlib.sha256(f.read()).hexdigest()


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("version", nargs="?")
    ap.add_argument("--notes", help="a text file with the release notes")
    ap.add_argument("--since", help="the tag of the last release (default: the newest v* tag)")
    ap.add_argument("--assets", help="the folder of the built interface files, for example public/build")
    ap.add_argument("--check", action="store_true", help="check RELEASE.sha256 against the staged files")
    a = ap.parse_args()

    if a.check:
        try:
            with open(os.path.join(ROOT, "RELEASE.sha256"), encoding="utf-8") as f:
                have = f.read()
        except OSError:
            raise SystemExit("There is no RELEASE.sha256.")
        if have != sums_text():
            raise SystemExit("RELEASE.sha256 does not match the staged files.")
        print("RELEASE.sha256 matches the staged files.")
        return 0

    if not a.version or not VERSION.match(a.version):
        raise SystemExit("Give a version such as 2027.1.0.")
    dirty = [line for line in git(["status", "--porcelain", "--untracked-files=no"]).splitlines() if line[3:] not in OWN]
    if dirty:
        raise SystemExit("Commit or put away the changes first:\n" + "\n".join(dirty[:20]))
    since = a.since
    if since is None:
        try:
            since = git(["describe", "--tags", "--abbrev=0", "--match", "v*"]).strip() or None
        except SystemExit:
            since = None
    added = [p for p in git(["diff", "--name-only", "--diff-filter=A", since, "HEAD", "--", "database/migrations"]).splitlines() if p.endswith(".php")] if since else []
    notes = ""
    if a.notes:
        with open(a.notes, encoding="utf-8") as f:
            notes = f.read().strip()
    manifest = {
        "version": a.version,
        "tag": "v" + a.version,
        "since": since,
        "notes": notes,
        "migrations": [os.path.basename(p) for p in added],
        "irreversible": [os.path.basename(p) for p in added if irreversible(p)],
        "assets": None,
    }
    if a.assets:
        source = os.path.realpath(os.path.join(ROOT, a.assets))
        if not os.path.isfile(os.path.join(source, "manifest.json")):
            raise SystemExit("The interface folder has no manifest.json. Build the interface first.")
        name, path, digest = interface_archive(source, a.version)
        manifest["assets"] = {"name": name, "sha256": digest}
        print("Interface archive: %s" % path)
    with open(os.path.join(ROOT, "RELEASE.json"), "w", encoding="utf-8", newline="\n") as f:
        json.dump(manifest, f, indent=2)
        f.write("\n")
    git(["add", "RELEASE.json"])
    with open(os.path.join(ROOT, "RELEASE.sha256"), "w", encoding="utf-8", newline="\n") as f:
        f.write(sums_text())
    git(["add", "RELEASE.sha256"])
    count = len(staged_files()) - 1
    print("RELEASE.json and RELEASE.sha256 are written and staged: %d files listed." % count)
    if manifest["irreversible"]:
        print("Database changes that cannot be taken back: " + ", ".join(manifest["irreversible"]))
    print("Next steps:")
    print("  git commit -m \"Release %s\"" % a.version)
    print("  git tag -s v%s -m \"Release %s\"     (or -a when you have no signing key)" % (a.version, a.version))
    print("  git push origin main v%s" % a.version)
    print("  bash scripts/release/build-release.sh %s --push     (makes the release v%s with every file the update page" % (a.version, a.version))
    print("  and the light install read%s; docs/operations/release/PUBLISH.md has the whole order)" % (": " + manifest["assets"]["name"] + " is attached from storage/app/releases" if manifest["assets"] else ""))
    return 0


if __name__ == "__main__":
    sys.exit(main())
