"""The numbers of the speaker bench and the changing phrase (work row W-0976). No model and no audio is needed.
Run from voice-assistant/: python -m unittest tests.test_speaker_bench"""
import os
import shutil
import subprocess
import sys
import unittest

HERE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(HERE, "tools", "speaker_bench"))

import challenge  # noqa: E402
import record_samples  # noqa: E402
import score  # noqa: E402


class Numbers(unittest.TestCase):
    def test_the_print_is_the_mean_of_the_enrolment_and_the_score_is_the_cosine(self):
        p = score.mean_print([[2.0, 0.0], [0.0, 4.0]])
        self.assertAlmostEqual(p[0], p[1])
        self.assertAlmostEqual(score.cosine([1.0, 0.0], [3.0, 0.0]), 1.0)
        self.assertAlmostEqual(score.cosine([1.0, 0.0], [0.0, 1.0]), 0.0)

    def test_false_accept_and_false_reject_at_a_threshold(self):
        targets, impostors = [0.9, 0.8, 0.7, 0.4], [0.6, 0.3, 0.2, 0.1]
        self.assertEqual(score.rates_at(targets, impostors, 0.5), (0.25, 0.25))
        self.assertEqual(score.rates_at(targets, impostors, 0.65), (0.0, 0.25))
        e, t = score.eer(targets, impostors)
        self.assertAlmostEqual(e, 0.25)
        t, fa, fr = score.threshold_for(targets, impostors, 0.0)
        self.assertEqual((fa, fr), (0.0, 0.25))
        self.assertGreater(t, 0.6)
        t, fa, fr = score.threshold_for(targets, impostors, 0.25)
        self.assertEqual((t, fa, fr), (0.4, 0.25, 0.0))

    def test_households_of_four_first_of_one_sex_then_mixed_and_the_same_each_run(self):
        people = {str(i): ("F" if i % 2 else "M") for i in range(16)}
        hs = score.households(people, 4)
        self.assertEqual([h["kind"] for h in hs], ["same"] * 4 + ["mixed"] * 4)
        for h in hs:
            self.assertEqual(len(h["members"]), 4)
            sexes = {people[m] for m in h["members"]}
            self.assertEqual(len(sexes), 1 if h["kind"] == "same" else 2)
        self.assertEqual(hs, score.households(dict(reversed(list(people.items()))), 4))

    def test_the_scores_of_one_household_and_of_people_outside(self):
        prints = {"a": [1.0, 0.0], "b": [0.0, 1.0]}
        checks = {"a": [[1.0, 0.1]], "b": [[0.1, 1.0]], "x": [[1.0, 1.0]]}
        tg, inh, outs = score.trials(["a", "b"], prints, checks, ["x"])
        self.assertEqual((len(tg), len(inh), len(outs)), (2, 2, 2))
        self.assertGreater(min(tg), max(inh))

    def test_the_rule_of_the_display_takes_the_best_member_only_when_it_is_sure(self):
        self.assertEqual(score.decide({"a": 0.9, "b": 0.5}, 0.8, 0.08), "a")
        self.assertIsNone(score.decide({"a": 0.79, "b": 0.5}, 0.8, 0.08), "under the threshold: the screen asks")
        self.assertIsNone(score.decide({"a": 0.9, "b": 0.85}, 0.8, 0.08), "two members are close: the screen asks")
        prints = {"a": [1.0, 0.0], "b": [0.0, 1.0]}
        checks = {"a": [[1.0, 0.0], [0.7, 0.7]], "b": [[1.0, 0.05]], "x": [[0.0, 1.0], [0.7, 0.7]]}
        n = score.household_rule(["a", "b"], prints, checks, 0.8, 0.08, ["x"])
        self.assertEqual(n, {"member_checks": 3, "right": 1, "wrong": 1, "asked": 1, "outsider_checks": 2, "outsider_taken": 1})


class ChangingPhrase(unittest.TestCase):
    def test_the_phrase_changes_and_passes_once_inside_the_time(self):
        self.assertEqual(challenge.count(), 1280)
        seen = {challenge.new(0.0)["text"] for _ in range(200)}
        self.assertGreater(len(seen), 100)
        p = challenge.new(100.0, pick=lambda xs: xs[0])
        self.assertEqual(p["text"], "two red tigers")
        self.assertTrue(challenge.passes(p, "Two red tigers.", 105.0))
        self.assertFalse(challenge.passes(p, "Two red tigers.", 106.0), "a phrase is used once")
        late = challenge.new(100.0, pick=lambda xs: xs[0])
        self.assertFalse(challenge.passes(late, "two red tigers", 100.0 + challenge.VALID_S + 1))

    def test_speech_to_text_forms_of_the_words_pass(self):
        for heard in ("2 red tigers", "Okay, two red tigers please", "TWO RED TIGERS!"):
            self.assertTrue(challenge.passes(challenge.new(0.0, pick=lambda xs: xs[0]), heard, 1.0), heard)
        p = challenge.new(0.0, pick=lambda xs: xs[-1])
        self.assertEqual(p["text"], "twelve golden windows")
        self.assertTrue(challenge.passes(p, "12 gold windows", 1.0))

    def test_a_recording_made_earlier_does_not_pass(self):
        """A recording holds the words of its own time. The phrase of now is another one."""
        old = ["two red tigers", "please turn on the lights in the kitchen", "yes confirm my vote", "tigers red two", "two red", "two green tigers"]
        for heard in old[1:]:
            self.assertFalse(challenge.passes(challenge.new(0.0, pick=lambda xs: xs[0]), heard, 1.0), heard)
        other = challenge.new(0.0, pick=lambda xs: xs[1])
        self.assertFalse(challenge.passes(other, old[0], 1.0))

    def test_no_two_words_of_a_list_are_the_same(self):
        for words in (challenge.NUMBERS, challenge.COLOURS, challenge.THINGS):
            self.assertEqual(len(words), len(set(words)))


class SampleRecorder(unittest.TestCase):
    def setUp(self):
        import tempfile
        self.dir = tempfile.mkdtemp()
        self.out = os.path.join(self.dir, "samples")
        self.ran = []

        def fake(args, check=False):
            self.ran.append(args)
            with open(args[-1], "wb") as f:
                f.write(b"\x00" * (record_samples.RATE * 2 * 5))
        self._run, record_samples.RUN = record_samples.RUN, fake

    def tearDown(self):
        import shutil
        record_samples.RUN = self._run
        shutil.rmtree(self.dir, ignore_errors=True)

    def test_nothing_is_recorded_without_a_yes(self):
        self.assertEqual(record_samples.record(self.out, "anna", ask=lambda q: "no", show=lambda t: None), 0)
        self.assertEqual(self.ran, [])
        self.assertFalse(os.path.exists(self.out))

    def test_a_person_reads_the_phrases_and_a_stopped_run_goes_on(self):
        n = record_samples.record(self.out, "anna", ask=lambda q: "yes", show=lambda t: None)
        self.assertEqual(n, len(record_samples.PHRASES))
        self.assertEqual(self.ran[0][:3], ["timeout", "--signal=INT", "6"])
        self.assertEqual(self.ran[0][3:10], ["pw-record", "--rate", "16000", "--channels", "1", "--format", "s16"])
        if os.name == "posix":
            self.assertEqual(os.stat(self.out).st_mode & 0o777, 0o700)
        os.remove(os.path.join(self.out, "anna", "03.wav"))
        self.ran.clear()
        record_samples.record(self.out, "anna", ask=lambda q: "yes", show=lambda t: None)
        self.assertEqual(len(self.ran), 1, "only the phrase that is absent is recorded again")
        self.assertEqual(record_samples.listing(self.out), {"anna": len(record_samples.PHRASES)})

    def test_a_name_is_a_plain_folder_name(self):
        for bad in ("", "../x", "a b", "a/b", "x" * 41):
            with self.assertRaises(SystemExit):
                record_samples.person_name(bad)

    def test_delete_removes_every_recording_and_only_a_folder_of_this_program(self):
        other = os.path.join(self.dir, "other")
        os.makedirs(other)
        self.assertFalse(record_samples.delete(other, show=lambda t: None))
        self.assertTrue(os.path.isdir(other))
        record_samples.record(self.out, "anna", ask=lambda q: "yes", show=lambda t: None)
        self.assertTrue(record_samples.delete(self.out, show=lambda t: None))
        self.assertFalse(os.path.exists(self.out))

    @unittest.skipUnless(shutil.which("sh"), "needs a shell")
    def test_the_household_command_leaves_no_voice_print_and_keeps_the_recordings_only_when_the_bench_failed(self):
        with open(os.path.join(HERE, "tools", "speaker_bench", "household.sh"), encoding="utf-8") as f:
            script = f.read()
        for code in (0, 1):
            work = os.path.join(self.dir, "work%d" % code).replace("\\", "/")
            # docker and python3 are played by shell functions: the bench writes a voice print and a result, then ends with `code`.
            fake = ("docker() { echo x > \"$WORK/emb-household-campplus.json\"; echo n > \"$WORK/results-household.json\"; echo 'EER 1' >> \"$WORK/bench.log\"; return %d; }\n"
                    "python3() { case \"$2\" in record) mkdir -p \"$WORK/samples/$6\";; delete) rm -r \"$WORK/samples\";; esac; }\n") % code
            r = subprocess.run(["sh", "-s", "anna", "ben"], input=(fake + script).encode(), env=dict(os.environ, SPEAKER_BENCH_DIR=work), capture_output=True)
            self.assertEqual(r.returncode, code, r.stderr)
            self.assertFalse(os.path.exists(work + "/emb-household-campplus.json"))
            self.assertTrue(os.path.exists(work + "/results-household.json"))
            self.assertEqual(os.path.isdir(work + "/samples/anna"), code == 1)
            self.assertEqual(b"did not finish" in r.stdout, code == 1)

    def test_the_phrases_are_long_enough_for_the_bench(self):
        self.assertGreaterEqual(len(record_samples.PHRASES), 13)   # 3 to enrol and 10 checks
        self.assertGreaterEqual(record_samples.SECONDS, 5)


class TheReport(unittest.TestCase):
    """The written comparison of the row (W-0976) keeps what the row asks for."""

    def setUp(self):
        self.docs = os.path.join(HERE, "..", "docs")
        with open(os.path.join(self.docs, "architecture", "VOICE_SPEAKER_METHODS.md"), encoding="utf-8") as f:
            self.doc = f.read()

    def test_it_compares_at_least_three_methods_by_memory_time_and_both_error_rates(self):
        with open(os.path.join(HERE, "tools", "speaker_bench", "bench.py"), encoding="utf-8") as f:
            bench = f.read()
        for key, name in (("resemblyzer", "Resemblyzer"), ("wespeaker-resnet34", "WeSpeaker ResNet34"), ("campplus", "CAM++"), ("titanet-small", "TitaNet small")):
            self.assertIn('"%s"' % key, bench)
            self.assertIn("| %s" % name, self.doc)
        for word in ("Memory in use", "One check of 3 s", "Enrolment", "False accept", "False reject", "Raspberry Pi 5"):
            self.assertIn(word, self.doc)

    def test_it_names_one_method_with_a_threshold_and_keeps_the_screen_as_the_fallback(self):
        self.assertIn("## The method named: CAM++", self.doc)
        self.assertIn("Strong limit 0.55", self.doc)
        self.assertIn("A recording of an older phrase passed 0 of", self.doc)
        self.assertIn("the screen stays the fallback", self.doc)
        self.assertIn("No voice of the household was measured", self.doc)   # the part that is still open

    def test_the_document_list_names_it(self):
        with open(os.path.join(self.docs, "README.md"), encoding="utf-8") as f:
            self.assertIn("(architecture/VOICE_SPEAKER_METHODS.md)", f.read())

    def test_the_phrase_check_goes_on_when_a_loaded_box_gives_no_answer(self):
        with open(os.path.join(HERE, "tools", "speaker_bench", "phrase_check.py"), encoding="utf-8") as f:
            src = f.read()
        self.assertIn("for attempt in range(3)", src)
        self.assertIn("calls with no answer", src)


if __name__ == "__main__":
    unittest.main()
