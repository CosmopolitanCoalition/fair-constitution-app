"""The room side of speaker identification (W-0538), with a faked speaker model and a faked Statecraft.
Run from voice-assistant/: python -m unittest tests.test_speaker"""
import unittest
from unittest import mock

from statecraft_voice import speaker


class FakeEncoder:
    pass


class SpeakerTest(unittest.TestCase):
    def setUp(self):
        speaker._MODEL.update({"enc": FakeEncoder(), "tried": True})
        self.calls = []

    def tearDown(self):
        speaker._MODEL.update({"enc": None, "tried": False})

    def fake_call(self, answers):
        def call(name, body=None):
            self.calls.append((name, body))
            return answers[(name, body is None)]
        return call

    def test_no_model_means_nothing_is_sent(self):
        speaker._MODEL.update({"enc": None, "tried": True})
        with mock.patch.object(speaker, "_call") as call:
            self.assertIsNone(speaker.propose(b"\0" * 64000))
            self.assertIn("cannot learn voices", speaker.enrol(lambda t: None, lambda: b""))
            call.assert_not_called()

    def test_propose_sends_numbers_only(self):
        answers = {("speaker", False): {"ask": "who", "say": "Who is speaking? Tap your name on the screen."}}
        with mock.patch.object(speaker, "_call", self.fake_call(answers)), mock.patch.object(speaker, "embed", return_value=[0.5] * 16):
            out = speaker.propose(b"\1" * 64000, "open")
        self.assertEqual(out["ask"], "who")
        name, body = self.calls[0]
        self.assertEqual(name, "speaker")
        self.assertEqual(set(body), {"vector", "act", "model"})
        self.assertEqual(body["vector"], [0.5] * 16)

    def test_enrol_needs_a_start_on_the_settings_page(self):
        answers = {("speaker/enrol", True): {"pending": False}}
        with mock.patch.object(speaker, "_call", self.fake_call(answers)):
            self.assertIn("settings page", speaker.enrol(lambda t: None, lambda: b""))
        self.assertEqual(len(self.calls), 1)

    def test_enrol_reads_three_phrases_and_sends_their_prints(self):
        answers = {("speaker/enrol", True): {"pending": True, "name": "Bo"}, ("speaker/enrol", False): {"enrolled": True, "say": "Done."}}
        said = []
        with mock.patch.object(speaker, "_call", self.fake_call(answers)), mock.patch.object(speaker, "embed", side_effect=lambda pcm: [float(len(pcm))] * 16):
            end = speaker.enrol(said.append, lambda: b"\1" * 32000)
        self.assertEqual(end, "Done.")
        self.assertEqual(len(said), 3)
        self.assertEqual(len(self.calls[-1][1]["samples"]), 3)

    def test_a_box_with_no_model_asks_statecraft_with_no_print(self):
        # W-0538: two or more people in the household: the screen asks who is speaking.
        speaker._MODEL.update({"enc": None, "tried": True})
        speaker._NO_MODEL["until"] = 0.0
        sent = []

        def call(name, body=None, timeout=10):
            sent.append((name, body, timeout))
            return {"ask": "who", "say": "Who is speaking? Tap your name on the screen."}
        with mock.patch.object(speaker, "_call", call):
            out = speaker.ask_without_model("open", now=1000.0)
            again = speaker.ask_without_model("open", now=1001.0)
        self.assertEqual(out["ask"], "who")
        self.assertEqual(again["ask"], "who")
        self.assertEqual(sent[0][0], "speaker")
        self.assertEqual(sent[0][1], {"act": "open", "model": ""})   # no print and no sound
        self.assertLessEqual(sent[0][2], 3)                          # a slow node does not hold the request for long
        self.assertEqual(len(sent), 2)

    def test_a_household_of_one_person_is_asked_once_and_then_left_alone(self):
        speaker._MODEL.update({"enc": None, "tried": True})
        speaker._NO_MODEL["until"] = 0.0
        sent = []

        def call(name, body=None, timeout=10):
            sent.append(name)
            return {"ask": "none", "say": "", "again_s": 600}
        with mock.patch.object(speaker, "_call", call):
            self.assertEqual(speaker.ask_without_model("open", now=1000.0)["ask"], "none")
            self.assertIsNone(speaker.ask_without_model("open", now=1300.0))
            self.assertIsNone(speaker.ask_without_model("open", now=1599.0))
            self.assertEqual(speaker.ask_without_model("open", now=1601.0)["ask"], "none")
        self.assertEqual(len(sent), 2)

    def test_an_older_node_or_no_node_is_tried_again_after_a_minute(self):
        speaker._MODEL.update({"enc": None, "tried": True})
        speaker._NO_MODEL["until"] = 0.0
        sent = []

        def call(name, body=None, timeout=10):
            sent.append(name)
            raise OSError("no node")
        with mock.patch.object(speaker, "_call", call):
            self.assertIsNone(speaker.ask_without_model("open", now=1000.0))
            self.assertIsNone(speaker.ask_without_model("open", now=1030.0))
            self.assertIsNone(speaker.ask_without_model("open", now=1061.0))
        self.assertEqual(len(sent), 2)
        speaker._NO_MODEL["until"] = 0.0


if __name__ == "__main__":
    unittest.main()
