#!/usr/bin/env python3
"""pointer-corner.py - puts the mouse pointer of the screen into the bottom right corner, where it is not seen.

The screen program and the browser draw an arrow in the middle of the screen from the start. The page hides it
at the first key of the remote (resources/js/lib/pointerHide.js), but the browser asks the page only after the
pointer moved once. On a box with a remote and no mouse it never moves, so the arrow stayed over every page.

The service statecraft-kiosk runs this as root after each start of the screen. It makes a mouse of the kernel
(/dev/uinput), moves it far down and to the right, and takes it away. A real mouse then moves the pointer out.
"""
import fcntl
import os
import struct
import subprocess
import sys
import time

EV_SYN, EV_KEY, EV_REL = 0, 1, 2
UI_SET_EVBIT, UI_SET_KEYBIT, UI_SET_RELBIT = 0x40045564, 0x40045565, 0x40045566
UI_DEV_CREATE, UI_DEV_DESTROY = 0x5501, 0x5502
BTN_LEFT = 0x110


def device() -> bytes:
    """struct uinput_user_dev: name, id (USB, no real maker), effects, and the empty tables of a stick."""
    return struct.pack("80sHHHHI", b"Statecraft pointer corner", 3, 0, 0, 1, 0) + bytes(4 * 64 * 4)


def event(kind: int, code: int, value: int) -> bytes:
    """struct input_event. The kernel fills in the time."""
    return struct.pack("llHHi", 0, 0, kind, code, value)


def main(wait: float) -> int:
    if not os.path.exists("/dev/uinput"):
        subprocess.run(["modprobe", "uinput"], check=False)
    fd = os.open("/dev/uinput", os.O_WRONLY)
    try:
        for ask, value in ((UI_SET_EVBIT, EV_KEY), (UI_SET_KEYBIT, BTN_LEFT), (UI_SET_EVBIT, EV_REL), (UI_SET_RELBIT, 0), (UI_SET_RELBIT, 1)):
            fcntl.ioctl(fd, ask, value)
        os.write(fd, device())
        fcntl.ioctl(fd, UI_DEV_CREATE)
        # The screen program opens a while after its start, on slow boxes later. Each move goes to the same corner.
        end = time.monotonic() + wait
        while time.monotonic() < end:
            time.sleep(1)
            os.write(fd, event(EV_REL, 0, 20000) + event(EV_REL, 1, 20000) + event(EV_SYN, 0, 0))
        fcntl.ioctl(fd, UI_DEV_DESTROY)
    finally:
        os.close(fd)
    return 0


if __name__ == "__main__":
    sys.exit(main(float(sys.argv[1]) if len(sys.argv) > 1 else 10))
