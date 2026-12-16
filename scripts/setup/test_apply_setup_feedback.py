#!/usr/bin/env python3
"""Tests of apply_setup_feedback.py (setup flow, W-0769, design R7). No network.

Run: python scripts/setup/test_apply_setup_feedback.py
"""

from __future__ import annotations

import contextlib
import io
import json
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

import apply_setup_feedback as feedback  # noqa: E402

BLOCK = "\n".join([
    "S1.2 | What kind of box is this | satellite | phone | none | change | Say box, not node / please",
    "S4.1 | Get the community data | owner_full | desktop | halted | broken | Halt did not stop",
    "S1.2 | What kind of box is this | owner_full | tv | none | good |",
    "this line is not a note",
    "S2.1 | Household | owner_full | any | none | maybe | an unknown verdict",
    "",
])


def run(*args: str) -> tuple[int, str]:
    err = io.StringIO()
    out = io.StringIO()
    with contextlib.redirect_stderr(err), contextlib.redirect_stdout(out):
        code = feedback.main(["apply_setup_feedback.py", *args])
    return code, err.getvalue() + out.getvalue()


class ParseBlockTest(unittest.TestCase):
    def test_lines_group_by_step_and_bad_lines_are_kept(self) -> None:
        result = feedback.parse_block(BLOCK)
        self.assertEqual(list(result["steps"]), ["S1.2", "S4.1"])
        self.assertEqual(result["counts"], {"S1.2": 2, "S4.1": 1})
        self.assertEqual(result["total"], 3)
        first = result["steps"]["S1.2"][0]
        self.assertEqual(first["note"], "Say box, not node / please")
        self.assertEqual(first["line"], 1)
        # An empty note at the end of a line is still read.
        self.assertEqual(result["steps"]["S1.2"][1]["note"], "")
        self.assertEqual([u["line"] for u in result["unread"]], [4, 5])


class PathGuardTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)
        self.block = self.dir / "block.txt"
        self.block.write_text(BLOCK, encoding="utf-8")

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def test_a_good_run_writes_the_output_file(self) -> None:
        target = self.dir / "out" / "feedback.json"
        code, text = run(str(self.block), str(target))
        self.assertEqual(code, 0, text)
        data = json.loads(target.read_text(encoding="utf-8"))
        self.assertEqual(data["total"], 3)

    def test_an_output_path_under_the_desk_folder_is_refused(self) -> None:
        target = feedback.DESK / "feedback_out_test.json"
        code, text = run(str(self.block), str(target))
        self.assertEqual(code, 1)
        self.assertIn("does not write into docs/plans/ui/tools", text)
        self.assertFalse(target.exists())

    def test_an_input_path_under_the_desk_folder_is_refused(self) -> None:
        # The file need not exist: the guard answers before the script reads anything.
        source = feedback.DESK / "work.json"
        target = self.dir / "feedback.json"
        code, text = run(str(source), str(target))
        self.assertEqual(code, 1)
        self.assertIn("does not read from docs/plans/ui/tools", text)
        self.assertFalse(target.exists())
        code, _ = run(str(feedback.DESK / "sub" / ".." / "x.txt"), str(target))
        self.assertEqual(code, 1)

    def test_under_desk(self) -> None:
        desk = self.dir / "docs" / "plans" / "ui" / "tools"
        self.assertTrue(feedback.under_desk(desk, desk.resolve()))
        self.assertTrue(feedback.under_desk(desk / "a" / "b.txt", desk.resolve()))
        self.assertFalse(feedback.under_desk(self.dir / "docs" / "plans" / "ui" / "toolsx", desk.resolve()))
        self.assertFalse(feedback.under_desk(self.dir / "block.txt", desk.resolve()))

    def test_a_missing_input_file_and_wrong_arguments(self) -> None:
        code, text = run(str(self.dir / "none.txt"), str(self.dir / "o.json"))
        self.assertEqual(code, 1)
        self.assertIn("not found", text)
        code, _ = run(str(self.block))
        self.assertEqual(code, 2)


if __name__ == "__main__":
    unittest.main()
