"""What the room loop hears in a script with no space between words, with other digits, or from right to left (work row W-1110).

The words come from sample lists, as the node serves them (fixtures/spoken_words_samples.json: SpokenScriptsTest writes and checks
it). They are no translation of the box."""
import datetime
import json
import os
import unittest
from unittest import mock

from statecraft_voice import flows, lines, listening, loop, script

HERE = os.path.dirname(os.path.abspath(__file__))
FILE = os.path.join(HERE, "fixtures", "spoken_words_samples.json")


def served(locale):
    with open(FILE, encoding="utf-8") as f:
        return json.load(f)[locale]


class Letters(unittest.TestCase):
    def test_each_letter_and_digit_has_one_form(self):
        for said, want in (("٣٫٥", "3 5"), ("۱۲", "12"), ("१२", "12"), ("৪৫", "45"), ("１２", "12"), ("كِتَاب", "كتاب"), ("می\u200cخواهم", "می خواهم"),
                           ("क्\u200dष", "क्ष"), ("İstanbul", "istanbul"), ("Don’t stop!", "dont stop"), ("la 2ª opción", "la 2ª opción")):
            self.assertEqual(flows.plain(said), want, said)

    def test_words_are_counted_where_no_space_stands(self):
        self.assertEqual(script.tokens("打开tv 灯"), ["打", "开", "tv", "灯"])
        self.assertEqual(script.tokens("turn on"), ["turn", "on"])
        self.assertEqual(script.tokens("แม่"), ["แม่"[0:1], "ม่"])
        self.assertEqual(script.word_starts("turn on"), [0, 5])


class Loop(unittest.TestCase):
    def use(self, locale):
        w = flows.compile_words(served(locale))
        p = mock.patch.dict(flows.WORDS, {"w": w})
        p.start()
        self.addCleanup(p.stop)
        return w

    def test_cancel_and_the_end_of_dictation_need_no_space(self):
        for locale, cancel, said, want in (("zh-Hans", "停。", "买牛奶。停止听写。", "买牛奶"), ("zh-Hans", "别说了", "买牛奶停止听写", "买牛奶"),
                                           ("ja", "止めて。", "牛乳を買う、書き取り終わり。", "牛乳を買う")):
            w = self.use(locale)
            self.assertTrue(flows.loop_word("cancel", cancel, w), cancel)
            self.assertEqual(flows.loop_end("dictate_end", said, w), want)
            self.assertIsNone(flows.loop_end("dictate_end", want, w))
        w = self.use("ar")
        self.assertTrue(flows.loop_word("cancel", "توقّف!", w))
        self.assertTrue(flows.loop_word("cancel", "إسكت", w), "another way to write the first letter")

    def test_a_yes_that_begins_with_a_polite_word_stays_whole(self):
        w = self.use("zh-Hans")
        self.assertEqual(flows.norm("好的。", w), "好的")
        self.assertEqual(flows.norm("请下一步吧", w), "下一步")

    def test_a_sentence_that_goes_on_keeps_the_microphone_open(self):
        for locale, more, whole in (("zh-Hans", "我想买牛奶和", "我想买牛奶。"), ("ja", "牛乳と", "牛乳を買って"), ("hi", "मुझे दूध और", "मुझे दूध चाहिए"),
                                    ("ar", "أريد الحليب و", "أريد الحليب"), ("de", "Milch und", "Milch kaufen")):
            carry = self.use(locale)["carry"]
            self.assertTrue(listening.unfinished(more, carry), more)
            self.assertFalse(listening.unfinished(whole, carry), whole)
        self.assertTrue(listening.unfinished("الحليب،"))
        self.assertFalse(listening.unfinished("مرحبا؟"))

    def test_its_own_voice_is_known_and_a_short_command_is_not(self):
        self.assertTrue(loop.echo_of("今天有三个会议第一个", "今天有三个会议，第一个在九点。"))
        self.assertFalse(loop.echo_of("停止", "说停止就会停下来。"))
        self.assertFalse(loop.echo_of("明天天气怎么样", "今天有三个会议，第一个在九点。"))
        self.assertTrue(loop.echo_of("لديك ثلاثة اجتماعات اليوم", "لديك ثلاثة اجتماعات اليوم."))
        self.assertTrue(loop.echo_of("you have three meetings", "You have three meetings today."))

    def test_words_of_another_script_are_words(self):
        self.use("hi")
        self.assertEqual(loop.clean("मुझे दूध चाहिए"), "मुझे दूध चाहिए")
        self.assertEqual(loop.clean("。"), "")

    def test_the_part_of_the_day_is_said_the_way_of_the_language(self):
        w = served("hi")
        halves = ["रात"] * 4 + ["सुबह"] * 8 + ["दोपहर"] * 4 + ["शाम"] * 4 + ["रात"] * 4
        w["clock"].update({"hours": 12, "halves": halves, "half_first": True})
        self.addCleanup(lines.take, None)
        lines.take(w["say"], w["clock"])
        self.assertIn("शाम 5:30", lines.time_line(datetime.datetime(2027, 1, 20, 17, 30)))
        self.assertIn("सुबह 7:05", lines.time_line(datetime.datetime(2027, 1, 20, 7, 5)))


if __name__ == "__main__":
    unittest.main()
