"""python device-control/test_state_poll.py

The state read of the room devices (W-0994). No sound server runs: the read is replaced. Pins: a read that
fails gives 503 with a plain answer, never a raised error; while the failure is remembered no second read
starts; a good answer is kept for the callers that come next; an action forgets the kept answer; the HTTP
route answers 503, it does not close the connection."""
import http.server
import json
import os
import subprocess
import sys
import threading
import unittest
import urllib.error
import urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
sys.path.insert(0, os.path.join(os.path.dirname(HERE), "host-admin"))

import device_control  # noqa: E402

GOOD = {"speaker": {"volume": 45, "muted": False}, "mic": {"muted": False}, "camera": {"present": False, "enabled": False}}


class PollCase(unittest.TestCase):
    def setUp(self):
        self.old = device_control.state
        self.calls = 0
        self.fail = False
        self.clock = 100.0
        device_control.forget_state()

        def fake():
            self.calls += 1
            if self.fail:
                raise subprocess.TimeoutExpired(("wpctl",), 2)
            return GOOD
        device_control.state = fake

    def tearDown(self):
        device_control.state = self.old
        device_control.forget_state()

    def now(self):
        return self.clock

    def test_a_failed_read_is_a_plain_503_and_is_not_repeated_at_once(self):
        self.fail = True
        self.assertEqual(device_control.polled_state(self.now)[0], 503)
        self.clock += 1
        code, out = device_control.polled_state(self.now)
        self.assertEqual((code, out["error"]), (503, "audio"))
        self.assertEqual(self.calls, 1)
        self.clock += device_control.STATE_DOWN
        self.fail = False
        self.assertEqual(device_control.polled_state(self.now), (200, GOOD))
        self.assertEqual(self.calls, 2)

    def test_a_good_answer_serves_the_next_callers_and_an_action_forgets_it(self):
        self.assertEqual(device_control.polled_state(self.now), (200, GOOD))
        self.clock += device_control.STATE_KEEP / 2
        self.assertEqual(device_control.polled_state(self.now), (200, GOOD))
        self.assertEqual(self.calls, 1)
        device_control.forget_state()
        device_control.polled_state(self.now)
        self.assertEqual(self.calls, 2)
        self.clock += device_control.STATE_KEEP + 1
        device_control.polled_state(self.now)
        self.assertEqual(self.calls, 3)

    def test_the_route_answers_503_and_keeps_the_connection_whole(self):
        self.fail = True
        old_token = device_control.token
        device_control.token = lambda: "t"
        srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), device_control.H)
        threading.Thread(target=srv.serve_forever, daemon=True).start()
        try:
            req = urllib.request.Request("http://127.0.0.1:%d/state" % srv.server_address[1], headers={"X-Device-Token": "t"})
            with self.assertRaises(urllib.error.HTTPError) as e:
                urllib.request.urlopen(req, timeout=5)
            self.assertEqual(e.exception.code, 503)
            self.assertEqual(json.loads(e.exception.read())["error"], "audio")
        finally:
            srv.shutdown()
            srv.server_close()
            device_control.token = old_token


if __name__ == "__main__":
    unittest.main()
