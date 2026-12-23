#!/usr/bin/env python3
"""box_input.py - a finger, a remote and a keyboard made of software, for the own screen of a box.

kiosk_drive.mjs steers the page through the debugging port of the browser. A display with the browser
rules on (LOCK_BROWSER=yes, the default) and no desk tool port set refuses it: "Target is not
inspectable". The rule is off only while KIOSK_DRIVE_PORT is set (operator ruling 2026-12-23). This
file needs no port and does not touch the browser at all: it makes a touch panel and a keyboard in the
kernel (/dev/uinput), so the press goes the way a real finger or a real remote goes: kernel, screen
session, browser, page. Rows W-0740, W-0628, W-0730.

On the box, in the account of the display:

    printf 'swipe 50 0.5 50 40\\nshot /tmp/a.png\\n' | sudo python3 scripts/ops/fleet/box_input.py

One command on a line. Places are a share of the screen from 0 to 100 (across, down).

    tap X Y                     a short touch
    hold X Y MS                 a touch that stays still for MS
    swipe X1 Y1 X2 Y2 [MS]      a finger that moves (300 ms)
    key NAME [COUNT]            a key: up down left right ok back tab playpause play pause next prev menu
    text WORDS                  letters, digits, space and simple marks on the keyboard. Never a password.
    wait MS
    shot FILE                   a picture of the screen (grim), written as the account that called sudo

Each line is answered with "ok" or "bad". The two devices go away when the input ends.
"""
import fcntl
import os
import struct
import subprocess
import sys
import time

EV_SYN, EV_KEY, EV_ABS = 0, 1, 3
ABS_X, ABS_Y, SLOT, MT_X, MT_Y, TRACK = 0, 1, 0x2F, 0x35, 0x36, 0x39
BTN_TOUCH, PROP_DIRECT, TOP = 0x14A, 1, 32767
UI_CREATE, UI_DESTROY, UI_SETUP, UI_ABS = 0x5501, 0x5502, 0x405C5503, 0x401C5504
UI_EVBIT, UI_KEYBIT, UI_ABSBIT, UI_PROPBIT = 0x40045564, 0x40045565, 0x40045567, 0x4004556E

KEYS = {'up': 103, 'down': 108, 'left': 105, 'right': 106, 'ok': 28, 'back': 1, 'tab': 15, 'playpause': 164,
        'play': 207, 'pause': 201, 'next': 163, 'prev': 165, 'menu': 127, 'backspace': 14}
ROWS = {2: '1234567890-=', 16: 'qwertyuiop[]', 30: "asdfghjkl;'", 44: 'zxcvbnm,./', 57: ' '}
CHARS = {c: first + i for first, row in ROWS.items() for i, c in enumerate(row)}
SHIFT = 42


def event(kind, code, value):
    """One input_event of a 64-bit kernel (x86 and ARM)."""
    return struct.pack('llHHi', 0, 0, kind, code, value)


def place(share):
    """A share of the screen (0 to 100) as a number of the touch panel."""
    n = float(share)
    if not 0 <= n <= 100:
        raise ValueError('a place is from 0 to 100')
    return round(n * TOP / 100)


def touch_frames(x1, y1, x2, y2, ms, finger=1):
    """The frames of one touch as (events, pause in seconds). The finger moves in steps of 10 ms."""
    steps = max(1, round(ms / 10))
    x, y = place(x1), place(y1)
    yield [(EV_ABS, SLOT, 0), (EV_ABS, TRACK, finger), (EV_ABS, MT_X, x), (EV_ABS, MT_Y, y),
           (EV_KEY, BTN_TOUCH, 1), (EV_ABS, ABS_X, x), (EV_ABS, ABS_Y, y)], ms / 1000 / steps
    for i in range(1, steps + 1):
        nx = round(place(x1) + (place(x2) - place(x1)) * i / steps)
        ny = round(place(y1) + (place(y2) - place(y1)) * i / steps)
        moved = []
        if nx != x:
            moved += [(EV_ABS, MT_X, nx), (EV_ABS, ABS_X, nx)]
        if ny != y:
            moved += [(EV_ABS, MT_Y, ny), (EV_ABS, ABS_Y, ny)]
        x, y = nx, ny
        yield moved, ms / 1000 / steps
    yield [(EV_ABS, TRACK, -1), (EV_KEY, BTN_TOUCH, 0)], 0


def key_frames(word):
    """The presses of a text: (key, with shift). A mark that is not on the plain keyboard is refused."""
    out = []
    for c in word:
        if c.lower() not in CHARS:
            raise ValueError('this mark cannot be typed: %r' % c)
        out.append((CHARS[c.lower()], c != c.lower()))
    return out


def device(name, product, keys, touch=False):
    fd = os.open('/dev/uinput', os.O_WRONLY | os.O_NONBLOCK)
    fcntl.ioctl(fd, UI_EVBIT, EV_KEY)
    for k in keys:
        fcntl.ioctl(fd, UI_KEYBIT, k)
    if touch:
        fcntl.ioctl(fd, UI_EVBIT, EV_ABS)
        fcntl.ioctl(fd, UI_PROPBIT, PROP_DIRECT)
        for code, top in ((ABS_X, TOP), (ABS_Y, TOP), (SLOT, 4), (MT_X, TOP), (MT_Y, TOP), (TRACK, 65535)):
            fcntl.ioctl(fd, UI_ABSBIT, code)
            # The resolution (100 points in a millimetre) tells the screen session that this is a panel of about 33 cm.
            fcntl.ioctl(fd, UI_ABS, struct.pack('Hxxiiiiii', code, 0, 0, top, 0, 0, 100 if top == TOP else 0))
    fcntl.ioctl(fd, UI_SETUP, struct.pack('HHHH80sI', 3, 0x1D6B, product, 1, name.encode(), 0))
    fcntl.ioctl(fd, UI_CREATE)
    return fd


def send(fd, events):
    if events:
        os.write(fd, b''.join(event(*e) for e in events) + event(EV_SYN, 0, 0))


def press(fd, code, shift=False):
    if shift:
        send(fd, [(EV_KEY, SHIFT, 1)])
    send(fd, [(EV_KEY, code, 1)])
    time.sleep(0.04)
    send(fd, [(EV_KEY, code, 0)])
    if shift:
        send(fd, [(EV_KEY, SHIFT, 0)])
    time.sleep(0.12)


def shot(path):
    uid, gid = int(os.environ.get('SUDO_UID', os.getuid())), int(os.environ.get('SUDO_GID', os.getgid()))
    run = '/run/user/%d' % uid
    sockets = sorted(n for n in os.listdir(run) if n.startswith('wayland-') and not n.endswith('.lock'))
    if not sockets:
        raise ValueError('no screen session of this account')
    env = {'XDG_RUNTIME_DIR': run, 'WAYLAND_DISPLAY': sockets[0], 'PATH': '/usr/bin:/bin'}
    subprocess.run(['grim', '-s', '0.5', path], env=env, user=uid, group=gid, extra_groups=[], check=True, timeout=30)


def act(line, touch, keyboard):
    name, _, rest = line.partition(' ')
    a = rest.split()
    if name in ('tap', 'hold', 'swipe'):
        if name == 'swipe':
            x1, y1, x2, y2 = a[:4]
            ms = float(a[4]) if len(a) > 4 else 300
        else:
            x1, y1 = x2, y2 = a[:2]
            ms = float(a[2]) if name == 'hold' else 60
        for events, pause in touch_frames(x1, y1, x2, y2, ms):
            send(touch, events)
            time.sleep(pause)
        time.sleep(0.3)
    elif name == 'key':
        for _ in range(int(a[1]) if len(a) > 1 else 1):
            press(keyboard, KEYS[a[0]])
    elif name == 'text':
        for code, shift in key_frames(rest):
            press(keyboard, code, shift)
    elif name == 'wait':
        time.sleep(float(a[0]) / 1000)
    elif name == 'shot':
        shot(rest)
    else:
        raise ValueError('unknown command')


def main():
    touch = device('Statecraft test touch', 0x7401, [BTN_TOUCH], True)
    keyboard = device('Statecraft test remote', 0x7402, sorted(set(KEYS.values()) | set(CHARS.values()) | {SHIFT}))
    bad = 0
    try:
        time.sleep(1.5)  # the screen session finds the new devices
        for line in sys.stdin:
            line = line.strip()
            if not line or line.startswith('#'):
                continue
            try:
                act(line, touch, keyboard)
                print('ok ' + line.split()[0], flush=True)
            except (ValueError, KeyError, IndexError, OSError, subprocess.SubprocessError) as e:
                bad += 1
                print('bad %s: %s' % (line.split()[0], e), flush=True)
    finally:
        for fd in (touch, keyboard):
            fcntl.ioctl(fd, UI_DESTROY)
            os.close(fd)
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main())
