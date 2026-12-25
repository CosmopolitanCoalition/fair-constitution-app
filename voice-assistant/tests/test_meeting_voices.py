"""The voices of one piece of meeting sound (work row W-1119), with a stand-in for the speaker model.
Run from voice-assistant/: python -m unittest tests.test_meeting_voices"""
import json
import math
import random
import socket
import sys
import threading
import types
import unittest
from array import array
from unittest import mock

from statecraft_voice import meeting_voices as mv
from statecraft_voice import speaker

RATE = 16000


def tone(hz, seconds, loud=6000):
    """A stand-in voice: one pitch, with the small dips of speech."""
    return array("h", [int(loud * (0.6 + 0.4 * math.sin(i / 700.0)) * math.sin(2 * math.pi * hz * i / RATE)) for i in range(int(seconds * RATE))]).tobytes()


def quiet(seconds):
    r = random.Random(1)
    return array("h", [r.randint(-20, 20) for _ in range(int(seconds * RATE))]).tobytes()


def by_pitch(pcm):
    """A stand-in print: how strongly each of three pitches sounds."""
    s = array("h")
    s.frombytes(pcm)
    out = []
    for hz in (200, 500, 900):
        c = sum(x * math.cos(2 * math.pi * hz * i / RATE) for i, x in enumerate(s))
        d = sum(x * math.sin(2 * math.pi * hz * i / RATE) for i, x in enumerate(s))
        out.append(math.hypot(c, d) / len(s))
    return out


class SplitTest(unittest.TestCase):
    def test_two_people_at_one_device_are_two_voices(self):
        out = mv.split(tone(200, 3) + quiet(0.6) + tone(500, 3, 3000) + quiet(0.6) + tone(200, 2), by_pitch)
        self.assertEqual([p["voice"] for p in out["parts"]], [0, 1, 0])
        self.assertEqual(len(out["voices"]), 2)
        self.assertAlmostEqual(out["parts"][1]["start"], 3.6, delta=0.15)
        self.assertAlmostEqual(out["parts"][1]["end"], 6.6, delta=0.15)
        self.assertGreater(out["parts"][0]["level"], out["parts"][1]["level"] + 3, "the nearer voice is the louder one")

    def test_a_change_with_no_silence_is_found(self):
        out = mv.split(tone(200, 4) + tone(900, 4), by_pitch)
        self.assertEqual([p["voice"] for p in out["parts"]], [0, 1])
        self.assertAlmostEqual(out["parts"][1]["start"], 4.0, delta=0.9)
        self.assertEqual(out["parts"][0]["end"], out["parts"][1]["start"])

    def test_one_voice_is_one_part_and_a_moment_of_noise_is_no_person(self):
        self.assertEqual([p["voice"] for p in mv.split(tone(200, 3) + quiet(1) + tone(200, 3), by_pitch)["parts"]], [0])
        out = mv.split(tone(200, 4) + quiet(0.6) + tone(900, 0.5) + quiet(0.6) + tone(200, 3), by_pitch)
        self.assertEqual([p["voice"] for p in out["parts"]], [0])

    def test_silence_and_a_model_that_makes_no_print_give_nothing(self):
        self.assertEqual(mv.split(quiet(5), by_pitch), {"voices": [], "parts": []})
        self.assertEqual(mv.split(b"", by_pitch), {"voices": [], "parts": []})
        self.assertEqual(mv.split(tone(200, 3), lambda pcm: None), {"voices": [], "parts": []})

    def test_the_number_of_parts_has_a_limit(self):
        sound = b"".join(tone(200 if i % 2 else 500, 1.4) + quiet(0.6) for i in range(14))
        out = mv.split(sound, by_pitch)
        self.assertLessEqual(len(out["parts"]), mv.MAX_PARTS)
        for a, b in zip(out["parts"], out["parts"][1:]):
            self.assertNotEqual(a["voice"], b["voice"])
            self.assertLessEqual(a["end"], b["start"])


class ServiceTest(unittest.TestCase):
    def ask(self, kind, data=None, payload=b""):
        with mv.Server(("127.0.0.1", 0), mv.Handler) as server:
            threading.Thread(target=server.serve_forever, daemon=True).start()
            try:
                with socket.create_connection(server.server_address, timeout=10) as s:
                    mv._send(s, kind, data, payload)
                    line = s.makefile("rb").readline()
                    return json.loads(line) if line else None
            finally:
                server.shutdown()

    def test_the_service_answers_a_piece_and_says_whether_it_has_a_model(self):
        with mock.patch.object(speaker, "encoder", return_value=None):
            self.assertEqual(self.ask("describe")["data"]["speakers"], {"model": "", "ready": False})
            self.assertEqual(self.ask("voices", {"rate": RATE, "width": 2, "channels": 1}, tone(200, 2))["type"], "error")
        with mock.patch.object(speaker, "encoder", return_value=object()), mock.patch.object(speaker, "embed", by_pitch):
            self.assertTrue(self.ask("describe")["data"]["speakers"]["ready"])
            out = self.ask("voices", {"rate": RATE, "width": 2, "channels": 1}, tone(200, 3))
            self.assertEqual((out["type"], out["data"]["model"], len(out["data"]["parts"])), ("voices", "resemblyzer-256", 1))
            self.assertEqual(self.ask("voices", {"rate": 48000, "width": 2, "channels": 1}, tone(200, 1))["type"], "error")

    def test_a_message_that_is_too_long_is_not_read(self):
        with mv.Server(("127.0.0.1", 0), mv.Handler) as server:
            threading.Thread(target=server.serve_forever, daemon=True).start()
            with socket.create_connection(server.server_address, timeout=10) as s:
                s.sendall(json.dumps({"type": "voices", "data": {}, "payload_length": mv.MAX_BYTES + 1}).encode() + b"\n")
                self.assertEqual(s.makefile("rb").readline(), b"")
            server.shutdown()


class ModelTest(unittest.TestCase):
    """The model file of the package loads with a PyTorch that refuses its format by default (measured in W-0976)."""

    def tearDown(self):
        speaker._MODEL.update({"enc": None, "tried": False})

    def modules(self, fail=False):
        torch = types.ModuleType("torch")
        torch.backends = types.SimpleNamespace(mkldnn=types.SimpleNamespace(enabled=True))

        def load(path, weights_only=True):
            if weights_only or fail:
                raise RuntimeError("Weights only load failed")
            return "weights"
        torch.load = load
        res = types.ModuleType("resemblyzer")
        res.VoiceEncoder = lambda device, verbose: ("encoder", torch.load("pretrained.pt"))
        return torch, {"torch": torch, "resemblyzer": res}

    def test_the_old_weights_file_loads_and_torch_is_left_as_it_was(self):
        speaker._MODEL.update({"enc": None, "tried": False})
        torch, mods = self.modules()
        plain = torch.load
        with mock.patch.dict(sys.modules, mods):
            self.assertEqual(speaker.encoder(), ("encoder", "weights"))
        self.assertIs(torch.load, plain)
        self.assertFalse(torch.backends.mkldnn.enabled)

    def test_a_model_that_does_not_load_is_said_and_one_that_is_not_installed_is_not(self):
        for fail, said in ((True, True), (False, False)):
            speaker._MODEL.update({"enc": None, "tried": False})
            mods = self.modules(True)[1] if fail else {"torch": None}
            with mock.patch.dict(sys.modules, mods), mock.patch.object(speaker.sys, "stderr") as err:
                self.assertIsNone(speaker.encoder())
            self.assertEqual(err.write.called, said)


if __name__ == "__main__":
    unittest.main()
