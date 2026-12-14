"""The Bluetooth pairing agent of the display box (W-0741, lane box-files). Part of the device control service.

Some devices pair only with a PIN or a passkey. This agent pairs one device at a time and passes each
question to the display:
  confirm    the device and the box show the same six digits; the person answers yes or no.
  show       the box shows digits; the person types them on the device (a keyboard).
  enter      the device has a fixed PIN (often 0000 or 1234); the person types it on the display.
  authorize  the device asks to use a service of the box; the person answers yes or no.
The answer goes back to the agent. The agent stops on no, on a failure, and when its time limit ends.

The agent is one bluetoothctl process with a fixed argument list. It reads only these commands on its
input, each built from checked parts: "agent KeyboardDisplay", "default-agent", "pair <address>",
"trust <address>", "yes", "no", a PIN of digits only, and "quit".
"""
import re
import secrets
import subprocess
import threading
import time

ANSI = re.compile(r"\x1b\[[0-9;]*[A-Za-z]|\x01|\x02")
PIN = re.compile(r"^[0-9]{1,16}$")
ADDRESS = re.compile(r"^[0-9A-F]{2}(:[0-9A-F]{2}){5}$")

# What bluetoothctl writes, and the state each line gives. The first match in the output wins.
PATTERNS = [
    (re.compile(r"Confirm passkey (\d{4,6})"), "confirm"),
    (re.compile(r"Request confirmation.*?(\d{6})"), "confirm"),
    (re.compile(r"Passkey: (\d{4,6})"), "show"),
    (re.compile(r"PIN code: (\d{1,16})"), "show"),
    (re.compile(r"Enter PIN code|Enter passkey"), "enter"),
    (re.compile(r"Authorize service"), "authorize"),
    (re.compile(r"Pairing successful"), "done"),
    (re.compile(r"Failed to pair|AuthenticationFailed|AuthenticationCanceled|AuthenticationRejected|not available"), "failed"),
]
OPEN = ("starting", "waiting", "confirm", "show", "enter", "authorize")
QUESTIONS = ("confirm", "enter", "authorize")


def _spawn():
    """The one process. A fixed argument list, no shell."""
    return subprocess.Popen(["bluetoothctl"], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.STDOUT)


# The process maker. A test puts a fake here.
SPAWN = _spawn


class Session:
    def __init__(self, address, seconds):
        if not ADDRESS.match(address):
            raise ValueError("address")
        self.id = secrets.token_hex(8)
        self.address = address
        self.state = "starting"
        self.pin = None
        self.started = time.time()
        self.seconds = seconds
        self.lock = threading.Lock()
        self.buffer = ""
        self.pos = 0
        self.proc = SPAWN()
        self.timer = threading.Timer(seconds, self.expire)
        self.timer.daemon = True
        self.timer.start()
        threading.Thread(target=self._read, daemon=True).start()
        self._send("agent KeyboardDisplay")
        self._send("default-agent")
        self._send("pair " + address)
        with self.lock:
            if self.state == "starting":
                self.state = "waiting"

    def _send(self, line):
        try:
            self.proc.stdin.write((line + "\n").encode())
            self.proc.stdin.flush()
        except (OSError, ValueError):
            pass

    def _read(self):
        out = self.proc.stdout
        while True:
            try:
                chunk = out.read1(4096) if hasattr(out, "read1") else out.read(4096)
            except (OSError, ValueError):
                chunk = b""
            if not chunk:
                with self.lock:
                    if self.state in OPEN:
                        self.state = "failed"
                return
            self.feed(chunk.decode("utf-8", "ignore"))
            if self.state not in OPEN:
                return

    def feed(self, text):
        """Reads new output. A question line often has no line end, so the whole buffer is searched."""
        with self.lock:
            self.buffer = (self.buffer + ANSI.sub("", text))[-20000:]
            self.pos = min(self.pos, len(self.buffer))
            while self.state in OPEN:
                best = None
                for rx, state in PATTERNS:
                    m = rx.search(self.buffer, self.pos)
                    if m and (best is None or m.start() < best[0].start()):
                        best = (m, state)
                if best is None:
                    break
                m, state = best
                self.pos = m.end()
                self.state = state
                self.pin = m.group(1) if m.groups() else (None if state == "enter" else self.pin)
        if self.state == "done":
            self._send("trust " + self.address)
            self._finish()
        elif self.state == "failed":
            self._finish()

    def answer(self, value):
        """The person's answer: yes or no to a question, or a PIN of digits. Returns the new state."""
        with self.lock:
            state = self.state
        if state in ("confirm", "authorize") and value in ("yes", "no"):
            if value == "no":
                self._send(value)
                with self.lock:
                    if self.state in OPEN:
                        self.state = "refused"
                self._finish()
            else:
                # The state moves to waiting BEFORE the answer is sent, so a "Pairing successful" that the
                # reader sees at once is not written over by a late "waiting".
                with self.lock:
                    if self.state == state:
                        self.state = "waiting"
                self._send(value)
            return self.view()
        if state == "enter" and isinstance(value, str) and PIN.match(value):
            with self.lock:
                if self.state == state:
                    self.state = "waiting"
            self._send(value)
            return self.view()
        if state == "enter" and value == "no":
            self.stop("refused")
            return self.view()
        raise ValueError("answer")

    def expire(self):
        with self.lock:
            late = self.state in OPEN
            if late:
                self.state = "timeout"
        if late:
            self._finish()

    def stop(self, state="stopped"):
        with self.lock:
            if self.state in OPEN:
                self.state = state
        self._finish()

    def _finish(self):
        self.timer.cancel()
        self._send("quit")
        try:
            self.proc.wait(timeout=3)
        except Exception:
            try:
                self.proc.kill()
            except Exception:
                pass

    def view(self):
        with self.lock:
            left = max(0, int(self.seconds - (time.time() - self.started))) if self.state in OPEN else 0
            return {"session": self.id, "address": self.address, "state": self.state,
                    "pin": self.pin if self.state in ("confirm", "show") else None,
                    "question": self.state in QUESTIONS, "seconds_left": left}


# One pairing at a time on a box. A new pairing stops the one before it.
_CURRENT = {"session": None}
_GUARD = threading.Lock()


def start(address, seconds):
    with _GUARD:
        old = _CURRENT["session"]
        if old is not None:
            old.stop()
        s = Session(address, seconds)
        _CURRENT["session"] = s
        return s.view()


def find(session_id):
    s = _CURRENT["session"]
    # Compared as bytes: compare_digest refuses a str with non-ASCII signs by raising TypeError.
    if s is None or not isinstance(session_id, str) or not secrets.compare_digest(s.id.encode(), session_id.encode("utf-8", "ignore")):
        return None
    return s
