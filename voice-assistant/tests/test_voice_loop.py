"""Tests of the parts of the room voice loop that need no microphone, speaker or speech service.

  python -m unittest discover -s voice-assistant/tests

The end of a request, the failure sentences and the failure codes, and what the microphone does after
an answer (W-0551). Each runs on any box."""
import os
import socket
import sys
import unittest
import urllib.error

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import failures, listening, loop  # noqa: E402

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


class AfterAnswer(unittest.TestCase):
    """W-0551: the microphone closes after an answer that asked nothing."""
    CFG = {"followup_s": 6, "max_followups": 2}

    def test_an_answer_that_asks_nothing_closes_the_microphone(self):
        self.assertEqual(loop.after_answer({"follow": False, "window": 0, "fault": None}, self.CFG, 1), "close")
        # A failure asks nothing either.
        self.assertEqual(loop.after_answer({"follow": False, "window": 0, "fault": "node_down"}, self.CFG, 1), "close")

    def test_an_approval_question_waits_for_a_yes_or_no_without_the_wake_word(self):
        self.assertEqual(loop.after_answer({"follow": False, "window": 8, "fault": None}, self.CFG, 1), "window")

    def test_a_question_keeps_the_microphone_open_until_the_follow_ups_run_out(self):
        asked = {"follow": True, "window": 0, "fault": None}
        self.assertEqual(loop.after_answer(asked, self.CFG, 1), "follow")
        self.assertEqual(loop.after_answer(asked, self.CFG, 2), "follow")
        self.assertEqual(loop.after_answer(asked, self.CFG, 3), "close")
        self.assertEqual(loop.after_answer(asked, {"followup_s": 0, "max_followups": 2}, 1), "close")

    def test_a_dictation_or_a_guided_flow_keeps_it_open(self):
        asked = {"follow": True, "window": 0, "fault": None}
        self.assertEqual(loop.after_answer(asked, self.CFG, 9, dictating=True), "follow")
        self.assertEqual(loop.after_answer(asked, self.CFG, 9, flow_active=True), "follow")
        # Even then, an answer that asks nothing closes it.
        self.assertEqual(loop.after_answer({"follow": False, "window": 0}, self.CFG, 1, dictating=True), "close")

    def test_the_main_loop_uses_this_rule(self):
        import inspect
        self.assertIn("after_answer(res, cfg, follow", inspect.getsource(loop.main))


if __name__ == "__main__":
    unittest.main()
