"""The tests of the room voice loop do not read the settings of the box they run on.

Found on Discovery (Raspberry Pi 3B+, a satellite box) on 2026-12-22: one test of a full box read
~/.config/statecraft-voice/settings.json of the box, saw mode satellite and failed. Here the workout
tests run again in a new process whose settings folder says satellite, and then full. Both must pass.
Run from voice-assistant/: python -m unittest tests.test_box_settings_stay_out"""
import json
import os
import subprocess
import sys
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


class BoxSettingsStayOut(unittest.TestCase):
    def run_with_mode(self, mode):
        with tempfile.TemporaryDirectory() as conf:
            with open(os.path.join(conf, "settings.json"), "w", encoding="utf-8") as f:
                json.dump({"mode": mode, "api_url": "http://127.0.0.1:9/api/v1/assistant/voice"}, f)
            env = dict(os.environ, STATECRAFT_VOICE_DIR=conf, STATECRAFT_VOICE_STATE=os.path.join(conf, "state"))
            env.pop("STATECRAFT_VOICE_MODE", None)
            return subprocess.run([sys.executable, "-m", "unittest", "tests.test_workout_words"], cwd=ROOT, env=env,
                                  capture_output=True, text=True, timeout=600)

    def test_the_workout_tests_pass_on_a_satellite_box(self):
        got = self.run_with_mode("satellite")
        self.assertEqual(got.returncode, 0, got.stderr[-2000:])

    def test_the_workout_tests_pass_on_a_full_box(self):
        got = self.run_with_mode("full")
        self.assertEqual(got.returncode, 0, got.stderr[-2000:])


if __name__ == "__main__":
    unittest.main()
