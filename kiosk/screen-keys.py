#!/usr/bin/env python3
"""screen-keys.py [SECONDS] - gives the screen a keyboard layout when it has none.

The screen program (cage) forgets the layout when a keyboard goes away that was not the last one used: a USB
receiver that is pulled out, a Bluetooth remote that goes to sleep. It has a layout again at the next key press.
Chromium that starts in between ends with a memory error about 12 seconds later, and again at each new start
(Discovery, 2026-12-30: a start each 35 seconds). An open page is not touched: it has its layout already.

screen-wait.sh runs this at each start of the browser. With a layout present it ends at once. With none it makes
a keyboard of the screen program itself (no key is ever pressed), says "ready", and holds it for SECONDS (120),
so the browser that starts gets a layout. It uses only what Python has.
"""
import array
import os
import socket
import struct
import sys
import time

KEYMAP = (b'xkb_keymap { xkb_keycodes { include "evdev+aliases(qwerty)" }; xkb_types { include "complete" }; '
          b'xkb_compat { include "complete" }; xkb_symbols { include "pc+us+inet(evdev)" }; };\0')


class Screen:
    def __init__(self):
        path = os.path.join(os.environ["XDG_RUNTIME_DIR"], os.environ.get("WAYLAND_DISPLAY", "wayland-0"))
        self.s = socket.socket(socket.AF_UNIX)
        self.s.connect(path)
        self.buf, self.last, self.names = b"", 1, {}
        self.registry = self.new()
        self.ask(1, 1, struct.pack("I", self.registry))
        for thing, what, data in self.answers():
            if thing == self.registry and what == 0:
                number, size = struct.unpack("II", data[:8])
                self.names.setdefault(data[8:8 + size - 1].decode(), number)

    def new(self):
        self.last += 1
        return self.last

    def ask(self, thing, what, data=b"", fd=None):
        message = struct.pack("II", thing, (len(data) + 8) << 16 | what) + data
        extra = [(socket.SOL_SOCKET, socket.SCM_RIGHTS, array.array("i", [fd]))] if fd is not None else []
        self.s.sendmsg([message], extra)

    def answers(self):
        """Everything the screen program says until it has handled all requests so far."""
        done = self.new()
        self.ask(1, 0, struct.pack("I", done))
        until = time.time() + 5
        while time.time() < until:
            while len(self.buf) >= 8:
                thing, word = struct.unpack("II", self.buf[:8])
                size = word >> 16
                if len(self.buf) < size:
                    break
                data, self.buf = self.buf[8:size], self.buf[size:]
                if thing == 1 and word & 0xFFFF == 0:
                    raise OSError("the screen program refused a request")
                if thing == done:
                    return
                yield thing, word & 0xFFFF, data
            self.s.settimeout(max(0.05, until - time.time()))
            got, extra, _, _ = self.s.recvmsg(65536, socket.CMSG_SPACE(64))
            for _, _, raw in extra:
                handles = array.array("i")
                handles.frombytes(raw[:len(raw) - len(raw) % handles.itemsize])
                for fd in handles:
                    os.close(fd)
            if not got:
                raise OSError("the screen program closed")
            self.buf += got
        raise OSError("the screen program does not answer")

    def bind(self, name, version=1):
        i, raw = self.new(), name.encode() + b"\0"
        text = struct.pack("I", len(raw)) + raw + b"\0" * (-len(raw) % 4)
        self.ask(self.registry, 0, struct.pack("I", self.names[name]) + text + struct.pack("II", version, i))
        return i

    def layout(self, seat):
        """True when a new window gets a keyboard layout."""
        keyboard = self.new()
        self.ask(seat, 1, struct.pack("I", keyboard))
        return any(thing == keyboard and what == 0 for thing, what, _ in list(self.answers()))


def main(seconds):
    w = Screen()
    seat = w.bind("wl_seat")
    if any(thing == seat and what == 0 and not struct.unpack("I", data)[0] & 2 for thing, what, data in list(w.answers())):
        return 0  # no keyboard at all: the browser asks for none
    if w.layout(seat):
        return 0
    maker, keyboard = w.bind("zwp_virtual_keyboard_manager_v1"), w.new()
    w.ask(maker, 0, struct.pack("II", seat, keyboard))
    fd = os.memfd_create("layout")
    os.write(fd, KEYMAP)
    w.ask(keyboard, 0, struct.pack("II", 1, len(KEYMAP)), fd)
    w.ask(keyboard, 2, struct.pack("IIII", 0, 0, 0, 0))
    print("ready" if w.layout(seat) else "the screen program took no layout", flush=True)
    os.close(1)  # the caller waits for the end of this output, not of this program
    time.sleep(seconds)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(float(sys.argv[1]) if len(sys.argv) > 1 else 120))
    except (OSError, KeyError, ValueError, struct.error) as error:
        print("screen-keys: %s" % error, file=sys.stderr)
        sys.exit(1)
