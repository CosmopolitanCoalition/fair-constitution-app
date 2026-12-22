"""Every container of the node can start on both processor types (amd64 and arm64).

The official postgis/postgis image is built for amd64 only (read from its registry on 2026-12-22).
The install scripts set POSTGIS_IMAGE in .env on an arm64 host (a Raspberry Pi). So no file may name
that image as a fixed text: each place takes it from POSTGIS_IMAGE. Found from Discovery, the small
ARM box: docker/patroni/Dockerfile named it as fixed text, so the high-availability database could
not be built on arm64.

Reads the files as text and as YAML. No Docker and no network is needed.
Run: python3 -m unittest tests/deploy/test_arm_images.py
"""

from pathlib import Path
import re
import unittest

import yaml


REPO = Path(__file__).resolve().parents[2]
AMD64_ONLY = "postgis/postgis"
VARIABLE = re.compile(r"^\$\{POSTGIS_IMAGE(:-[^}]*)?\}$")


class Loader(yaml.SafeLoader):
    """Reads the compose tags (!reset, !override) as the plain value they mark."""


def _plain(loader, suffix, node):
    if isinstance(node, yaml.MappingNode):
        return loader.construct_mapping(node)
    if isinstance(node, yaml.SequenceNode):
        return loader.construct_sequence(node)
    return loader.construct_scalar(node)


Loader.add_multi_constructor("!", _plain)


def read(path):
    return yaml.load(path.read_text(encoding="utf-8"), Loader=Loader) or {}


def compose_files():
    return sorted(REPO.glob("docker-compose*.yml"))


def dockerfiles():
    return sorted(p for p in (REPO / "docker").rglob("Dockerfile*") if p.is_file())


class ArmImagesTest(unittest.TestCase):
    def test_no_dockerfile_starts_from_the_amd64_only_image_as_fixed_text(self):
        for path in dockerfiles():
            for line in path.read_text(encoding="utf-8").splitlines():
                if line.strip().upper().startswith("FROM "):
                    self.assertNotIn(AMD64_ONLY, line, f"{path.relative_to(REPO)}: {line.strip()}")

    def test_a_dockerfile_that_takes_the_database_image_declares_the_argument_before_from(self):
        text = (REPO / "docker/patroni/Dockerfile").read_text(encoding="utf-8")
        lines = [l.strip() for l in text.splitlines() if l.strip() and not l.strip().startswith("#")]
        self.assertEqual(lines[0], "ARG POSTGIS_IMAGE=postgis/postgis:17-3.5")
        self.assertEqual(lines[1], "FROM ${POSTGIS_IMAGE}")

    def test_no_compose_service_names_the_amd64_only_image_as_fixed_text(self):
        for path in compose_files():
            doc = read(path)
            for name, svc in (doc.get("services") or {}).items():
                image = str((svc or {}).get("image") or "")
                if AMD64_ONLY in image:
                    self.assertRegex(image, VARIABLE, f"{path.name}: service {name}")

    def test_each_build_of_the_patroni_image_gets_the_database_image_of_the_host(self):
        seen = 0
        for path in compose_files():
            doc = read(path)
            for name, svc in (doc.get("services") or {}).items():
                build = (svc or {}).get("build")
                if isinstance(build, dict) and str(build.get("dockerfile") or "").endswith("docker/patroni/Dockerfile"):
                    seen += 1
                    arg = str((build.get("args") or {}).get("POSTGIS_IMAGE") or "")
                    self.assertRegex(arg, VARIABLE, f"{path.name}: service {name}")
        self.assertGreaterEqual(seen, 2)

    def test_the_install_scripts_choose_the_arm_image_on_an_arm_host(self):
        for name in ("get-started.sh", "deploy.sh"):
            text = (REPO / name).read_text(encoding="utf-8")
            self.assertRegex(text, r"POSTGIS_IMAGE[ =]imresamu/postgis:17-3\.5", name)
        self.assertIn("${POSTGIS_IMAGE:-imresamu/postgis:17-3.5}",
                      (REPO / "docker-compose.light.yml").read_text(encoding="utf-8"))


if __name__ == "__main__":
    unittest.main()
