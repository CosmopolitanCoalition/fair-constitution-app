"""The light compose profile (light-install lane, W-0722).

Reads docker-compose.light.yml as YAML. No Docker is needed.

Run: python3 -m unittest discover -s tests/deploy -p 'test_light_compose.py' -v
"""

from pathlib import Path
import re
import unittest

import yaml


REPO = Path(__file__).resolve().parents[2]
LIGHT = REPO / "docker-compose.light.yml"

INTENDED = {"nginx", "app", "postgres", "redis", "worker", "scheduler"}
NEVER = {"etl", "horizon", "vite", "matrix", "mas", "livekit", "mediamtx", "ollama", "voice", "tlsproxy", "tunnel", "relay"}


class LightComposeTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.doc = yaml.safe_load(LIGHT.read_text(encoding="utf-8"))
        cls.services = cls.doc["services"]

    def started_with(self, profiles):
        """The services `docker compose up` starts with these profiles on."""
        out = set()
        for name, svc in self.services.items():
            own = svc.get("profiles") or []
            if not own or set(own) & set(profiles):
                out.add(name)
        return out

    def test_the_light_profile_names_only_the_intended_services(self):
        self.assertEqual(self.started_with(["light"]), INTENDED)

    def test_without_the_profile_nothing_starts(self):
        self.assertEqual(self.started_with([]), set())

    def test_the_etl_the_large_queue_and_the_model_servers_are_absent(self):
        self.assertEqual(set(self.services) & NEVER, set())

    def test_nothing_is_built_on_the_box(self):
        for name, svc in self.services.items():
            self.assertNotIn("build", svc, f"{name} must name an image, not a build")
            self.assertIn("image", svc, f"{name} names an image")

    def test_every_service_has_a_memory_cap_from_env(self):
        for name, svc in self.services.items():
            self.assertRegex(str(svc.get("mem_limit", "")), r"^\$\{[A-Z_]+:-\d+m\}$", name)
            self.assertRegex(str(svc.get("memswap_limit", "")), r"^\$\{[A-Z_]+:-\d+m\}$", name)

    def test_the_app_image_is_pinned_by_the_installer(self):
        for name in ("app", "worker", "scheduler"):
            self.assertIn("CGA_APP_IMAGE", self.services[name]["image"], name)

    def test_the_database_gets_the_profile_name_and_its_memory(self):
        env = self.services["postgres"]["environment"]
        self.assertEqual(env["CGA_MEM_PROFILE"], "light")
        self.assertIn("POSTGRES_MEM_LIMIT", env["CGA_DB_MEM_LIMIT"])
        command = " ".join(self.services["postgres"]["command"])
        for key in ("PG_SYNC_COMMIT", "PG_CHECKPOINT_TIMEOUT", "PG_WAL_COMPRESSION"):
            self.assertIn(key, command)

    def test_the_community_engines_are_off_in_the_app_services(self):
        for name in ("app", "worker", "scheduler"):
            env = self.services[name]["environment"]
            self.assertEqual(env["CGA_INSTALL_PROFILE"], "light", name)
            self.assertIn("false", str(env["CGA_ENGINE_PUMPS"]), name)
            self.assertIn("true", str(env["CGA_CLOCKS_FROZEN"]), name)

    def test_the_interface_files_come_from_the_release_folder(self):
        vols = " ".join(self.services["app"]["volumes"])
        self.assertIn("/public/build:/var/www/html/public/build:ro", vols)
        self.assertNotRegex(vols, r"(^|\s)\.:/var/www/html")

    def test_the_queue_host_resolves_to_the_one_redis(self):
        aliases = self.services["redis"]["networks"]["fc_network"]["aliases"]
        self.assertIn("redis_queue", aliases)


if __name__ == "__main__":
    unittest.main()
