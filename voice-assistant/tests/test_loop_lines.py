"""The sentences the voice loop says by itself: in the language the node served, else in English."""
import ast
import os
import re
import sys
import unittest
from datetime import datetime

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.dirname(HERE))
from statecraft_voice import failures, flows, lines  # noqa: E402

PACKAGE = os.path.join(os.path.dirname(HERE), "statecraft_voice")


class LoopLinesTest(unittest.TestCase):
    def setUp(self):
        self.addCleanup(lines.take, None)
        self.addCleanup(flows.WORDS.update, {"w": None, "t": 0.0})
        lines.take(None)

    def test_the_english_is_said_when_the_node_served_nothing(self):
        at = datetime(2026, 12, 3, 19, 5)
        self.assertEqual("It is 7:05 P M.", lines.time_line(at))
        self.assertEqual("It is 12:00 A M.", lines.time_line(datetime(2026, 12, 3, 0, 0)))
        self.assertEqual("Today is Thursday, December 3.", lines.date_line(at))
        self.assertEqual("Please say: " + lines.phrases()[0], lines.line("learn_say", phrase=lines.phrases()[0]))
        self.assertEqual(failures.SENTENCES["node_down"], failures.sentence("node_down"))
        self.assertEqual(failures.SENTENCES["server_error"], failures.sentence("no_such_code"))

    def test_the_sentences_of_the_node_are_said_in_the_language_of_the_person(self):
        flows.use_words({"language": "xx", "say": {"miss": "MISS XX", "time": "XX {time}", "date": "{day} {month} XX {weekday}",
                                                   "fault_node_down": "DOWN XX", "learn_say": "{phrase} XX", "phrase_1": "P1"},
                         "clock": {"hours": 24, "days": ["d%d" % n for n in range(7)], "months": ["m%d" % n for n in range(12)]}})
        at = datetime(2026, 12, 3, 19, 5)
        self.assertEqual("MISS XX", lines.line("miss"))
        self.assertEqual("XX 19:05", lines.time_line(at))
        self.assertEqual("3 m11 XX d3", lines.date_line(at))
        self.assertEqual("DOWN XX", failures.sentence("node_down"))
        self.assertEqual("P1 XX", lines.line("learn_say", phrase=lines.phrases()[0]))
        # A sentence the node did not send is said in English, not left out.
        self.assertEqual(lines.ENGLISH["dictate_empty"], lines.line("dictate_empty"))
        # An older node sends no clock and no such sentence.
        flows.use_words({"language": "en", "say": {"parked": "x"}})
        self.assertEqual("It is 7:05 P M.", lines.time_line(at))

    def test_no_sentence_is_said_from_the_code_of_the_loop(self):
        """Every say(), cue() and returned sentence of the enrolment comes from lines.py. A log line is not said."""
        bad = []
        for name in ("loop.py", "speaker.py"):
            with open(os.path.join(PACKAGE, name), encoding="utf-8") as f:
                tree = ast.parse(f.read())
            for n in ast.walk(tree):
                if isinstance(n, ast.Call) and getattr(n.func, "id", "") in ("say", "cue", "speak"):
                    spots = n.args
                elif isinstance(n, ast.Return) and n.value is not None:
                    spots = [n.value]
                else:
                    continue
                for spot in spots:
                    bad += ["%s:%d %s" % (name, n.lineno, c.value) for c in ast.walk(spot)
                            if isinstance(c, ast.Constant) and isinstance(c.value, str) and re.match(r"[A-Z][a-z]* ?[a-z]*.*[.?!:]", c.value)]
        self.assertEqual([], bad)
        with open(os.path.join(PACKAGE, "loop.py"), encoding="utf-8") as f:
            self.assertNotIn("strftime(\"It is", f.read())


if __name__ == "__main__":
    unittest.main()
