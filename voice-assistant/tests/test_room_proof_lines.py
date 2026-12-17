"""The three log lines of one spoken request (W-0797, the room proof).

  python -m unittest discover -s voice-assistant/tests

The real loop (loop.main) runs one wake word, one request and one answer with fake audio:
a fake microphone gives loud and quiet 64 ms chunks, a fake detector wakes once, speech to text
and the node answer are stubbed, and the player is a fake process. No microphone, speaker,
speech service or node is used. The test reads stdout, where log() and audio._sent write.
It checks exactly one line of each kind, the words of the request in the transcript line only,
and a count of words (never the words) in the answer line. scripts/ops/room_proof.sh reads the
same three lines from the journal."""
import array
import contextlib
import io
import os
import shutil
import sys
import tempfile
import threading
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import audio, config, loop  # noqa: E402

CHUNK_SAMPLES = loop.CHUNK // 2
LOUD = array.array("h", [3000 if i % 2 else -3000 for i in range(CHUNK_SAMPLES)]).tobytes()
QUIET = bytes(loop.CHUNK)
REQUEST = "turn on the kitchen lights"
ANSWER = "The kitchen lights are on now."


class Stop(Exception):
    """Ends loop.main after the answer has gone to the speaker."""


class FakeMic:
    """Quiet, then 12 loud chunks (about 0.8 s of speech), then quiet. It ends the loop after the answer played."""
    def __init__(self, done):
        self.done, self.n, self.last = done, 0, time.time()

    def get(self, timeout=1.0):
        if self.done.is_set():
            raise Stop()
        if time.time() - self.last > 20:
            raise AssertionError("no answer reached the speaker in 20 s")
        self.n += 1
        if self.n == 1:
            return QUIET          # the chunk the detector wakes on
        if 3 <= self.n <= 14:
            return LOUD
        time.sleep(0.01)
        return QUIET

    def drain(self, before=None):
        return 0.0


class FakeDetector:
    def __init__(self):
        self.calls, self.last = 0, "hey_jarvis"

    def feed(self, chunk, cutoff):
        self.calls += 1
        return self.calls == 1

    def reset(self):
        pass


class FakePlayer:
    def __init__(self, done):
        self.pid, self.done = 4242, done

    def wait(self, timeout=None):
        self.done.set()
        return 0

    def kill(self):
        pass


class RoomProofLines(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.tmp, True)
        # Each test starts in a quiet room: nothing was said, nothing plays, no room turn waits.
        loop.SPOKE.update({"text": "", "t": 0.0, "end": 0.0})
        loop.INTR["t"] = 0.0
        loop.PENDING.update({"turn": None, "status": "done"})
        loop.FLOOR["v"] = 15.0
        loop.HISTORY.clear()
        audio._PENDING.update({"n": 0, "stop": 0.0})

    def run_one_request(self, route_answer):
        done = threading.Event()
        cfg = dict(config.DEFAULTS, silence_ms=200, mid_sentence_ms=200, live_port=0, rooms=False, wait_s=3.0)
        out = io.StringIO()
        patches = [
            mock.patch.object(loop, "settings", lambda: dict(cfg)),
            mock.patch.object(loop, "api_key", lambda: "test-key-not-real"),
            mock.patch.object(loop, "Mic", lambda: FakeMic(done)),
            mock.patch.object(loop, "Detectors", FakeDetector),
            mock.patch.object(loop, "STATE", os.path.join(self.tmp, "loop.json")),
            mock.patch.object(loop, "route", lambda text, wakeless=False: dict(route_answer)),
            mock.patch.object(loop.screen, "show", lambda *a, **k: None),
            mock.patch.object(loop.rooms, "claim", lambda level: {"take": True, "turn": None}),
            mock.patch.object(loop.rooms, "level_db", lambda peak, floor: 20),
            mock.patch.object(loop.rooms, "answer", lambda turn, reply: None),
            mock.patch.object(loop.rooms, "end", lambda turn, status="done": None),
            mock.patch.object(loop.notices, "start", lambda: None),
            mock.patch.object(loop.notices, "due", lambda: []),
            mock.patch.object(loop.voices, "start", lambda: None),
            mock.patch.object(loop.satellite, "on", lambda: False),
            mock.patch.object(loop.modes, "fetch", lambda: None),
            mock.patch.object(loop.modes, "dictating", lambda: False),
            mock.patch.object(loop.modes, "prompt", lambda limit=None: ""),
            mock.patch.object(loop.speaker, "encoder", lambda: None),
            mock.patch.object(loop.sounds, "play", lambda name, wait=True: True),
            mock.patch.object(loop.wakewords, "names", lambda cfg: ["hey_jarvis"]),
            mock.patch.object(loop.wyoming, "transcribe", lambda pcm, language="en", port=None, prompt="": REQUEST),
            mock.patch.object(audio.wyoming, "synthesize", lambda text, voice=None, timeout=None: (bytes(200), {"rate": 22050})),
            mock.patch.object(audio, "aec_up", lambda wait=True: False),
            mock.patch.object(audio, "settings", lambda: dict(cfg)),
            mock.patch.object(audio, "SPEAK_WAV", os.path.join(self.tmp, "speak.wav")),
            mock.patch.object(audio, "SPEAK_PID", os.path.join(self.tmp, "speak.pid")),
            mock.patch.object(audio, "STATE_DIR", self.tmp),
            mock.patch.object(audio.subprocess, "Popen", lambda *a, **k: FakePlayer(done)),
        ]
        with contextlib.ExitStack() as stack:
            for p in patches:
                stack.enter_context(p)
            stack.enter_context(contextlib.redirect_stdout(out))
            with self.assertRaises(Stop):
                loop.main()
            # The player thread may still be closing; its log line is written before the player starts.
            time.sleep(0.05)
        return out.getvalue().splitlines()

    def answer(self, **extra):
        a = {"speech": ANSWER, "follow": False, "window": 0, "fault": None, "ignored": False, "confirm": None, "voice": None}
        a.update(extra)
        return a

    def test_one_request_logs_one_wake_word_one_transcript_and_one_spoken_answer(self):
        lines = self.run_one_request(self.answer())
        wake = [l for l in lines if l.startswith("wake word heard")]
        said = [l for l in lines if l.startswith("transcript: ")]
        spoken = [l for l in lines if l.startswith("answer sent to the speaker: ")]
        self.assertEqual(wake, ["wake word heard (hey_jarvis)"], lines)
        self.assertEqual(said, ["transcript: " + REQUEST], lines)
        self.assertEqual(spoken, ["answer sent to the speaker: %d words" % len(ANSWER.split())], lines)

    def test_the_words_of_the_answer_are_never_in_the_log(self):
        lines = self.run_one_request(self.answer())
        self.assertFalse([l for l in lines if "kitchen lights are on" in l], lines)
        # The words of the request are in the transcript line and in no other line.
        self.assertEqual(len([l for l in lines if REQUEST in l]), 1, lines)

    def test_a_failure_sentence_is_not_counted_as_an_answer(self):
        lines = self.run_one_request(self.answer(speech=loop.failures.sentence("node_down"), fault="node_down"))
        self.assertFalse([l for l in lines if l.startswith("answer sent to the speaker")], lines)
        self.assertTrue([l for l in lines if l.startswith("speech sent to the speaker")], lines)


if __name__ == "__main__":
    unittest.main()
