"""The words the room loop answers by itself, for a person who speaks Spanish. The lists come from the node
(fixtures/spoken_words_es.json is what SpokenLexicon serves: SpanishVoiceTest checks it)."""
import json
import os
import re
import unittest
from unittest import mock

from statecraft_voice import flows, lines, loop, workout

HERE = os.path.dirname(os.path.abspath(__file__))


def ascii_words(text):
    """The words as turn() reads them for the English rules."""
    return re.sub(r"\s+", " ", re.sub(r"[^a-z ]", "", text.lower())).strip()


class SpanishWords(unittest.TestCase):
    def setUp(self):
        with open(os.path.join(HERE, "fixtures", "spoken_words_es.json"), encoding="utf-8") as f:
            flows.use_words(json.load(f))
        self.addCleanup(self._reset)

    @staticmethod
    def _reset():
        flows.WORDS.update(w=None, t=0.0)
        lines.take(None, None)

    def test_words_that_only_stop_the_speech(self):
        for said in ("Para.", "¡Cállate!", "cállese", "Basta", "Olvídalo.", "no importa", "Silencio", "deja de hablar", "Stop"):
            self.assertTrue(loop.cancels(ascii_words(said), said), said)

    def test_a_command_of_one_word_is_not_a_cancel_word(self):
        # Each one is near an English word ("siguiente" and "quiet") and was thrown away before.
        for said in ("Siguiente", "canciones", "listo", "súbele", "pausa", "sí", "vuelve", "calendario"):
            self.assertFalse(loop.cancels(ascii_words(said), said), said)

    def test_english_words_heard_nearly_right_still_cancel_for_an_english_speaker(self):
        flows.WORDS.update(w=None, t=0.0)
        self.assertTrue(loop.cancels("cancle", "cancle"))
        self.assertFalse(loop.cancels("next", "next"))

    def test_the_time_and_the_day(self):
        with mock.patch.object(lines, "time_line", return_value="T"), mock.patch.object(lines, "date_line", return_value="D"):
            for said in ("¿Qué hora es?", "dime la hora", "¿Me dices la hora?", "¿qué horas son?"):
                self.assertEqual(loop.local_intent(ascii_words(said), said), "T", said)
            for said in ("¿Qué día es hoy?", "¿a cuánto estamos?", "dígame la fecha"):
                self.assertEqual(loop.local_intent(ascii_words(said), said), "D", said)
            for said in ("¿a qué hora es la reunión?", "qué tengo hoy"):
                self.assertIsNone(loop.local_intent(ascii_words(said), said), said)

    def test_a_dictation_starts_and_ends(self):
        for said in ("Toma dictado", "empieza a dictar", "quiero dictar"):
            self.assertTrue(flows.loop_word("dictate", said), said)
        self.assertEqual(loop.dictated("Comprar pan y leche. Termina el dictado."), ("Comprar pan y leche", True))
        self.assertEqual(loop.dictated("fin del dictado"), ("", True))
        self.assertEqual(loop.dictated("el dictado fue largo"), ("el dictado fue largo", False))
        self.assertEqual(loop.dictated("Buy bread. End dictation."), ("Buy bread", True))

    def test_the_voice_of_the_person_and_the_sounds(self):
        self.assertTrue(flows.loop_word("learn", "aprende mi voz"))
        self.assertEqual(loop.clean("Gracias."), "")
        self.assertEqual(loop.clean("sí"), "sí")

    def test_the_steps_of_a_workout(self):
        self.assertEqual(workout.step_words("Siguiente."), "siguiente")
        self.assertEqual(workout.step_words("¡Terminé!"), "terminé")
        self.assertEqual(workout.step_words("pausa"), "pausa")
        self.assertEqual(workout.step_words("done"), "done")
        self.assertEqual(workout.step_words("qué hora es"), "")


if __name__ == "__main__":
    unittest.main()
