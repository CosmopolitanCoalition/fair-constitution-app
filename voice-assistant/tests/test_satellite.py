"""Satellite mode of the room voice loop (W-0726), with the node faked.

A small web server on this machine (127.0.0.1) plays the node. Nothing is sent off the machine.
Run from voice-assistant/: python -m unittest tests.test_satellite"""
import json
import os
import shutil
import sys
import tempfile
import threading
import unittest
import urllib.error
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import failures, satellite, sounds  # noqa: E402

KEY = "cga_" + "t" * 40
WAV = b"RIFF" + b"\x00" * 40 + b"fake speech"


class FakeNode(BaseHTTPRequestHandler):
    """The satellite calls of a node. Each call is kept in the class lists for the test to read."""
    pieces = []
    turns = []
    spoken = []
    voices = []
    headers_seen = []
    answer = {"mode": "command", "speech": "It is ten past four.", "heard": "what time is it", "follow": False,
              "approval_window": 0, "confirm": {"sound": None, "say": True, "text": "It is ten past four."}}

    def log_message(self, *a):
        pass

    def _send(self, status, body, ctype="application/json"):
        raw = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def do_GET(self):
        FakeNode.headers_seen.append(dict(self.headers))
        if self.path.endswith("/satellite/hello"):
            return self._send(200, {"room": "Kitchen", "chunk_max_bytes": 4000, "max_seconds": 60, "rates": [16000],
                                    "sentences": {"node_down": failures.sentence("node_down")}})
        self._send(404, {})

    def do_POST(self):
        FakeNode.headers_seen.append(dict(self.headers))
        if self.headers.get("Authorization") != "Bearer " + KEY:
            return self._send(401, {"message": "Missing or invalid API key."})
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        if self.path.endswith("/satellite/audio"):
            FakeNode.pieces.append((self.headers.get("X-Utterance"), int(self.headers.get("X-Seq")), int(self.headers.get("X-Rate")), body))
            return self._send(202, {"ok": True})
        if self.path.endswith("/satellite/turn"):
            FakeNode.turns.append(json.loads(body))
            return self._send(200, FakeNode.answer)
        if self.path.endswith("/satellite/speak"):
            FakeNode.spoken.append(json.loads(body)["text"])
            FakeNode.voices.append(json.loads(body).get("voice"))
            return self._send(200, WAV, "audio/wav")
        self._send(404, {})


class SatelliteTest(unittest.TestCase):
    def setUp(self):
        FakeNode.pieces, FakeNode.turns, FakeNode.spoken, FakeNode.headers_seen = [], [], [], []
        FakeNode.voices = []
        self.server = ThreadingHTTPServer(("127.0.0.1", 0), FakeNode)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.tmp = tempfile.mkdtemp(prefix="sat-test-")
        self.cfg = {
            "api_url": "http://127.0.0.1:%d/api/v1/assistant/voice" % self.server.server_address[1],
            "mode": "satellite", "room": "", "sat_chunk_bytes": 3000, "sat_tries": 3, "sat_retry_s": 0.5,
            "sat_backoff_max_s": 4.0, "sat_timeout_s": 5.0, "listen_max_s": 60,
            "prime_stt": True, "prime_chars": 200,
        }
        self.patches = [
            mock.patch.object(satellite, "settings", side_effect=lambda: dict(self.cfg)),
            mock.patch.object(satellite, "api_key", return_value=KEY),
            mock.patch.object(satellite, "SENT_DIR", os.path.join(self.tmp, "sentences")),
            mock.patch.object(satellite, "LIMITS", {"chunk_max_bytes": None, "max_seconds": None, "sentences": {}}),
            mock.patch.object(satellite, "HEALTH", {"down": False, "delay": 0.0, "watching": True}),
            mock.patch.object(satellite, "log"),
        ]
        for p in self.patches:
            p.start()

    def tearDown(self):
        for p in reversed(self.patches):
            p.stop()
        self.server.shutdown()
        self.server.server_close()
        shutil.rmtree(self.tmp, ignore_errors=True)

    def files(self):
        out = []
        for root, _, names in os.walk(self.tmp):
            out += [os.path.relpath(os.path.join(root, n), self.tmp).replace("\\", "/") for n in names]
        return sorted(out)

    def test_the_mode_is_a_setting_of_the_same_program(self):
        self.assertTrue(satellite.on())
        self.cfg["mode"] = "full"
        self.assertFalse(satellite.on())

    def test_the_request_is_sent_in_pieces_in_order_and_the_answer_comes_back(self):
        pcm = bytes(range(256)) * 40   # 10240 bytes
        ans = satellite.ask(pcm, "sess-1", history=[{"role": "user", "text": "hi"}], tz="UTC")
        self.assertEqual(ans["speech"], "It is ten past four.")
        self.assertEqual(ans["heard"], "what time is it")
        self.assertIsNone(ans["fault"])
        self.assertFalse(ans["ignored"])
        # Four pieces of at most 3000 bytes, one request id, numbered in order, and nothing lost.
        self.assertEqual([len(p[3]) for p in FakeNode.pieces], [3000, 3000, 3000, 1240])
        self.assertEqual(len({p[0] for p in FakeNode.pieces}), 1)
        self.assertEqual([p[1] for p in FakeNode.pieces], [0, 1, 2, 3])
        self.assertEqual({p[2] for p in FakeNode.pieces}, {16000})
        self.assertEqual(b"".join(p[3] for p in FakeNode.pieces), pcm)
        self.assertEqual(FakeNode.turns[0]["utterance"], FakeNode.pieces[0][0])
        self.assertEqual(FakeNode.turns[0]["session"], "sess-1")
        self.assertNotIn("wakeless", FakeNode.turns[0])

    def test_a_piece_is_never_larger_than_the_node_takes_and_the_room_is_named(self):
        satellite.hello()
        self.cfg["sat_chunk_bytes"] = 99999
        self.cfg["room"] = "Kitchen"
        self.assertEqual(satellite.chunk_size(), 4000)
        satellite.ask(b"\x01\x00" * 5000, "sess-2", wakeless=True)
        self.assertEqual([len(p[3]) for p in FakeNode.pieces], [4000, 4000, 2000])
        self.assertTrue(FakeNode.turns[0]["wakeless"])
        self.assertIn("Kitchen", [h.get("X-Room") for h in FakeNode.headers_seen])

    def test_the_reply_is_played_from_the_speech_the_node_made(self):
        played = []
        ans = satellite.ask(b"\x00\x01" * 2000, "sess-3")
        sound, said = sounds.plan(ans)
        sounds.deliver(sound, said, lambda name: played.append(("sound", name)), lambda t: played.append(("wav", satellite.speech(t))))
        self.assertEqual(FakeNode.spoken, ["It is ten past four."])
        self.assertEqual(played, [("wav", WAV)])

    def test_the_reply_is_spoken_in_the_voice_the_node_names(self):
        # Lane satellite-node (W-0726): the node names the voice of the brain that answered; the box asks for the speech in it.
        FakeNode.answer = dict(FakeNode.answer, voice="en_GB-alba-medium")
        try:
            ans = satellite.ask(b"\x00\x01" * 2000, "sess-v")
        finally:
            FakeNode.answer = {k: v for k, v in FakeNode.answer.items() if k != "voice"}
        self.assertEqual(ans["voice"], "en_GB-alba-medium")
        self.assertEqual(satellite.speech("It is ten past four.", ans["voice"]), WAV)
        self.assertEqual(FakeNode.voices, ["en_GB-alba-medium"])
        # A name that is not a plain voice name is not passed on.
        FakeNode.answer = dict(FakeNode.answer, voice="../etc")
        try:
            self.assertIsNone(satellite.ask(b"\x00\x01" * 2000, "sess-w")["voice"])
        finally:
            FakeNode.answer = {k: v for k, v in FakeNode.answer.items() if k != "voice"}

    def test_the_answer_carries_the_brain_the_node_names(self):
        # Lane wb-turn-model: the key of the brain that answered goes on to the log line of the turn.
        FakeNode.answer = dict(FakeNode.answer, answered_by="program")
        try:
            ans = satellite.ask(b"\x00\x01" * 2000, "sess-b")
        finally:
            FakeNode.answer = {k: v for k, v in FakeNode.answer.items() if k != "answered_by"}
        self.assertEqual(ans["answered_by"], "program")
        self.assertIsNone(satellite.ask(b"\x00\x01" * 2000, "sess-c")["answered_by"])

    def test_the_failure_sentences_are_kept_once_and_the_folder_does_not_grow(self):
        satellite.hello()
        satellite.keep_sentences()
        satellite.keep_sentences()
        self.assertEqual(self.files(), ["sentences/node_down.wav"])
        self.assertEqual(FakeNode.spoken, [failures.sentence("node_down")])

    def test_node_down_plays_the_error_sound_and_the_stored_sentence_after_retries(self):
        satellite.hello()
        satellite.keep_sentences()
        spoken_before = len(FakeNode.spoken)
        self.cfg["api_url"] = "http://127.0.0.1:9/api/v1/assistant/voice"   # nothing listens there
        waits, tries = [], []
        real_send = satellite.send_audio

        def counted(pcm):
            tries.append(1)
            return real_send(pcm)

        with mock.patch.object(satellite, "_sleep", side_effect=waits.append), mock.patch.object(satellite, "send_audio", side_effect=counted), \
                mock.patch.object(satellite.threading, "Thread"):
            ans = satellite.ask(b"\x00\x01" * 2000, "sess-4")
        self.assertEqual(ans["fault"], "node_down")
        self.assertEqual(len(tries), 3)          # tried three times
        self.assertEqual(waits, [0.5, 1.0])      # with a wait that doubles
        self.assertTrue(satellite.HEALTH["down"])

        played = []
        sound, said = sounds.plan(ans)
        sounds.deliver(sound, said, lambda name: played.append(("sound", name)), lambda t: played.append(("wav", satellite.speech(t))))
        self.assertEqual(played[0], ("sound", "error"))
        self.assertEqual(played[1], ("wav", WAV))   # the kept sentence, read from its file
        self.assertEqual(len(FakeNode.spoken), spoken_before)   # the node was not asked

    def test_the_check_waits_longer_each_time_and_stops_when_the_node_is_back(self):
        self.assertEqual(satellite.next_delay(0.5), 1.0)
        self.assertEqual(satellite.next_delay(1.0), 2.0)
        self.assertEqual(satellite.next_delay(3.0), 4.0)   # never past sat_backoff_max_s
        self.assertEqual(satellite.next_delay(4.0), 4.0)
        satellite.HEALTH["down"] = True
        self.assertTrue(satellite.check_once())
        self.assertFalse(satellite.HEALTH["down"])
        self.cfg["api_url"] = "http://127.0.0.1:9/api/v1/assistant/voice"
        self.assertFalse(satellite.check_once())

    def test_a_refused_key_is_not_tried_again(self):
        waits = []
        with mock.patch.object(satellite, "api_key", return_value="cga_" + "x" * 40), mock.patch.object(satellite, "_sleep", side_effect=waits.append):
            ans = satellite.ask(b"\x00\x01" * 100, "sess-5")
        self.assertEqual(ans["fault"], "key_refused")
        self.assertEqual(waits, [])
        self.assertEqual(ans["speech"], failures.sentence("key_refused"))

    def test_no_audio_file_is_left_behind(self):
        satellite.ask(b"\x00\x01" * 4000, "sess-6")
        self.cfg["api_url"] = "http://127.0.0.1:9/api/v1/assistant/voice"
        with mock.patch.object(satellite, "_sleep"), mock.patch.object(satellite.threading, "Thread"):
            satellite.ask(b"\x00\x01" * 4000, "sess-7")
        # No sentence was kept (the node never sent a hello), and no request was written anywhere.
        self.assertEqual(self.files(), [])

    def test_an_answer_that_was_not_for_this_box_is_ignored(self):
        FakeNode.answer = dict(FakeNode.answer, mode="ignored", speech="", heard="")
        try:
            ans = satellite.ask(b"\x00\x01" * 100, "sess-8", wakeless=True)
        finally:
            FakeNode.answer = dict(FakeNode.answer, mode="command", speech="It is ten past four.", heard="what time is it")
        self.assertTrue(ans["ignored"])
        self.assertEqual(ans["speech"], "")



class AnsweredByTest(unittest.TestCase):
    """Lane wb-turn-model: the node names the brain that answered, and the loop puts its key on the time line."""

    def test_a_short_key_is_taken(self):
        self.assertEqual(satellite.answered_by({"answered_by": "program"}), "program")
        self.assertEqual(satellite.answered_by({"answered_by": "node"}), "node")

    def test_anything_else_is_left_out(self):
        for bad in (None, 7, "", "It is ten past four.", "Program", "a" * 21, "own\nkey"):
            self.assertIsNone(satellite.answered_by({"answered_by": bad}), repr(bad))
        self.assertIsNone(satellite.answered_by("not a dict"))

    def test_the_time_line_names_the_brain(self):
        self.assertEqual(satellite.took_line("satellite turn", 3.21, {"answered_by": "program"}), "satellite turn took 3.2 s, answered by program")
        self.assertEqual(satellite.took_line("route", 0.8, {"answered_by": "rules"}), "route took 0.8 s, answered by rules")

    def test_the_time_line_is_unchanged_with_no_brain(self):
        self.assertEqual(satellite.took_line("satellite turn", 3.2, {"answered_by": None}), "satellite turn took 3.2 s")
        self.assertEqual(satellite.took_line("route", 1.0, {}), "route took 1.0 s")


class TheInstall(unittest.TestCase):
    """W-0726 done-when: a board with no Docker and no speech model runs the loop after a documented install."""
    HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

    def read(self, name):
        with open(os.path.join(self.HERE, name), encoding="utf-8") as f:
            return f.read()

    def test_the_satellite_requirements_hold_the_wake_word_and_no_speech_model(self):
        pkgs = [ln.split("==")[0].split(">=")[0].strip().lower() for ln in self.read("requirements-satellite.txt").splitlines()
                if ln.strip() and not ln.lstrip().startswith("#")]
        self.assertIn("pymicro-wakeword", pkgs)
        for model in ("faster-whisper", "openai-whisper", "whisper", "piper-tts", "piper", "vosk", "torch", "ctranslate2", "onnxruntime"):
            self.assertNotIn(model, pkgs, model)

    def test_the_install_needs_no_docker_and_writes_satellite_mode(self):
        script = self.read("install-satellite.sh")
        # The comment lines say "no Docker". No command line names it.
        commands = [ln for ln in script.lower().splitlines() if not ln.lstrip().startswith("#")]
        self.assertFalse([ln for ln in commands if "docker" in ln])
        self.assertIn('"mode": "satellite"', script)
        self.assertIn("requirements-satellite.txt", script)
        self.assertIn("statecraft-voice-satellite.service", script)

    def test_the_install_is_documented(self):
        readme = self.read("README.md")
        self.assertIn("## Satellite mode: a small board with no Docker and no speech model", readme)
        self.assertIn("sh install-satellite.sh", readme)
        self.assertIn("python3 -m statecraft_voice.pair", readme)


if __name__ == "__main__":
    unittest.main()
