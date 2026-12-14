#!/usr/bin/env python3
"""Lane sec-rails (W-0656): writes the section "Permission rails" of docs/operations/SECURITY_RUN.md.

The rows come from the data table in tests/Feature/SecurityRailsTest.php (RAILS and OPEN_WRITES), so
the document and the test cannot differ. The test checks the same rows against the document.

    python scripts/ops/security_rails_doc.py                     # rows, result "not run"
    python scripts/ops/security_rails_doc.py --junit rails.xml   # rows with the result of a test run

The junit file is the one phpunit writes with --log-junit. The script reads files only. It never
connects to anything.
"""
import argparse
import os
import re
import sys
import xml.etree.ElementTree as ET

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
TEST = os.path.join(ROOT, "tests", "Feature", "SecurityRailsTest.php")
DOC = os.path.join(ROOT, "docs", "operations", "SECURITY_RUN.md")
START = "<!-- permission-rails:start -->"
END = "<!-- permission-rails:end -->"
KEYS = ["rail", "decides", "guards", "test", "attempt", "refusal", "records"]
STRING = r"'((?:[^'\\]|\\.)*)'"


def php_string(raw):
    """The value of a single-quoted PHP string: only \\' and \\\\ are escapes."""
    return raw.replace("\\\\", "\0").replace("\\'", "'").replace("\0", "\\")


def block(src, name):
    """The text between 'public const NAME = [' and the matching '];'."""
    m = re.search(r"public const " + name + r" = \[(.*?)\n    \];", src, re.S)
    if not m:
        sys.exit("No constant %s in %s" % (name, TEST))
    return m.group(1)


def rails(src):
    rows = []
    for line in block(src, "RAILS").splitlines():
        line = line.strip()
        if not line.startswith("['"):
            continue
        pairs = dict((k, php_string(v)) for k, v in re.findall(r"'(\w+)' => " + STRING, line))
        missing = [k for k in KEYS if k not in pairs]
        if missing:
            sys.exit("A rail row lacks %s: %s" % (", ".join(missing), line[:80]))
        rows.append(pairs)
    return rows


def open_writes(src):
    out = []
    for m in re.finditer(STRING + r" => \[" + STRING + r", " + STRING + r"\]", block(src, "OPEN_WRITES")):
        out.append((php_string(m.group(1)), php_string(m.group(2)), php_string(m.group(3))))
    return out


def results(path):
    """test name -> passed, failed or skipped, from a phpunit junit file."""
    found = {}
    if not path:
        return found
    for case in ET.parse(path).getroot().iter("testcase"):
        if "SecurityRailsTest" not in (case.get("class") or case.get("classname") or case.get("file") or ""):
            continue
        name = case.get("name", "").split(" ")[0]
        tags = {child.tag for child in case}
        found[name] = "failed" if tags & {"failure", "error"} else ("skipped" if "skipped" in tags else "passed")
    return found


def section(src, junit):
    done = results(junit)
    lines = [
        START,
        "## Permission rails",
        "",
        "Written by `scripts/ops/security_rails_doc.py` from the data table in `tests/Feature/SecurityRailsTest.php`.",
        "Do not edit the lines between the markers by hand. Run the script again.",
        "",
        "### Run sheet",
        "",
        "1. On the test box, run `php artisan test --filter=SecurityRailsTest --log-junit storage/logs/security-rails.xml`.",
        "2. Run `python3 scripts/ops/security_rails_doc.py --junit storage/logs/security-rails.xml`.",
        "3. The column Result shows passed, failed or skipped for each attempt. A failed row is a defect: report it.",
        "4. Run `python3 -m unittest device-control/test_removable.py` for the device-control row.",
        "",
        "Each row is one attempt by a person without the right. The test asserts the refusal and its record.",
        "",
        "| Rail | Decides | Guards | Test | Attempt | Refusal | Recorded | Result |",
        "|---|---|---|---|---|---|---|---|",
    ]
    for r in rails(src):
        if r["test"].startswith("test_"):
            result = done.get(r["test"], "not run")
        else:
            result = "runs outside phpunit"
        lines.append("| " + " | ".join(r[k] for k in KEYS) + " | " + result + " |")
    lines += [
        "",
        "### Write routes open by design",
        "",
        "The sweep test fails for any route that changes data (POST, PUT, PATCH, DELETE) with no sign-in, "
        "signature or secret middleware, unless the route is in this list. Horizon routes are left to its own gate.",
        "",
        "| Route | Kind | Why it is open |",
        "|---|---|---|",
    ]
    for uri, kind, why in open_writes(src):
        lines.append("| /" + uri + " | " + kind + " | " + why + " |")
    lines.append(END)
    return "\n".join(lines)


def main():
    ap = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    ap.add_argument("--junit", help="the junit file of a phpunit run of SecurityRailsTest")
    args = ap.parse_args()
    src = open(TEST, encoding="utf-8").read()
    new = section(src, args.junit)
    old = open(DOC, encoding="utf-8").read() if os.path.exists(DOC) else "# Security run\n\n"
    if START in old and END in old:
        head, rest = old.split(START, 1)
        text = head + new + rest.split(END, 1)[1]
    else:
        text = old.rstrip("\n") + "\n\n" + new + "\n"
    with open(DOC, "w", encoding="utf-8", newline="\n") as f:
        f.write(text)
    print("Wrote the permission rails section of " + os.path.relpath(DOC, ROOT))


if __name__ == "__main__":
    main()
