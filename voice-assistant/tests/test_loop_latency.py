"""Speed and load behaviour of the room voice loop (wave V9, lane voice).

  python -m unittest discover -s voice-assistant/tests

Each test uses fake sound and fake services with real clocks. No microphone, speaker, speech
service or node is used, and no model is downloaded. A fake is not a real box: the times here
show the order of the steps, not the speed of Voyager.

  - The wake word to the start of the recording: the slow calls run beside the wake sound.
  - Only the sound from before the wake word is dropped. The box's own wake sound cannot start a request.
  - Each chunk carries the time its sound was made, also when it waited upstream of the reader.
  - A loop that is behind the microphone drops the old sound, with one log line, and ignores a wake word in it.
  - A short microphone gap is logged. A long one is said once. Its return is logged, not said.
  - Speech to text: a fixed language, and one call to the larger engine for a whole request.
  - Speech output: one try again with a longer wait, then the failure, which clears by itself and restores the screen.
"""
import array
import contextlib
import io
import os
import shutil
import socket
import struct
import sys
import tempfile
import threading
import time
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import audio, config, loop, wyoming  # noqa: E402

CHUNK_SAMPLES = loop.CHUNK // 2
LOUD = array.array("h", [3000 if i % 2 else -3000 for i in range(CHUNK_SAMPLES)]).tobytes()
QUIET = bytes(loop.CHUNK)
SOUND_S = 0.18   # the length of sounds/wake.wav


class Stop(Exception):
    pass


class RealTimeMic:
    """A quiet chunk every 64 ms, as a real microphone gives them. It notes when the recording first reads."""
    def __init__(self):
        self.first_get, self.t_got = None, time.time()

    def get(self, timeout=1.0):
        time.sleep(loop.chunk_s())
        now = time.time()
        if self.first_get is None:
            self.first_get = now
        self.t_got = now
        return QUIET

    def drain(self, before=None):
        return 0.0


class Base(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.addCleanup(shutil.rmtree, self.tmp, True)
        loop.SPOKE.update({"text": "", "t": 0.0, "end": 0.0})
        loop.INTR["t"] = 0.0
        loop.WAKE["t"] = 0.0
        loop.PENDING.update({"turn": None, "status": "done"})
        loop.FLOOR["v"] = 15.0
        loop.HISTORY.clear()
        audio._PENDING.update({"n": 0, "stop": 0.0})
        audio._AEC.update({"t": 0.0, "v": False, "busy": False})
        audio._TTS.update({"down": False, "probe": False})
        self.cfg = dict(config.DEFAULTS, live_port=0, rooms=False, wait_s=0.3, log_level="debug")

    def patches(self, *extra):
        base = [
            mock.patch.object(loop, "settings", lambda: dict(self.cfg)),
            mock.patch.object(audio, "settings", lambda: dict(self.cfg)),
            mock.patch.object(loop, "api_key", lambda: "test-key-not-real"),
            mock.patch.object(loop, "STATE", os.path.join(self.tmp, "loop.json")),
            mock.patch.object(loop.screen, "show", lambda *a, **k: None),
            mock.patch.object(loop.satellite, "on", lambda: False),
            mock.patch.object(loop.speaker, "encoder", lambda: None),
            mock.patch.object(loop.modes, "dictating", lambda: False),
            mock.patch.object(loop.modes, "prompt", lambda limit=None: ""),
            mock.patch.object(audio, "SPEAK_PID", os.path.join(self.tmp, "speak.pid")),
        ]
        stack = contextlib.ExitStack()
        for p in base + list(extra):
            stack.enter_context(p)
        return stack


class WakeToRecording(Base):
    def run_first_turn(self, fetch_s, wpctl_s):
        """One first turn. The mode read takes fetch_s, wpctl takes wpctl_s. Returns (sound end, first read, log)."""
        mic, marks = RealTimeMic(), {}

        def slow_fetch():
            time.sleep(fetch_s)

        def slow_wpctl(*a, **k):
            time.sleep(wpctl_s)
            return mock.Mock(stdout="")

        def play(name, wait=True):
            time.sleep(SOUND_S)
            marks["sound_end"] = time.time()
            return True

        out = io.StringIO()
        with self.patches(
            mock.patch.object(loop.modes, "fetch", slow_fetch),
            mock.patch.object(loop.sounds, "play", play),
            mock.patch.object(audio.subprocess, "run", slow_wpctl),
        ), contextlib.redirect_stdout(out):
            res = loop.turn(mic, True)
            deadline = time.time() + wpctl_s + 2   # the echo cancel check in the background ends while its fake is in place
            while audio._AEC.get("busy") and time.time() < deadline:
                time.sleep(0.05)
        self.assertEqual(res["fault"], None)
        return marks["sound_end"], mic.first_get, out.getvalue().splitlines()

    def test_the_recording_starts_within_one_second_after_the_wake_sound(self):
        # A node that takes 2 s to give the mode (its own limit) and a wpctl that takes 3 s.
        # Before this change both ran before the recording: about 5 s more than the wake sound.
        end, first, lines = self.run_first_turn(fetch_s=2.0, wpctl_s=3.0)
        self.assertLess(first - end, 1.0, lines)

    def test_each_step_has_a_timing_line_at_debug_and_none_at_info(self):
        _, _, lines = self.run_first_turn(fetch_s=0.0, wpctl_s=0.0)
        steps = [l for l in lines if l.startswith("timing: ")]
        for step in ("screen told", "wake sound", "drain", "recording starts", "recording and speech to text", "mode read"):
            self.assertTrue([l for l in steps if l.startswith("timing: " + step)], (step, lines))
        self.cfg["log_level"] = "info"
        _, _, lines = self.run_first_turn(fetch_s=0.0, wpctl_s=0.0)
        self.assertFalse([l for l in lines if l.startswith("timing: ")], lines)

    def test_the_mode_is_read_before_it_is_used(self):
        seen = {}

        def fetch():
            time.sleep(0.5)
            seen["fetched"] = time.time()

        def dictating():
            seen.setdefault("used", time.time())
            return False

        with self.patches(mock.patch.object(loop.modes, "fetch", fetch), mock.patch.object(loop.modes, "dictating", dictating),
                          mock.patch.object(loop.sounds, "play", lambda name, wait=True: True),
                          mock.patch.object(audio, "aec_up", lambda wait=True: True)), contextlib.redirect_stdout(io.StringIO()):
            self.cfg["wait_s"] = 0.1
            loop.turn(RealTimeMic(), True)
        self.assertLessEqual(seen["fetched"], seen["used"])

    def test_the_echo_cancel_check_never_waits_when_asked_not_to(self):
        def slow(*a, **k):
            time.sleep(1.0)
            return mock.Mock(stdout="echo_cancel.sink echo_cancel.source")

        with mock.patch.object(audio.subprocess, "run", slow):
            t0 = time.time()
            self.assertFalse(audio.aec_up(wait=False))   # the cached answer
            self.assertLess(time.time() - t0, 0.2)
            deadline = time.time() + 3
            while audio._AEC["busy"] and time.time() < deadline:
                time.sleep(0.05)
            self.assertTrue(audio.aec_up(wait=False))    # the check in the background found the pair


class Drain(Base):
    def test_only_the_sound_from_before_the_wake_word_is_dropped(self):
        mic = loop.Mic(start=False)
        wake = 1000.0
        for i in range(10):
            mic.put(QUIET, wake - 1.0 + i * 0.128)   # about 1 s before the wake word, then after it
        kept_from = sum(1 for i in range(10) if wake - 1.0 + i * 0.128 >= wake)
        dropped = mic.drain(before=wake)
        self.assertAlmostEqual(dropped, (10 - kept_from) * loop.chunk_s())
        self.assertEqual(mic.q.qsize(), kept_from)
        self.assertGreater(kept_from, 0)
        self.assertIsNotNone(mic.get(0))
        self.assertGreaterEqual(mic.t_got, wake)

    def test_drain_with_no_time_drops_everything(self):
        mic = loop.Mic(start=False)
        for i in range(5):
            mic.put(QUIET, 1.0 + i)
        self.assertAlmostEqual(mic.drain(), 5 * loop.chunk_s())
        self.assertIsNone(mic.get(0))

    def test_the_wake_sound_cannot_start_a_request(self):
        """No echo cancelling: loud chunks that came before the wake sound ended are kept, but do not start the request."""
        mic = loop.Mic(start=False)
        now = time.time()
        for i in range(6):
            mic.put(LOUD, now - 1.0 + i * 0.01)   # the wake sound
        with self.patches(mock.patch.object(audio, "aec_up", lambda wait=True: False)), contextlib.redirect_stdout(io.StringIO()):
            text, heard, secs = loop.record(mic, 0.3, 200, max_s=1.0, start_after=now)
        self.assertFalse(heard)
        self.assertEqual(text, "")
        # The same sound with no wake sound time does start a request.
        for i in range(6):
            mic.put(LOUD, now + i * 0.01)
        with self.patches(mock.patch.object(audio, "aec_up", lambda wait=True: False),
                          mock.patch.object(loop.wyoming, "transcribe", lambda pcm, language="en", port=None, prompt="": "")), \
                contextlib.redirect_stdout(io.StringIO()):
            text, heard, secs = loop.record(mic, 0.3, 200, max_s=1.0)
        self.assertTrue(heard)


class RoomNoiseTest(Base):
    def test_speech_is_never_taken_for_the_noise_of_the_room(self):
        self.assertIsNone(loop.even([200.0] * 10), "too short to know")
        self.assertAlmostEqual(loop.even([230.0, 215.0, 250.0] * 8), 231.7, places=1)
        self.assertIsNone(loop.even([900.0, 2400.0, 150.0] * 8))

    def test_a_request_ends_when_the_noise_is_louder_than_the_room_was_before(self):
        """The noise level was learned while the microphone still woke up. Its own noise lies above the quiet limit."""
        def chunk(level):
            return struct.pack("<h", level) * (loop.CHUNK // 2)
        mic = loop.Mic(start=False)
        for level in [3000, 800] * 6 + [230] * 80:
            mic.put(chunk(level), time.time())
        clock = {"t": time.time()}

        def tick():
            clock["t"] += loop.chunk_s() / 4.0   # the loop reads the clock some times for each chunk
            return clock["t"]
        loop.FLOOR["v"] = 66.0
        with self.patches(mock.patch.object(audio, "aec_up", lambda wait=True: False), mock.patch.object(loop.time, "time", tick),
                          mock.patch.object(loop.wyoming, "transcribe", lambda pcm, language="en", port=None, prompt="": "")), \
                contextlib.redirect_stdout(io.StringIO()):
            text, heard, secs = loop.record(mic, 5, 1400, max_s=60)
        self.assertTrue(heard)
        self.assertLess(secs, 5.0)
        self.assertAlmostEqual(loop.FLOOR["v"], 230.0, delta=2)


class ScriptedMic:
    """Gives the chunks of a script, then raises Stop. Each item is (seconds behind now, chunk) or None (no sound)."""
    def __init__(self, script, last_ago=0.0):
        self.script, self.t_got = list(script), time.time()
        self.last = time.time() - last_ago

    def get(self, timeout=1.0):
        if not self.script:
            raise Stop()
        item = self.script.pop(0)
        if item is None:
            return None
        if item == "back":
            self.last = time.time()
            item = (0.0, QUIET)
        ago, chunk = item
        self.t_got = time.time() - ago
        return chunk

    def behind(self):
        return time.time() - self.t_got

    def drain(self, before=None):
        return 0.0


class FakeStream:
    """A pipe from ffmpeg on a fake clock. Script items: ("live", n) reads that each wait one chunk for
    its sound, ("stall", s) the reader stops for s seconds inside the next read, ("buffered", n) reads
    that find their sound already waiting and take no time."""
    def __init__(self, script):
        self.now, self.reads = 0.0, []
        for kind, v in script:
            if kind == "stall":
                self.reads.append(("stall", v))
            else:
                self.reads.extend([(kind, None)] * v)

    def clock(self):
        return self.now

    def read(self, size):
        if not self.reads:
            return b""
        kind, v = self.reads.pop(0)
        if kind == "stall":
            self.now += v
            kind, _ = self.reads.pop(0)
        if kind == "live":
            self.now += loop.chunk_s()
        return QUIET[:size]


def pumped(script):
    """The real reader of loop.Mic on a FakeStream. read_at holds the clock at each queued chunk."""
    stream = FakeStream(script)
    mic = loop.Mic(start=False)
    mic.read_at = []
    put = mic.put

    def record_put(b, t=None):
        mic.read_at.append(stream.now)
        put(b, t)

    mic.put = record_put
    mic.pump(stream, clock=stream.clock)
    return mic


class Detector:
    def __init__(self, wake=False):
        self.fed, self.last, self.wake = 0, "hey_jarvis", wake

    def feed(self, chunk, cutoff):
        self.fed += 1
        return self.wake

    def reset(self):
        pass


class MainLoop(Base):
    def run_main(self, mic, det):
        out, spoken = io.StringIO(), []
        with self.patches(
            mock.patch.object(loop, "Mic", lambda: mic),
            mock.patch.object(loop, "Detectors", lambda: det),
            mock.patch.object(loop.notices, "start", lambda: None),
            mock.patch.object(loop.notices, "due", lambda: []),
            mock.patch.object(loop.voices, "start", lambda: None),
            mock.patch.object(loop.wakewords, "names", lambda cfg: ["hey_jarvis"]),
            mock.patch.object(loop, "confirm", lambda answer: spoken.append(answer.get("speech"))),
            mock.patch.object(loop, "turn", lambda *a, **k: (_ for _ in ()).throw(AssertionError("a turn ran"))),
            mock.patch.object(audio, "aec_up", lambda wait=True: False),
        ), contextlib.redirect_stdout(out):
            with self.assertRaises(Stop):
                loop.main()
        return out.getvalue().splitlines(), spoken

    def test_the_bound_comes_from_the_wake_window_and_the_chunk(self):
        self.assertAlmostEqual(loop.stale_bound(dict(self.cfg, wait_s=6.0, stale_s=0.0)), 6.0 + 1024 / 16000.0)
        self.assertEqual(loop.stale_bound(dict(self.cfg, stale_s=2.5)), 2.5)
        with mock.patch.dict(os.environ, {"STATECRAFT_VOICE_STALE_S": "4"}):
            self.assertEqual(config.settings()["stale_s"], 4.0)

    def test_old_sound_is_dropped_with_one_line_and_its_wake_word_is_ignored(self):
        self.cfg["wait_s"] = 6.0
        det = Detector(wake=True)
        lines, _ = self.run_main(ScriptedMic([(45.0, QUIET)]), det)
        behind = [l for l in lines if l.startswith("the loop was ")]
        self.assertEqual(len(behind), 1, lines)
        self.assertIn("behind the microphone", behind[0])
        self.assertEqual(det.fed, 0)
        self.assertFalse([l for l in lines if l.startswith("wake word heard")], lines)

    def test_sound_that_waited_upstream_is_dropped_with_one_line(self):
        """45 s of sound waits upstream of the reader (PipeWire, ffmpeg, the pipe), then comes all at once.
        The real reader stamps it, and the real main loop drops all of it with one line."""
        self.cfg["wait_s"] = 6.0
        bound = loop.stale_bound(self.cfg)
        mic = pumped([("live", 3), ("stall", 45.0), ("buffered", int(45.0 / loop.chunk_s())), ("live", 3)])
        lags = [read - made for (made, _), read in zip(list(mic.q.queue), mic.read_at[-mic.q.qsize():])]
        # The queue keeps the newest 400 chunks. The sound in the stall is stamped with the time it was made.
        self.assertGreater(lags[0], bound)
        self.assertLess(lags[-1], 0.1)   # the newest chunk is live again
        fresh = sum(1 for l in lags if l <= bound)
        det = Detector()
        lines, _ = self.run_main(ScriptedMic([(l, QUIET) for l in lags]), det)
        behind = [l for l in lines if l.startswith("the loop was ")]
        self.assertEqual(len(behind), 1, lines)
        self.assertEqual(det.fed, fresh)   # no old chunk reached the wake word detector

    def test_the_reader_stamps_each_chunk_with_the_time_its_sound_was_made(self):
        step = loop.chunk_s()
        # Live reads: each chunk is stamped with its read time.
        mic = pumped([("live", 20)])
        for (made, _), read in zip(mic.q.queue, mic.read_at):
            self.assertAlmostEqual(made, read, places=6)
        # A reader that stops inside one read for 10 s, after a full window of live reads. That read and
        # the next two find their sound waiting. The stop does not make the waiting sound look new.
        mic = pumped([("live", 10), ("stall", 10.0), ("buffered", 3)])
        made = [t for t, _ in mic.q.queue]
        self.assertAlmostEqual(made[11] - made[10], step, places=6)
        self.assertAlmostEqual(mic.read_at[-1] - made[-1], 10.0 - 3 * step, places=6)
        # 10 s of sound was lost upstream (only 3 chunks came). A full window of live reads brings the
        # stamps back to the live sound, so the loop does not drop live sound for ever.
        mic = pumped([("live", 10), ("stall", 10.0), ("buffered", 3), ("live", 8)])
        self.assertGreater(mic.read_at[-9] - mic.q.queue[-9][0], 9.0)
        self.assertAlmostEqual(mic.q.queue[-1][0], mic.read_at[-1], places=6)

    def test_a_short_gap_is_logged_and_not_said(self):
        self.cfg.update(no_mic_s=6, no_mic_say_s=90)
        lines, spoken = self.run_main(ScriptedMic([None, None, None, "back"], last_ago=10), Detector())
        self.assertEqual(len([l for l in lines if l.startswith("microphone gap")]), 1, lines)
        self.assertEqual(spoken, [])
        self.assertFalse([l for l in lines if l.startswith("failure:")], lines)
        self.assertEqual([l for l in lines if "microphone is back" in l], ["the microphone is back"], lines)

    def test_a_long_gap_is_said_once_until_the_microphone_returns(self):
        self.cfg.update(no_mic_s=6, no_mic_say_s=90)
        lines, spoken = self.run_main(ScriptedMic([None, None, None, "back"], last_ago=100), Detector())
        self.assertEqual(spoken, [loop.failures.sentence("no_mic")])
        self.assertEqual(len([l for l in lines if l == "failure: no_mic"]), 1, lines)
        self.assertEqual([l for l in lines if "microphone is back" in l], ["the microphone is back"], lines)

    def test_the_watch_steps(self):
        w, cfg = loop.MicWatch(), {"no_mic_s": 6, "no_mic_say_s": 90}
        self.assertIsNone(w.silent(3, cfg))
        self.assertEqual(w.silent(7, cfg), "gap")
        self.assertIsNone(w.silent(8, cfg))
        self.assertEqual(w.silent(91, cfg), "lost")
        self.assertIsNone(w.silent(200, cfg))
        self.assertEqual(w.sound(), "back_lost")
        self.assertIsNone(w.sound())


class SpeechToText(Base):
    def phrases(self, live_ok):
        calls = []

        def transcribe(pcm, language="en", port=None, prompt=""):
            calls.append({"port": port, "language": language, "len": len(pcm)})
            if port and not live_ok:
                raise ConnectionRefusedError()
            return "word"

        self.cfg.update(live_port=10301, language="de")
        with self.patches(mock.patch.object(loop.wyoming, "transcribe", transcribe)), contextlib.redirect_stdout(io.StringIO()):
            p = loop.Phrases()
            for _ in range(3):
                p.add(bytes(loop.RATE * 2))
            text = p.finish()
        return text, calls

    def test_without_the_streaming_engine_the_request_goes_to_the_larger_engine_once(self):
        text, calls = self.phrases(live_ok=False)
        self.assertEqual(text, "word")
        self.assertEqual([c["port"] for c in calls], [10301, None])   # one failed streaming call, then ONE larger call
        self.assertEqual(calls[1]["len"], 3 * loop.RATE * 2)
        self.assertEqual({c["language"] for c in calls}, {"de"})

    def test_with_the_streaming_engine_each_phrase_is_written_down_as_it_comes(self):
        text, calls = self.phrases(live_ok=True)
        self.assertEqual(text, "word word word")
        self.assertEqual([c["port"] for c in calls], [10301] * 3)

    def test_each_phrase_waits_for_the_mode_read(self):
        mode, hints = {"p": "old words"}, []

        def fetch():
            time.sleep(0.3)
            mode["p"] = "new words"

        def transcribe(pcm, language="en", port=None, prompt=""):
            hints.append(prompt)
            return "word"

        self.cfg.update(live_port=10301)
        with self.patches(mock.patch.object(loop.wyoming, "transcribe", transcribe),
                          mock.patch.object(loop.modes, "prompt", lambda limit=None: mode["p"])), contextlib.redirect_stdout(io.StringIO()):
            th = threading.Thread(target=fetch)
            th.start()
            p = loop.Phrases(mode_read=th)
            p.add(bytes(loop.RATE * 2))
            p.add(bytes(loop.RATE * 2))
            p.finish()
        self.assertEqual(hints, ["new words", "new words"])

    def test_the_language_goes_into_the_request(self):
        sent = []

        class Sock:
            def sendall(self, b):
                sent.append(b)

        wyoming._send(Sock(), "transcribe", {"language": "de"})
        self.assertIn(b'"language": "de"', sent[0])

    def test_the_warm_up_reaches_each_engine(self):
        ports = []
        self.cfg.update(live_port=10301, whisper_port=10300)
        with self.patches(mock.patch.object(loop.wyoming, "transcribe", lambda pcm, language="en", port=None, prompt="": ports.append(port) or "")), \
                contextlib.redirect_stdout(io.StringIO()):
            loop.warm_up()
        self.assertEqual(ports, [10301, 10300])


class SpeechOutput(Base):
    def test_a_timeout_is_tried_once_more_with_twice_the_time(self):
        self.cfg["piper_timeout_s"] = 7.0
        waits = []

        def synth(text, voice=None, timeout=None):
            waits.append(timeout)
            if len(waits) == 1:
                raise socket.timeout()
            return b"pcm", {"rate": 22050}

        with self.patches(mock.patch.object(audio.wyoming, "synthesize", synth)), contextlib.redirect_stdout(io.StringIO()):
            self.assertEqual(audio.synth("Hello."), (b"pcm", {"rate": 22050}))
        self.assertEqual(waits, [7.0, 14.0])

    def test_a_refused_connection_is_not_tried_again(self):
        waits = []

        def synth(text, voice=None, timeout=None):
            waits.append(timeout)
            raise ConnectionRefusedError()

        with self.patches(mock.patch.object(audio.wyoming, "synthesize", synth)):
            with self.assertRaises(ConnectionRefusedError):
                audio.synth("Hello.")
        self.assertEqual(len(waits), 1)

    def test_two_timeouts_give_the_failure_and_it_clears_when_the_service_answers(self):
        self.cfg["piper_timeout_s"] = 1.0
        failed, back, asks = [], threading.Event(), []

        def synth(text, voice=None, timeout=None):
            raise socket.timeout()

        def describe(timeout=10):
            asks.append(timeout)
            if len(asks) == 1:
                raise ConnectionRefusedError()
            return ["en_GB-northern_english_male-medium"]

        with self.patches(mock.patch.object(audio.wyoming, "synthesize", synth), mock.patch.object(audio.wyoming, "voices", describe),
                          mock.patch.dict(audio.ON_FAIL, {"fn": failed.append}), mock.patch.dict(audio.ON_BACK, {"fn": back.set}),
                          mock.patch.object(audio, "STATE_DIR", self.tmp)), contextlib.redirect_stdout(io.StringIO()):
            audio.speak("Hello.")
            self.assertTrue(back.wait(10), "the failure did not clear")
        self.assertEqual(failed, ["tts_down"])
        self.assertFalse(audio._TTS["down"])
        self.assertEqual(len(asks), 2)

    def test_a_failure_just_as_the_check_thread_ends_starts_a_new_check(self):
        class HookLock:
            """The real lock. Right after the check thread decides to end, the speech output fails again."""
            def __init__(self):
                self.lock, self.fired = threading.Lock(), False

            def __enter__(self):
                self.lock.acquire()

            def __exit__(self, *a):
                self.lock.release()
                if not self.fired and not audio._TTS["probe"] and not audio._TTS["down"]:
                    self.fired = True
                    audio.tts_down()

        back, failed = [], []
        audio._TTS.update({"down": True, "probe": True})
        with mock.patch.object(audio, "_TTS_LOCK", HookLock()), mock.patch.object(audio.wyoming, "voices", lambda timeout=10: ["v"]), \
                mock.patch.dict(audio.ON_BACK, {"fn": lambda: back.append(1)}), mock.patch.dict(audio.ON_FAIL, {"fn": failed.append}), \
                contextlib.redirect_stdout(io.StringIO()):
            audio._probe()
            deadline = time.time() + 5
            while (audio._TTS["down"] or audio._TTS["probe"]) and time.time() < deadline:
                time.sleep(0.02)
        self.assertEqual(failed, ["tts_down"])
        self.assertEqual(back, [1, 1])   # the second failure cleared too
        self.assertFalse(audio._TTS["down"])

    def test_the_screen_shows_again_what_it_showed_when_speech_output_is_back(self):
        shown = []
        with self.patches(mock.patch.object(loop.screen, "show", lambda state, *a, **k: shown.append((state, k.get("fault"))))), \
                contextlib.redirect_stdout(io.StringIO()):
            loop.publish("listening", window=5)
            loop.fault("tts_down", speak=False)
            loop.speech_back()
            self.assertEqual(shown, [("listening", None), ("error", "tts_down"), ("listening", None)])
            self.assertEqual(loop.SHOWN["window"], 5)
            # A state that came after the failure stays.
            loop.fault("tts_down", speak=False)
            loop.publish("thinking")
            loop.speech_back()
            self.assertEqual(shown[-1], ("thinking", None))
            self.assertEqual(len(shown), 5)

    def test_a_sentence_that_is_made_clears_the_failure(self):
        back = []
        audio._TTS["down"] = True
        with mock.patch.dict(audio.ON_BACK, {"fn": lambda: back.append(1)}), contextlib.redirect_stdout(io.StringIO()):
            audio.tts_ok()
            audio.tts_ok()
        self.assertEqual(back, [1])


if __name__ == "__main__":
    unittest.main()
