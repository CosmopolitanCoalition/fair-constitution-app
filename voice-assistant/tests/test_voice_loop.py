"""Tests of the parts of the room voice loop that need no microphone, speaker or speech service.

  python -m unittest discover -s voice-assistant/tests

The end of a request, the failure sentences and the failure codes. Each runs on any box."""
import os
import socket
import sys
import unittest
import urllib.error

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import failures, listening  # noqa: E402

CFG = {"silence_ms": 1400, "mid_sentence_ms": 2600, "listen_max_s": 60}


class EndOfRequest(unittest.TestCase):
    def test_a_finished_sentence_ends_on_the_short_pause(self):
        self.assertEqual(listening.pause_needed("Turn on the kitchen lights.", CFG), 1.4)
        self.assertEqual(listening.ended(1.5, 5, "Turn on the kitchen lights", CFG), "pause")

    def test_a_sentence_that_stops_mid_way_waits_for_the_longer_pause(self):
        for words in ("When I get home tonight I would like the", "Add milk and", "Remind me to,", "Play some music..."):
            self.assertEqual(listening.pause_needed(words, CFG), 2.6, words)
            self.assertIsNone(listening.ended(1.5, 8, words, CFG), words)
            self.assertEqual(listening.ended(2.7, 8, words, CFG), "pause", words)

    def test_the_request_never_runs_past_the_limit(self):
        self.assertEqual(listening.ended(0.1, 60, "and then the", CFG), "limit")
        self.assertEqual(listening.ended(0.1, 20, "and", CFG, max_s=20), "limit")

    def test_no_words_yet_uses_the_short_pause(self):
        self.assertEqual(listening.pause_needed("", CFG), 1.4)
        self.assertFalse(listening.unfinished(""))

    def test_the_limits_come_from_the_settings(self):
        cfg = {"silence_ms": 800, "mid_sentence_ms": 500, "listen_max_s": 10}
        # A mid sentence pause is never shorter than the normal pause.
        self.assertEqual(listening.pause_needed("and the", cfg), 0.8)
        self.assertEqual(listening.ended(0.1, 10, "", cfg), "limit")


class Failures(unittest.TestCase):
    def test_each_failure_is_one_plain_sentence_that_says_what_to_do(self):
        for code, text in failures.SENTENCES.items():
            self.assertTrue(text.endswith("."), code)
            self.assertEqual(text.count("."), 1, code)
            self.assertIn(", so ", text, code)
            self.assertNotIn("\u2014", text, code)

    def test_the_codes_the_loop_finds_itself(self):
        self.assertEqual(failures.for_http(401), "key_refused")
        self.assertEqual(failures.for_http(403), "key_refused")
        self.assertEqual(failures.for_http(500), "server_error")
        self.assertEqual(failures.for_exception(urllib.error.URLError("refused")), "node_down")
        self.assertEqual(failures.for_exception(socket.timeout()), "node_down")
        self.assertEqual(failures.for_exception(ConnectionRefusedError()), "node_down")
        self.assertEqual(failures.for_exception(ValueError("bad json")), "server_error")
        self.assertEqual(failures.sentence("unknown"), failures.SENTENCES["server_error"])

    def test_the_loop_and_the_node_say_the_same_sentences(self):
        here = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        with open(os.path.join(here, "app", "Services", "Assistant", "Voice", "VoiceFailures.php"), encoding="utf-8") as f:
            php = f.read()
        for code, text in failures.SENTENCES.items():
            self.assertIn("'%s' => '%s'" % (code, text), php, code)


if __name__ == "__main__":
    unittest.main()
