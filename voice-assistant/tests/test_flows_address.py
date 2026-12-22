"""Work row W-0867: the flow address of the node, as the voice loop makes it from api_url.

The other tests of the guided flows by voice replace _get and _post, so none of them saw the address.
On a real box the address had the word "assistant" twice (.../api/v1/assistant/assistant/flows). The
node answered 404, the loop kept no names and no words, and no guide opened by voice on a full box.
Here the address is read where it is used: at the call that opens the connection."""
import io
import json
import os
import sys
import unittest
from unittest import mock

sys.path.insert(0, os.path.join(os.path.dirname(__file__), ".."))

from statecraft_voice import flows  # noqa: E402


class Answer(io.BytesIO):
    def __enter__(self):
        return self

    def __exit__(self, *a):
        return False


class FlowAddressTest(unittest.TestCase):
    def setUp(self):
        self.asked = []
        flows.clear()
        flows.NAMES.update(names=None, t=0.0)
        flows.WORDS.update(w=None, t=0.0)

    def tearDown(self):
        flows.clear()
        flows.NAMES.update(names=None, t=0.0)
        flows.WORDS.update(w=None, t=0.0)

    def urlopen(self, body):
        def fake(req, timeout=None):
            self.asked.append((req.get_method(), req.full_url))
            return Answer(json.dumps(body).encode())
        return fake

    def patched(self, api_url, body):
        return [mock.patch.object(flows, "settings", return_value={"api_url": api_url}),
                mock.patch.object(flows, "api_key", return_value="fixture"),
                mock.patch.object(flows.urllib.request, "urlopen", self.urlopen(body))]

    def test_the_flow_address_is_the_neighbour_of_the_voice_address(self):
        for api_url, want in [
            ("http://127.0.0.1:8080/api/v1/assistant/voice", "http://127.0.0.1:8080/api/v1/assistant/flows"),
            ("https://node.example.org/api/v1/assistant/voice", "https://node.example.org/api/v1/assistant/flows"),
        ]:
            with mock.patch.object(flows, "settings", return_value={"api_url": api_url}):
                self.assertEqual(want, flows.flows_url())

    def test_the_names_and_a_turn_are_asked_at_that_address(self):
        served = {"flows": [{"id": "add-task", "names": ["add a task", "adding a task"]}],
                  "words": {"language": "en", "start": [["^practice (.+)$", "practice"]]}}
        patches = self.patched("http://127.0.0.1:8080/api/v1/assistant/voice", served)
        for p in patches:
            p.start()
        try:
            self.assertEqual({"kind": "start", "name": "adding a task", "mode": "practice"}, flows.intent("Practice adding a task."))
            self.assertTrue(flows.takes("practice adding a task"))
            flows._post({"text": "practice adding a task"})
        finally:
            for p in patches:
                p.stop()
        self.assertEqual([("GET", "http://127.0.0.1:8080/api/v1/assistant/flows"), ("POST", "http://127.0.0.1:8080/api/v1/assistant/flows")], self.asked)


if __name__ == "__main__":
    unittest.main()
