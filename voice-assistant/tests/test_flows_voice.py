"""The guided flows by voice (lane F29-W1), with no microphone, speaker, speech service or node.

  python -m unittest discover -s voice-assistant/tests

  - The words that open a flow, and the words that do not.
  - Inside a flow every word goes to the flow address, with the closed token of the turn before.
  - Words the node passes go to the assistant.
  - Sealed words (a ballot's order) are in no log line, no state file, no screen update and no history.
  - A private answer of the node is said aloud and shown nowhere.

A fake stands in for the node and for the sound. What a real room does to the words (speech to
text of names, a noisy car) is not tested here."""
import contextlib
import io
import json
import os
import shutil
import sys
import tempfile
import unittest
import urllib.error
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import audio, config, flows, loop  # noqa: E402

ORDER = "Vesna Okonkwo then Tariq Bellweather then Ines Quillfeather"
READ_BACK = "Your order is: 1: Vesna Okonkwo. 2: Tariq Bellweather. 3: Ines Quillfeather. Say yes to keep it."


class Intents(unittest.TestCase):
    def test_words_that_open_a_practice(self):
        for said, name in (
            ("Practice a chamber vote.", "a chamber vote"),
            ("practise a chamber vote", "a chamber vote"),
            ("Teach me to vote", "vote"),
            ("teach me how to add a task", "add a task"),
            ("I want to practice the hearing", "the hearing"),
            ("Let's practice casting a ballot", "casting a ballot"),
            ("Learn to vote", "vote"),
            ("start the board vote practice", "board vote"),
        ):
            got = flows.intent(said)
            self.assertEqual(got, {"kind": "start", "name": name, "mode": "practice"}, said)

    def test_words_that_open_a_real_guide(self):
        for said, name in (
            ("Start the hearing guide.", "hearing"),
            ("open the chamber vote guide", "chamber vote"),
            ("Guide me through a chamber vote", "a chamber vote"),
            ("walk me through adding a task", "adding a task"),
            ("start the guide for the hearing", "the hearing"),
        ):
            self.assertEqual(flows.intent(said), {"kind": "start", "name": name, "mode": "real"}, said)

    def test_the_list_and_the_open_run(self):
        for said in ("What can I practice?", "what can i practise", "What can I learn here?", "List the guides", "what guides are there", "What can you teach me?"):
            self.assertEqual(flows.intent(said), {"kind": "list"}, said)
        for said in ("Continue the guide", "resume my practice", "Back to the guide.", "continue where I left off"):
            self.assertEqual(flows.intent(said), {"kind": "resume"}, said)

    def test_other_words_go_to_the_assistant(self):
        for said in ("What time is it", "turn on the kitchen lights", "next", "yes", "stop", "add milk to the list",
                     "what is on my calendar", "start the dishwasher", "open my calendar", "play some music", "practice"):
            self.assertIsNone(flows.intent(said), said)
            self.assertFalse(flows.takes(said), said)

    def test_the_patterns_are_the_patterns_of_the_node(self):
        """The loop chooses the address; the node decides. Both hold the same patterns (SpokenIntents.php)."""
        here = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        with open(os.path.join(here, "app", "Services", "Flows", "Spoken", "SpokenIntents.php"), encoding="utf-8") as f:
            php = f.read()
        for pattern in [flows.LIST.pattern, flows.RESUME.pattern] + [p.pattern for p, _ in flows.START] + [p.pattern for p, _ in flows.LOOSE]:
            self.assertIn("'/" + pattern + "/'", php, pattern)

    def test_loose_words_open_a_guide_only_by_a_whole_name_the_node_lists(self):
        """"How do I pair a screen" names a guide; "help me with my calendar" does not. The names come
        from the node (GET assistant/flows), so a new guide of the node needs no change here."""
        names = ["pair a screen", "pair screen", "make a routine", "routine", "sign a petition", "vote", "committee meeting"]
        for said, name in (
            ("How do I pair a screen?", "pair a screen"),
            ("help me make a routine", "make a routine"),
            ("Help me to sign a petition.", "sign a petition"),
            ("how can I vote", "vote"),
            ("how do i run a committee meeting", None),
        ):
            got = flows.intent(said, names=names)
            if name is None:
                self.assertIsNone(got, said)
            else:
                self.assertEqual(got, {"kind": "start", "name": name, "mode": "practice", "loose": True}, said)
        for said in ("help me with my calendar", "how do I get to the station", "help me find my keys", "how do i"):
            self.assertIsNone(flows.intent(said, names=names), said)
        # The strict words still need no list from the node.
        self.assertEqual(flows.intent("Practice a committee meeting", names=[]), {"kind": "start", "name": "a committee meeting", "mode": "practice"})
        self.assertEqual(flows.intent("Teach me to sign a petition", names=[]), {"kind": "start", "name": "sign a petition", "mode": "practice"})

    def test_the_names_are_read_from_the_node_and_kept_for_a_while(self):
        flows.NAMES.update(names=None, t=0.0)
        self.addCleanup(flows.NAMES.update, {"names": None, "t": 0.0})
        calls = []

        def get():
            calls.append(1)
            return {"flows": [{"id": "pair-screen", "names": ["pair screen", "pair a screen"]}, {"id": "make-routine", "names": ["Make a routine"]}, "junk"]}
        with mock.patch.object(flows, "settings", lambda: dict(config.DEFAULTS)):
            self.assertEqual(flows.known_names(now=1000.0, get=get), ["make a routine", "pair a screen", "pair screen"])
            flows.known_names(now=1000.0 + 599, get=get)
            self.assertEqual(len(calls), 1, "kept for flow_names_ttl_s")
            flows.known_names(now=1000.0 + 601, get=get)
            self.assertEqual(len(calls), 2)

            def down():
                raise urllib.error.URLError("down")
            flows.NAMES.update(names=None, t=0.0)
            self.assertEqual(flows.known_names(now=5000.0, get=down), [], "a node that does not answer gives no names")
            self.assertEqual(flows.known_names(now=5000.0 + 30, get=get), [], "and is asked again after a minute, not on every word")
            self.assertEqual(flows.known_names(now=5000.0 + 61, get=get), ["make a routine", "pair a screen", "pair screen"])


class Base(unittest.TestCase):
    def setUp(self):
        flows.clear()
        self.addCleanup(flows.clear)
        self.cfg = dict(config.DEFAULTS, live_port=0, rooms=False, log_level="info")
        p = mock.patch.object(flows, "settings", lambda: dict(self.cfg))
        p.start()
        self.addCleanup(p.stop)


class Place(Base):
    def node(self, *answers):
        sent, left = [], list(answers)

        def post(body):
            sent.append(dict(body))
            a = left.pop(0)
            if isinstance(a, Exception):
                raise a
            return a
        return sent, post

    def test_the_token_goes_back_with_the_next_words(self):
        sent, post = self.node(
            {"mode": "flow", "speech": "Practice: Add a task. Say next to go on.", "follow": True, "active": True, "carry": "tok-1", "wants": "next", "flow": "add-task"},
            {"mode": "flow", "speech": "When is it due? 1: Today. 2: Tomorrow.", "follow": True, "active": True, "carry": "tok-2", "wants": "option", "flow": "add-task"},
            {"mode": "flow", "speech": "I stopped the guide.", "follow": False, "active": False, "carry": None},
        )
        a = flows.ask("practice adding a task", post=post, now=100.0)
        self.assertEqual((a["speech"], a["follow"], a["fault"], a["private"]), ("Practice: Add a task. Say next to go on.", True, None, False))
        self.assertTrue(flows.active(now=101.0))
        self.assertTrue(flows.takes("next", now=101.0), "inside a flow every word is for the flow")
        flows.ask("next", post=post, now=101.0)
        self.assertEqual(sent[0], {"message": "practice adding a task"})
        self.assertEqual(sent[1], {"message": "next", "carry": "tok-1"})
        a = flows.ask("stop", post=post, now=102.0)
        self.assertEqual(sent[2]["carry"], "tok-2")
        self.assertFalse(a["follow"])
        self.assertFalse(flows.active(now=103.0), "the node ended the flow")
        self.assertFalse(flows.takes("next", now=103.0))

    def test_words_the_node_passes_go_to_the_assistant(self):
        _, post = self.node({"mode": "pass", "speech": ""})
        self.assertIsNone(flows.ask("practice the piano piece", post=post))
        self.assertFalse(flows.active())

    def test_an_older_node_without_the_flow_address_passes(self):
        _, post = self.node(urllib.error.HTTPError("u", 404, "Not Found", {}, None))
        self.assertIsNone(flows.ask("what can i practice", post=post))

    def test_a_failure_is_said_and_keeps_the_place(self):
        _, post = self.node(
            {"mode": "flow", "speech": "Step one.", "follow": True, "active": True, "carry": "tok-1"},
            urllib.error.URLError("down"),
            urllib.error.HTTPError("u", 401, "no", {}, None),
        )
        flows.ask("continue the guide", post=post, now=10.0)
        a = flows.ask("next", post=post, now=11.0)
        self.assertEqual(a["fault"], "node_down")
        self.assertFalse(a["follow"])
        self.assertEqual(flows.STATE["carry"], "tok-1", "the place is kept: the next words try again")
        self.assertEqual(flows.ask("next", post=post, now=12.0)["fault"], "key_refused")

    def test_a_spoken_flow_ends_on_this_box_after_the_idle_time(self):
        _, post = self.node({"mode": "flow", "speech": "Step one.", "follow": True, "active": True, "carry": "tok-1", "sealed": True})
        flows.ask("continue the guide", post=post, now=1000.0)
        self.assertTrue(flows.sealed(now=1000.0 + 899))
        self.assertFalse(flows.active(now=1000.0 + 901))
        self.assertFalse(flows.sealed(now=1000.0 + 901))
        self.assertIsNone(flows.STATE["carry"])

    def test_the_log_of_the_flow_address_holds_counts_only(self):
        lines = []
        _, post = self.node({"mode": "flow", "speech": READ_BACK, "follow": True, "active": True, "carry": "tok-9", "private": True, "sealed": True, "flow": "ranked-ballot"})
        flows.STATE.update(carry="tok-8", t=50.0, sealed=True)
        a = flows.ask(ORDER, post=post, now=51.0, log=lambda *x: lines.append(" ".join(str(i) for i in x)))
        self.assertTrue(a["private"])
        text = "\n".join(lines)
        for word in ("Vesna", "Okonkwo", "Tariq", "Quillfeather", "tok-9", "tok-8"):
            self.assertNotIn(word, text)
        self.assertIn("not shown", text)


class FakeMic:
    t_got = 0.0

    def drain(self, before=None):
        return 0.0

    def get(self, timeout=1.0):
        return None


class InTheLoop(Base):
    """One turn of the loop (loop.turn) with the recording, the sound and the node replaced."""
    def setUp(self):
        super().setUp()
        self.tmp = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.tmp, True)
        loop.SPOKE.update({"text": "", "t": 0.0, "end": 0.0})
        loop.INTR["t"] = 0.0
        loop.HISTORY.clear()
        loop.SESSION["id"] = "session-not-real"
        self.shown, self.said, self.routed, self.sent, self.room = [], [], [], [], []
        self.node = []
        self.heard = []

    def run_turn(self, first=False):
        def record(mic, wait_s, silence_ms, **k):
            self.waits = getattr(self, "waits", []) + [wait_s]
            return self.heard.pop(0), True, 2.0

        def post(body):
            self.sent.append(dict(body))
            return self.node.pop(0)

        def route(text, wakeless=False):
            self.routed.append(text)
            return {"speech": "From the assistant.", "follow": False, "window": 0, "fault": None, "ignored": False, "confirm": None}

        out = io.StringIO()
        patches = [
            mock.patch.object(loop, "settings", lambda: dict(self.cfg)),
            mock.patch.object(audio, "settings", lambda: dict(self.cfg)),
            mock.patch.object(loop, "STATE", os.path.join(self.tmp, "loop.json")),
            mock.patch.object(loop.screen, "show", lambda *a, **k: self.shown.append((a, k))),
            mock.patch.object(loop.satellite, "on", lambda: False),
            mock.patch.object(loop.speaker, "encoder", lambda: None),
            mock.patch.object(loop.modes, "dictating", lambda: False),
            mock.patch.object(loop.modes, "fetch", lambda: None),
            mock.patch.object(loop.audio, "speaking", lambda: False),
            mock.patch.object(loop.audio, "aec_up", lambda wait=True: True),
            mock.patch.object(loop.audio, "stop_speech", lambda: None),
            mock.patch.object(loop.audio, "chime", lambda *a: None),
            mock.patch.object(loop.sounds, "play", lambda name, wait=True: True),
            mock.patch.object(loop.time, "sleep", lambda s: None),
            mock.patch.object(loop, "record", record),
            mock.patch.object(loop, "route", route),
            mock.patch.object(loop, "say", lambda text, voice=None, kind="": self.said.append(text)),
            mock.patch.object(loop.rooms, "answer", lambda turn, text: self.room.append(text)),
            mock.patch.object(flows, "_post", post),
        ]
        with contextlib.ExitStack() as stack:
            for p in patches:
                stack.enter_context(p)
            with contextlib.redirect_stdout(out), contextlib.redirect_stderr(out):
                res = loop.turn(FakeMic(), first)
        self.log = getattr(self, "log", "") + out.getvalue()
        return res

    def everything_written(self):
        """Every place the loop writes words: its log, the screen updates, the room screen, the state file, the history."""
        state = ""
        path = os.path.join(self.tmp, "loop.json")
        if os.path.exists(path):
            with open(path, encoding="utf-8") as f:
                state = f.read()
        return "\n".join([self.log, json.dumps(self.shown, default=str), json.dumps(self.room), state, json.dumps(list(loop.HISTORY))])

    def test_a_practice_starts_and_the_microphone_stays_open(self):
        self.heard = ["Practice a chamber vote."]
        self.node = [{"mode": "flow", "speech": "Practice: A chamber vote. Say next to go on.", "follow": True, "active": True, "carry": "tok-1", "flow": "chamber-vote"}]
        res = self.run_turn(first=True)
        self.assertEqual(res, {"follow": True, "window": 0, "fault": None})
        self.assertEqual(self.said, ["Practice: A chamber vote. Say next to go on."])
        self.assertEqual(self.routed, [], "the assistant was not asked")
        self.assertEqual(self.sent, [{"message": "Practice a chamber vote."}])
        self.assertEqual(list(loop.HISTORY), [], "a flow turn is not conversation history")
        self.assertIn("transcript: Practice a chamber vote.", self.log)

    def test_inside_a_flow_stop_and_one_word_answers_go_to_the_node(self):
        flows.STATE.update(carry="tok-1", t=loop.time.time(), sealed=False)
        self.heard = ["Top.", "Stop."]
        self.node = [
            {"mode": "flow", "speech": "I did not get which one.", "follow": True, "active": True, "carry": "tok-2"},
            {"mode": "flow", "speech": "I stopped the guide.", "follow": False, "active": False, "carry": None},
        ]
        self.assertTrue(self.run_turn()["follow"])
        self.assertFalse(self.run_turn()["follow"])
        self.assertEqual([b["message"] for b in self.sent], ["Top.", "Stop."])
        self.assertEqual([b["carry"] for b in self.sent], ["tok-1", "tok-2"])
        self.assertNotIn("cancel word", self.log)
        self.assertFalse(flows.active())
        self.assertGreaterEqual(self.waits[0], 20.0, "a step waits longer for its answer than a follow-up question")

    def test_an_answer_that_repeats_the_words_of_the_step_is_not_dropped_as_an_echo(self):
        flows.STATE.update(carry="tok-1", t=loop.time.time(), sealed=False)
        loop.SPOKE.update({"text": "1: Ada Lovelace. 2: Grace Hopper. Say the names in your order.", "t": loop.time.time()})
        self.heard = ["Ada Lovelace, Grace Hopper"]
        self.node = [{"mode": "flow", "speech": "Your order is set.", "follow": True, "active": True, "carry": "tok-2"}]
        self.run_turn()
        self.assertEqual(len(self.sent), 1)
        self.assertNotIn("my own voice", self.log)

    def test_words_the_node_passes_reach_the_assistant(self):
        self.heard = ["Practice the piano piece."]
        self.node = [{"mode": "pass", "speech": ""}]
        self.run_turn(first=True)
        self.assertEqual(self.routed, ["Practice the piano piece."])
        self.assertEqual(self.said, ["From the assistant."])

    def test_a_sealed_ranking_is_written_nowhere_on_this_box(self):
        flows.STATE.update(carry="tok-1", t=loop.time.time(), sealed=True)
        self.heard = [ORDER, "Yes."]
        self.node = [
            {"mode": "flow", "speech": READ_BACK, "follow": True, "active": True, "carry": "tok-2", "sealed": True, "private": True, "flow": "ranked-ballot"},
            {"mode": "flow", "speech": "Your order is set. Say yes to do this: Cast my vote.", "follow": True, "active": True, "carry": "tok-3", "sealed": False, "private": False, "flow": "ranked-ballot"},
        ]
        self.run_turn()
        self.run_turn()
        self.assertEqual(self.sent[0], {"message": ORDER, "carry": "tok-1"}, "the words went to the flow address only")
        self.assertEqual(self.routed, [])
        self.assertEqual(self.said[0], READ_BACK, "the order is read back aloud")
        written = self.everything_written()
        for word in ("Vesna", "Okonkwo", "Tariq", "Bellweather", "Ines", "Quillfeather"):
            self.assertNotIn(word, written)
        self.assertIn("transcript: %d words, not kept" % len(ORDER.split()), self.log)
        self.assertIn("Your order is set.", json.dumps(self.shown), "an answer that is not private shows as before")

    def test_the_live_words_of_a_sealed_step_are_not_shown_while_the_person_speaks(self):
        flows.STATE.update(carry="tok-1", t=loop.time.time(), sealed=True)
        shown = []
        with mock.patch.object(loop, "settings", lambda: dict(self.cfg, live_port=1)), \
                mock.patch.object(loop.screen, "show", lambda *a, **k: shown.append(a)), \
                mock.patch.object(loop.modes, "prompt", lambda limit=None: ""), \
                mock.patch.object(loop.wyoming, "transcribe", lambda pcm, **k: "Vesna Okonkwo"):
            p = loop.Phrases()
            p.add(bytes(loop.RATE * 2))
            text = p.finish()
        self.assertEqual(text, "Vesna Okonkwo", "the words are still written down for the node")
        self.assertEqual(shown, [])
        flows.clear()
        with mock.patch.object(loop, "settings", lambda: dict(self.cfg, live_port=1)), \
                mock.patch.object(loop.screen, "show", lambda *a, **k: shown.append(a)), \
                mock.patch.object(loop.modes, "prompt", lambda limit=None: ""), \
                mock.patch.object(loop.wyoming, "transcribe", lambda pcm, **k: "turn on the lights"):
            p = loop.Phrases()
            p.add(bytes(loop.RATE * 2))
            p.finish()
        self.assertEqual(len(shown), 1, "outside a sealed step the words show as before")


if __name__ == "__main__":
    unittest.main()
