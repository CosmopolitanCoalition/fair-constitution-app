#!/usr/bin/env python3
"""Ask the owner for a yes on the Statecraft screen (or by voice) and wait for it.

  ask-approval.py "Run the migration" --detail "adds one table" [--high] [--minutes 30]
      exit 0 approved, 1 rejected, 2 expired or unreachable

  ask-approval.py --hook
      for a Claude Code PermissionRequest hook: reads the hook JSON on stdin and answers allow or deny.
      With no decision it prints nothing, so the normal prompt appears.

STATECRAFT_URL (default http://127.0.0.1:8080) and STATECRAFT_APPROVAL_KEY_FILE
(default ~/.config/statecraft-approvals/api_key, scope approvals:request). Never commit the key."""
import argparse
import json
import os
import sys
import time
import urllib.request

BASE = os.environ.get("STATECRAFT_URL", "http://127.0.0.1:8080").rstrip("/") + "/api/v1/approvals"
KEY_FILE = os.environ.get("STATECRAFT_APPROVAL_KEY_FILE", os.path.expanduser("~/.config/statecraft-approvals/api_key"))


def call(url, body=None):
    with open(KEY_FILE) as f:
        key = f.read().strip()
    req = urllib.request.Request(url, json.dumps(body).encode() if body else None, {"Authorization": "Bearer " + key, "Content-Type": "application/json", "Accept": "application/json"})
    with urllib.request.urlopen(req, timeout=15) as r:
        return json.loads(r.read())["data"]


def ask(title, detail="", high=False, minutes=30):
    a = call(BASE, {"title": title[:200], "detail": detail[:4000], "risk": "high" if high else "normal", "minutes": minutes, "kind": "build"})
    end = time.time() + minutes * 60
    while time.time() < end:
        time.sleep(2)
        s = call(BASE + "/" + a["id"])["status"]
        if s != "pending":
            return s
    return "expired"


def main():
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument("title", nargs="?")
    p.add_argument("--detail", default="")
    p.add_argument("--high", action="store_true")
    p.add_argument("--minutes", type=int, default=30)
    p.add_argument("--hook", action="store_true")
    a = p.parse_args()
    try:
        if a.hook:
            j = json.load(sys.stdin)
            s = ask("Allow " + str(j.get("tool_name", "a tool")), json.dumps(j.get("tool_input", {}), indent=1), minutes=9)
            if s in ("approved", "rejected"):
                print(json.dumps({"hookSpecificOutput": {"hookEventName": "PermissionRequest", "decision": {"behavior": "allow" if s == "approved" else "deny"}}}))
            return 0
        if not a.title:
            p.error("give a title or --hook")
        s = ask(a.title, a.detail, a.high, a.minutes)
        print(s)
        return {"approved": 0, "rejected": 1}.get(s, 2)
    except Exception as e:
        print("approval not asked: %s" % type(e).__name__, file=sys.stderr)
        return 0 if a.hook else 2


sys.exit(main())
