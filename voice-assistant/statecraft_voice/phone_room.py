"""A telephone caller in a call of this box (W-1118), a part of the phone stream program.

The telephone provider sends the sound of the caller over a websocket (phone_stream.py). The telephone
part of the call server (LiveKit SIP) speaks SIP and RTP. This file stands between them:

    1. the program makes a name for this one call and tells the node (POST .../phone-stream/<call>/room)
    2. the node lets the call server call that name, here, on PHONE_ROOM_SIP_PORT (UDP)
    3. the sound of the caller goes to the call server, and the sound of the room goes to the caller

Both sides use the telephone sound G.711 mu-law with 8000 samples each second, so no sound is changed.
Nothing is kept. The port is open to the network of the box only, and a name that was not made here a
moment ago gets no answer but "not found".

Everything here is the Python standard library."""
import base64
import json
import os
import re
import secrets
import socket
import struct
import threading
import time
import urllib.error
import urllib.request

SIP_PORT = int(os.environ.get("PHONE_ROOM_SIP_PORT", "5062"))
# The call server has this long to call after the node asked for it.
RING_SECONDS = 20
# How often the node is asked if the caller may stay, and the questions with no answer that end the call.
STAY_SECONDS = 20
STAY_LOST = 6
MAX_PACKET = 65535
PCMU = 0


def ask_node(node, call, mark, name="", timeout=15):
    """True: yes. False: the node says no. None: no answer."""
    headers = {"Accept": "application/json", "X-Stream-Mark": mark}
    if name:
        headers["X-Sip-Name"] = name
    req = urllib.request.Request(node.rstrip("/") + "/api/v1/outside/phone-stream/" + call + "/room", data=b"", method="POST", headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as res:
            res.read(1024)
            return True
    except urllib.error.HTTPError as e:
        return False if e.code in (401, 403, 404) else None
    except (urllib.error.URLError, OSError):
        return None


# ── SIP (RFC 3261), only what an answering telephone needs ────────────────────────────────────

class Message:
    """One SIP message: the first line, the headers in their order and the body."""

    SHORT = {"v": "via", "f": "from", "t": "to", "i": "call-id", "m": "contact", "l": "content-length", "c": "content-type"}

    def __init__(self, data):
        head, _, self.body = data.partition(b"\r\n\r\n")
        lines = re.sub(r"\r\n[ \t]+", " ", head.decode("utf-8", "replace")).split("\r\n")
        self.first = lines[0]
        self.headers = []
        for line in lines[1:200]:
            name, colon, value = line.partition(":")
            if colon:
                name = name.strip().lower()
                self.headers.append((self.SHORT.get(name, name), value.strip()))
        self.is_answer = self.first.startswith("SIP/2.0 ")
        parts = self.first.split(" ")
        self.method = "" if self.is_answer else parts[0]
        self.uri = parts[1] if len(parts) > 1 else ""

    def all(self, name):
        return [v for n, v in self.headers if n == name]

    def get(self, name):
        got = self.all(name)
        return got[0] if got else ""

    def name(self):
        """The part of the called address before the @."""
        m = re.match(r"^sips?:([^@;>]+)@", self.uri)
        return m.group(1) if m else ""


def answer(msg, code, reason, tag="", extra=(), body=b""):
    """The answer to a request, with the headers an answer has to repeat."""
    to = msg.get("to")
    if tag and ";tag=" not in to:
        to += ";tag=" + tag
    lines = ["SIP/2.0 %d %s" % (code, reason)]
    lines += ["Via: " + v for v in msg.all("via")]
    lines += ["Record-Route: " + v for v in msg.all("record-route")]
    lines += ["From: " + msg.get("from"), "To: " + to, "Call-ID: " + msg.get("call-id"), "CSeq: " + msg.get("cseq")]
    lines += list(extra)
    lines.append("Content-Length: %d" % len(body))
    return ("\r\n".join(lines) + "\r\n\r\n").encode() + body


def offered(body):
    """(address, port) the other side listens on for mu-law sound, or None when it offers none."""
    host, port, here = "", 0, False
    for line in body.decode("utf-8", "replace").splitlines():
        line = line.strip()
        if line.startswith("c=IN IP4 ") and (here or not port):
            host = line[9:].split("/")[0].strip()
        elif line.startswith("m="):
            if port:
                break
            parts = line[2:].split()
            here = parts[0] == "audio"
            if here and len(parts) > 3 and parts[2] == "RTP/AVP" and str(PCMU) in parts[3:] and parts[1].isdigit():
                port = int(parts[1])
    try:
        socket.inet_aton(host)
    except OSError:
        return None
    return (host, port) if 0 < port < 65536 else None


def own_address(peer):
    """The address of this machine that the other side reaches."""
    with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as s:
        try:
            s.connect(peer)
            return s.getsockname()[0]
        except OSError:
            return "127.0.0.1"


class Leg:
    """The side of one caller towards the call server: one SIP call and its sound."""

    def __init__(self, desk):
        self.desk = desk
        self.name = secrets.token_hex(16)
        self.tag = secrets.token_hex(8)
        self.rtp = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.rtp.bind((desk.bind, 0))
        self.rtp.settimeout(1)
        self.peer = None       # where the sound goes
        self.source = None     # where the SIP messages go
        self.invite = None
        self.ok = b""
        self.answered = threading.Event()
        self.acked = threading.Event()
        self.closed = threading.Event()
        self.left = False      # the call server ended the call itself
        self.seq = secrets.randbelow(1 << 16)
        self.stamp = secrets.randbelow(1 << 32)
        self.ssrc = secrets.randbelow(1 << 32)
        self.first = True

    # The call server calls.
    def take(self, msg, source):
        if self.invite is not None and self.invite.get("call-id") != msg.get("call-id"):
            self.desk.send(answer(msg, 486, "Busy Here", self.tag), source)
            return
        peer = offered(msg.body) if msg.body.strip() else self.peer
        if peer is None:
            self.desk.send(answer(msg, 488, "Not Acceptable Here", self.tag), source)
            return
        self.invite = msg if self.invite is None else self.invite
        self.source, self.peer = source, peer
        here, rtp = own_address(source), self.rtp
        if rtp is None:
            self.desk.send(answer(msg, 480, "Temporarily Unavailable", self.tag), source)
            return
        sdp = ("v=0\r\no=- %d 1 IN IP4 %s\r\ns=-\r\nc=IN IP4 %s\r\nt=0 0\r\nm=audio %d RTP/AVP 0\r\na=rtpmap:0 PCMU/8000\r\na=ptime:20\r\na=sendrecv\r\n"
               % (self.ssrc, here, here, rtp.getsockname()[1])).encode()
        self.ok = answer(msg, 200, "OK", self.tag, ("Contact: <sip:%s@%s:%d>" % (self.name, here, self.desk.port), "Allow: INVITE, ACK, BYE, CANCEL, OPTIONS", "Content-Type: application/sdp"), sdp)
        self.desk.send(self.ok, source)
        if not self.answered.is_set():
            self.answered.set()
            threading.Thread(target=self.insist, daemon=True).start()

    def insist(self):
        """UDP can lose the answer: it is sent again until the call server confirms it."""
        wait, end = 0.5, time.monotonic() + 32
        while not self.acked.wait(wait) and not self.closed.is_set():
            if time.monotonic() > end:
                self.hang_up()
                return
            self.desk.send(self.ok, self.source)
            wait = min(4, wait * 2)

    # The sound.
    def play(self, ulaw):
        """The sound of the caller to the room, in packets of 20 ms."""
        rtp = self.rtp
        if self.peer is None or rtp is None or self.closed.is_set():
            return  # nobody listens yet, so old sound is never played late
        for i in range(0, len(ulaw), 160):
            piece = ulaw[i:i + 160]
            head = struct.pack(">BBHII", 0x80, (0x80 if self.first else 0) | PCMU, self.seq, self.stamp, self.ssrc)
            self.first = False
            self.seq = (self.seq + 1) & 0xFFFF
            self.stamp = (self.stamp + len(piece)) & 0xFFFFFFFF
            try:
                rtp.sendto(head + piece, self.peer)
            except OSError:
                return

    def hear(self):
        """The next piece of the sound of the room. b"" when there is none now, None when the call is over."""
        rtp = self.rtp
        if rtp is None or self.closed.is_set():
            return None
        try:
            data, source = rtp.recvfrom(MAX_PACKET)
        except socket.timeout:
            return b""
        except OSError:
            return None
        if self.peer is None or source[0] != self.peer[0]:
            return b""
        return sound_of(data)

    def hang_up(self):
        """Ends the call on this side."""
        with self.desk.lock:
            if self.rtp is None:
                return
            rtp, self.rtp = self.rtp, None
        self.closed.set()
        if self.invite is not None and not self.left:
            m = re.search(r"<([^>]+)>", self.invite.get("contact"))
            uri = m.group(1) if m else (self.invite.get("contact").split(";")[0] or "sip:room@%s:%d" % self.source)
            lines = ["BYE %s SIP/2.0" % uri, "Via: SIP/2.0/UDP %s:%d;branch=z9hG4bK%s;rport" % (own_address(self.source), self.desk.port, secrets.token_hex(8)),
                     "Max-Forwards: 70"] + ["Route: " + v for v in self.invite.all("record-route")] + [
                     "From: " + self.invite.get("to").split(";tag=")[0] + ";tag=" + self.tag, "To: " + self.invite.get("from"),
                     "Call-ID: " + self.invite.get("call-id"), "CSeq: 1 BYE", "Content-Length: 0"]
            bye = ("\r\n".join(lines) + "\r\n\r\n").encode()
            for _ in range(2):  # the call server also ends a call whose sound stops
                self.desk.send(bye, self.source)
        rtp.close()


def sound_of(data):
    """The mu-law sound in one RTP packet. Any other packet gives nothing."""
    if len(data) < 12 or data[0] >> 6 != 2 or data[1] & 0x7F != PCMU:
        return b""
    start = 12 + 4 * (data[0] & 0x0F)
    if data[0] & 0x10:
        if len(data) < start + 4:
            return b""
        start += 4 + 4 * struct.unpack(">H", data[start + 2:start + 4])[0]
    end = len(data) - (data[-1] if data[0] & 0x20 else 0)
    return data[start:end] if end > start else b""


class Desk:
    """The one SIP address of the program. It knows the callers that wait for the call server, by their name."""

    def __init__(self, bind="0.0.0.0", port=SIP_PORT):
        self.bind = bind
        self.sock = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        self.sock.bind((bind, port))
        self.port = self.sock.getsockname()[1]
        self.legs = {}
        self.lock = threading.Lock()
        threading.Thread(target=self.serve, daemon=True).start()

    def open(self):
        leg = Leg(self)
        with self.lock:
            self.legs[leg.name] = leg
        return leg

    def close(self, leg):
        leg.hang_up()
        with self.lock:
            self.legs.pop(leg.name, None)

    def send(self, data, to):
        try:
            self.sock.sendto(data, to)
        except OSError:
            pass

    def of(self, msg):
        """The caller a message is about: by the called name, or by the call it belongs to."""
        with self.lock:
            leg = self.legs.get(msg.name())
            if leg is None:
                leg = next((x for x in self.legs.values() if x.invite is not None and x.invite.get("call-id") == msg.get("call-id")), None)
        return leg

    def serve(self):
        while True:
            try:
                data, source = self.sock.recvfrom(MAX_PACKET)
            except OSError:
                return
            try:
                self.message(Message(data), source)
            except (ValueError, IndexError, OSError):
                continue  # not a SIP message

    def message(self, msg, source):
        if msg.is_answer or not msg.get("call-id") or not msg.get("via"):
            return
        leg = self.of(msg)
        if msg.method == "OPTIONS":
            self.send(answer(msg, 200, "OK", "x"), source)
        elif leg is None:
            if msg.method != "ACK":
                self.send(answer(msg, 404, "Not Found", "x"), source)
        elif msg.method == "INVITE":
            leg.take(msg, source)
        elif msg.method == "ACK":
            leg.acked.set()
        elif msg.method in ("BYE", "CANCEL"):
            self.send(answer(msg, 200, "OK", leg.tag), source)
            if msg.method == "BYE":
                leg.left = True
                leg.closed.set()
        else:
            self.send(answer(msg, 405, "Method Not Allowed", leg.tag), source)


class Room:
    """One caller in a room: starts the call, passes the sound of the room on, and asks if the caller may stay."""

    def __init__(self, desk, node, call, mark, play, over):
        """`play` takes sound for the caller. `over` is called one time, when the call ends on the other side."""
        self.desk, self.node, self.call, self.mark = desk, node, call, mark
        self.play, self.over = play, over
        self.leg = desk.open()

    def start(self):
        threading.Thread(target=self.run, daemon=True).start()

    def run(self):
        """The whole call: the call server is asked to call, the sound passes, the call ends."""
        if ask_node(self.node, self.call, self.mark, self.leg.name) is True and self.leg.answered.wait(RING_SECONDS):
            threading.Thread(target=self.stay, daemon=True).start()
            while (sound := self.leg.hear()) is not None:
                if sound:
                    self.play(sound)
        self.desk.close(self.leg)
        self.over()

    def stay(self):
        lost = 0
        while not self.leg.closed.wait(STAY_SECONDS):
            yes = ask_node(self.node, self.call, self.mark)
            lost = lost + 1 if yes is None else 0
            if yes is False or lost >= STAY_LOST:
                self.leg.hang_up()
                return

    def hear(self, ulaw):
        self.leg.play(ulaw)

    def end(self):
        self.desk.close(self.leg)


def media(stream, ulaw):
    """The message that plays a piece of sound to the caller."""
    return json.dumps({"event": "media", "streamSid": stream, "media": {"payload": base64.b64encode(ulaw).decode()}}).encode()
