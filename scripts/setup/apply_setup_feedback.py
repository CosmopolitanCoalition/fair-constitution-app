#!/usr/bin/env python3
"""Setup flow wave V1 (W-0769, design R7): file a pasted rehearsal feedback block by step id.

The setup rehearsal (/setup/rehearsal, Notes, 'Copy feedback') builds one text block, one line
per note, seven fields joined by ' | ':

    step id | title | variant | layout | state shown | verdict | note

The note is the last field, so each line is split into seven parts at most. This script reads
such a block from a file and writes one JSON file with the lines grouped by step id, in the
order the steps first appear in the block. Lines that do not have seven fields are kept under
"unread" with their line number, so nothing pasted is lost.

Usage:
    python scripts/setup/apply_setup_feedback.py <input block file> <output json file>

It reads only the input file and writes only the output file. Neither may lie under
docs/plans/ui/tools, which the desk owns.
"""

from __future__ import annotations

import json
import sys
from pathlib import Path

FIELDS = ["step", "title", "variant", "layout", "state", "verdict", "note"]
VERDICTS = {"good", "change", "broken", "question"}


def parse_block(text: str) -> dict:
    """Group the lines of a feedback block by step id."""
    steps: dict[str, list[dict]] = {}
    unread: list[dict] = []
    for number, raw in enumerate(text.splitlines(), start=1):
        line = raw.strip()
        if not line:
            continue
        if line.endswith(" |"):
            # An empty note: the trailing space after the last separator was trimmed by a paste.
            line += " "
        parts = [p.strip() for p in line.split(" | ", len(FIELDS) - 1)]
        if len(parts) != len(FIELDS) or not parts[0]:
            unread.append({"line": number, "text": line})
            continue
        row = dict(zip(FIELDS, parts))
        if row["verdict"] not in VERDICTS:
            unread.append({"line": number, "text": line})
            continue
        row["line"] = number
        steps.setdefault(row["step"], []).append(row)
    return {
        "steps": steps,
        "counts": {step: len(rows) for step, rows in steps.items()},
        "total": sum(len(rows) for rows in steps.values()),
        "unread": unread,
    }


DESK = (Path(__file__).resolve().parents[2] / "docs" / "plans" / "ui" / "tools").resolve()


def under_desk(path: Path, desk: Path = DESK) -> bool:
    """True when the path is the desk folder docs/plans/ui/tools or lies under it."""
    resolved = path.resolve()
    return resolved == desk or desk in resolved.parents


def main(argv: list[str]) -> int:
    if len(argv) != 3:
        print("Usage: apply_setup_feedback.py <input block file> <output json file>", file=sys.stderr)
        return 2
    source = Path(argv[1])
    target = Path(argv[2])
    # The desk owns docs/plans/ui/tools; this script never reads from there and never writes there.
    if under_desk(source):
        print("This script does not read from docs/plans/ui/tools.", file=sys.stderr)
        return 1
    if under_desk(target):
        print("This script does not write into docs/plans/ui/tools.", file=sys.stderr)
        return 1
    if not source.is_file():
        print(f"The input file was not found: {source}", file=sys.stderr)
        return 1
    result = parse_block(source.read_text(encoding="utf-8"))
    target.parent.mkdir(parents=True, exist_ok=True)
    target.write_text(json.dumps(result, indent=2, ensure_ascii=False) + "\n", encoding="utf-8")
    print(f"{result['total']} notes on {len(result['steps'])} steps written to {target}. Lines not read: {len(result['unread'])}.")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv))
