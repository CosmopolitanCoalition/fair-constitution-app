"""Lane reader-language: the language sent to speech to text is the language of the person.

  python -m unittest discover -s voice-assistant/tests

  - The node serves the language of the person with the spoken words. That language goes to speech
    to text when the engine hears it.
  - The "language" setting of the box is the fallback only: before the node answered, and for a
    language the engine does not hear.
  - The streaming engine hears one language. A person with another language gets the larger engine.
  - No fixed "en" is sent to speech to text by the loop or the workout words.

No microphone, speech service or node is used."""
import os
import re
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from statecraft_voice import flows  # noqa: E402

HERE = os.path.join(os.path.dirname(__file__), "..", "statecraft_voice")
CFG = {"language": "en", "live_language": "en", "live_port": 10301}


class SpeechLanguageTest(unittest.TestCase):
    def test_the_language_of_the_person_goes_to_speech_to_text(self):
        self.assertEqual("es", flows.speech_language(CFG, {"language": "es"}))
        self.assertEqual("pt", flows.speech_language(CFG, {"language": "pt-BR"}))
        self.assertEqual("zh", flows.speech_language(CFG, {"language": "zh-Hans"}))
        self.assertEqual("no", flows.speech_language(CFG, {"language": "nb"}))

    def test_the_setting_of_the_box_is_the_fallback_only(self):
        self.assertEqual("en", flows.speech_language(CFG, {}))
        self.assertEqual("en", flows.speech_language(CFG, {"language": "xx"}), "a language the engine does not hear")
        self.assertEqual("de", flows.speech_language({"language": "de"}, {"language": "xx"}))
        self.assertEqual("es", flows.speech_language({"language": "de"}, {"language": "es"}), "the person wins over the setting")

    def test_the_streaming_engine_is_used_for_its_own_language_only(self):
        self.assertEqual(10301, flows.live_port(CFG, {"language": "en"}))
        self.assertEqual(0, flows.live_port(CFG, {"language": "es"}))
        self.assertEqual(10301, flows.live_port(dict(CFG, live_language="es"), {"language": "es"}))
        self.assertEqual(0, flows.live_port(dict(CFG, live_port=0), {"language": "en"}))

    def test_no_request_code_sends_a_fixed_language(self):
        """The pin: a call of speech to text that names the setting directly comes back as a failure here."""
        for name in ("loop.py", "workout.py", "satellite.py"):
            with open(os.path.join(HERE, name), encoding="utf-8") as f:
                code = f.read()
            for m in re.finditer(r"transcribe\([^\n]*language=([^,)\n]+)", code):
                said = m.group(1).strip()
                if name == "loop.py" and "bytes(RATE * 2)" in m.group(0):
                    continue  # the warm-up at start sends quiet, before any person is known
                self.assertNotIn('cfg.get("language")', said, name + ": " + m.group(0))
            self.assertNotRegex(code, r'self\.lang\s*=\s*str\(cfg\.get\("language"\)', name)


if __name__ == "__main__":
    unittest.main()
