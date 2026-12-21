"""Lane voice-sounds (W-0731, W-0743): short sounds in place of spoken confirmations, and the wake words of a box.

  python -m unittest discover -s voice-assistant/tests

No microphone, speaker, wake word engine or node is used: the engine and the player are faked."""
import json
import os
import shutil
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, HERE)
sys.path.insert(0, os.path.join(HERE, "tools"))

import make_sounds  # noqa: E402
from statecraft_voice import config, failures, sounds, wakewords  # noqa: E402


def heard(answer):
    """What the room hears for one answer, in order: ("sound", name) and ("say", text)."""
    out = []
    sound, text = sounds.plan(answer)
    sounds.deliver(sound, text, lambda n: out.append(("sound", n)), lambda t: out.append(("say", t)))
    return out


class Confirmations(unittest.TestCase):
    def setUp(self):
        sounds.PREFS.update({"sounds": True, "speak_confirmations": False})

    def test_lights_off_plays_the_done_sound_and_says_nothing(self):
        answer = {"speech": "", "fault": None, "confirm": {"sound": "done", "say": False, "text": "Done.", "sounds": True, "speak_confirmations": False}}
        self.assertEqual(heard(answer), [("sound", "done")])

    def test_a_question_gets_a_sentence(self):
        answer = {"speech": "It is sunny today.", "fault": None, "confirm": {"sound": None, "say": True, "text": "It is sunny today.", "sounds": True, "speak_confirmations": False}}
        self.assertEqual(heard(answer), [("say", "It is sunny today.")])

    def test_an_error_plays_the_error_sound_then_one_sentence(self):
        text = "The room devices did not answer."
        answer = {"speech": text, "fault": None, "confirm": {"sound": "error", "say": True, "text": text, "sounds": True, "speak_confirmations": False}}
        self.assertEqual(heard(answer), [("sound", "error"), ("say", text)])

    def test_a_failure_the_loop_finds_itself_plays_the_error_sound_then_its_sentence(self):
        text = failures.sentence("node_down")
        self.assertEqual(heard({"speech": text, "fault": "node_down", "confirm": None}), [("sound", "error"), ("say", text)])

    def test_with_speak_confirmations_on_the_sentence_is_said(self):
        answer = {"speech": "", "fault": None, "confirm": {"sound": "done", "say": True, "text": "Done.", "sounds": True, "speak_confirmations": True}}
        self.assertEqual(heard(answer), [("sound", "done"), ("say", "Done.")])
        # The loop keeps the choice for what it decides by itself.
        self.assertEqual(sounds.local("dictation_end", "Dictation ended."), ("dictation_end", "Dictation ended."))

    def test_with_sounds_off_only_the_sentence_is_said(self):
        answer = {"speech": "", "fault": None, "confirm": {"sound": None, "say": True, "text": "Done.", "sounds": False, "speak_confirmations": False}}
        self.assertEqual(heard(answer), [("say", "Done.")])
        self.assertEqual(sounds.local("acknowledge"), (None, ""))
        self.assertEqual(sounds.local("dictation_start", "I am listening."), (None, "I am listening."))

    def test_an_older_node_without_the_field_is_said_as_before(self):
        self.assertEqual(heard({"speech": "It is noon.", "fault": None}), [("say", "It is noon.")])

    def test_each_sound_of_the_loop_has_its_own_file(self):
        for name in ("acknowledge", "done", "error", "notice", "dictation_start", "dictation_end", "wake"):
            self.assertIn(name, sounds.NAMES)
            self.assertIsNotNone(sounds.path(name), name)
        self.assertIsNone(sounds.path("not_a_sound"))
        self.assertEqual(set(sounds.NAMES), set(make_sounds.NAMES))

    def test_error_acknowledgement_notice_and_dictation_each_play_their_own_sound(self):
        # W-0731 done-when: each event plays its own sound, and no two events share a file.
        events = {
            "error": heard({"speech": "", "fault": None, "confirm": {"sound": "error", "say": False, "text": "", "sounds": True, "speak_confirmations": False}}),
            "notice": heard({"speech": "", "fault": None, "confirm": {"sound": "notice", "say": False, "text": "", "sounds": True, "speak_confirmations": False}}),
        }
        for name in ("acknowledge", "dictation_start", "dictation_end"):
            out = []
            sound, text = sounds.local(name, "")
            sounds.deliver(sound, text, lambda n: out.append(("sound", n)), lambda t: out.append(("say", t)))
            events[name] = out
        for name, out in events.items():
            self.assertEqual(out, [("sound", name)], name)
        files = {}
        for name in ("done", "error", "acknowledge", "notice", "dictation_start", "dictation_end"):
            with open(sounds.path(name), "rb") as f:
                files[name] = f.read()
        self.assertEqual(len(set(files.values())), len(files), "each sound has its own content")

    def test_the_committed_sounds_are_the_output_of_the_generator(self):
        tmp = tempfile.mkdtemp()
        try:
            make_sounds.write_all(tmp)
            for name in make_sounds.NAMES:
                with open(os.path.join(tmp, name + ".wav"), "rb") as a, open(config.asset("sounds", name + ".wav"), "rb") as b:
                    self.assertEqual(a.read(), b.read(), name)
        finally:
            shutil.rmtree(tmp)


class FakeFeatures:
    """Turns each piece of sound into one feature: the piece itself, as text."""
    def process_streaming(self, chunk):
        yield chunk.decode()


class FakeModel:
    """Wakes when the feature is its own name."""
    loaded = []

    def __init__(self, name):
        self.name, self.probability_cutoff = name, 0.0

    @classmethod
    def from_config(cls, config_path):
        with open(config_path, encoding="utf-8") as f:
            data = json.load(f)
        if data.get("broken"):
            raise ValueError("bad model")
        cls.loaded.append(config_path)
        return cls(os.path.basename(config_path)[:-5])

    def process_streaming(self, feature):
        return feature == self.name


class WakeWords(unittest.TestCase):
    def setUp(self):
        self.conf = tempfile.mkdtemp()
        os.makedirs(os.path.join(self.conf, "wakewords"))
        self.lines = []

    def tearDown(self):
        shutil.rmtree(self.conf)

    def model(self, name, word, broken=False):
        with open(os.path.join(self.conf, "wakewords", name + ".json"), "w", encoding="utf-8") as f:
            json.dump({"type": "micro", "wake_word": word, "model": name + ".tflite", "broken": broken}, f)

    def bank(self, cfg):
        return wakewords.Bank(FakeModel, FakeFeatures, cfg, log=self.lines.append, conf_dir=self.conf)

    def test_two_wake_words_both_wake(self):
        self.model("box_name", "Box name")
        b = self.bank({"wake_model": "box_name", "wake_aliases": ["hey_jarvis"]})
        self.assertEqual(b.report, {"active": ["Box name", "Hey Jarvis"], "missing": []})
        self.assertTrue(b.feed(b"box_name", 0.8))
        self.assertEqual(b.last, "box_name")
        self.assertTrue(b.feed(b"hey_jarvis", 0.8))
        self.assertEqual(b.last, "hey_jarvis")
        self.assertFalse(b.feed(b"something else", 0.8))

    def test_a_missing_model_is_reported_in_plain_words_and_the_alias_still_wakes(self):
        b = self.bank({"wake_model": "box_name", "wake_aliases": ["hey_jarvis"]})
        self.assertEqual(b.report["active"], ["Hey Jarvis"])
        self.assertEqual(b.report["missing"], [{"name": "Box name", "reason": "not_found"}])
        self.assertIn("The wake word model for Box name is missing, so", self.lines[0])
        self.assertTrue(b.feed(b"hey_jarvis", 0.8))
        self.assertFalse(b.feed(b"box_name", 0.8))

    def test_a_model_that_does_not_load_is_reported_and_no_word_at_all_keeps_the_loop_running(self):
        self.model("box_name", "Box name", broken=True)
        b = self.bank({"wake_model": "box_name", "wake_aliases": []})
        self.assertEqual(b.report, {"active": [], "missing": [{"name": "Box name", "reason": "not_loaded"}]})
        self.assertTrue(any("did not load, so" in line for line in self.lines))
        self.assertTrue(any("No wake word works on this box" in line for line in self.lines))
        self.assertFalse(b.feed(b"box_name", 0.8))   # nothing wakes, and nothing fails

    def test_the_names_come_from_the_settings_with_the_older_setting_read_as_aliases(self):
        # Order of 2026-12-20: the word of a box is "computer"; "hey_jarvis" stays as an alias.
        self.assertEqual(wakewords.names(dict(config.DEFAULTS)), ["computer", "hey_jarvis"])
        self.assertEqual(wakewords.names({"wake_model": "box_name", "wake_aliases": ["hey_jarvis", "box_name"]}), ["box_name", "hey_jarvis"])
        self.assertEqual(wakewords.names({"wake_model": "", "wake_aliases": ["hey_jarvis"], "wake_words": ["other"]}), ["hey_jarvis", "other"])

    def test_the_word_computer_wakes_the_box_and_hey_jarvis_still_works(self):
        # The engine is a fake: this proves the settings and the loading, not the hearing of a real model.
        self.model("computer", "Computer")
        b = self.bank(dict(config.DEFAULTS))
        self.assertEqual(b.report, {"active": ["Computer", "Hey Jarvis"], "missing": []})
        self.assertTrue(b.feed(b"computer", 0.8))
        self.assertEqual(b.last, "computer")
        self.assertTrue(b.feed(b"hey_jarvis", 0.8))
        self.assertEqual(b.last, "hey_jarvis")

    def test_with_no_model_for_computer_the_box_says_so_and_hey_jarvis_still_wakes_it(self):
        b = self.bank(dict(config.DEFAULTS))
        self.assertEqual(b.report, {"active": ["Hey Jarvis"], "missing": [{"name": "Computer", "reason": "not_found"}]})
        self.assertIn("The wake word model for Computer is missing, so", self.lines[0])
        self.assertTrue(b.feed(b"hey_jarvis", 0.8))

    def test_the_box_tells_the_words_it_holds(self):
        self.model("computer", "Computer")
        self.model("Bad Name", "Bad")          # not a model name: left out
        shelf = wakewords.shelf(self.conf)
        self.assertEqual(shelf, [{"name": "computer", "word": "Computer"}, {"name": "hey_jarvis", "word": "Hey Jarvis"}])
        for i in range(30):
            self.model("word_%02d" % i, "Word %d" % i)
        self.assertEqual(len(wakewords.shelf(self.conf)), wakewords.SHELF_MAX)

    def test_the_word_is_a_setting_of_the_box_and_only_a_word_on_the_box_is_taken(self):
        path = os.path.join(self.conf, "settings.json")
        with open(path, "w", encoding="utf-8") as f:
            json.dump({"wake_cutoff": 0.9}, f)
        self.assertFalse(wakewords.choose("computer", path, self.conf))    # no files for it on this box
        self.assertFalse(wakewords.choose("../secret", path, self.conf))   # not a model name
        self.model("computer", "Computer")
        self.assertFalse(wakewords.choose("computer", path, self.conf))    # it is the word already (the default)
        self.assertTrue(wakewords.choose("hey_jarvis", path, self.conf))
        with open(path, encoding="utf-8") as f:
            self.assertEqual(json.load(f), {"wake_cutoff": 0.9, "wake_model": "hey_jarvis"})   # the other settings stay
        self.assertTrue(wakewords.choose("", path, self.conf))             # no word of its own: the aliases still wake it
        self.assertTrue(wakewords.choose("computer", path, self.conf))
        self.assertFalse(os.path.exists(path + ".new"))

    def test_the_box_takes_the_word_a_person_chose_on_the_node(self):
        self.model("computer", "Computer")
        path = os.path.join(self.conf, "settings.json")
        sent, answers = [], [{"ok": True}, {"ok": True, "wake_model": "hey_jarvis"}, {"ok": True, "wake_model": "not_here"}]

        def cfg():
            d = dict(config.DEFAULTS)
            try:
                with open(path, encoding="utf-8") as f:
                    d.update(json.load(f))
            except OSError:
                pass
            return d

        def post(body):
            sent.append(body)
            if not answers:
                raise OSError("the node is away")
            return answers.pop(0)

        sync = wakewords.Sync(post, cfg, log=self.lines.append, settings_file=path, conf_dir=self.conf)
        b = self.bank(cfg())
        self.assertFalse(sync.once(b))                       # the node names no word: nothing changes
        self.assertEqual(sent[0], {"active": ["Computer", "Hey Jarvis"], "missing": [], "model": "computer",
                                   "available": [{"name": "computer", "word": "Computer"}, {"name": "hey_jarvis", "word": "Hey Jarvis"}]})
        self.assertTrue(sync.once(b))                        # a person chose Hey Jarvis on the node
        self.assertEqual(cfg()["wake_model"], "hey_jarvis")
        self.assertIn("the word of this box is now Hey Jarvis, as chosen on the node", self.lines)
        b = self.bank(cfg())
        self.assertEqual(b.report, {"active": ["Hey Jarvis"], "missing": []})
        self.assertFalse(sync.once(b))                       # a word that is not on this box is not taken
        self.assertEqual(cfg()["wake_model"], "hey_jarvis")
        self.assertEqual(sent[2]["model"], "hey_jarvis")
        self.assertFalse(sync.once(b))                       # the node is away: nothing changes, nothing fails
        self.assertTrue(any("wake words not reported" in line for line in self.lines))

    def test_each_problem_is_one_plain_sentence(self):
        for reason in ("not_found", "not_loaded"):
            text = wakewords.problem("Box name", reason)
            self.assertEqual(text.count("."), 1)
            self.assertIn(", so ", text)
            self.assertNotIn("—", text)


if __name__ == "__main__":
    unittest.main()
