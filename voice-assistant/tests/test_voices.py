"""The voice of each brain (brain-voices lane, W-0732), with a faked speech service and a faked Statecraft.
Run from voice-assistant/: python -m unittest tests.test_voices"""
import json
import unittest
from unittest import mock

from statecraft_voice import voices, wyoming


class FakeFile:
    """A Wyoming connection that answers one event with a fixed list of lines."""
    def __init__(self, lines):
        self.lines = [(json.dumps(x) + "\n").encode() for x in lines]
        self.sent = b""

    def readline(self):
        return self.lines.pop(0) if self.lines else b""

    def read(self, n):
        return b""

    def write(self, b):
        self.sent += b

    def flush(self):
        pass


class FakeSock:
    def __init__(self, f):
        self.f = f

    def settimeout(self, t):
        pass

    def makefile(self, mode):
        return self.f

    def close(self):
        pass


class VoicesTest(unittest.TestCase):
    def tearDown(self):
        voices.KNOWN["names"] = []

    def test_the_installed_voices_are_read_from_the_describe_answer(self):
        info = {"type": "info", "data": {"tts": [{"name": "piper", "voices": [
            {"name": "en_US-ryan-medium", "installed": True}, {"name": "en_GB-cori-high", "installed": True}, {"name": "de_DE-x-low", "installed": False}]}]}}
        f = FakeFile([info])
        with mock.patch.object(wyoming.socket, "create_connection", return_value=FakeSock(f)):
            names = wyoming.voices()
        self.assertEqual(names, ["en_GB-cori-high", "en_US-ryan-medium"])
        self.assertIn(b'"describe"', f.sent)

    def test_a_named_voice_goes_into_the_synthesize_event(self):
        f = FakeFile([{"type": "audio-start", "data": {"rate": 22050, "width": 2, "channels": 1}}, {"type": "audio-stop"}])
        with mock.patch.object(wyoming.socket, "create_connection", return_value=FakeSock(f)):
            wyoming.synthesize("Switched to the local model.", "en_GB-cori-high")
        event = json.loads(f.sent.decode().splitlines()[0])
        self.assertEqual(event["data"]["voice"], {"name": "en_GB-cori-high"})
        f2 = FakeFile([{"type": "audio-stop"}])
        with mock.patch.object(wyoming.socket, "create_connection", return_value=FakeSock(f2)):
            wyoming.synthesize("Hello.")
        self.assertNotIn("voice", json.loads(f2.sent.decode().splitlines()[0])["data"])

    def test_the_report_sends_names_only_and_a_failure_sends_an_empty_list(self):
        sent = []
        with mock.patch.object(wyoming, "voices", return_value=["a-voice", "b-voice"]), mock.patch.object(voices.screen, "post", side_effect=lambda n, b: sent.append((n, b))):
            self.assertEqual(voices.report(), ["a-voice", "b-voice"])
        with mock.patch.object(wyoming, "voices", side_effect=OSError("down")), mock.patch.object(voices.screen, "post", side_effect=lambda n, b: sent.append((n, b))):
            self.assertEqual(voices.report(), [])
        self.assertEqual(sent, [("voices", {"voices": ["a-voice", "b-voice"]}), ("voices", {"voices": []})])

    def test_an_answer_names_the_voice_and_an_unknown_one_falls_back(self):
        voices.KNOWN["names"] = ["a-voice", "b-voice"]
        self.assertEqual(voices.pick({"voice": "b-voice"}), "b-voice")
        self.assertIsNone(voices.pick({"voice": "gone-voice"}))
        self.assertIsNone(voices.pick({"voice": None}))
        self.assertIsNone(voices.pick({}))


if __name__ == "__main__":
    unittest.main()
