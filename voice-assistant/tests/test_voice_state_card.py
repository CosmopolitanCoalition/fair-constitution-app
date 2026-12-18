"""Lane wi-voice-state-card: the screen says "listening" only while the microphone records.

  python -m unittest discover -s voice-assistant/tests

  - After speech ends and before the words are written down, the loop shows "transcribing".
  - A helper box (satellite) shows "transcribing" until the node returns the words, then "thinking".
  - The screen sender keeps every change of state, in order. Only repeats of one state are joined.
No microphone, speaker, speech service or node is used.
"""
import collections
import contextlib
import io
import os
import sys
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import loop, screen  # noqa: E402
from test_loop_latency import LOUD, QUIET, Base  # noqa: E402


class Quiet:
    """Stands in for the wake-up event of the sender, so the sender thread does not take the test queue."""
    def set(self):
        pass

    def clear(self):
        pass

    def wait(self, timeout=None):
        time.sleep(0.05)
        return False


def states(shown):
    """The states in order, with repeats that follow each other joined."""
    out = []
    for s in shown:
        if not out or out[-1] != s:
            out.append(s)
    return out


class RecordStates(Base):
    def test_listening_while_the_microphone_records_then_transcribing_never_thinking(self):
        mic = loop.Mic(start=False)
        now = time.time()
        for i in range(8):
            mic.put(LOUD, now + i * 0.01)
        for i in range(8):
            mic.put(QUIET, now + 0.1 + i * 0.01)
        shown = []
        with self.patches(mock.patch.object(loop.screen, "show", lambda state, *a, **k: shown.append(state)),
                          mock.patch.object(loop.wyoming, "transcribe", lambda pcm, language="en", port=None, prompt="": "add milk to my list")), \
                contextlib.redirect_stdout(io.StringIO()):
            text, heard, secs = loop.record(mic, 0.3, 200, max_s=1.0)
        self.assertTrue(heard)
        self.assertEqual(text.lower().rstrip("."), "add milk to my list")
        self.assertEqual(states(shown), ["listening", "transcribing"])

    def test_dictation_does_not_show_transcribing_between_phrases(self):
        mic = loop.Mic(start=False)
        now = time.time()
        for i in range(8):
            mic.put(LOUD, now + i * 0.01)
        shown = []
        with self.patches(mock.patch.object(loop.screen, "show", lambda state, *a, **k: shown.append(state)),
                          mock.patch.object(loop.wyoming, "transcribe", lambda pcm, language="en", port=None, prompt="": "one line")), \
                contextlib.redirect_stdout(io.StringIO()):
            loop.record(mic, 0.3, 200, max_s=1.0, before="earlier words", state="dictating")
        self.assertNotIn("transcribing", shown)

    def test_a_phrase_written_down_after_the_microphone_closed_shows_as_transcribing(self):
        shown = []
        with self.patches(mock.patch.object(loop.screen, "show", lambda state, *a, **k: shown.append(state))):
            p = loop.Phrases()
            p.live = 1
            p.ended = True
            with mock.patch.object(p, "_live", lambda pcm: "milk"):
                p.add(QUIET * 20)
                p.finish()
        self.assertEqual(shown, ["transcribing"])


class SatelliteStates(Base):
    def test_a_helper_box_shows_transcribing_until_the_node_returns_the_words(self):
        shown, order = [], []

        def ask(pcm, session, wakeless=False, history=None, tz=None):
            order.append(("ask", list(shown)))
            return {"heard": "add milk to my list", "ignored": False, "fault": None, "speech": "Added the task: Milk.", "follow": False, "window": 0}

        loop.LAST["pcm"] = b"\x00\x01" * 400
        with self.patches(mock.patch.object(loop.screen, "show", lambda state, *a, **k: shown.append(state)),
                          mock.patch.object(loop.satellite, "ask", ask),
                          mock.patch.object(loop, "answer_out", lambda ans, text, done: done)), \
                contextlib.redirect_stdout(io.StringIO()):
            loop.satellite_turn(True, None, {"follow": False, "window": 0, "fault": None})
        # While the node writes the words down the screen says so. "thinking" comes only with the words.
        self.assertEqual(order[0][1], ["transcribing"])
        self.assertEqual(shown, ["transcribing", "thinking"])


class SenderOrder(unittest.TestCase):
    def setUp(self):
        stack = contextlib.ExitStack()
        self.addCleanup(stack.close)
        stack.enter_context(mock.patch.object(screen, "_new", Quiet()))
        stack.enter_context(mock.patch.object(screen, "_queue", collections.deque()))
        stack.enter_context(mock.patch.object(screen, "post", lambda name, body: {}))

    def test_every_change_of_state_is_kept_in_order(self):
        screen.show("listening")
        screen.show("transcribing")
        screen.show("thinking", "add milk to my list")
        screen.show("speaking", "add milk to my list", "Added the task: Milk.")
        self.assertEqual([b["state"] for b in screen.pending()], ["listening", "transcribing", "thinking", "speaking"])

    def test_only_word_updates_of_the_same_state_are_joined(self):
        screen.show("listening")
        screen.show("listening", "add")
        screen.show("listening", "add milk")
        screen.show("transcribing", "add milk to my list")
        got = screen.pending()
        self.assertEqual([b["state"] for b in got], ["listening", "transcribing"])
        self.assertEqual(got[0]["heard"], "add milk")

    def test_a_long_outage_drops_word_updates_before_any_change_of_state(self):
        for i in range(screen.QUEUE_MAX + 10):
            screen.show("listening" if i % 2 else "idle")
        got = screen.pending()
        self.assertEqual(len(got), screen.QUEUE_MAX)
        # Alternating states never repeat, so the oldest go first and the newest are kept in order.
        self.assertEqual(got[-1]["state"], "listening" if (screen.QUEUE_MAX + 9) % 2 else "idle")


if __name__ == "__main__":
    unittest.main()
