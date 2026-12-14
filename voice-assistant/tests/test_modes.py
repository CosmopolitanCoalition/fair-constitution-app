"""Tests of the assistant modes part of the room voice loop (lane assistant-modes, W-0733).

  python -m unittest discover -s voice-assistant/tests

The loop keeps the mode an answer carries, gives the primed words as a short hint, and knows when it
dictates. No node, microphone or speech service is used."""
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import modes  # noqa: E402

NETWORK = {"key": "network", "name": "Network", "primed": ["router", "packet loss", "Zabbix"], "dictation": False, "end_words": []}
DICTATION = {"key": "dictation", "name": "Dictation", "primed": ["end dictation"], "dictation": True, "end_words": ["end dictation"]}


class Modes(unittest.TestCase):
    def setUp(self):
        modes.CURRENT["mode"] = None

    def test_an_answer_with_a_mode_changes_the_kept_mode(self):
        self.assertEqual(modes.take({"assistant_mode": NETWORK})["key"], "network")
        # An answer with no mode, or with a broken one, keeps the mode.
        self.assertEqual(modes.take({"speech": "Done."})["key"], "network")
        self.assertEqual(modes.take({"assistant_mode": {"name": "no key"}})["key"], "network")
        self.assertEqual(modes.take(None)["key"], "network")

    def test_the_hint_is_the_primed_words_and_never_longer_than_the_limit(self):
        self.assertEqual(modes.prompt(), "")
        modes.take({"assistant_mode": NETWORK})
        self.assertEqual(modes.prompt(limit=200), "router, packet loss, Zabbix")
        # A hint that does not fit is cut after the last whole phrase.
        self.assertEqual(modes.prompt(limit=20), "router, packet loss")
        self.assertEqual(modes.prompt(limit=3), "")
        self.assertEqual(modes.prompt(limit=0), "")

    def test_dictation_is_known_from_the_mode(self):
        self.assertFalse(modes.dictating())
        modes.take({"assistant_mode": DICTATION})
        self.assertTrue(modes.dictating())
        modes.take({"assistant_mode": NETWORK})
        self.assertFalse(modes.dictating())


if __name__ == "__main__":
    unittest.main()
