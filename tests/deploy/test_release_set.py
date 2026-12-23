"""The file set of a release holds every file its two readers ask for, with matching checksums (W-0816).

The light install (scripts/install/light-install.sh) and the update page of a node
(device-control/node_update.py) read the same release. This test makes a release in a temp git folder
with the REAL scripts/release/make_release.py and release_set.py, serves the set from 127.0.0.1, and
reads it back with the real functions of both readers: the checksum rule of light_lib.sh and the
download, the checksum and the unpack of node_update.py. It also reads the tag run
(.github/workflows/release.yml) and scripts/release/build-release.sh as text.

No network beyond 127.0.0.1, no Docker, no tag, no push and no release on the code host.
Run: python3 -m unittest tests/deploy/test_release_set.py
"""

from pathlib import Path
import functools
import hashlib
import http.server
import importlib.util
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import threading
import unittest

REPO = Path(__file__).resolve().parents[2]
V = "1.2.3"
BASH = shutil.which("bash")


def load(path, name):
    spec = importlib.util.spec_from_file_location(name, path)
    mod = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(mod)
    return mod


def sha(path):
    return hashlib.sha256(Path(path).read_bytes()).hexdigest()


class ReleaseSetTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.tmp = Path(tempfile.mkdtemp(prefix="release-set-"))
        src = cls.tmp / "src"
        (src / "scripts/release").mkdir(parents=True)
        (src / "public/build/assets").mkdir(parents=True)
        (src / "public/i18n").mkdir(parents=True)
        for f in ("make_release.py", "release_set.py", "build-release.sh"):
            shutil.copy(REPO / "scripts/release" / f, src / "scripts/release" / f)
        (src / "public/build/manifest.json").write_text('{"app.js": {"file": "assets/app-1.js"}}\n', encoding="utf-8")
        (src / "public/build/assets/app-1.js").write_text("console.log(1)\n", encoding="utf-8")
        (src / "public/i18n/en.json").write_text('{"hello": "Hello"}\n', encoding="utf-8")
        (src / ".gitignore").write_text("/public/build/\n/public/i18n/\n/storage/app/\n/dist/\n", encoding="utf-8")
        (src / "notes.txt").write_text("The first release.\n", encoding="utf-8")
        cls.src = src
        cls.git("init", "-q", ".")
        cls.git("config", "core.autocrlf", "false")
        cls.git("add", "-A")
        cls.git("-c", "user.name=test", "-c", "user.email=test@example.org", "commit", "-q", "-m", "code")
        cls.run_py("make_release.py", V, "--notes", "notes.txt", "--assets", "public/build")
        cls.manifest = json.loads((src / "RELEASE.json").read_text(encoding="utf-8"))
        cls.desk_file = src / "storage/app/releases" / cls.manifest["assets"]["name"]
        cls.rs = load(src / "scripts/release/release_set.py", "release_set_under_test")

    @classmethod
    def tearDownClass(cls):
        shutil.rmtree(cls.tmp, ignore_errors=True)

    @classmethod
    def git(cls, *args):
        subprocess.run(["git", "-C", str(cls.src), *args], check=True, capture_output=True)

    @classmethod
    def run_py(cls, script, *args, ok=True):
        r = subprocess.run([sys.executable, str(cls.src / "scripts/release" / script), *args], cwd=cls.src, capture_output=True, text=True)
        if ok and r.returncode:
            raise AssertionError("%s %s failed: %s%s" % (script, " ".join(args), r.stdout, r.stderr))
        return r

    def new_set(self, name):
        """A folder with the light files of the release and the interface file, with its checksum list."""
        d = self.tmp / name
        shutil.rmtree(d, ignore_errors=True)
        d.mkdir()
        (d / ("cga-assets-%s.tar.gz" % V)).write_bytes(b"interface files of the light install")
        (d / ("images-%s.txt" % V)).write_text("app=registry.example.org/app@sha256:%s\n" % ("a" * 64), encoding="utf-8")
        (d / "VERSION").write_text(V + "\n", encoding="utf-8")
        self.run_py("release_set.py", "interface", V, "--out", str(d), "--build", "public/build")
        self.run_py("release_set.py", "sums", V, str(d))
        return d

    def check(self, d):
        return self.run_py("release_set.py", "check", V, str(d), ok=False)

    # ------------------------------------------------------------------ the set
    def test_a_whole_set_passes_and_names_every_file(self):
        d = self.new_set("whole")
        r = self.check(d)
        self.assertEqual(r.returncode, 0, r.stdout)
        for name in ("cga-assets-%s.tar.gz" % V, "images-%s.txt" % V, "VERSION", "interface-build-%s.tar.gz" % V, "SHA256SUMS"):
            self.assertIn(name, r.stdout)
            self.assertTrue((d / name).is_file(), name)

    def test_the_interface_file_made_from_the_same_build_has_the_bytes_of_release_json(self):
        d = self.new_set("same")
        name = self.manifest["assets"]["name"]
        self.assertEqual(name, "interface-build-%s.tar.gz" % V)
        self.assertEqual(sha(d / name), self.manifest["assets"]["sha256"])
        self.assertEqual(sha(d / name), sha(self.desk_file), "the file of the desk and the file made again differ")
        self.assertFalse((d / ".made").exists(), "the work folder stayed in the set")

    def test_a_set_with_no_interface_file_is_refused_because_the_update_page_would_stop(self):
        d = self.new_set("nointerface")
        (d / self.manifest["assets"]["name"]).unlink()
        r = self.check(d)
        self.assertEqual(r.returncode, 1)
        self.assertIn("RELEASE.json names it: the update page stops at its download", r.stdout)

    def test_a_changed_interface_file_is_refused(self):
        d = self.new_set("changed")
        (d / self.manifest["assets"]["name"]).write_bytes(b"other bytes")
        r = self.check(d)
        self.assertEqual(r.returncode, 1)
        self.assertIn("differs from the sha256 in RELEASE.json", r.stdout)

    def test_each_missing_or_changed_light_file_is_a_fault(self):
        for name in ("cga-assets-%s.tar.gz" % V, "images-%s.txt" % V, "VERSION", "SHA256SUMS"):
            d = self.new_set("missing")
            (d / name).unlink()
            r = self.check(d)
            self.assertEqual(r.returncode, 1, name)
            self.assertIn(name, r.stdout)
        d = self.new_set("damaged")
        (d / ("cga-assets-%s.tar.gz" % V)).write_bytes(b"damaged")
        self.assertIn("differs from SHA256SUMS", self.check(d).stdout)
        d = self.new_set("otherversion")
        (d / "VERSION").write_text("9.9.9\n", encoding="utf-8")
        self.run_py("release_set.py", "sums", V, str(d))
        self.assertIn("VERSION does not hold %s" % V, self.check(d).stdout)
        d = self.new_set("nodigest")
        (d / ("images-%s.txt" % V)).write_text("app=registry.example.org/app:latest\n", encoding="utf-8")
        self.run_py("release_set.py", "sums", V, str(d))
        self.assertIn("does not name the app image by its checksum", self.check(d).stdout)
        # A placeholder after sha256: is not a checksum (local release 0.9.0-rc1, 2026-12-23).
        d = self.new_set("placeholder")
        (d / ("images-%s.txt" % V)).write_text("app=registry.example.org/app@sha256:(not pushed)\n", encoding="utf-8")
        self.run_py("release_set.py", "sums", V, str(d))
        self.assertIn("does not name the app image by its checksum", self.check(d).stdout)
        # The set of a build with no push names the image on this computer by its own checksum.
        d = self.new_set("localimage")
        (d / ("images-%s.txt" % V)).write_text("app=registry.example.org/app:%s\napp_id=sha256:%s\n" % (V, "b" * 64), encoding="utf-8")
        self.run_py("release_set.py", "sums", V, str(d))
        self.assertEqual(self.check(d).returncode, 0, self.check(d).stdout)

    def test_a_file_in_no_checksum_list_is_a_fault(self):
        d = self.new_set("stray")
        (d / "notes-for-me.txt").write_text("x", encoding="utf-8")
        r = self.check(d)
        self.assertEqual(r.returncode, 1)
        self.assertIn("notes-for-me.txt is in the folder and in no checksum list", r.stdout)

    def test_a_build_with_other_bytes_is_not_taken_and_the_desk_file_is(self):
        other = self.tmp / "otherbuild/build"
        (other / "assets").mkdir(parents=True)
        (other / "manifest.json").write_text('{"app.js": {"file": "assets/app-2.js"}}\n', encoding="utf-8")
        (other / "assets/app-2.js").write_text("console.log(2)\n", encoding="utf-8")
        d = self.tmp / "other"
        d.mkdir()
        r = self.run_py("release_set.py", "interface", V, "--out", str(d), "--build", str(other), ok=False)
        self.assertEqual(r.returncode, 3, r.stdout + r.stderr)
        self.assertIn("No file has the sha256 RELEASE.json holds", r.stderr)
        self.assertEqual([p.name for p in d.iterdir()], [], "a file with other bytes went into the set")
        r = self.run_py("release_set.py", "interface", V, "--out", str(d), "--build", str(other), "--have", str(self.desk_file))
        self.assertEqual(sha(d / self.manifest["assets"]["name"]), self.manifest["assets"]["sha256"])

    def test_release_json_of_another_version_is_refused(self):
        d = self.new_set("wrongversion")
        r = self.run_py("release_set.py", "check", "4.5.6", str(d), ok=False)
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("is for version %s, not for 4.5.6" % V, r.stdout + r.stderr)

    # ------------------------------------------------------------------ the two readers
    def test_the_names_of_the_set_are_the_names_the_readers_ask_for(self):
        light = (REPO / "scripts/install/light-install.sh").read_text(encoding="utf-8")
        self.assertIn('download "$REL_URL/SHA256SUMS"', light)
        self.assertIn('for f in "images-$VERSION.txt" "cga-assets-$VERSION.tar.gz"; do', light)
        self.assertIn('"$BASE/latest/download/VERSION"', light)
        self.assertIn('REL_URL="$BASE/download/v$VERSION"', light)
        self.assertEqual(sorted(self.rs.light_names(V)), sorted(["images-%s.txt" % V, "cga-assets-%s.tar.gz" % V, "VERSION"]))
        box = (REPO / "device-control/node_update.py").read_text(encoding="utf-8")
        self.assertIn('ASSET = re.compile(r"%s")' % self.rs.ASSET.pattern, box, "the name rule of the interface file differs from the box")
        self.assertIn('self.box.download("%s/%s/%s" % (base.rstrip("/"), self.spec["tag"], assets["name"]), path)', box)
        self.assertIn('if file_sha(path) != assets["sha256"]:', box)
        self.assertIn('"https://github.com/%s/releases/download"', box)
        make = (REPO / "scripts/release/make_release.py").read_text(encoding="utf-8")
        self.assertIn('name = "interface-build-%s.tar.gz" % version', make)

    def test_both_readers_read_the_same_set_from_a_local_address(self):
        d = self.new_set("served")
        site = self.tmp / "site"
        (site / "download").mkdir(parents=True)
        (site / "latest/download").mkdir(parents=True)
        shutil.copytree(d, site / "download" / ("v" + V))
        shutil.copy(d / "VERSION", site / "latest/download/VERSION")
        class Quiet(http.server.SimpleHTTPRequestHandler):
            def log_message(self, *args):
                pass
        handler = functools.partial(Quiet, directory=str(site))
        server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), handler)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        base = "http://127.0.0.1:%d" % server.server_address[1]
        try:
            box = load(REPO / "device-control/node_update.py", "node_update_under_test")
            got = self.tmp / "got"
            got.mkdir()
            # The update page: the address form, the download, the checksum and the unpack of the box.
            assets = self.manifest["assets"]
            self.assertTrue(box.ASSET.match(assets["name"]))
            path = got / assets["name"]
            box.Box().download("%s/%s/%s" % ((base + "/download").rstrip("/"), "v" + V, assets["name"]), str(path))
            self.assertEqual(box.file_sha(str(path)), assets["sha256"])
            box.safe_extract(str(path), str(got / "build"))
            self.assertTrue((got / "build/manifest.json").is_file())
            self.assertTrue((got / "build/i18n/en.json").is_file(), "the texts of the interface are not in the file")
            # The light install: the newest version, then each file against the checksum list, by its own rule.
            latest = got / "VERSION"
            box.Box().download(base + "/latest/download/VERSION", str(latest))
            self.assertEqual(latest.read_text(encoding="utf-8").strip(), V)
            rel = "%s/download/v%s" % (base, V)
            for name in ("SHA256SUMS", "images-%s.txt" % V, "cga-assets-%s.tar.gz" % V):
                box.Box().download("%s/%s" % (rel, name), str(got / name))
            if BASH:
                for name in ("images-%s.txt" % V, "cga-assets-%s.tar.gz" % V):
                    r = subprocess.run([BASH, "-c", '. "$1"; cga_verify_file "$2" "$3" "$4"', "_", (REPO / "scripts/install/light_lib.sh").as_posix(),
                                        (got / name).as_posix(), (got / "SHA256SUMS").as_posix(), name], capture_output=True, text=True)
                    self.assertEqual(r.returncode, 0, "%s: the checksum rule of the light install refuses the file: %s" % (name, r.stderr))
                (got / ("cga-assets-%s.tar.gz" % V)).write_bytes(b"changed on the way")
                r = subprocess.run([BASH, "-c", '. "$1"; cga_verify_file "$2" "$3" "$4"', "_", (REPO / "scripts/install/light_lib.sh").as_posix(),
                                    (got / ("cga-assets-%s.tar.gz" % V)).as_posix(), (got / "SHA256SUMS").as_posix(), "cga-assets-%s.tar.gz" % V], capture_output=True)
                self.assertNotEqual(r.returncode, 0, "a changed file passed the checksum rule of the light install")
            else:
                sums = self.rs.read_sums(str(got / "SHA256SUMS"))
                for name in ("images-%s.txt" % V, "cga-assets-%s.tar.gz" % V):
                    self.assertEqual(sums[name], sha(got / name))
        finally:
            server.shutdown()
            server.server_close()

    # ------------------------------------------------------------------ the installer images
    def test_an_installer_image_goes_in_parts_and_joins_to_the_same_bytes(self):
        d = self.new_set("installers")
        image = self.tmp / "statecraft-pi5.img.xz"
        image.write_bytes(os.urandom(5 * 1024 * 1024 + 123))
        small = self.tmp / "statecraft-pi3.img.xz"
        small.write_bytes(os.urandom(1000))
        self.run_py("release_set.py", "installers", str(d), str(image), str(small), "--part-mb", "2")
        names = sorted(p.name for p in d.iterdir())
        for part in ("statecraft-pi5.img.xz.part-01", "statecraft-pi5.img.xz.part-02", "statecraft-pi5.img.xz.part-03", "statecraft-pi3.img.xz", "INSTALLERS.sha256"):
            self.assertIn(part, names)
        self.assertNotIn("statecraft-pi5.img.xz", names)
        listing = (d / "INSTALLERS.sha256").read_text(encoding="utf-8")
        self.assertIn("# whole %s %d 3 statecraft-pi5.img.xz" % (sha(image), image.stat().st_size), listing)
        self.assertIn("# whole %s 1000 0 statecraft-pi3.img.xz" % sha(small), listing)
        self.assertEqual(self.check(d).returncode, 0, self.check(d).stdout)
        if shutil.which("sha256sum"):
            r = subprocess.run(["sha256sum", "-c", "--quiet", "INSTALLERS.sha256"], cwd=d, capture_output=True, text=True)
            self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        out = self.tmp / "joined.img.xz"
        self.run_py("release_set.py", "join", str(d), "statecraft-pi5.img.xz", "--out", str(out))
        self.assertEqual(sha(out), sha(image))
        (d / "statecraft-pi5.img.xz.part-02").write_bytes(b"damaged")
        r = self.check(d)
        self.assertEqual(r.returncode, 1)
        self.assertIn("statecraft-pi5.img.xz.part-02 differs from INSTALLERS.sha256", r.stdout)
        r = self.run_py("release_set.py", "join", str(d), "statecraft-pi5.img.xz", "--out", str(self.tmp / "bad.img.xz"), ok=False)
        self.assertNotEqual(r.returncode, 0)
        self.assertFalse((self.tmp / "bad.img.xz").exists(), "a joined image with a damaged part was written")

    def test_a_part_of_two_gib_or_more_is_refused(self):
        r = self.run_py("release_set.py", "installers", str(self.tmp / "big"), str(self.desk_file), "--part-mb", "2048", ok=False)
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("2 GiB", r.stdout + r.stderr)
        self.assertLess(1900 * 1024 * 1024, self.rs.HOST_LIMIT)

    # ------------------------------------------------------------------ the two publish paths
    def test_the_tag_run_attaches_the_interface_file_and_checks_the_set_before_it_attaches(self):
        import yaml
        text = (REPO / ".github/workflows/release.yml").read_text(encoding="utf-8")
        flow = yaml.safe_load(text)
        steps = flow["jobs"]["publish"]["steps"]
        runs = [s.get("run", "") for s in steps]
        idx = lambda needle: next(i for i, r in enumerate(runs) if needle in r)
        self.assertLess(idx("release_set.py interface"), idx("release_set.py check"))
        both = runs[idx("release_set.py check")]
        self.assertLess(both.index("release_set.py sums"), both.index("release_set.py check"))
        self.assertLess(idx("release_set.py check"), idx("gh release upload"))
        self.assertLess(idx("release_set.py check"), idx("gh release create"))
        self.assertIn("--clobber release-set/*", runs[idx("gh release upload")])
        self.assertIn("gh release download", runs[idx("release_set.py interface")], "the file the desk attached is not looked for")
        made = [s.get("run", "") for s in flow["jobs"]["assets"]["steps"]]
        self.assertTrue(any("release_set.py interface" in r and "--build public/build" in r for r in made))
        self.assertTrue(any("actions/checkout" in str(s.get("uses", "")) for s in steps), "the publish job has no RELEASE.json to read")
        # The run starts on a tag a person pushed. It makes no tag and pushes no commit.
        self.assertNotRegex(text, r"\bgit (tag|push|commit)\b")

    def test_the_desk_script_publishes_nothing_without_push_and_checks_the_set_first(self):
        text = (REPO / "scripts/release/build-release.sh").read_text(encoding="utf-8")
        self.assertLess(text.index('"$SET" check "$VERSION" "$OUT"'), text.index("gh release create"))
        self.assertIn('--have "storage/app/releases/interface-build-$VERSION.tar.gz"', text)
        self.assertNotRegex(text, r"\bgit (tag|push|commit)\b")
        if not BASH:
            self.skipTest("no bash on this machine")
        r = subprocess.run([BASH, "scripts/release/build-release.sh", V, "--dry-run"], cwd=self.src, capture_output=True, text=True)
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertNotIn("gh release", r.stdout)
        self.assertIn("Nothing was pushed or published", r.stdout)
        self.assertRegex(r.stdout, r"would write dist/%s/images-%s\.txt with app=\S+:%s app_id=sha256:" % (re.escape(V), re.escape(V), re.escape(V)))
        r = subprocess.run([BASH, "scripts/release/build-release.sh", V, "--push", "--dry-run"], cwd=self.src, capture_output=True, text=True)
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertIn("[dry run] $ gh release create v%s" % V, r.stdout)
        r = subprocess.run([BASH, "scripts/release/build-release.sh", "7.7.7", "--push", "--dry-run"], cwd=self.src, capture_output=True, text=True)
        self.assertEqual(r.returncode, 1, "a release with no RELEASE.json of its version would be published")
        self.assertIn("Nothing was published", r.stdout + r.stderr)


if __name__ == "__main__":
    unittest.main()
