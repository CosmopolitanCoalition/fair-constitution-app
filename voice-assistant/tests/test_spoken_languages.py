"""The words the room loop answers by itself, for a person who speaks Spanish, Portuguese, French or Italian. The lists
come from the node (fixtures/spoken_words_<language>.json is what SpokenLexicon serves: SpokenLanguagesTest checks it)."""
import json
import os
import re
import unittest
from unittest import mock

from statecraft_voice import flows, lines, loop, workout

HERE = os.path.dirname(os.path.abspath(__file__))

# cancel: words that only stop the speech. command: words that are a command or an answer, some of them near an English
# word that stops the speech ("siguiente", "seguinte", "suivant" and "quiet"). dictated: what was said, what is kept.
SAID = {
    "es": {
        "cancel": ("Para.", "¡Cállate!", "cállese", "Basta", "Olvídalo.", "no importa", "Silencio", "deja de hablar", "Stop"),
        "command": ("Siguiente", "canciones", "listo", "súbele", "pausa", "sí", "vuelve", "calendario"),
        "time": ("¿Qué hora es?", "dime la hora", "¿Me dices la hora?", "¿qué horas son?"),
        "date": ("¿Qué día es hoy?", "¿a cuánto estamos?", "dígame la fecha"),
        "neither": ("¿a qué hora es la reunión?", "qué tengo hoy"),
        "dictate": ("Toma dictado", "empieza a dictar", "quiero dictar"),
        "dictated": (("Comprar pan y leche. Termina el dictado.", ("Comprar pan y leche", True)), ("fin del dictado", ("", True)),
                     ("el dictado fue largo", ("el dictado fue largo", False))),
        "learn": ("aprende mi voz",),
        "noise": "Gracias.", "yes": "sí",
        "steps": (("Siguiente.", "siguiente"), ("¡Terminé!", "terminé"), ("pausa", "pausa")),
        "no_step": ("qué hora es",),
    },
    "pt": {
        "cancel": ("Para.", "Pare!", "Cala-te!", "Cale-se", "Chega", "Esquece.", "deixa pra lá", "Silêncio", "para de falar", "Stop"),
        "command": ("Seguinte", "próxima", "canções", "pronto", "aumenta", "pausa", "sim", "volta", "calendário"),
        "time": ("Que horas são?", "me diz as horas", "diz-me as horas", "Você sabe que horas são?"),
        "date": ("Que dia é hoje?", "qual é a data de hoje?", "a quantos estamos?"),
        "neither": ("a que horas é a reunião?", "o que tenho hoje"),
        "dictate": ("Começa a ditar", "inicia o ditado", "quero ditar"),
        "dictated": (("Comprar pão e leite. Termina o ditado.", ("Comprar pão e leite", True)), ("fim do ditado", ("", True)),
                     ("o ditado foi longo", ("o ditado foi longo", False))),
        "learn": ("aprende a minha voz", "registe a minha voz"),
        "noise": "Obrigado.", "yes": "sim",
        "steps": (("Próximo.", "próximo"), ("Terminei!", "terminei"), ("pausa", "pausa")),
        "no_step": ("que horas são",),
    },
    "fr": {
        "cancel": ("Arrête.", "Arrêtez !", "Tais-toi !", "taisez-vous", "Ça suffit", "Laisse tomber.", "Silence", "arrête de parler", "Stop"),
        "command": ("Suivant", "chansons", "prêt", "monte", "pause", "oui", "retour", "calendrier"),
        "time": ("Quelle heure est-il ?", "dis-moi l'heure", "dites-moi l’heure", "Il est quelle heure ?"),
        "date": ("Quel jour sommes-nous ?", "on est le combien ?", "c'est quoi la date", "la date d'aujourd'hui"),
        "neither": ("à quelle heure est la réunion ?", "qu'est-ce que j'ai aujourd'hui"),
        "dictate": ("Commence la dictée", "commencez à dicter", "je veux dicter"),
        "dictated": (("Acheter du pain et du lait. Fin de la dictée.", ("Acheter du pain et du lait", True)), ("fin de la dictée", ("", True)),
                     ("la dictée était longue", ("la dictée était longue", False))),
        "learn": ("apprends ma voix", "enregistrez ma voix"),
        "noise": "Merci.", "yes": "oui",
        "steps": (("Suivant.", "suivant"), ("J'ai fini !", "j ai fini"), ("pause", "pause")),
        "no_step": ("quelle heure est-il",),
    },
    "it": {
        "cancel": ("Basta.", "Fermati!", "Stai zitto!", "Zitto", "Lascia perdere.", "non importa", "Silenzio", "smetti di parlare", "Stop"),
        "command": ("Prossimo", "canzoni", "pronto", "alza", "pausa", "sì", "indietro", "calendario"),
        "time": ("Che ore sono?", "dimmi l'ora", "mi dica l’ora", "Che ora è?"),
        "date": ("Che giorno è oggi?", "quanti ne abbiamo oggi?", "che data è oggi"),
        "neither": ("a che ora è la riunione?", "cosa ho oggi"),
        "dictate": ("Inizia la dettatura", "inizia a dettare", "voglio dettare"),
        "dictated": (("Comprare pane e latte. Fine della dettatura.", ("Comprare pane e latte", True)), ("fine dettatura", ("", True)),
                     ("la dettatura era lunga", ("la dettatura era lunga", False))),
        "learn": ("impara la mia voce", "registri la mia voce"),
        "noise": "Grazie.", "yes": "sì",
        "steps": (("Prossimo.", "prossimo"), ("Finito!", "finito"), ("pausa", "pausa")),
        "no_step": ("che ore sono",),
    },
}


def ascii_words(text):
    """The words as turn() reads them for the English rules."""
    return re.sub(r"\s+", " ", re.sub(r"[^a-z ]", "", text.lower())).strip()


class SpokenLanguages(unittest.TestCase):
    def setUp(self):
        self.addCleanup(self._reset)

    @staticmethod
    def _reset():
        flows.WORDS.update(w=None, t=0.0)
        lines.take(None, None)

    def each(self):
        """Every language with the lists of the node in use."""
        for language, words in SAID.items():
            with open(os.path.join(HERE, "fixtures", f"spoken_words_{language}.json"), encoding="utf-8") as f:
                flows.use_words(json.load(f))
            yield words

    def test_words_that_only_stop_the_speech(self):
        for w in self.each():
            for said in w["cancel"]:
                self.assertTrue(loop.cancels(ascii_words(said), said), said)

    def test_a_command_of_one_word_is_not_a_cancel_word(self):
        for w in self.each():
            for said in w["command"]:
                self.assertFalse(loop.cancels(ascii_words(said), said), said)

    def test_english_words_heard_nearly_right_still_cancel_for_an_english_speaker(self):
        flows.WORDS.update(w=None, t=0.0)
        self.assertTrue(loop.cancels("cancle", "cancle"))
        self.assertFalse(loop.cancels("next", "next"))

    def test_the_time_and_the_day(self):
        with mock.patch.object(lines, "time_line", return_value="T"), mock.patch.object(lines, "date_line", return_value="D"):
            for w in self.each():
                for said in w["time"]:
                    self.assertEqual(loop.local_intent(ascii_words(said), said), "T", said)
                for said in w["date"]:
                    self.assertEqual(loop.local_intent(ascii_words(said), said), "D", said)
                for said in w["neither"]:
                    self.assertIsNone(loop.local_intent(ascii_words(said), said), said)

    def test_a_dictation_starts_and_ends(self):
        for w in self.each():
            for said in w["dictate"]:
                self.assertTrue(flows.loop_word("dictate", said), said)
            for said, kept in w["dictated"]:
                self.assertEqual(loop.dictated(said), kept, said)
            self.assertEqual(loop.dictated("Buy bread. End dictation."), ("Buy bread", True))

    def test_the_voice_of_the_person_and_the_sounds(self):
        for w in self.each():
            for said in w["learn"]:
                self.assertTrue(flows.loop_word("learn", said), said)
            self.assertEqual(loop.clean(w["noise"]), "", w["noise"])
            self.assertEqual(loop.clean(w["yes"]), w["yes"])

    def test_the_steps_of_a_workout(self):
        for w in self.each():
            for said, step in w["steps"]:
                self.assertEqual(workout.step_words(said), step, said)
            self.assertEqual(workout.step_words("done"), "done")
            for said in w["no_step"]:
                self.assertEqual(workout.step_words(said), "", said)


if __name__ == "__main__":
    unittest.main()
