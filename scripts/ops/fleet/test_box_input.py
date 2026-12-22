"""python -m unittest scripts/ops/fleet/test_box_input.py  (W-0740: the finger and the remote made of software)"""
import os
import sys
import types
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
sys.modules.setdefault('fcntl', types.ModuleType('fcntl'))  # a desk on Windows has none; no device is made here
import box_input as b  # noqa: E402


class BoxInput(unittest.TestCase):
    def test_a_swipe_goes_down_moves_and_lifts(self):
        frames = [f for f, _ in b.touch_frames(50, 0, 50, 40, 100)]
        self.assertIn((b.EV_KEY, b.BTN_TOUCH, 1), frames[0])
        ys = [v for f in frames for k, c, v in f if (k, c) == (b.EV_ABS, b.MT_Y)]
        self.assertEqual(ys, sorted(ys))
        self.assertEqual((ys[0], ys[-1]), (0, b.place(40)))
        self.assertEqual(frames[-1], [(b.EV_ABS, b.TRACK, -1), (b.EV_KEY, b.BTN_TOUCH, 0)])

    def test_a_still_finger_sends_no_moves(self):
        frames = [f for f, _ in b.touch_frames(50, 50, 50, 50, 700)]
        self.assertTrue(all(f == [] for f in frames[1:-1]))

    def test_places_and_marks_are_checked(self):
        self.assertRaises(ValueError, b.place, 101)
        self.assertEqual(b.key_frames('Ab 1'), [(30, True), (48, False), (57, False), (2, False)])
        self.assertRaises(ValueError, b.key_frames, 'é')
        self.assertRaises(ValueError, b.act, 'fly 1 2', None, None)


if __name__ == '__main__':
    unittest.main()
