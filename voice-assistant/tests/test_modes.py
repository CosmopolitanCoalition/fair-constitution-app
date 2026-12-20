"""Tests of the assistant modes part of the room voice loop (lane assistant-modes, W-0733).

  python -m unittest discover -s voice-assistant/tests

The loop keeps the mode an answer carries, gives the primed words as a short hint, and knows when it
dictates. No node, microphone or speech service is used."""
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import modes  # noqa: E402

NETWORK = {"key": "network", "name": "Network", "primed": ["router", "packet loss", "Zabbix"], "dictation": False, "end_words": []}
DICTATION = {"key": "dictation", "name": "Dictation", "primed": ["end dictation"], "dictation": True, "end_words": ["end dictation"]}


class Modes(unittest.TestCase):
    def setUp(self):
        modes.CURRENT["mode"] = None

    def test_an_answer_with_a_mode_changes_the_kept_mode(self):
        self.assertEqual(modes.take({"assistant_mode": NETWORK})["key"], "network")
        # An answer with no mode, or with a broken one, keeps the mode.
        self.assertEqual(modes.take({"speech": "Done."})["key"], "network")
        self.assertEqual(modes.take({"assistant_mode": {"name": "no key"}})["key"], "network")
        self.assertEqual(modes.take(None)["key"], "network")

    def test_the_hint_is_the_primed_words_and_never_longer_than_the_limit(self):
        self.assertEqual(modes.prompt(), "")
        modes.take({"assistant_mode": NETWORK})
        self.assertEqual(modes.prompt(limit=200), "router, packet loss, Zabbix")
        # A hint that does not fit is cut after the last whole phrase.
        self.assertEqual(modes.prompt(limit=20), "router, packet loss")
        self.assertEqual(modes.prompt(limit=3), "")
        self.assertEqual(modes.prompt(limit=0), "")

    def test_after_network_mode_the_speech_service_gets_the_network_words_first(self):
        """W-0733: the answer to "network mode" carries the network words. The next request's sound goes to the speech
        service with those words as its hint, from the phrase reader of the loop."""
        import json
        from unittest import mock
        from statecraft_voice import loop, wyoming

        class Sock:
            def __init__(self):
                self.sent = b""

            def sendall(self, b):
                self.sent += b

            def settimeout(self, t):
                pass

            def makefile(self, mode):
                import io
                return io.BytesIO((json.dumps({"type": "transcript", "data": {"text": "server status"}}) + "\n").encode())

            def close(self):
                pass

        socks = []

        def connect(*a, **k):
            socks.append(Sock())
            return socks[-1]

        modes.take({"speech": "Network mode.", "assistant_mode": NETWORK})
        with mock.patch.object(wyoming.socket, "create_connection", side_effect=connect), mock.patch.object(loop.screen, "show"):
            phrases = loop.Phrases()
            phrases.add(bytes(loop.RATE * 2))
            self.assertEqual(phrases.finish(), "server status")
        self.assertTrue(socks)
        first = json.loads(socks[0].sent.decode("latin-1").splitlines()[0])
        self.assertEqual(first["type"], "transcribe")
        self.assertEqual(first["data"]["initial_prompt"], "router, packet loss, Zabbix")

        # With no mode the request carries no hint.
        modes.CURRENT["mode"] = None
        socks.clear()
        with mock.patch.object(wyoming.socket, "create_connection", side_effect=connect), mock.patch.object(loop.screen, "show"):
            phrases = loop.Phrases()
            phrases.add(bytes(loop.RATE * 2))
            phrases.finish()
        self.assertNotIn("initial_prompt", json.loads(socks[0].sent.decode("latin-1").splitlines()[0])["data"])

    def test_dictation_is_known_from_the_mode(self):
        self.assertFalse(modes.dictating())
        modes.take({"assistant_mode": DICTATION})
        self.assertTrue(modes.dictating())
        modes.take({"assistant_mode": NETWORK})
        self.assertFalse(modes.dictating())


if __name__ == "__main__":
    unittest.main()
