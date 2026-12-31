#!/usr/bin/python3
"""seal-screen.py PICTURE [SECONDS] - keeps the seal of Statecraft on the screen while the browser starts.

The screen program (cage) takes the screen from the start picture at once, and the browser draws its first page
only many seconds later. The screen was black in that time (virtual PC, 2026-12-30: 30 seconds). This program is
the first window of the screen: the seal on the same colour as the start picture. It ends when the window of the
browser opens, and after SECONDS (90) at the latest. It uses only what Python has, so nothing is installed for it.
"""
import array
import mmap
import os
import socket
import struct
import sys
import time
import zlib

BACK = (100, 50, 100)  # the colour of picture/statecraft.script


def read_png(path):
    """The size and the RGBA rows of an 8-bit picture with no interlace."""
    data = open(path, "rb").read()
    at, body, head = 8, b"", None
    while at < len(data):
        size, kind = struct.unpack(">I4s", data[at:at + 8])
        part = data[at + 8:at + 8 + size]
        if kind == b"IHDR":
            head = struct.unpack(">IIBBBBB", part)
        elif kind == b"IDAT":
            body += part
        at += 12 + size
    wide, high, bits, colour, _, _, lace = head
    if bits != 8 or colour not in (2, 6) or lace:
        raise ValueError("an 8-bit RGB or RGBA picture is needed")
    n = 4 if colour == 6 else 3
    raw, step, last, rows = zlib.decompress(body), wide * n, bytearray(wide * n), []
    for y in range(high):
        how, row = raw[y * (step + 1)], bytearray(raw[y * (step + 1) + 1:(y + 1) * (step + 1)])
        for i in range(step):
            a = row[i - n] if i >= n else 0
            b = last[i]
            c = last[i - n] if i >= n else 0
            if how == 1:
                row[i] = (row[i] + a) & 255
            elif how == 2:
                row[i] = (row[i] + b) & 255
            elif how == 3:
                row[i] = (row[i] + (a + b) // 2) & 255
            elif how == 4:
                p = a + b - c
                pa, pb, pc = abs(p - a), abs(p - b), abs(p - c)
                row[i] = (row[i] + (a if pa <= pb and pa <= pc else b if pb <= pc else c)) & 255
        rows.append(row)
        last = row
    return wide, high, n, rows


def paint(wide, high, picture):
    """The pixels (blue, green, red, unused) of a screen of this size with the seal in the middle."""
    pw, ph, n, rows = picture
    size = min(wide, high) // 2
    left, top = (wide - size) // 2, (high - size) // 2
    dot = bytes((BACK[2], BACK[1], BACK[0], 0))
    empty, before, after = dot * wide, dot * left, dot * (wide - left - size)
    places = [x * pw // size * n for x in range(size)]
    out = [empty] * high
    for y in range(size):
        row = rows[y * ph // size]
        out[top + y] = before + b"".join([bytes((row[i + 2], row[i + 1], row[i], 0)) for i in places]) + after
    return b"".join(out)


class Screen:
    def __init__(self):
        path = os.path.join(os.environ["XDG_RUNTIME_DIR"], os.environ.get("WAYLAND_DISPLAY", "wayland-0"))
        self.s = socket.socket(socket.AF_UNIX)
        self.s.connect(path)
        self.buf, self.last, self.names = b"", 1, {}

    def new(self):
        self.last += 1
        return self.last

    def ask(self, thing, what, data=b"", fd=None):
        message = struct.pack("II", thing, (len(data) + 8) << 16 | what) + data
        extra = [(socket.SOL_SOCKET, socket.SCM_RIGHTS, array.array("i", [fd]))] if fd is not None else []
        self.s.sendmsg([message], extra)

    def events(self, until):
        while time.time() < until:
            while len(self.buf) >= 8:
                thing, word = struct.unpack("II", self.buf[:8])
                size = word >> 16
                if len(self.buf) < size:
                    break
                data, self.buf = self.buf[8:size], self.buf[size:]
                yield thing, word & 0xFFFF, data
            self.s.settimeout(max(0.05, until - time.time()))
            try:
                got = self.s.recv(65536)
            except socket.timeout:
                return
            if not got:
                return
            self.buf += got

    @staticmethod
    def text(word):
        raw = word.encode() + b"\0"
        return struct.pack("I", len(raw)) + raw + b"\0" * (-len(raw) % 4)

    def bind(self, registry, name, version):
        i = self.new()
        self.ask(registry, 0, struct.pack("I", self.names[name]) + self.text(name) + struct.pack("II", version, i))
        return i


def show(picture_file, seconds):
    end = time.time() + seconds
    w = Screen()
    registry, done = w.new(), w.new()
    w.ask(1, 1, struct.pack("I", registry))
    w.ask(1, 0, struct.pack("I", done))
    for thing, what, data in w.events(end):
        if thing == registry and what == 0:
            number, size = struct.unpack("II", data[:8])
            w.names.setdefault(data[8:8 + size - 1].decode(), number)
        if thing == done:
            break
    compositor, memory, base = w.bind(registry, "wl_compositor", 1), w.bind(registry, "wl_shm", 1), w.bind(registry, "xdg_wm_base", 1)
    surface, xdg, window = w.new(), w.new(), w.new()
    w.ask(compositor, 0, struct.pack("I", surface))
    w.ask(base, 2, struct.pack("II", xdg, surface))
    w.ask(xdg, 1, struct.pack("I", window))
    w.ask(window, 2, w.text("Statecraft"))
    w.ask(window, 11, struct.pack("I", 0))
    w.ask(surface, 6)
    size, shown, front = (1280, 720), None, False
    for thing, what, data in w.events(end):
        if thing == 1 and what == 0:
            return 1
        if thing == base and what == 0:
            w.ask(base, 3, data[:4])
        elif thing == window and what == 0:
            wide, high = struct.unpack("ii", data[:8])
            if wide > 0 and high > 0:
                size = (wide, high)
            # 4 = this window has the focus. It goes away when the window of the browser opens with its first picture.
            states = struct.unpack("%dI" % (len(data) // 4 - 3), data[12:])
            if front and 4 not in states:
                return 0
            front = front or 4 in states
        elif thing == window and what == 1:
            return 0
        elif thing == xdg and what == 0:
            w.ask(xdg, 4, data[:4])
            # The plain colour is there at once. The seal follows when it is read: a slow box needs two seconds for it.
            for full in (False, True) if size != shown else ():
                pixels = paint(size[0], size[1], read_png(picture_file)) if full else bytes((BACK[2], BACK[1], BACK[0], 0)) * (size[0] * size[1])
                fd = os.memfd_create("seal")
                os.ftruncate(fd, len(pixels))
                with mmap.mmap(fd, len(pixels)) as area:
                    area[:] = pixels
                pool, buffer = w.new(), w.new()
                w.ask(memory, 0, struct.pack("Ii", pool, len(pixels)), fd)
                w.ask(pool, 0, struct.pack("IiiiiI", buffer, 0, size[0], size[1], size[0] * 4, 1))
                os.close(fd)
                w.ask(surface, 1, struct.pack("Iii", buffer, 0, 0))
                w.ask(surface, 2, struct.pack("iiii", 0, 0, size[0], size[1]))
                w.ask(surface, 6)
            shown = size
    return 0


if __name__ == "__main__":
    try:
        sys.exit(show(sys.argv[1], float(sys.argv[2]) if len(sys.argv) > 2 else 90))
    except (OSError, KeyError, ValueError, struct.error) as error:
        print("seal-screen: %s" % error, file=sys.stderr)
        sys.exit(1)
