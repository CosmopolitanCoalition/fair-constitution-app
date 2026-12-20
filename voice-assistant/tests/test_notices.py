"""The notifier lines of the room voice loop (lane notifier, W-0736), with a faked Statecraft.
Run from voice-assistant/: python -m unittest tests.test_notices"""
import io
import os
import sys
import unittest
import urllib.error
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import notices  # noqa: E402


class NoticesTest(unittest.TestCase):
    def setUp(self):
        notices.due()

    def test_the_url_sits_beside_the_voice_call(self):
        with mock.patch.object(notices, "settings", return_value={"api_url": "http://node:8080/api/v1/assistant/voice"}):
            self.assertEqual(notices._url(), "http://node:8080/api/v1/assistant/notifier/unspoken")

    def test_urgent_lines_come_first_and_empty_lines_are_left_out(self):
        answer = {"data": [{"said": "The washer is done", "priority": 2}, {"said": "  ", "priority": 1}, {"said": "The door is open", "priority": 1}]}
        with mock.patch.object(notices, "_post", side_effect=lambda timeout=6, url=None: {} if url else answer):
            lines, err = notices.fetch()
        self.assertIsNone(err)
        self.assertEqual(lines, ["The door is open", "The washer is done"])

    def test_an_older_node_answers_404_and_nothing_is_said(self):
        e = urllib.error.HTTPError("u", 404, "missing", {}, io.BytesIO(b""))
        with mock.patch.object(notices, "_post", side_effect=e):
            self.assertEqual(notices.fetch(), ([], "missing"))
        with mock.patch.object(notices, "_post", side_effect=OSError("down")):
            self.assertEqual(notices.fetch(), ([], "error"))

    def test_the_result_of_a_scheduled_routine_is_read_after_the_notifier_lines(self):
        # Work row W-0557: the room reads a scheduled run aloud. The routine call sits beside the voice call.
        with mock.patch.object(notices, "settings", return_value={"api_url": "http://node:8080/api/v1/assistant/voice"}):
            self.assertEqual(notices._routines_url(), "http://node:8080/api/v1/assistant/routines/unspoken")
        asked = []

        def post(timeout=6, url=None):
            asked.append(url)
            if url:
                return {"data": [{"routine": "Wake", "said": "Time to get up."}, {"routine": "Empty", "said": " "}, "junk"]}
            return {"data": [{"said": "The door is open", "priority": 1}]}

        with mock.patch.object(notices, "settings", return_value={"api_url": "http://node:8080/api/v1/assistant/voice"}), \
                mock.patch.object(notices, "_post", side_effect=post):
            lines, err = notices.fetch()
        self.assertIsNone(err)
        self.assertEqual(lines, ["The door is open", "Time to get up."])
        self.assertEqual(asked, [None, "http://node:8080/api/v1/assistant/routines/unspoken"])

    def test_a_node_without_the_notifier_still_gives_the_routine_results(self):
        e = urllib.error.HTTPError("u", 404, "missing", {}, io.BytesIO(b""))

        def post(timeout=6, url=None):
            if url:
                return {"data": [{"routine": "Wake", "said": "Time to get up."}]}
            raise e

        with mock.patch.object(notices, "settings", return_value={"api_url": "http://node:8080/api/v1/assistant/voice"}), \
                mock.patch.object(notices, "_post", side_effect=post):
            self.assertEqual(notices.fetch(), (["Time to get up."], "missing"))

    def test_a_routine_call_that_fails_says_nothing_and_stops_nothing(self):
        def post(timeout=6, url=None):
            if url:
                raise OSError("down")
            return {"data": [{"said": "The washer is done", "priority": 2}]}

        with mock.patch.object(notices, "settings", return_value={"api_url": "http://node:8080/api/v1/assistant/voice"}), \
                mock.patch.object(notices, "_post", side_effect=post):
            self.assertEqual(notices.fetch(), (["The washer is done"], None))

    def test_each_line_is_handed_out_once(self):
        notices._LINES.put("one")
        notices._LINES.put("two")
        self.assertEqual(notices.due(), ["one", "two"])
        self.assertEqual(notices.due(), [])


if __name__ == "__main__":
    unittest.main()
