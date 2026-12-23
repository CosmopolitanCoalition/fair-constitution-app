"""The wake word training tool and its documents (work row W-0743). No download and no model is needed."""
import json
import os
import subprocess
import sys
import tempfile
import unittest

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
TOOL = os.path.join(HERE, "tools", "train_wake_word")
sys.path.insert(0, HERE)

from statecraft_voice import config, wakewords  # noqa: E402


def read(*parts):
    with open(os.path.join(*parts), encoding="utf-8") as f:
        return f.read()


class TheTrainingTool(unittest.TestCase):
    def test_an_empty_settings_file_of_the_voice_stops_its_own_stage(self):
        # Seen on 2026-12-23: the release address answered 404, the file was empty, and the next stage failed.
        sh = read(TOOL, "run.sh")
        self.assertIn("raw.githubusercontent.com/rhasspy/piper-sample-generator/master/models/en_US-libritts_r-medium.pt.json", sh)
        self.assertIn('[ -s "$cfg" ] || wget', sh)
        self.assertIn('  [ -s "$cfg" ]\n  mark psg', sh)
        self.assertNotIn("pt.json' || true", sh)

    def test_every_stage_is_skipped_when_done_so_a_run_goes_on_where_it_stopped(self):
        sh = read(TOOL, "run.sh")
        for stage in ("apt", "pip", "psg", "samples", "rirs", "audioset", "fma", "negatives", "features", "train"):
            self.assertIn("if ! stage %s; then" % stage, sh)
            self.assertIn("mark %s" % stage, sh)
        self.assertIn("say ALL-DONE", sh)

    def test_the_manifest_of_a_trained_word_has_the_form_the_loop_reads(self):
        with tempfile.TemporaryDirectory() as d:
            subprocess.run([sys.executable, os.path.join(TOOL, "write_manifest.py"), "computer", "computer", d], check=True, capture_output=True)
            with open(os.path.join(d, "computer.json"), encoding="utf-8") as f:
                m = json.load(f)
            self.assertEqual((m["type"], m["wake_word"], m["model"]), ("micro", "Computer", "computer.tflite"))
            self.assertEqual(wakewords.spoken("computer", os.path.join(d, "computer.json")), "Computer")
            with open(os.path.join(HERE, "wakewords", "hey_jarvis.json"), encoding="utf-8") as f:
                self.assertEqual(sorted(m), sorted(json.load(f)))

    def test_the_documents_say_where_the_model_belongs_and_which_data_trained_it(self):
        self.assertEqual(config.DEFAULTS["wake_model"], "computer")
        guide = read(HERE, "WAKE_WORD.md")
        self.assertIn("belong in the `wakewords/` folder of this program (ruling of 2026-12-23", guide)
        readme = read(TOOL, "README.md")
        for name in ("davidscripka/MIT_environmental_impulse_responses", "agkphysics/AudioSet", "mchl914/fma_xsmall", "kahrendt/microwakeword"):
            self.assertIn("https://huggingface.co/datasets/" + name, readme)
        self.assertIn("CC BY-NC 4.0", readme)
        self.assertIn("## Put the model of the word \"computer\" into the program", readme)

    def test_the_guide_and_the_folder_agree_on_whether_the_model_is_there(self):
        there = wakewords.find("computer", conf_dir=os.path.join(HERE, "no-such-folder")) is not None
        says_missing = "does not\n  hold them yet" in read(HERE, "WAKE_WORD.md")
        self.assertNotEqual(there, says_missing, "WAKE_WORD.md and the wakewords folder do not agree")
        if there:
            with open(os.path.join(HERE, "wakewords", "computer.json"), encoding="utf-8") as f:
                m = json.load(f)
            model = os.path.join(HERE, "wakewords", m["model"])
            self.assertGreater(os.path.getsize(model), 10000)
            self.assertIn("wakewords/computer.tflite", read(HERE, "NOTICE.md"))


if __name__ == "__main__":
    unittest.main()
