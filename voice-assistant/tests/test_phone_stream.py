"""The stream bridge of the phone assistant (W-0622), with a pretend provider and a pretend node.

A small web server on this machine (127.0.0.1) plays the node, and a plain socket plays the
websocket of the telephone provider. Nothing is sent off the machine and no call is made.
Run from voice-assistant/: python -m unittest tests.test_phone_stream"""
import base64
import json
import math
import os
import socket
import struct
import sys
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import phone_stream as ps  # noqa: E402

CALL = "0a1b2c3d-0000-4000-8000-00000000abcd"
MARK = "m" * 48


def tone(seconds, size=8000, rate=8000):
    return struct.pack("<%dh" % int(seconds * rate), *[int(size * math.sin(2 * math.pi * 440 * i / rate)) for i in range(int(seconds * rate))])


class FakeNode(BaseHTTPRequestHandler):
    seen = []
    answers = []

    def log_message(self, *a):
        pass

    def do_POST(self):
        body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
        FakeNode.seen.append({"path": self.path, "mark": self.headers.get("X-Stream-Mark"), "rate": self.headers.get("X-Sound-Rate"), "bytes": len(body)})
        if self.headers.get("X-Stream-Mark") != MARK:
            self.send_response(403)
            self.end_headers()
            return
        raw = json.dumps(FakeNode.answers.pop(0)).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)


class Provider:
    """The provider's side of one stream: a websocket client on a plain socket."""

    def __init__(self, port):
        self.sock = socket.create_connection(("127.0.0.1", port), timeout=10)
        self.sock.sendall(b"GET /stream HTTP/1.1\r\nHost: box\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n")
        self.file = self.sock.makefile("rb")
        self.status = self.file.readline().decode()
        self.headers = {}
        while True:
            line = self.file.readline().decode()
            if line in ("\r\n", ""):
                break
            k, _, v = line.partition(":")
            self.headers[k.strip().lower()] = v.strip()

    def send(self, msg):
        data = json.dumps(msg).encode()
        key = b"\x01\x02\x03\x04"
        n = len(data)
        head = bytes([0x81]) + (bytes([0x80 | n]) if n < 126 else bytes([0x80 | 126]) + struct.pack(">H", n))
        try:
            self.sock.sendall(head + key + bytes(b ^ key[i % 4] for i, b in enumerate(data)))
        except OSError:
            pass  # the bridge closed the stream

    def heard(self):
        """Waits until the bridge has taken everything that was sent: a ping, and its pong."""
        try:
            self.sock.sendall(bytes([0x89, 0x80]) + b"\x01\x02\x03\x04")
        except OSError:
            return None
        return self.read()

    def start(self, call=CALL, mark=MARK, **more):
        self.send({"event": "connected", "protocol": "Call", "version": "1.0.0"})
        self.send({"event": "start", "streamSid": "MZ" + "1" * 32, "start": {"streamSid": "MZ" + "1" * 32,
                   "mediaFormat": {"encoding": "audio/x-mulaw", "sampleRate": 8000, "channels": 1}, "customParameters": {"call": call, "mark": mark, "seconds": "300", **more}}})

    def sound(self, pcm):
        ulaw = ps.pcm_to_ulaw(pcm)
        for i in range(0, len(ulaw), ps.FRAME):
            self.send({"event": "media", "media": {"track": "inbound", "payload": base64.b64encode(ulaw[i:i + ps.FRAME]).decode()}})

    def read(self):
        """The next frame of the bridge: (opcode, payload), or None when the bridge closed."""
        try:
            head = self.file.read(2)
            if len(head) < 2:
                return None
            n = head[1] & 0x7F
            if n == 126:
                n = struct.unpack(">H", self.file.read(2))[0]
            elif n == 127:
                n = struct.unpack(">Q", self.file.read(8))[0]
            return head[0] & 0x0F, self.file.read(n)
        except OSError:
            return None

    def close(self):
        try:
            self.file.close()
            self.sock.close()
        except OSError:
            pass


class PhoneStreamTest(unittest.TestCase):
    def setUp(self):
        FakeNode.seen, FakeNode.answers = [], []
        self.node = ThreadingHTTPServer(("127.0.0.1", 0), FakeNode)
        threading.Thread(target=self.node.serve_forever, daemon=True).start()
        self.bridge = ps.Bridge(("127.0.0.1", 0), "http://127.0.0.1:%d" % self.node.server_address[1])
        self.bridge.sleep = lambda seconds: None
        self.now = [0.0]
        self.bridge.clock = lambda: self.now[0]
        threading.Thread(target=self.bridge.serve_forever, daemon=True).start()
        self.port = self.bridge.server_address[1]

    def tearDown(self):
        for s in (self.bridge, self.node):
            s.shutdown()
            s.server_close()

    def test_telephone_sound_goes_both_ways(self):
        pcm = tone(0.1)
        back = struct.unpack("<800h", ps.ulaw_to_pcm(ps.pcm_to_ulaw(pcm)))
        for a, b in zip(struct.unpack("<800h", pcm), back):
            self.assertLess(abs(a - b), 400)
        self.assertEqual(ps.ulaw_to_pcm(ps.pcm_to_ulaw(struct.pack("<2h", 0, -32768)))[:2], struct.pack("<h", 0))
        self.assertEqual(len(ps.to_rate(tone(0.5, rate=22050), 22050)), 8000)
        self.assertEqual(ps.to_rate(pcm, 8000), pcm)
        self.assertGreater(ps.loudness(ps.pcm_to_ulaw(pcm)), ps.LOUD)
        self.assertLess(ps.loudness(ps.pcm_to_ulaw(b"\x00\x00" * 160)), ps.LOUD)

    def test_what_the_caller_said_goes_to_the_node_and_the_answer_plays_to_the_caller(self):
        FakeNode.answers = [{"next": "listen", "audio": base64.b64encode(tone(0.5, rate=16000)).decode(), "rate": 16000},
                            {"next": "close", "audio": base64.b64encode(tone(0.2)).decode(), "rate": 8000}]
        p = Provider(self.port)
        self.assertIn("101", p.status)
        self.assertEqual(p.headers["sec-websocket-accept"], "s3pPLMBiTxaQ9kYGzzhZRbK+xOo=")
        # The start names another address for the pieces. The bridge does not use it.
        p.start(turn="http://127.0.0.1:1/elsewhere")
        self.assertEqual(p.heard()[0], 0xA)
        p.sound(tone(0.6) + b"\x00\x00" * 8000)

        op, payload = p.read()
        self.assertEqual(op, 0x1)
        first = json.loads(payload)
        self.assertEqual(first["event"], "media")
        self.assertEqual(first["streamSid"], "MZ" + "1" * 32)
        self.assertEqual(len(base64.b64decode(first["media"]["payload"])), 4000, "half a second of telephone sound")
        self.assertEqual(FakeNode.seen[0]["path"], "/api/v1/outside/phone-stream/%s/turn" % CALL)
        self.assertEqual(FakeNode.seen[0]["mark"], MARK)
        self.assertEqual(FakeNode.seen[0]["rate"], "8000")
        self.assertGreater(FakeNode.seen[0]["bytes"], 2 * 8000 * 0.6, "the piece holds the words and the pause")

        # While the answer plays the bridge does not listen: this sound makes no piece.
        p.sound(tone(0.6) + b"\x00\x00" * 8000)
        self.assertEqual(p.heard()[0], 0xA)
        self.assertEqual(len(FakeNode.seen), 1)
        # After the answer the caller speaks again. The node ends the call: the answer plays and the stream closes.
        self.now[0] = 5.0
        p.sound(tone(0.6) + b"\x00\x00" * 8000)
        self.assertEqual(json.loads(p.read()[1])["event"], "media")
        closed = p.read()
        self.assertTrue(closed is None or closed[0] == 0x8)
        self.assertEqual(len(FakeNode.seen), 2)
        p.close()

    def test_a_stream_with_a_wrong_mark_or_no_call_is_closed(self):
        FakeNode.answers = []
        p = Provider(self.port)
        p.start(mark="x" * 48)
        p.sound(tone(0.6) + b"\x00\x00" * 8000)
        closed = p.read()
        self.assertTrue(closed is None or closed[0] == 0x8, "the node refused the mark, so the stream closes")
        self.assertEqual(len(FakeNode.seen), 1)
        p.close()

        for call in ("", "../../admin", "not-a-call"):
            q = Provider(self.port)
            q.start(call=call)
            closed = q.read()
            self.assertTrue(closed is None or closed[0] == 0x8, call)
            q.close()
        self.assertEqual(len(FakeNode.seen), 1, "nothing is posted for a stream with no call id")

    def test_a_silent_caller_and_the_end_of_the_time_are_told_to_the_node(self):
        FakeNode.answers = [{"next": "listen", "audio": "", "rate": 8000}, {"next": "close", "audio": "", "rate": 8000}]
        p = Provider(self.port)
        p.start()
        self.assertEqual(p.heard()[0], 0xA)
        self.now[0] = ps.QUIET_SECONDS + 1
        p.sound(b"\x00\x00" * 160)
        self.assertEqual(p.heard()[0], 0xA)
        self.now[0] = 301
        p.sound(b"\x00\x00" * 160)
        closed = p.read()
        self.assertTrue(closed is None or closed[0] == 0x8)
        self.assertEqual([s["bytes"] for s in FakeNode.seen], [0, 0])
        p.close()

    def test_a_stream_that_names_no_call_is_closed_and_the_streams_are_counted(self):
        p = Provider(self.port)
        self.assertEqual(p.heard()[0], 0xA)
        self.now[0] = ps.START_SECONDS + 1
        closed = p.heard()
        self.assertTrue(closed is None or closed[0] == 0x8, "a stream with no call does not stay open")
        p.close()

        most, ps.MAX_STREAMS = ps.MAX_STREAMS, 1
        self.addCleanup(setattr, ps, "MAX_STREAMS", most)
        small = ps.Bridge(("127.0.0.1", 0), self.bridge.node)
        self.addCleanup(small.server_close)
        self.addCleanup(small.shutdown)
        threading.Thread(target=small.serve_forever, daemon=True).start()
        q = Provider(small.server_address[1])
        self.assertIn("101", q.status)
        s = socket.create_connection(("127.0.0.1", small.server_address[1]), timeout=10)
        try:
            refused = s.recv(10)
        except OSError:
            refused = b""
        self.assertEqual(refused, b"", "a stream above the most streams is closed at once")
        s.close()
        q.close()

    def test_a_short_time_left_is_kept(self):
        FakeNode.answers = [{"next": "close", "audio": "", "rate": 8000}]
        p = Provider(self.port)
        p.start(seconds="10")
        self.assertEqual(p.heard()[0], 0xA)
        self.now[0] = 11
        p.sound(b"\x00\x00" * 160)
        closed = p.read()
        self.assertTrue(closed is None or closed[0] == 0x8)
        self.assertEqual([s["bytes"] for s in FakeNode.seen], [0])
        p.close()

    def test_a_plain_web_request_gets_no_stream(self):
        s = socket.create_connection(("127.0.0.1", self.port), timeout=10)
        s.sendall(b"GET / HTTP/1.1\r\nHost: box\r\n\r\n")
        self.assertIn(b"400", s.recv(200))
        s.close()


if __name__ == "__main__":
    unittest.main()
