"""A telephone caller in a call of the box (W-1118), with a pretend provider, a pretend node and a pretend call server.

The pretend call server is a small SIP telephone on this machine (127.0.0.1): it calls the name the program
gave to the node, as LiveKit SIP does. Nothing is sent off the machine and no call is made.
Run from voice-assistant/: python -m unittest tests.test_phone_room"""
import base64
import json
import os
import re
import socket
import struct
import sys
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from statecraft_voice import phone_room as pr  # noqa: E402
from statecraft_voice import phone_stream as ps  # noqa: E402
from tests.test_phone_stream import CALL, MARK, Provider  # noqa: E402


class CallServer:
    """The telephone part of the call server: calls a name and exchanges sound."""

    def __init__(self, port, media="RTP/AVP 0 8 101"):
        self.to = ("127.0.0.1", port)
        self.media = media
        self.sip = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.sip.bind(("127.0.0.1", 0))
        self.sip.settimeout(5)
        self.rtp = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.rtp.bind(("127.0.0.1", 0))
        self.rtp.settimeout(5)
        self.peer = None
        self.id = "call-%d" % self.sip.getsockname()[1]
        self.name = ""

    def request(self, method, cseq, body=b"", tag=""):
        at = "127.0.0.1:%d" % self.sip.getsockname()[1]
        head = ["%s sip:%s@phone-stream:5062 SIP/2.0" % (method, self.name), "Via: SIP/2.0/UDP %s;branch=z9hG4bK%s%d" % (at, method, cseq),
                "f: <sip:room@%s>;tag=server" % at, "t: <sip:%s@phone-stream:5062>%s" % (self.name, tag), "i: " + self.id, "CSeq: %d %s" % (cseq, method),
                "m: <sip:room@%s>" % at, "Content-Length: %d" % len(body)]
        self.sip.sendto(("\r\n".join(head) + "\r\n\r\n").encode() + body, self.to)

    def read(self):
        return pr.Message(self.sip.recvfrom(65535)[0])

    def call(self, name):
        self.name = name
        self.request("INVITE", 1, ("v=0\r\no=- 1 1 IN IP4 127.0.0.1\r\ns=x\r\nc=IN IP4 127.0.0.1\r\nt=0 0\r\nm=audio %d %s\r\n" % (self.rtp.getsockname()[1], self.media)).encode())
        got = self.read()
        if got.first.startswith("SIP/2.0 200"):
            self.peer = pr.offered(got.body)
            self.tag = got.get("to").split(">")[1]
            self.request("ACK", 1, tag=self.tag)
        return got

    def close(self):
        self.sip.close()
        self.rtp.close()


class RoomNode(BaseHTTPRequestHandler):
    seen, stays, server_call = [], True, None

    def log_message(self, *a):
        pass

    def do_POST(self):
        self.rfile.read(int(self.headers.get("Content-Length", "0")))
        name = self.headers.get("X-Sip-Name") or ""
        RoomNode.seen.append((self.path, name))
        ok = self.headers.get("X-Stream-Mark") == MARK and (name != "" or RoomNode.stays)
        self.send_response(200 if ok else 403)
        self.send_header("Content-Length", "0")
        self.end_headers()
        if ok and name and RoomNode.server_call:
            threading.Thread(target=RoomNode.server_call, args=(name,), daemon=True).start()


class PhoneRoomTest(unittest.TestCase):
    def setUp(self):
        RoomNode.seen, RoomNode.stays = [], True
        self.was = pr.STAY_SECONDS, pr.RING_SECONDS
        self.node = ThreadingHTTPServer(("127.0.0.1", 0), RoomNode)
        threading.Thread(target=self.node.serve_forever, daemon=True).start()
        self.desk = pr.Desk("127.0.0.1", 0)
        self.bridge = ps.Bridge(("127.0.0.1", 0), "http://127.0.0.1:%d" % self.node.server_address[1], self.desk)
        threading.Thread(target=self.bridge.serve_forever, daemon=True).start()
        self.server = CallServer(self.desk.port)
        self.up = threading.Event()

        def calls(name):
            self.server.call(name)
            self.up.set()
        RoomNode.server_call = calls

    def tearDown(self):
        pr.STAY_SECONDS, pr.RING_SECONDS = self.was
        RoomNode.server_call = None
        for s in (self.bridge, self.node):
            s.shutdown()
            s.server_close()
        self.desk.sock.close()
        self.server.close()

    def caller(self):
        p = Provider(self.bridge.server_address[1])
        p.start(room="1")
        return p

    def say(self, provider, ulaw):
        provider.send({"event": "media", "media": {"track": "inbound", "payload": base64.b64encode(ulaw).decode()}})

    def test_the_sound_goes_both_ways_unchanged(self):
        p = self.caller()
        self.assertTrue(self.up.wait(5))
        self.assertEqual(RoomNode.seen[0][0], "/api/v1/outside/phone-stream/%s/room" % CALL)
        self.say(p, bytes(range(160)))
        self.say(p, b"\x11" * 160)
        first, second = self.server.rtp.recvfrom(2048)[0], self.server.rtp.recvfrom(2048)[0]
        self.assertEqual(first[12:], bytes(range(160)))
        self.assertEqual(second[12:], b"\x11" * 160)
        a, b = struct.unpack(">BBHII", first[:12]), struct.unpack(">BBHII", second[:12])
        self.assertEqual(((a[2] + 1) & 0xFFFF, (a[3] + 160) & 0xFFFFFFFF, a[4]), (b[2], b[3], b[4]))
        self.assertEqual((a[1], b[1]), (0x80, 0))
        self.server.rtp.sendto(struct.pack(">BBHII", 0x80, 0, 1, 1, 1) + b"\x22" * 160, self.server.peer)
        op, data = p.read()
        self.assertEqual(op, 1)
        msg = json.loads(data)
        self.assertEqual((msg["event"], base64.b64decode(msg["media"]["payload"])), ("media", b"\x22" * 160))
        p.close()
        self.assertTrue(self.server.read().first.startswith("BYE sip:room@"), "a caller who hangs up ends the call in the room")

    def test_the_call_server_ends_the_call_and_the_stream_closes(self):
        p = self.caller()
        self.assertTrue(self.up.wait(5))
        self.server.request("BYE", 2, tag=self.server.tag)
        self.assertTrue(self.server.read().first.startswith("SIP/2.0 200"))
        self.assertEqual(p.read()[0], 8)
        for _ in range(50):
            if not self.desk.legs:
                break
            time.sleep(0.05)
        self.assertEqual(self.desk.legs, {})
        p.close()

    def test_a_removed_caller_is_out_after_the_next_question(self):
        pr.STAY_SECONDS = 0.1
        p = self.caller()
        self.assertTrue(self.up.wait(5))
        RoomNode.stays = False
        self.assertEqual(p.read()[0], 8)
        self.assertTrue(self.server.read().method == "BYE")
        p.close()

    def test_a_wrong_mark_or_a_silent_call_server_ends_the_stream(self):
        pr.RING_SECONDS = 0.2
        RoomNode.server_call = None
        p = self.caller()
        self.assertEqual(p.read()[0], 8, "nobody called")
        p.close()
        q = Provider(self.bridge.server_address[1])
        q.start(mark="w" * 48, room="1")
        self.assertEqual(q.read()[0], 8, "the node refused the mark")
        q.close()

    def test_a_name_that_was_not_made_here_is_not_found(self):
        self.assertTrue(self.server.call("0" * 32).first.startswith("SIP/2.0 404"))
        leg = self.desk.open()
        self.addCleanup(self.desk.close, leg)
        self.assertRegex(leg.name, r"^[a-f0-9]{32}$")
        secure = CallServer(self.desk.port, "RTP/SAVP 0")
        self.assertTrue(secure.call(leg.name).first.startswith("SIP/2.0 488"), "only plain mu-law sound")
        secure.close()

    def test_a_lost_answer_is_sent_again(self):
        leg = self.desk.open()
        self.server.name = leg.name
        self.server.request("INVITE", 1, b"v=0\r\nc=IN IP4 127.0.0.1\r\nm=audio 4000 RTP/AVP 0\r\n")
        self.assertEqual(self.server.read().first, self.server.read().first)
        self.desk.close(leg)

    def test_other_packets_give_no_sound(self):
        self.assertEqual(pr.sound_of(b"short"), b"")
        self.assertEqual(pr.sound_of(struct.pack(">BBHII", 0x80, 101, 1, 1, 1) + b"xxxx"), b"", "a telephone key")
        self.assertEqual(pr.sound_of(struct.pack(">BBHIIHH", 0x90, 0, 1, 1, 1, 7, 1) + b"eeee" + b"ss"), b"ss", "a header extension is left out")
        self.assertEqual(pr.sound_of(struct.pack(">BBHII", 0xA0, 0, 1, 1, 1) + b"ss\x00\x02"), b"ss", "padding is left out")

    def test_the_program_names_no_outside_address(self):
        with open(pr.__file__, encoding="utf-8") as f:
            text = f.read()
        self.assertEqual(re.findall(r"https?://", text), [])


if __name__ == "__main__":
    unittest.main()
