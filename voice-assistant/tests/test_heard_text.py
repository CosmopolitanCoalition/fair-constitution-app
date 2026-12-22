"""Work row W-0795: a phrase goes to the voice loop as text (statecraft_voice/heard.py).

  python -m unittest voice-assistant/tests/test_heard_text.py

No microphone, speaker, speech service or node is used.
"""
import os
import sys
import types
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import heard  # noqa: E402


class Loop:
    def __init__(self, answer):
        self.SESSION = {"id": ""}
        self.answer = answer
        self.routed = []
        self.said = []

    def route(self, text):
        self.routed.append((text, self.SESSION["id"]))
        return self.answer

    def say(self, text, voice=None):
        self.said.append(text)


class Screen:
    def __init__(self, fail=False):
        self.posts = []
        self.fail = fail

    def post(self, name, body):
        if self.fail:
            raise OSError("no node")
        self.posts.append((name, body))


class HeardTextTest(unittest.TestCase):
    def test_the_phrase_takes_the_way_of_heard_words(self):
        loop, screen = Loop({"speech": "It is nine.", "follow": False, "window": 0, "fault": None, "ignored": False}), Screen()
        out = heard.send("  what   time is it ", loop=loop, screen=screen, pause=lambda s: None)
        self.assertEqual(loop.routed[0][0], "what time is it")
        self.assertTrue(loop.routed[0][1])   # one listening session, as after a wake word
        self.assertEqual([p[1]["state"] for p in screen.posts], ["thinking", "speaking", "idle"])
        self.assertEqual(screen.posts[0][1]["heard"], "what time is it")
        self.assertEqual(out["answer_words"], 3)
        self.assertTrue(out["ok"])
        self.assertNotIn("answer", out)      # the words of the answer are not printed
        self.assertEqual(loop.said, [])      # no sound without --speak

    def test_speak_says_the_answer_and_show_prints_it(self):
        loop = Loop({"speech": "Done.", "follow": True, "window": 8, "fault": None, "ignored": False})
        out = heard.send("add milk", speak=True, show=True, loop=loop, screen=Screen(), pause=lambda s: None)
        self.assertEqual(loop.said, ["Done."])
        self.assertEqual(out["answer"], "Done.")
        self.assertTrue(out["follow"])
        self.assertEqual(out["window"], 8)

    def test_a_failure_is_reported_and_a_dead_screen_does_not_stop_the_phrase(self):
        loop = Loop({"speech": "The node does not answer.", "follow": False, "window": 0, "fault": "node_down", "ignored": False})
        out = heard.send("hello", loop=loop, screen=Screen(fail=True), pause=lambda s: None)
        self.assertFalse(out["ok"])
        self.assertEqual(out["fault"], "node_down")

    def test_no_phrase_is_refused(self):
        self.assertEqual(heard.send("   ", loop=Loop({}), screen=Screen()), {"ok": False, "error": "no phrase"})


if __name__ == "__main__":
    unittest.main()
