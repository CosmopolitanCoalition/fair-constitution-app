"""The workout words of the room voice loop (work row W-0629), with a faked node and no microphone.
Run from voice-assistant/: python -m unittest tests.test_workout_words

During a live workout "done", "next" and "pause" need no wake word. With no live workout nothing is
cut from the microphone sound, nothing is written down and nothing is sent."""
import io
import json
import os
import queue
import sys
import unittest
import urllib.error
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import loop, workout  # noqa: E402

CFG = {"workout_words": True, "workout_poll_s": 5, "workout_max_s": 3.0, "workout_gap_s": 1.0, "language": "en", "live_port": 0,
       "api_url": "http://node:8080/api/v1/assistant/voice", "mode": "full"}
CHUNK_S = 0.064
LOUD, SOFT = b"\x10\x10" * 1024, b"\x00\x00" * 1024


def run(seg, levels, start=100.0):
    """Feeds one piece of sound for each level. Returns the finished segments."""
    out, now = [], start
    for level in levels:
        got = seg.feed(LOUD if level > 300 else SOFT, level, 300.0, 200.0, now)
        now += CHUNK_S
        if got is not None:
            out.append(got)
    return out, now


class WorkoutWords(unittest.TestCase):
    def setUp(self):
        workout.LIVE.update(on=False, t=0.0)
        workout._CUT["seg"] = None
        for q in (workout._SEGMENTS, workout._DUE):
            while True:
                try:
                    q.get_nowait()
                except queue.Empty:
                    break

    def test_only_the_words_of_a_workout_step_are_kept(self):
        for said in ("Done.", "done", "Set done!", "I'm done", "Next.", "next exercise", "Skip it", "Pause.", "pause the workout", "Resume", "go on"):
            self.assertNotEqual(workout.step_words(said), "", said)
        self.assertEqual(workout.step_words(" Done. "), "done")
        for said in ("", "what time is it", "I am not done yet", "next week we go", "end the workout", "previous exercise", "hey jarvis done", "done done done"):
            self.assertEqual(workout.step_words(said), "", said)

    def test_the_words_match_the_words_the_node_reads(self):
        """Every word this box keeps is a step the node takes without the wake word (SpokenWorkout)."""
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        with open(os.path.join(root, "app", "Services", "Workouts", "SpokenWorkout.php"), encoding="utf-8") as f:
            php = f.read()
        self.assertIn("public const WAKELESS = ['done', 'next', 'pause', 'resume'];", php)
        # The node reads its words from the lists of the language (CommandWords). The box keeps the English ones.
        with open(os.path.join(root, "resources", "js", "i18n", "locales", "en", "c_spoken.json"), encoding="utf-8") as f:
            spoken = json.load(f)
        for name, step, entries in (("done", "done|set done|im done|i am done|finished", ["done", "set done", "im done", "i am done", "finished"]),
                                    ("next", "next|next one|next exercise|skip|skip it", ["next", "next one", "next exercise", "skip", "skip it"]),
                                    ("pause", "pause|pause (?:the |my )?workout", ["pause", "pause [the|my] workout"]),
                                    ("resume", "resume|continue|unpause|go on", ["resume", "continue", "unpause", "go on"])):
            self.assertIn(f"$lex->is('workout_{name}', $t) => '{name}'", php)
            self.assertIn(step, workout.WORDS.pattern)
            words = [e.strip() for e in spoken[f"spoken_words_workout_{name}"].split(";")]
            for entry in entries:
                self.assertIn(entry, words)

    def test_pause_as_speech_to_text_writes_it_down_is_the_step_pause(self):
        """Measured on a box on 2026-12-23: the one word "Pause" came back as "Pulse", "Paul's" or "Poles"."""
        for said in ("Pulse", "Pulse.", "Paul's", "Poles", " paws "):
            self.assertEqual(workout.step_words(said), "pause", said)
        for said in ("my pulse is high", "pulse rate", "the poles", "Paul's done"):
            self.assertEqual(workout.step_words(said), "", said)
        # A full box sends the step word itself, so the node needs no list for it.
        with mock.patch.object(workout.satellite, "on", return_value=False), mock.patch.object(workout, "settings", return_value=CFG), \
                mock.patch.object(workout.wyoming, "transcribe", return_value="Pulse."):
            self.assertEqual(workout.write_down(b"\x00\x00" * 16000, 5.0), {"text": "pause", "t": 5.0})
        # The node holds the same list for a satellite, where the node writes the sound down.
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        with open(os.path.join(root, "app", "Services", "Workouts", "SpokenWorkout.php"), encoding="utf-8") as f:
            php = f.read()
        block = php[php.index("public const SOUNDS_LIKE = ["):]
        block = block[:block.index("];")]
        import re
        self.assertEqual(dict(re.findall(r"'([a-z]+)' => '([a-z]+)'", block)), workout.SOUNDS_LIKE)
        for step in set(workout.SOUNDS_LIKE.values()):
            self.assertTrue(workout.WORDS.match(step), step)

    def test_the_url_sits_beside_the_voice_call(self):
        with mock.patch.object(workout, "settings", return_value=CFG):
            self.assertEqual(workout._url(), "http://node:8080/api/v1/assistant/workout")

    def test_live_follows_the_node_and_an_old_answer_counts_as_no(self):
        with mock.patch.object(workout, "settings", return_value=CFG):
            self.assertFalse(workout.live(now=1000.0))
            with mock.patch.object(workout, "_get", return_value={"live": True}):
                self.assertIsNone(workout.fetch(now=1000.0))
            self.assertTrue(workout.live(now=1001.0))
            self.assertTrue(workout.live(now=1019.0))
            self.assertFalse(workout.live(now=1030.0), "the node was not heard from for too long")
            with mock.patch.object(workout, "_get", return_value={"live": False}):
                workout.fetch(now=1040.0)
            self.assertFalse(workout.live(now=1041.0))
            # A node that cannot be reached keeps the last answer until it is too old.
            with mock.patch.object(workout, "_get", return_value={"live": True}):
                workout.fetch(now=2000.0)
            with mock.patch.object(workout, "_get", side_effect=OSError("down")):
                self.assertEqual(workout.fetch(now=2005.0), "error")
            self.assertTrue(workout.live(now=2006.0))
            self.assertFalse(workout.live(now=2030.0))
            # An older node answers 404: no workout words, and the next ask waits longer.
            e = urllib.error.HTTPError("u", 404, "missing", {}, io.BytesIO(b""))
            with mock.patch.object(workout, "_get", side_effect=e):
                self.assertEqual(workout.fetch(now=2007.0), "missing")
            self.assertFalse(workout.live(now=2008.0))

    def test_the_setting_turns_the_workout_words_off(self):
        workout.LIVE.update(on=True, t=1000.0)
        self.assertTrue(workout.live(now=1001.0, cfg=CFG))
        self.assertFalse(workout.live(now=1001.0, cfg=dict(CFG, workout_words=False)))
        self.assertFalse(workout.live(now=1001.0, cfg=dict(CFG, workout_poll_s=0)))

    def test_a_short_sound_between_two_quiet_moments_is_one_segment(self):
        seg = workout.Segments(CHUNK_S, 3.0, 1.0)
        # Quiet, the word (about 0.5 s), then quiet.
        out, now = run(seg, [50] * 10 + [900] * 8 + [50] * 10)
        self.assertEqual(len(out), 1)
        secs = len(out[0]) / 32000.0
        self.assertTrue(0.5 < secs < 1.6, secs)
        # One loud piece alone (a click) starts nothing.
        out, now = run(seg, [50] * 5 + [900] + [50] * 12, start=now + 5)
        self.assertEqual(out, [])

    def test_long_talk_or_music_is_dropped_and_nothing_is_kept(self):
        seg = workout.Segments(CHUNK_S, 3.0, 1.0)
        out, now = run(seg, [50] * 5 + [900] * 80 + [50] * 10)   # more than five seconds of sound
        self.assertEqual(out, [])
        self.assertEqual(len(seg.buf), 0)
        # After the room was quiet again a word is heard as before.
        out, now = run(seg, [50] * 20 + [900] * 8 + [50] * 10, start=now + 2)
        self.assertEqual(len(out), 1)

    def test_two_sounds_closer_than_the_gap_give_one_segment(self):
        seg = workout.Segments(CHUNK_S, 3.0, 1.0)
        out, now = run(seg, [50] * 5 + [900] * 8 + [50] * 8 + [900] * 8 + [50] * 10)
        self.assertEqual(len(out), 1)

    def test_a_reset_forgets_the_sound_so_far(self):
        with mock.patch.object(workout, "settings", return_value=CFG), mock.patch.object(workout, "_start_worker"):
            now = 100.0
            for level in [50] * 5 + [900] * 6:
                workout.feed(LOUD, level, (300.0, 200.0), CHUNK_S, now)
                now += CHUNK_S
            self.assertTrue(workout._CUT["seg"].started)
            workout.reset()   # the wake word was heard, or the assistant talks
            self.assertFalse(workout._CUT["seg"].started)
            for level in [50] * 10:
                self.assertFalse(workout.feed(SOFT, level, (300.0, 200.0), CHUNK_S, now))
                now += CHUNK_S
            self.assertTrue(workout._SEGMENTS.empty())

    def test_a_segment_that_comes_while_the_worker_is_busy_is_dropped(self):
        with mock.patch.object(workout, "settings", return_value=CFG), mock.patch.object(workout, "_start_worker"):
            now, sent = 100.0, 0
            for _ in range(2):
                for level in [50] * 5 + [900] * 8 + [50] * 10:
                    sent += 1 if workout.feed(LOUD if level > 300 else SOFT, level, (300.0, 200.0), CHUNK_S, now) else 0
                    now += CHUNK_S
                now += 2
            self.assertEqual(sent, 1)
            self.assertEqual(workout._SEGMENTS.qsize(), 1)

    def test_a_full_box_writes_the_segment_down_and_keeps_only_a_step(self):
        # The mode is set here too: without it the test reads the settings of the box it runs on, and
        # on a satellite box (Discovery, a Raspberry Pi 3B+) the sound went to the node path.
        with mock.patch.object(workout, "settings", return_value=CFG), mock.patch.object(workout.satellite, "on", return_value=False):
            with mock.patch.object(workout.wyoming, "transcribe", return_value=" Done. ") as stt:
                self.assertEqual(workout.write_down(b"\x00" * 16000, 50.0), {"text": "done", "t": 50.0})
                self.assertEqual(stt.call_args.kwargs["prompt"], workout.HINT)
            with mock.patch.object(workout.wyoming, "transcribe", return_value="Did you see the game last night?"):
                self.assertIsNone(workout.write_down(b"\x00" * 16000, 50.0))
            with mock.patch.object(workout.wyoming, "transcribe", side_effect=OSError("speech to text is down")):
                self.assertIsNone(workout.write_down(b"\x00" * 16000, 50.0))

    def test_a_satellite_sends_the_sound_marked_as_words_without_the_wake_word(self):
        sat = dict(CFG, mode="satellite")
        acted = {"speech": "Set done. Rest for 60 seconds.", "ignored": False, "fault": None, "heard": "done"}
        with mock.patch.object(workout, "settings", return_value=sat), mock.patch.object(workout.satellite, "on", return_value=True), \
                mock.patch.object(workout.wyoming, "transcribe") as stt:
            with mock.patch.object(workout.satellite, "ask", return_value=acted) as ask:
                self.assertEqual(workout.write_down(b"\x01" * 8000, 7.0), {"ans": acted, "t": 7.0})
                self.assertTrue(ask.call_args.kwargs["wakeless"])
            with mock.patch.object(workout.satellite, "ask", return_value={"speech": "", "ignored": True, "fault": None}):
                self.assertIsNone(workout.write_down(b"\x01" * 8000, 7.0))
            with mock.patch.object(workout.satellite, "ask", return_value={"speech": "x", "ignored": False, "fault": "node_down"}):
                self.assertIsNone(workout.write_down(b"\x01" * 8000, 7.0))
            stt.assert_not_called()

    def test_a_step_written_down_too_late_is_dropped(self):
        workout._DUE.put({"text": "done", "t": 100.0})
        workout._DUE.put({"text": "next", "t": 109.0})
        self.assertEqual(workout.due(now=110.0), [{"text": "next", "t": 109.0}])
        self.assertEqual(workout.due(now=110.0), [])


class LoopSendsTheStep(unittest.TestCase):
    """The loop sends a step as words without the wake word and says the node's answer."""

    def test_the_step_goes_to_the_node_without_the_wake_word_and_the_answer_is_said(self):
        answer = {"speech": "Set done. Rest for 120 seconds.", "follow": False, "window": 0, "fault": None, "ignored": False, "confirm": None}
        with mock.patch.object(loop, "route", return_value=answer) as route, mock.patch.object(loop, "answer_out", return_value={"follow": False, "window": 0, "fault": None}) as out, \
                mock.patch.object(loop, "log"):
            loop.workout_step({"text": "done", "t": 1.0})
        route.assert_called_once_with("done", wakeless=True)
        self.assertEqual(out.call_args.args[0], answer)
        self.assertEqual(loop.SESSION["id"], "", "the listening session of the step is closed again")

    def test_words_the_node_ignores_and_failures_say_nothing(self):
        for answer in ({"speech": "", "ignored": True, "fault": None}, {"speech": "The node cannot be reached.", "ignored": False, "fault": "node_down"}):
            with mock.patch.object(loop, "route", return_value=answer), mock.patch.object(loop, "answer_out") as out, mock.patch.object(loop, "log"):
                loop.workout_step({"text": "next", "t": 1.0})
            out.assert_not_called()

    def test_a_satellite_answer_is_said_without_a_second_call(self):
        answer = {"speech": "Next: Pull-up.", "follow": False, "window": 0, "fault": None, "ignored": False, "confirm": None, "heard": "next"}
        with mock.patch.object(loop, "route") as route, mock.patch.object(loop, "answer_out") as out, mock.patch.object(loop, "log"):
            loop.workout_step({"ans": answer, "t": 1.0})
        route.assert_not_called()
        self.assertEqual(out.call_args.args[:2], (answer, "next"))

    def test_a_box_that_answers_late_is_asked_less_often(self):
        self.assertEqual(workout.wait_s(5, 0.1), 5)
        self.assertEqual(workout.wait_s(5, 1.0), 20)
        self.assertEqual(workout.wait_s(5, 4.0, "error"), 60)
        self.assertEqual(workout.wait_s(5, 4.0, "missing"), 50)

    def test_the_main_loop_cuts_sound_only_while_a_workout_is_live(self):
        """The call in the main loop: no live workout, the assistant talking or a wake word cuts nothing."""
        root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
        with open(os.path.join(root, "statecraft_voice", "loop.py"), encoding="utf-8") as f:
            src = f.read()
        at = src.index("if woke or sp or not workout.live():")
        block = src[at:at + 420]
        self.assertIn("workout.reset()", block)
        self.assertIn("workout.feed(c, r, thresholds(), chunk_s())", block)
        self.assertLess(src.index("woke = det.feed(c,"), at, "the wake word models hear the sound first")
        self.assertIn("workout.start()", src)


if __name__ == "__main__":
    unittest.main()
