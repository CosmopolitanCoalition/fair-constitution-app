"""Lane voice-quality: the speaking rate, the level and the voice of the assistant's speech on this box.
No player and no speech service runs. Run from voice-assistant/: python -m unittest tests.test_speechout"""
import io
import math
import os
import struct
import sys
import time
import unittest
import wave
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import speechout  # noqa: E402

CFG = {"mode": "full", "speech_speed": "normal", "speech_volume": 100, "speech_level": 1, "speech_target_dbfs": -14.0,
       "speech_boost_max_db": 12.0, "piper_length_scale": 0.0}


def tone(amplitude, seconds=0.5, rate=22050, gap=0.0):
    """16-bit mono samples of a 440 Hz tone at a share of full scale, then gap seconds of quiet."""
    n = int(rate * seconds)
    s = [int(amplitude * 32767 * math.sin(2 * math.pi * 440 * i / rate)) for i in range(n)] + [0] * int(rate * gap)
    return struct.pack("<%dh" % len(s), *s)


def wav_of(pcm, rate=22050):
    b = io.BytesIO()
    with wave.open(b, "wb") as w:
        w.setnchannels(1)
        w.setsampwidth(2)
        w.setframerate(rate)
        w.writeframes(pcm)
    return b.getvalue()


class SpeechOutTest(unittest.TestCase):
    def tearDown(self):
        speechout.STYLE["v"] = {}

    def test_the_four_speeds_map_to_the_piper_numbers(self):
        self.assertEqual(speechout.SPEEDS, {"slower": 1.15, "normal": 1.0, "quicker": 0.88, "quick": 0.78})

    def test_the_tempo_follows_the_chosen_speed_against_the_rate_the_service_started_with(self):
        speechout.take({"speech_style": {"speed": "quick", "length_scale": 0.78, "base_length_scale": 1.0}})
        self.assertAlmostEqual(speechout.tempo(None, CFG), 1 / 0.78, places=3)
        # The node's service already speaks at 0.88: "quicker" plays as it is made.
        speechout.take({"speech_style": {"speed": "quicker", "length_scale": 0.88, "base_length_scale": 0.88}})
        self.assertAlmostEqual(speechout.tempo(None, CFG), 1.0, places=3)
        # A full box with its own service started at 1.15 reads its own number.
        self.assertAlmostEqual(speechout.tempo(None, dict(CFG, piper_length_scale=1.15)), 1.15 / 0.88, places=3)
        # A satellite plays the node's speech: the node's number counts, not the box's.
        self.assertAlmostEqual(speechout.tempo(None, dict(CFG, mode="satellite", piper_length_scale=1.15)), 1.0, places=3)

    def test_with_no_choice_the_box_setting_is_used(self):
        self.assertAlmostEqual(speechout.tempo(None, dict(CFG, speech_speed="slower")), 1 / 1.15, places=3)
        self.assertEqual(speechout.volume(None, dict(CFG, speech_volume=130)), 130)

    def test_a_style_with_bad_values_is_cut_to_what_is_known(self):
        out = speechout.take({"speech_style": {"speed": "warp", "length_scale": 9, "volume": 999, "voice": "x; rm -rf /"}})
        self.assertEqual(out, {"volume": speechout.VOLUME_MAX})

    def test_an_answer_without_a_style_keeps_the_last_one(self):
        speechout.take({"speech_style": {"speed": "quick"}})
        speechout.take({"speech": "That did not work."})
        self.assertEqual(speechout.STYLE["v"], {"speed": "quick"})

    def test_quiet_speech_is_raised_to_the_target_and_loud_sound_is_not_lowered(self):
        quiet = speechout.level_dbfs(tone(0.05))
        self.assertAlmostEqual(quiet, 20 * math.log10(0.05 / math.sqrt(2)), delta=0.5)
        self.assertAlmostEqual(speechout.gain_db(quiet, {}, CFG), 12.0, places=3)   # capped by speech_boost_max_db
        loud = speechout.level_dbfs(tone(0.9))
        self.assertEqual(speechout.gain_db(loud, {}, CFG), 0.0)

    def test_quiet_stretches_do_not_count_in_the_level(self):
        a = speechout.level_dbfs(tone(0.2))
        b = speechout.level_dbfs(tone(0.2, gap=2.0))
        self.assertAlmostEqual(a, b, delta=0.5)

    def test_the_volume_setting_adds_to_the_gain(self):
        level = speechout.level_dbfs(tone(0.2))
        g100 = speechout.gain_db(level, {}, CFG)
        g50 = speechout.gain_db(level, {"volume": 50}, CFG)
        self.assertAlmostEqual(g100 - g50, 20 * math.log10(2), places=3)

    def test_speech_level_0_plays_the_level_as_it_is_made(self):
        self.assertEqual(speechout.gain_db(-30.0, {}, dict(CFG, speech_level=0)), 0.0)

    def test_the_filter_has_tempo_gain_and_limiter_only_when_needed(self):
        self.assertEqual(speechout.audio_filter(1.0, 0.0), "")
        self.assertEqual(speechout.audio_filter(1.282, 6.0), "atempo=1.282,volume=6.0dB,alimiter=limit=0.89")
        self.assertEqual(speechout.audio_filter(1.0, -6.0), "volume=-6.0dB")

    def test_the_player_reads_a_file_or_its_input(self):
        self.assertEqual(speechout.player("/x/speak.wav"), ["ffplay", "-nodisp", "-autoexit", "-loglevel", "quiet", "/x/speak.wav"])
        self.assertEqual(speechout.player("pipe:0", "volume=3.0dB")[-4:], ["-af", "volume=3.0dB", "-i", "pipe:0"])

    def test_the_small_player_takes_short_sounds_and_speech_that_needs_no_limiter(self):
        with mock.patch.object(speechout, "light", return_value="/usr/bin/paplay"), mock.patch.object(speechout, "small_box", return_value=False):
            self.assertEqual(speechout.sound_player("/x/wake.wav"), ["/usr/bin/paplay", "/x/wake.wav"])
            self.assertEqual(speechout.sound_player("/x/old.flac")[0], "ffplay")
            cmd, pcm = speechout.light_wav(wav_of(tone(0.05)), CFG)
            self.assertEqual((os.path.basename(cmd[0]), cmd[2:], pcm), ("pacat", ["--format=s16le", "--rate=22050", "--channels=1"], tone(0.05)))
            self.assertAlmostEqual(int(cmd[1].split("=")[1]), 65536 * 10 ** (12 / 60.0), delta=700)
            self.assertIsNone(speechout.light_wav(b"not a wav", CFG))
            speechout.take({"speech_style": {"speed": "quick", "length_scale": 0.78, "base_length_scale": 1.0}})
            self.assertIsNone(speechout.light_wav(wav_of(tone(0.05)), CFG))
        with mock.patch.object(speechout, "light", return_value=None):
            self.assertEqual(speechout.sound_player("/x/wake.wav")[0], "ffplay")
            self.assertIsNone(speechout.light_wav(wav_of(tone(0.05)), CFG))

    def test_a_wav_from_the_node_is_measured(self):
        raw = wav_of(tone(0.05))
        f = speechout.filter_for_wav(raw, CFG)
        self.assertIn("volume=12.0dB", f)
        self.assertEqual(speechout.wav_level(b"not a wav"), None)

    def test_the_level_of_a_long_answer_is_read_quickly(self):
        pcm = tone(0.3, seconds=20.0)
        t0 = time.time()
        speechout.level_dbfs(pcm)
        self.assertLess(time.time() - t0, 2.0)

    def test_the_chosen_voice_is_used_when_installed_and_fetched_once_when_not(self):
        got = []
        speechout.take({"speech_style": {"voice": "en_US-ljspeech-high"}})
        self.assertEqual(speechout.voice(["en_US-ljspeech-high"], CFG), "en_US-ljspeech-high")
        self.assertIsNone(speechout.voice(["en_GB-northern_english_male-medium"], CFG, fetch=got.append))
        for _ in range(50):
            if got:
                break
            time.sleep(0.02)
        self.assertEqual(got, ["en_US-ljspeech-high"])
        # A satellite passes the name to the node, which makes the speech.
        self.assertEqual(speechout.voice([], dict(CFG, mode="satellite")), "en_US-ljspeech-high")


if __name__ == "__main__":
    unittest.main()
