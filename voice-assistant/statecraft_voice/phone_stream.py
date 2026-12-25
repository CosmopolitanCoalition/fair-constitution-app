"""The stream bridge of the phone assistant (W-0622).

With the speech choice "the box hears and speaks", the telephone provider (Twilio Media Streams)
opens one websocket to this program for each call and sends the sound of the caller. This program
cuts the sound where the caller stops speaking, posts each piece to the node
(POST /api/v1/outside/phone-stream/<call>/turn) and plays the answer of the node to the caller.
The node does speech to text, the model and text to speech. This program keeps no sound.

    python -m statecraft_voice.phone_stream

Settings (environment):
    PHONE_STREAM_BIND   the address to listen on, default 127.0.0.1 (the web server of the box
                        passes the wss address on to it)
    PHONE_STREAM_PORT   default 8766
    PHONE_STREAM_NODE   the address of the node, default http://127.0.0.1:8080
    PHONE_ROOM_SIP_PORT the port the call server of the box calls (UDP), default 5062

A stream that carries room=1 is a caller who joins a call of the box (W-1118): phone_room.py passes the
sound on both ways, and the node hears none of it.

THE GUARD: a stream gives the id of its call and the one-call mark that the node gave the provider
for that call. The node checks the mark on every piece. This program posts only to PHONE_STREAM_NODE;
an address that arrives on a stream is never used.

Everything here is the Python standard library."""
import base64
import hashlib
import json
import os
import re
import socket
import socketserver
import struct
import threading
import time
import urllib.error
import urllib.request

from statecraft_voice import phone_room

GUID = "258EAFA5-E914-47DA-95CA-C5AB0DC85B11"
RATE = 8000
FRAME = 160  # 20 ms of telephone sound
CALL = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")
MARK = re.compile(r"^[A-Za-z0-9]{16,128}$")

# The caller speaks when the sound is louder than this for START_FRAMES frames, and has stopped
# after END_FRAMES quiet frames. One piece is at most MAX_SECONDS long.
LOUD = int(os.environ.get("PHONE_STREAM_LOUD", "500"))
START_FRAMES = 3
END_FRAMES = 35
MAX_SECONDS = 30
# With no word of the caller for this long, the node is asked what to say.
QUIET_SECONDS = 20
# The longest call the bridge holds, whatever the stream says.
LONGEST_CALL = 1800
# The longest call of a caller who joined a room. The node gives the time of each call.
LONGEST_ROOM = 14400
# The most streams at one time, and the seconds a new stream has to name its call. The address is
# open to the outside, so a stranger can open streams; one that names no call is closed.
MAX_STREAMS = int(os.environ.get("PHONE_STREAM_MAX", "20"))
START_SECONDS = 15
MAX_MESSAGE = 1 << 16


# ── telephone sound (G.711 mu-law) ────────────────────────────────────────────────────────────

def _decode_table():
    out = []
    for b in range(256):
        u = ~b & 0xFF
        t = (((u & 0x0F) << 3) + 0x84) << ((u & 0x70) >> 4)
        out.append((0x84 - t) if (u & 0x80) else (t - 0x84))
    return out


_DECODE = _decode_table()


def _encode_one(s):
    sign = 0x80 if s < 0 else 0
    s = min(-s if s < 0 else s, 32635) + 0x84
    exp = 7
    mask = 0x4000
    while exp > 0 and not (s & mask):
        exp -= 1
        mask >>= 1
    return ~(sign | (exp << 4) | ((s >> (exp + 3)) & 0x0F)) & 0xFF


def ulaw_to_pcm(data):
    """Telephone sound to 16-bit sound (little endian, one channel)."""
    return struct.pack("<%dh" % len(data), *[_DECODE[b] for b in data])


def pcm_to_ulaw(pcm):
    """16-bit sound (little endian, one channel) to telephone sound."""
    n = len(pcm) // 2
    return bytes(_encode_one(s) for s in struct.unpack("<%dh" % n, pcm[:n * 2]))


def to_rate(pcm, rate, want=RATE):
    """16-bit sound at `rate` as 16-bit sound at `want`. A plain line between two samples."""
    n = len(pcm) // 2
    if rate == want or n == 0:
        return pcm[:n * 2]
    src = struct.unpack("<%dh" % n, pcm[:n * 2])
    m = max(1, int(n * want / rate))
    out = []
    for i in range(m):
        x = i * rate / want
        a = int(x)
        b = min(a + 1, n - 1)
        out.append(int(src[a] + (src[b] - src[a]) * (x - a)))
    return struct.pack("<%dh" % m, *out)


def loudness(ulaw):
    """The mean size of the samples of one frame."""
    return sum(abs(_DECODE[b]) for b in ulaw) // len(ulaw) if ulaw else 0


# ── the websocket (RFC 6455), server side ─────────────────────────────────────────────────────

def accept_key(key):
    return base64.b64encode(hashlib.sha1((key + GUID).encode()).digest()).decode()


def frame(opcode, payload=b""):
    """One frame from the server: not masked."""
    head = bytes([0x80 | opcode])
    n = len(payload)
    if n < 126:
        head += bytes([n])
    elif n < 65536:
        head += bytes([126]) + struct.pack(">H", n)
    else:
        head += bytes([127]) + struct.pack(">Q", n)
    return head + payload


def read_frame(rfile):
    """(opcode, payload) of the next frame, or None when the other side is gone or the frame is not allowed."""
    head = rfile.read(2)
    if len(head) < 2:
        return None
    opcode = head[0] & 0x0F
    n = head[1] & 0x7F
    if not head[1] & 0x80:  # a client always masks
        return None
    if n == 126:
        n = struct.unpack(">H", rfile.read(2))[0]
    elif n == 127:
        n = struct.unpack(">Q", rfile.read(8))[0]
    if n > MAX_MESSAGE:
        return None
    key = rfile.read(4)
    data = rfile.read(n)
    if len(key) < 4 or len(data) < n:
        return None
    return opcode, bytes(b ^ key[i % 4] for i, b in enumerate(data))


# ── one call ──────────────────────────────────────────────────────────────────────────────────

class Ear:
    """Cuts the sound of the caller into pieces: one piece is what the caller said before a pause."""

    def __init__(self):
        self.piece = bytearray()
        self.loud = 0
        self.quiet = 0
        self.speaking = False

    def hear(self, ulaw):
        """Takes one frame. Returns the finished piece as telephone sound, or None."""
        is_loud = loudness(ulaw) >= LOUD
        if not self.speaking:
            self.loud = self.loud + 1 if is_loud else 0
            self.piece += ulaw
            del self.piece[:-FRAME * (START_FRAMES + 5)]  # a little sound before the first word is kept
            if self.loud >= START_FRAMES:
                self.speaking = True
                self.quiet = 0
            return None
        self.piece += ulaw
        self.quiet = 0 if is_loud else self.quiet + 1
        if self.quiet >= END_FRAMES or len(self.piece) >= MAX_SECONDS * RATE:
            done = bytes(self.piece)
            self.reset()
            return done
        return None

    def reset(self):
        self.piece = bytearray()
        self.loud = 0
        self.quiet = 0
        self.speaking = False


def ask_node(node, call, mark, pcm, timeout=60):
    """Posts one piece to the node. Returns its answer, or None when the node refuses or does not answer."""
    req = urllib.request.Request(
        node.rstrip("/") + "/api/v1/outside/phone-stream/" + call + "/turn", data=pcm, method="POST",
        headers={"Content-Type": "application/octet-stream", "Accept": "application/json", "X-Stream-Mark": mark, "X-Sound-Rate": str(RATE)})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as res:
            answer = json.loads(res.read().decode("utf-8"))
    except (urllib.error.URLError, OSError, ValueError):
        return None
    return answer if isinstance(answer, dict) else None


class Call(socketserver.StreamRequestHandler):
    """One websocket of the provider: one call."""
    timeout = 60

    def setup(self):
        super().setup()
        self.node = getattr(self.server, "node", "http://127.0.0.1:8080")
        self.clock = getattr(self.server, "clock", time.monotonic)
        self.stream = None
        self.call = None
        self.mark = None
        self.ends = None
        self.deaf_until = 0.0
        self.last_word = 0.0
        self.opened = self.clock()
        self.ear = Ear()
        self.room = None
        self.sending = threading.Lock()

    def handle(self):
        try:
            self.serve()
        except (OSError, ValueError, struct.error):
            return  # the other side is gone, or what it sent is not a stream
        finally:
            if self.room is not None:
                self.room.end()

    def serve(self):
        self.connection.settimeout(START_SECONDS)
        if not self.handshake():
            return
        while True:
            got = read_frame(self.rfile)
            if got is None:
                return
            if self.call is None and self.clock() - self.opened > START_SECONDS:
                self.leave()
                return
            opcode, payload = got
            if opcode == 0x8:
                self.send(frame(0x8))
                return
            if opcode == 0x9:
                self.send(frame(0xA, payload))
                continue
            if opcode != 0x1:
                continue
            try:
                msg = json.loads(payload.decode("utf-8"))
            except ValueError:
                return
            if not isinstance(msg, dict) or not self.message(msg):
                self.leave()
                return

    def leave(self):
        """Closes the stream in order: the close frame, then what the provider still sends is read
        until it closes too. A socket that is shut with unread sound can lose the last answer."""
        self.send(frame(0x8))
        try:
            self.connection.settimeout(2)
            for _ in range(500):
                got = read_frame(self.rfile)
                if got is None or got[0] == 0x8:
                    return
        except OSError:
            return

    def handshake(self):
        try:
            line = self.rfile.readline(4096).decode("latin-1")
            headers = {}
            for _ in range(64):
                h = self.rfile.readline(4096).decode("latin-1")
                if h in ("\r\n", "\n", ""):
                    break
                name, _, value = h.partition(":")
                headers[name.strip().lower()] = value.strip()
        except OSError:
            return False
        key = headers.get("sec-websocket-key", "")
        if not line.startswith("GET ") or headers.get("upgrade", "").lower() != "websocket" or key == "":
            self.send(b"HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
            return False
        self.send(("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: %s\r\n\r\n" % accept_key(key)).encode())
        return True

    def send(self, data):
        try:
            with self.sending:  # the sound of a room comes from a thread of its own
                self.wfile.write(data)
                self.wfile.flush()
        except (OSError, ValueError):
            pass

    def message(self, msg):
        """One message of the provider. False ends the call's stream."""
        event = msg.get("event")
        if event == "start":
            start = msg.get("start") if isinstance(msg.get("start"), dict) else {}
            given = start.get("customParameters") if isinstance(start.get("customParameters"), dict) else {}
            fmt = start.get("mediaFormat") if isinstance(start.get("mediaFormat"), dict) else {}
            call, mark = str(given.get("call", "")), str(given.get("mark", ""))
            if not CALL.match(call) or not MARK.match(mark) or fmt.get("encoding", "audio/x-mulaw") != "audio/x-mulaw" or int(fmt.get("sampleRate", RATE)) != RATE:
                return False
            try:
                seconds = int(given.get("seconds", LONGEST_CALL))
            except (TypeError, ValueError):
                seconds = LONGEST_CALL
            self.stream = str(start.get("streamSid") or msg.get("streamSid") or "")
            self.call, self.mark = call, mark
            self.connection.settimeout(self.timeout)
            now = self.clock()
            in_room = str(given.get("room", "")) == "1"
            self.ends = now + max(5, min(LONGEST_ROOM if in_room else LONGEST_CALL, seconds))
            self.last_word = now
            return self.join() if in_room else True
        if event == "stop":
            return False
        if event != "media" or self.call is None:
            return True  # "connected", "mark" and the like
        now = self.clock()
        if self.room is not None:
            return now < self.ends and self.to_room(msg)
        if now >= self.ends:
            return self.turn(b"")  # the node says the limit and ends the call
        media = msg.get("media") if isinstance(msg.get("media"), dict) else {}
        if media.get("track", "inbound") != "inbound" or now < self.deaf_until:
            return True  # the bridge does not listen while the answer plays
        try:
            ulaw = base64.b64decode(str(media.get("payload", "")), validate=True)
        except ValueError:
            return False
        piece = self.ear.hear(ulaw[:FRAME * 50])
        if piece is not None:
            return self.turn(ulaw_to_pcm(piece))
        if not self.ear.speaking and now - self.last_word >= QUIET_SECONDS:
            return self.turn(b"")
        return True

    def join(self):
        """Brings the caller into a call of the box. False when this program cannot do that."""
        desk = getattr(self.server, "desk", None)
        if desk is None:
            return False
        self.room = phone_room.Room(desk, self.node, self.call, self.mark,
                                    lambda sound: self.send(frame(0x1, phone_room.media(self.stream, sound))), self.over)
        self.room.start()
        return True

    def over(self):
        """The call ended on the side of the box: the stream closes, and the provider goes on with the call."""
        self.send(frame(0x8))
        try:
            self.connection.shutdown(socket.SHUT_RD)
        except OSError:
            pass

    def to_room(self, msg):
        """One piece of the sound of the caller, as it came."""
        media = msg.get("media") if isinstance(msg.get("media"), dict) else {}
        if media.get("track", "inbound") != "inbound":
            return True
        try:
            self.room.hear(base64.b64decode(str(media.get("payload", "")), validate=True)[:FRAME * 50])
        except ValueError:
            return False
        return not self.room.leg.closed.is_set()

    def turn(self, pcm):
        """Gives one piece to the node and plays its answer. False ends the stream."""
        answer = ask_node(self.node, self.call, self.mark, pcm)
        self.ear.reset()
        if answer is None:
            return False
        try:
            sound = to_rate(base64.b64decode(str(answer.get("audio", ""))), int(answer.get("rate", RATE)))
        except (ValueError, TypeError):
            return False
        ulaw = pcm_to_ulaw(sound)
        for i in range(0, len(ulaw), FRAME * 50):
            self.send(frame(0x1, json.dumps({"event": "media", "streamSid": self.stream, "media": {"payload": base64.b64encode(ulaw[i:i + FRAME * 50]).decode()}}).encode()))
        plays = len(ulaw) / RATE
        now = self.clock()
        self.deaf_until = now + plays
        self.last_word = now + plays
        if answer.get("next") != "listen":
            # The answer plays to its end, then the stream closes and the provider goes on with the call.
            getattr(self.server, "sleep", time.sleep)(plays)
            return False
        return True


class Bridge(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True

    def __init__(self, address, node, desk=None):
        super().__init__(address, Call)
        self.node = node
        self.desk = desk
        self.places = threading.BoundedSemaphore(MAX_STREAMS)

    def process_request(self, request, client_address):
        if not self.places.acquire(blocking=False):
            self.shutdown_request(request)  # the provider goes on with the call in turns
            return
        try:
            super().process_request(request, client_address)
        except Exception:
            self.places.release()
            raise

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.places.release()


def main():
    bind = os.environ.get("PHONE_STREAM_BIND", "127.0.0.1")
    port = int(os.environ.get("PHONE_STREAM_PORT", "8766"))
    node = os.environ.get("PHONE_STREAM_NODE", "http://127.0.0.1:8080")
    try:
        desk = phone_room.Desk(bind)
    except OSError as e:
        desk = None  # the phone assistant still works, and nobody joins a call by telephone
        print("the port for calls by telephone could not be opened: %s" % e, flush=True)
    with Bridge((bind, port), node, desk) as server:
        print("phone stream bridge on %s:%d, node %s" % (bind, port, node), flush=True)
        server.serve_forever()


if __name__ == "__main__":
    main()
