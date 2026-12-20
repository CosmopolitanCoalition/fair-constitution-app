"""Work row W-0545: the words of a person's own room pass the room voice loop to the node as they were said.

  python -m unittest discover -s voice-assistant/tests

"Hey Jarvis, start up my personal room", "go live", "turn on my camera", "invite a guest" and "end the call"
are commands of the node (app/Services/Assistant/Voice/PersonalRoomVoice.php, pinned in
tests/Feature/PersonalRoomVoiceTest.php). The loop does three things with them, and no more:
  - it takes the wake word off and keeps every other word;
  - it answers none of them itself (only the time and the date are answered on the box);
  - it sends the words to the node with the key of the box and says the answer of the node.
No microphone, speaker, speech service or node is used: the request to the node is a stand-in."""
import io
import json
import os
import sys
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import loop  # noqa: E402

WORDS = ["start up my personal room", "start my personal room", "go live", "stop the broadcast", "turn on my camera",
         "turn off my camera", "mute me", "invite a guest", "let them in", "end the call"]


class Answer(io.BytesIO):
    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


class LiveRoomWords(unittest.TestCase):
    def test_the_wake_word_goes_and_every_other_word_stays(self):
        self.assertEqual(loop.clean("Hey Jarvis, start up my personal room."), "start up my personal room.")
        for words in WORDS:
            self.assertEqual(loop.clean(words), words, words)

    def test_the_loop_answers_none_of_them_itself(self):
        for words in WORDS:
            self.assertIsNone(loop.local_intent(words), words)

    def test_the_words_go_to_the_node_and_its_answer_is_said(self):
        sent = []

        def fake_urlopen(req, timeout=None):
            sent.append((req.full_url, json.loads(req.data), dict(req.header_items())))
            return Answer(json.dumps({"speech": "Opening your room. The camera and the microphone of this box go on.", "mode": "command"}).encode())

        cfg = {"api_url": "http://node.example.org/api/v1/assistant/voice"}
        with mock.patch.object(loop, "settings", lambda: cfg), mock.patch.object(loop, "api_key", lambda: "fixture-box-key"), \
                mock.patch.object(loop.urllib.request, "urlopen", fake_urlopen), mock.patch.object(loop.apps, "show") as show:
            out = loop.route("start up my personal room")

        self.assertEqual(len(sent), 1)
        url, body, headers = sent[0]
        self.assertEqual(url, "http://node.example.org/api/v1/assistant/voice")
        self.assertEqual(body["message"], "start up my personal room")
        self.assertEqual(headers.get("Authorization"), "Bearer fixture-box-key")
        self.assertEqual(out["speech"], "Opening your room. The camera and the microphone of this box go on.")
        self.assertIsNone(out["fault"])
        self.assertFalse(out["ignored"])
        # The room opens in the page of the node on the display (the node tells the display). No other program is opened.
        show.assert_not_called()


if __name__ == "__main__":
    unittest.main()
