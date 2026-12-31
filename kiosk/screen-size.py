#!/usr/bin/env python3
"""screen-size.py WIDE HIGH - draws the screen at this size when the TV can show it.

A Raspberry Pi 3 has 1 GB of memory. At 1920 x 1080 the pictures of the screen alone took 200 MB, the programs were
read from the SD card again and again, and a film showed 4 to 10 pictures a second. At 1280 x 720 it showed all 30
(Discovery, 2026-12-30). The TV makes the picture large again, and the pages set their text in proportion
(resources/css/cga/device-modes.css), so they look as they do at the full size.

A screen that is not larger, or has no such size, keeps its size. The start program of the screen runs this on a
computer with little memory only.
"""
import importlib.util
import os
import struct
import sys

keys = importlib.util.spec_from_file_location("screen_keys", os.path.join(os.path.dirname(os.path.abspath(__file__)), "screen-keys.py"))
screen_keys = importlib.util.module_from_spec(keys)
keys.loader.exec_module(screen_keys)


def main(wide, high):
    w = screen_keys.Screen()
    manager = w.bind("zwlr_output_manager_v1")
    screens, sizes, serial = {}, {}, 0
    for thing, what, data in list(w.answers()):
        if thing == manager and what == 0:
            screens[struct.unpack("I", data)[0]] = {"now": None, "sizes": []}
        elif thing == manager and what == 1:
            serial = struct.unpack("I", data)[0]
        elif thing in screens and what == 3:
            size = struct.unpack("I", data)[0]
            screens[thing]["sizes"].append(size)
            sizes[size] = {"size": (0, 0), "rate": 0, "own": False}
        elif thing in screens and what == 5:
            screens[thing]["now"] = struct.unpack("I", data)[0]
        elif thing in sizes and what == 0:
            sizes[thing]["size"] = struct.unpack("ii", data)
        elif thing in sizes and what == 1:
            sizes[thing]["rate"] = struct.unpack("i", data)[0]
        elif thing in sizes and what == 2:
            sizes[thing]["own"] = True
    if len(screens) != 1:
        return  # no screen, or more than one: nothing is changed
    (screen, about), = screens.items()
    own = next((sizes[s]["size"] for s in about["sizes"] if sizes[s]["own"]), None)
    fits = [s for s in about["sizes"] if sizes[s]["size"] == (wide, high)]
    # Only a screen of the same shape that is larger. A small touch screen keeps its size.
    if not own or own[0] <= wide or own[0] * high != own[1] * wide or not fits:
        return
    if about["now"] is None or sizes[about["now"]]["size"] != (wide, high):
        plan = w.new()
        w.ask(manager, 0, struct.pack("II", plan, serial))
        part = w.new()
        w.ask(plan, 0, struct.pack("II", part, screen))
        w.ask(part, 0, struct.pack("I", max(fits, key=lambda s: sizes[s]["rate"])))
        w.ask(plan, 2)
        if not any(thing == plan and what == 0 for thing, what, _ in list(w.answers())):
            print("screen-size: the screen did not take the size", file=sys.stderr)


if __name__ == "__main__":
    try:
        main(int(sys.argv[1]), int(sys.argv[2]))
    except (OSError, KeyError, ValueError, IndexError, struct.error) as error:
        print("screen-size: %s" % error, file=sys.stderr)
        sys.exit(1)
