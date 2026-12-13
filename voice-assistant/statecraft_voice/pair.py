"""Pair this voice satellite with a person by a short code. No key is typed or copied by hand.

Run:  python -m statecraft_voice.pair [name]

The node gives a code. This program shows it. A signed-in person types the code on the node under
Settings, Apps and devices, and picks what this device may do. This program then receives the
device's own key and saves it in the key file with mode 600. The key is never printed."""
import json
import os
import socket
import sys
import time
import urllib.error
import urllib.request

from .config import KEY_FILE, settings


def _post(url, body):
    req = urllib.request.Request(url, json.dumps(body).encode(), {"Content-Type": "application/json", "Accept": "application/json"})
    try:
        with urllib.request.urlopen(req, timeout=15) as r:
            return r.status, json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read() or b"{}")
        except ValueError:
            return e.code, {}


def main(argv=None):
    argv = sys.argv[1:] if argv is None else argv
    name = (argv[0] if argv else socket.gethostname() or "Voice satellite")[:80]
    # The voice address ends in /assistant/voice. The pairing address sits beside it.
    base = settings()["api_url"].rsplit("/assistant/", 1)[0]

    try:
        status, start = _post(base + "/devices/pair", {"name": name, "kind": "voice"})
    except OSError as e:
        print("The node did not answer at %s (%s). Check api_url in the settings." % (base, e), file=sys.stderr)
        return 1
    if status != 201 or "code" not in start:
        print("The node did not give a code (answer %s). Check api_url in the settings." % status, file=sys.stderr)
        return 1
    print("Code: %s" % start["code"])
    print("Type this code at %s" % start.get("approve_at", "Settings, Apps and devices"))
    print("The code works for %d minutes." % (int(start.get("expires_in", 600)) // 60))

    wait = max(2, int(start.get("interval", 3)))
    deadline = time.time() + int(start.get("expires_in", 600)) + 600
    while time.time() < deadline:
        time.sleep(wait)
        try:
            status, answer = _post(base + "/devices/pair/poll", {"poll_token": start["poll_token"]})
        except OSError:
            continue  # the node was unreachable for a moment; the next poll tries again
        if status == 200 and answer.get("status") == "paired" and answer.get("key"):
            os.makedirs(os.path.dirname(KEY_FILE), mode=0o700, exist_ok=True)
            fd = os.open(KEY_FILE, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
            with os.fdopen(fd, "w") as f:
                f.write(answer["key"] + "\n")
            os.chmod(KEY_FILE, 0o600)
            print("Paired. The key is saved in %s" % KEY_FILE)
            if "assistant:voice" not in (answer.get("scopes") or []):
                print("This device was not allowed to use voice. Remove it on the node and pair again with Voice.", file=sys.stderr)
                return 1
            return 0
        if status == 410:
            print("The code ran out or was refused. Run this program again for a new code.", file=sys.stderr)
            return 1
        if status == 429:
            time.sleep(wait * 3)
    print("Nobody approved the code in time.", file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main())
