#!/usr/bin/env python3
"""The file set of one release: every file its two readers ask for, with matching checksums (W-0816).

A release v<version> has two readers:
  the light install (scripts/install/light-install.sh) downloads SHA256SUMS, images-<version>.txt and
      cga-assets-<version>.tar.gz, and VERSION for the newest release;
  the update page of a node (device-control/node_update.py) reads RELEASE.json inside the tag and, when
      that file names one, downloads interface-build-<version>.tar.gz and checks it against the sha256
      RELEASE.json holds.
A release that lacks one of these files stops one reader at its download. This program puts the two
sets together and checks them. It also carries the installer images (the USB stick, the Raspberry Pi
cards): a release file of the code host may not be larger than 2 GiB, so a larger image goes in parts.

  release_set.py interface <version> --out DIR [--build public/build] [--have FILE ...]
        Puts the interface file RELEASE.json names into DIR. A candidate is the archive made now from
        --build (the same bytes for the same files) or a file given with --have. Only a candidate with
        the sha256 of RELEASE.json is taken. Exit 3: no candidate has it. Exit 0 and no file: RELEASE.json
        names no interface file.
  release_set.py sums <version> DIR
        Writes DIR/SHA256SUMS over the files of the set that are in DIR.
  release_set.py installers DIR FILE [FILE ...] [--part-mb N]
        Copies each installer image into DIR, in parts of at most N MB (default 1900) when it is larger,
        and writes DIR/INSTALLERS.sha256: one line for each file in DIR and one "# whole" line for each image.
  release_set.py join DIR NAME --out FILE
        Makes one installer image again from its parts and checks it against its "# whole" line.
  release_set.py check <version> DIR
        Checks that DIR holds every file both readers ask for, that every checksum holds, and that no
        file of the set is outside its checksum list. Exit 1 with one line for each fault.

Every command takes --release-json FILE (default RELEASE.json at the top of the repository). Nothing is
pushed, tagged or published by this program.
"""
import argparse
import hashlib
import importlib.util
import json
import os
import re
import shutil
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.realpath(os.path.join(HERE, "..", ".."))
VERSION = re.compile(r"^[0-9][0-9A-Za-z.-]{0,38}$")
ASSET = re.compile(r"^[A-Za-z0-9._-]{1,100}\.tar\.gz$")       # the same rule as device-control/node_update.py
PLAIN = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$")
HEX = re.compile(r"^[0-9a-f]{64}$")
HOST_LIMIT = 2 * 1024 ** 3                                     # the largest release file of the code host


def file_sha(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def light_names(version):
    """The files the light install downloads (scripts/install/light-install.sh)."""
    return ["cga-assets-%s.tar.gz" % version, "images-%s.txt" % version, "VERSION"]


def manifest(path, version):
    """RELEASE.json, or None when the file is absent. A file for another version is refused."""
    try:
        with open(path, encoding="utf-8") as f:
            m = json.load(f)
    except OSError:
        return None
    except ValueError:
        raise SystemExit("%s is not a JSON file." % path)
    if not isinstance(m, dict) or m.get("version") != version:
        raise SystemExit("%s is for version %s, not for %s. Run scripts/release/make_release.py first." % (path, m.get("version") if isinstance(m, dict) else "?", version))
    return m


def interface_of(m):
    """(name, sha256) of the interface file RELEASE.json names, or None."""
    a = m.get("assets") if isinstance(m, dict) else None
    if not isinstance(a, dict):
        return None
    name, digest = str(a.get("name", "")), str(a.get("sha256", ""))
    if not ASSET.match(name) or not HEX.match(digest):
        raise SystemExit("RELEASE.json names an interface file with a name or a sha256 that is not plain.")
    return name, digest


def cmd_interface(a):
    m = manifest(a.release_json, a.version)
    if m is None:
        raise SystemExit("There is no %s. Run scripts/release/make_release.py first." % a.release_json)
    want = interface_of(m)
    if want is None:
        print("RELEASE.json names no interface file: a box builds the interface itself. Nothing to add.")
        return 0
    name, digest = want
    os.makedirs(a.out, exist_ok=True)
    target = os.path.join(a.out, name)
    seen = []
    for have in a.have or []:
        if os.path.isfile(have):
            got = file_sha(have)
            seen.append("%s  %s" % (got, have))
            if got == digest:
                if os.path.realpath(have) != os.path.realpath(target):
                    shutil.copyfile(have, target)
                print("The interface file of RELEASE.json is in the set: %s (from %s)." % (name, have))
                return 0
    if a.build:
        source = os.path.realpath(a.build)
        if not os.path.isfile(os.path.join(source, "manifest.json")):
            raise SystemExit("The interface folder %s has no manifest.json. Build the interface first." % a.build)
        spec = importlib.util.spec_from_file_location("make_release", os.path.join(HERE, "make_release.py"))
        mr = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mr)
        work = os.path.join(a.out, ".made")
        made_name, made, got = mr.interface_archive(source, a.version, work)
        seen.append("%s  made now from %s" % (got, a.build))
        if made_name == name and got == digest:
            os.replace(made, target)
            shutil.rmtree(work, ignore_errors=True)
            print("The interface file of RELEASE.json is in the set: %s (made now, the same bytes)." % name)
            return 0
        shutil.rmtree(work, ignore_errors=True)
    print("No file has the sha256 RELEASE.json holds for %s (%s)." % (name, digest), file=sys.stderr)
    for line in seen:
        print("  " + line, file=sys.stderr)
    print("The update page would stop at its download. Give the file make_release.py wrote (storage/app/releases/%s) with --have." % name, file=sys.stderr)
    return 3


def set_names(version, m):
    names = light_names(version)
    want = interface_of(m) if m else None
    if want:
        names.append(want[0])
    return names


def cmd_sums(a):
    m = manifest(a.release_json, a.version)
    lines = []
    for name in sorted(set_names(a.version, m)):
        path = os.path.join(a.dir, name)
        if os.path.isfile(path):
            lines.append("%s  %s\n" % (file_sha(path), name))
    with open(os.path.join(a.dir, "SHA256SUMS"), "w", encoding="utf-8", newline="\n") as f:
        f.writelines(lines)
    sys.stdout.writelines(lines)
    return 0


def read_sums(path):
    """{name: sha256} of a checksum list; comment lines are left out."""
    out = {}
    with open(path, encoding="utf-8") as f:
        for line in f:
            line = line.rstrip("\r\n")
            if not line or line.startswith("#"):
                continue
            m = re.match(r"^([0-9a-f]{64}) [ *](.+)$", line)
            if not m:
                raise SystemExit("%s holds a line that is not a checksum line." % path)
            out[m.group(2)] = m.group(1)
    return out


def whole_lines(path):
    """[(name, sha256, bytes, parts)] of the "# whole" lines of INSTALLERS.sha256."""
    out = []
    with open(path, encoding="utf-8") as f:
        for line in f:
            m = re.match(r"^# whole ([0-9a-f]{64}) ([0-9]+) ([0-9]+) (\S+)$", line.rstrip("\r\n"))
            if m:
                out.append((m.group(4), m.group(1), int(m.group(2)), int(m.group(3))))
    return out


def part_name(name, i):
    return "%s.part-%02d" % (name, i)


def cmd_installers(a):
    limit = a.part_mb * 1024 * 1024
    if limit <= 0 or limit >= HOST_LIMIT:
        raise SystemExit("--part-mb must be above 0 and below 2048: the code host takes no release file of 2 GiB or more.")
    os.makedirs(a.dir, exist_ok=True)
    lines, wholes = [], []
    for src in a.files:
        name = os.path.basename(src)
        if not PLAIN.match(name) or not os.path.isfile(src):
            raise SystemExit("No installer image with a plain name at %s." % src)
        size, whole, parts = os.path.getsize(src), hashlib.sha256(), 0
        with open(src, "rb") as f:
            if size <= limit:
                target, parts = os.path.join(a.dir, name), 0
                h = hashlib.sha256()
                with open(target + ".new", "wb") as out:
                    for chunk in iter(lambda: f.read(1 << 20), b""):
                        out.write(chunk); h.update(chunk); whole.update(chunk)
                os.replace(target + ".new", target)
                lines.append("%s  %s\n" % (h.hexdigest(), name))
            else:
                left = size
                while left > 0:
                    parts += 1
                    pn, h, take = part_name(name, parts), hashlib.sha256(), min(limit, left)
                    with open(os.path.join(a.dir, pn + ".new"), "wb") as out:
                        while take > 0:
                            chunk = f.read(min(1 << 20, take))
                            if not chunk:
                                raise SystemExit("The image %s changed while it was read." % src)
                            out.write(chunk); h.update(chunk); whole.update(chunk)
                            take -= len(chunk); left -= len(chunk)
                    os.replace(os.path.join(a.dir, pn + ".new"), os.path.join(a.dir, pn))
                    lines.append("%s  %s\n" % (h.hexdigest(), pn))
                    print("  %s: part %d, %d MB left" % (name, parts, left // 1048576))
        wholes.append("# whole %s %d %d %s\n" % (whole.hexdigest(), size, parts, name))
    head = ["# The installer images of this release. A line \"# whole <sha256> <bytes> <parts> <name>\" names one image.\n",
            "# parts 0: the image is one file. Otherwise join the parts in order: cat <name>.part-* > <name>\n",
            "# (scripts/release/release_set.py join does it and checks the result).\n"]
    with open(os.path.join(a.dir, "INSTALLERS.sha256"), "w", encoding="utf-8", newline="\n") as f:
        f.writelines(head + wholes + sorted(lines))
    sys.stdout.writelines(wholes + sorted(lines))
    return 0


def cmd_join(a):
    listing = os.path.join(a.dir, "INSTALLERS.sha256")
    found = [w for w in whole_lines(listing) if w[0] == a.name]
    if not found:
        raise SystemExit("INSTALLERS.sha256 names no image %s." % a.name)
    name, digest, size, parts = found[0]
    sums, h, written = read_sums(listing), hashlib.sha256(), 0
    sources = [name] if parts == 0 else [part_name(name, i) for i in range(1, parts + 1)]
    with open(a.out + ".new", "wb") as out:
        for s in sources:
            path = os.path.join(a.dir, s)
            if not os.path.isfile(path) or file_sha(path) != sums.get(s):
                out.close(); os.remove(a.out + ".new")
                raise SystemExit("The file %s is absent or differs from its checksum." % s)
            with open(path, "rb") as f:
                for chunk in iter(lambda: f.read(1 << 20), b""):
                    out.write(chunk); h.update(chunk); written += len(chunk)
    if h.hexdigest() != digest or written != size:
        os.remove(a.out + ".new")
        raise SystemExit("The joined image differs from its checksum. Nothing was written.")
    os.replace(a.out + ".new", a.out)
    print("%s  %s" % (digest, a.out))
    return 0


def faults_of(version, folder, release_json):
    """Every fault of the release set in folder, as text lines."""
    faults = []
    m = manifest(release_json, version)
    if m is None:
        faults.append("There is no %s: the update page reads it inside the tag." % release_json)
    want = interface_of(m) if m else None
    sums_path = os.path.join(folder, "SHA256SUMS")
    sums = read_sums(sums_path) if os.path.isfile(sums_path) else None
    if sums is None:
        faults.append("SHA256SUMS is absent: the light install stops at its first download.")
        sums = {}
    for name in light_names(version):
        path = os.path.join(folder, name)
        if not os.path.isfile(path):
            faults.append("%s is absent: the light install stops at its download." % name)
        elif name not in sums:
            faults.append("%s is not in SHA256SUMS: the light install refuses it." % name)
        elif file_sha(path) != sums[name]:
            faults.append("%s differs from SHA256SUMS: the light install refuses it." % name)
    vpath = os.path.join(folder, "VERSION")
    if os.path.isfile(vpath):
        with open(vpath, encoding="utf-8") as f:
            if f.read().strip() != version:
                faults.append("VERSION does not hold %s: the light install would ask for another release." % version)
    ipath = os.path.join(folder, "images-%s.txt" % version)
    if os.path.isfile(ipath):
        with open(ipath, encoding="utf-8") as f:
            app = [line.strip() for line in f if line.startswith("app=")]
        with open(ipath, encoding="utf-8") as f:
            ids = [line.strip() for line in f if line.startswith("app_id=")]
        # A whole checksum, 64 hex digits: a placeholder text after sha256: names no image.
        if not app or not (re.search(r"@sha256:[0-9a-f]{64}$", app[0]) or (ids and re.match(r"^app_id=sha256:[0-9a-f]{64}$", ids[0]))):
            faults.append("images-%s.txt does not name the app image by its checksum: the light install starts nothing." % version)
    if want:
        name, digest = want
        path = os.path.join(folder, name)
        if not os.path.isfile(path):
            faults.append("%s is absent, and RELEASE.json names it: the update page stops at its download." % name)
        else:
            got = file_sha(path)
            if got != digest:
                faults.append("%s differs from the sha256 in RELEASE.json: the update page refuses it." % name)
            if sums.get(name) != got:
                faults.append("%s is not in SHA256SUMS with its checksum." % name)
    listing = os.path.join(folder, "INSTALLERS.sha256")
    inst = {}
    if os.path.isfile(listing):
        inst = read_sums(listing)
        for name, digest in sorted(inst.items()):
            path = os.path.join(folder, name)
            if not os.path.isfile(path):
                faults.append("The installer file %s is absent." % name)
            elif os.path.getsize(path) >= HOST_LIMIT:
                faults.append("The installer file %s is 2 GiB or larger: the code host refuses it. Make parts (release_set.py installers)." % name)
            elif file_sha(path) != digest:
                faults.append("The installer file %s differs from INSTALLERS.sha256." % name)
        for name, digest, size, parts in whole_lines(listing):
            need = [name] if parts == 0 else [part_name(name, i) for i in range(1, parts + 1)]
            if any(n not in inst for n in need):
                faults.append("The installer image %s has a part that INSTALLERS.sha256 does not list." % name)
                continue
            h, total = hashlib.sha256(), 0
            for n in need:
                p = os.path.join(folder, n)
                if os.path.isfile(p):
                    with open(p, "rb") as f:
                        for chunk in iter(lambda: f.read(1 << 20), b""):
                            h.update(chunk); total += len(chunk)
            if h.hexdigest() != digest or total != size:
                faults.append("The installer image %s, joined from its files, differs from its checksum." % name)
    known = set(sums) | set(inst) | {"SHA256SUMS", "INSTALLERS.sha256"}
    for name in sorted(os.listdir(folder)):
        if os.path.isfile(os.path.join(folder, name)) and name not in known:
            faults.append("%s is in the folder and in no checksum list." % name)
    return faults


def cmd_check(a):
    faults = faults_of(a.version, a.dir, a.release_json)
    for line in faults:
        print("FAULT: " + line)
    if faults:
        print("%d faults. The release set is not ready." % len(faults))
        return 1
    m = manifest(a.release_json, a.version)
    print("The release set %s is whole: %s." % (a.version, ", ".join(sorted(set_names(a.version, m) + ["SHA256SUMS"]))))
    return 0


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = ap.add_subparsers(dest="cmd", required=True)

    def version(v):
        if not VERSION.match(v):
            raise argparse.ArgumentTypeError("give a version such as 2027.1.0")
        return v
    for name in ("interface", "sums", "installers", "join", "check"):
        p = sub.add_parser(name)
        p.add_argument("--release-json", default=os.path.join(ROOT, "RELEASE.json"))
        if name in ("interface", "sums", "check"):
            p.add_argument("version", type=version)
        if name == "interface":
            p.add_argument("--out", required=True)
            p.add_argument("--build")
            p.add_argument("--have", action="append")
        else:
            p.add_argument("dir")
        if name == "installers":
            p.add_argument("files", nargs="+")
            p.add_argument("--part-mb", type=int, default=1900)
        if name == "join":
            p.add_argument("name")
            p.add_argument("--out", required=True)
    a = ap.parse_args(argv)
    return {"interface": cmd_interface, "sums": cmd_sums, "installers": cmd_installers, "join": cmd_join, "check": cmd_check}[a.cmd](a)


if __name__ == "__main__":
    sys.exit(main())
