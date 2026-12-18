#!/usr/bin/env bash
#
# test_room_speech_node.sh - room voice on a small box whose speech runs on the node (ROOM_SPEECH=node).
#
# A small box (Raspberry Pi 3B+, 904 MB) cannot run whisper and piper. With ROOM_SPEECH=node it runs only
# the wake word, the microphone and the speaker. The node does speech to text and speech output through its
# own calls, with the paired voice key of the box. This test runs the REAL scripts/install/room-headless.sh
# in temp folders with every outside program stubbed on PATH, as tests/deploy/test_room_headless.sh does.
# A small web server on 127.0.0.1 plays the node. Nothing leaves this machine.
#
#   (1) a first run      the satellite requirements are installed (not requirements.txt); no docker call;
#                        .env is not changed; settings.json names the node and mode satellite; the unit
#                        drop-in sets STATECRAFT_VOICE_MODE=satellite; the node is said to answer; exit 0.
#   (2) a second run     changes nothing: no pip, no restart, the same files.
#   (3) settings kept    other values of an existing settings.json stay; mode and api_url change.
#   (4) no address       no screen settings file and no ROOM_NODE_URL: exit 2, nothing is changed.
#   (5) a bad address    an address with a path: exit 2.
#   (6) ROOM_NODE_URL    takes the place of NODE_URL of the screen settings file.
#   (7) node away        the node does not answer: said in plain words, exit 1.
#   (8) old node         the node has no voice calls (404): "Update the node", exit 1.
#   (9) box mode         the default mode keeps the speech services and sets STATECRAFT_VOICE_MODE=full.
# The room proof (scripts/ops/room_proof.sh) on a satellite box, Discovery 2026-12-17:
#   (10) satellite lines  a saved journal of a satellite turn: PASS, and the time of the node's call is
#                        printed as speech to text and answer on the node.
#   (10b) the brain     a time line that ends ", answered by KEY": the proof prints "answered by: KEY",
#                        for a satellite line and for the "route took" line of a full box.
#   (11) --feed           settings.json says satellite: the phrase is made by the node through the speak call
#                        with the saved key (the key is never printed), played, and the proof passes.
#   (12) --feed, unit     the unit sets STATECRAFT_VOICE_MODE=satellite and settings.json says full: the node
#                        makes the phrase.
#   (13) --feed, refused  the node refuses the key: said in plain words, exit 1, no key printed.
#   (14) the journal      "journalctl --user" finds no journal files (journal in memory only): the system
#                        journal is read by _SYSTEMD_USER_UNIT and _UID, then through sudo -n; with no line
#                        anywhere, the proof says how to read it.
#
# Run from the repo:  bash tests/deploy/test_room_speech_node.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
SCRIPT="$REPO/scripts/install/room-headless.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: $SCRIPT not found" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }

ROOM=roomtester
ROOM_UID=1000
REAL_PY="$(command -v python3 2>/dev/null || true)"
if [[ -n "$REAL_PY" ]] && ! "$REAL_PY" -c 'import json' >/dev/null 2>&1; then REAL_PY=""; fi
[[ -n "$REAL_PY" ]] || { echo "SKIP: no python3 on this machine; the script and the fake node need it." >&2; exit 0; }

# ---------------------------------------------------------------- the fake node
# It answers GET /api/v1/assistant/satellite/hello with the status in $NODE_STATE/status (401 by default,
# as a node answers a call with no key). Every other path is 404.
NODE_STATE="$(mktemp -d)"
echo 401 > "$NODE_STATE/status"
"$REAL_PY" - "$NODE_STATE" > /dev/null 2>&1 <<'PY' &
import io, json, os, sys, wave
from http.server import BaseHTTPRequestHandler, HTTPServer
state = sys.argv[1]
class H(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass
    def do_GET(self):
        with open(os.path.join(state, "calls"), "a") as f:
            f.write(self.path + " auth=" + str(self.headers.get("Authorization")) + "\n")
        code = 404
        if self.path == "/api/v1/assistant/satellite/hello":
            code = int(open(os.path.join(state, "status")).read().strip())
        body = b'{"message":"Unauthenticated."}'
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)
    def do_POST(self):
        # POST /api/v1/assistant/satellite/speak {"text"}: half a second of WAV, or the status in speak_status.
        n = int(self.headers.get("Content-Length") or 0)
        text = json.loads(self.rfile.read(n) or b"{}").get("text", "")
        with open(os.path.join(state, "calls"), "a") as f:
            f.write("POST " + self.path + " text=" + text + " auth=" + str(self.headers.get("Authorization")) + "\n")
        code = 404
        if self.path == "/api/v1/assistant/satellite/speak":
            p = os.path.join(state, "speak_status")
            code = int(open(p).read().strip()) if os.path.exists(p) else 200
        if code == 200:
            buf = io.BytesIO()
            with wave.open(buf, "wb") as w:
                w.setnchannels(1); w.setsampwidth(2); w.setframerate(22050)
                w.writeframes(b"\x01\x00" * 11025)
            body, ctype = buf.getvalue(), "audio/wav"
        else:
            body, ctype = b'{"message":"no"}', "application/json"
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)
s = HTTPServer(("127.0.0.1", 0), H)
with open(os.path.join(state, "port.tmp"), "w") as f:
    f.write(str(s.server_address[1]))
os.replace(os.path.join(state, "port.tmp"), os.path.join(state, "port"))
s.serve_forever()
PY
NODE_PID=$!
trap 'kill "$NODE_PID" 2>/dev/null; rm -rf "$NODE_STATE"' EXIT
for _ in $(seq 1 50); do [[ -s "$NODE_STATE/port" ]] && break; sleep 0.1; done
[[ -s "$NODE_STATE/port" ]] || { echo "FATAL: the fake node did not start" >&2; exit 2; }
NODE="http://127.0.0.1:$(cat "$NODE_STATE/port")"

# ---------------------------------------------------------------- the workspace and the stubs
make_workspace() {
  local ws; ws="$(mktemp -d)"
  mkdir -p "$ws/app/voice-assistant" "$ws/app/device-control" "$ws/home/$ROOM" "$ws/bin" "$ws/state" \
    "$ws/snd" "$ws/run/$ROOM_UID" "$ws/etc"
  cp "$REPO/voice-assistant/requirements.txt" "$REPO/voice-assistant/requirements-satellite.txt" \
     "$REPO/voice-assistant/statecraft-voice.service" "$ws/app/voice-assistant/"
  cp "$REPO/device-control/statecraft-device.service" "$ws/app/device-control/"
  printf 'APP_KEY=base64:test\nASSISTANT_ENDPOINT=\nASSISTANT_MODEL=\n' > "$ws/app/.env"
  printf 'NODE_URL=%s\nKIOSK_USER=%s\n' "$NODE" "$ROOM" > "$ws/etc/kiosk.conf"
  : > "$ws/snd/pcmC1D0c"
  : > "$ws/snd/pcmC0D3p"
  cat > "$ws/bin/id" <<STUB
#!/usr/bin/env bash
case "\$*" in
  -un|-nu) echo $ROOM;;
  -u)      echo $ROOM_UID;;
  "-u $ROOM") echo $ROOM_UID;;
  -u\ *)   exit 1;;
  *)       echo "uid=$ROOM_UID($ROOM)";;
esac
STUB
  cat > "$ws/bin/getent" <<STUB
#!/usr/bin/env bash
[[ "\$1" == passwd && "\$2" == $ROOM ]] && { echo "$ROOM:x:$ROOM_UID:$ROOM_UID::\$STUB_HOME:/bin/bash"; exit 0; }
exit 2
STUB
  cat > "$ws/bin/sudo" <<'STUB'
#!/usr/bin/env bash
echo "sudo $*" >> "$STUB_LOG"
[[ "$1" == "-n" ]] && shift
exec "$@"
STUB
  cat > "$ws/bin/loginctl" <<'STUB'
#!/usr/bin/env bash
echo "loginctl $*" >> "$STUB_LOG"
case "$1" in
  show-user) cat "$STUB_STATE/linger" 2>/dev/null || echo no;;
  enable-linger) echo yes > "$STUB_STATE/linger";;
esac
exit 0
STUB
  cat > "$ws/bin/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
args=("$@"); unit="${args[-1]}"
start() { grep -Fxq "$unit" "$STUB_STATE/active" 2>/dev/null || echo "$unit" >> "$STUB_STATE/active"; }
case "$*" in
  "--user is-enabled "*) if grep -Fxq "$unit" "$STUB_STATE/enabled" 2>/dev/null; then echo enabled; exit 0; fi; echo disabled; exit 1;;
  "--user is-active "*)  grep -Fxq "$unit" "$STUB_STATE/active" 2>/dev/null; exit $?;;
  "--user enable "*)     echo "$unit" >> "$STUB_STATE/enabled";;
  "--user start "*|"--user restart "*) start;;
  "--user show -p NRestarts --value "*) echo 0;;
  "--user show -p StartLimitIntervalUSec --value "*) echo 1s;;
esac
exit 0
STUB
  cat > "$ws/bin/python3" <<STUB
#!/usr/bin/env bash
if [[ "\$1" == -c ]]; then echo "python3 -c <code> \${*:3}" >> "\$STUB_LOG"; else echo "python3 \$*" >> "\$STUB_LOG"; fi
if [[ "\$1" == "-m" && "\$2" == "venv" ]]; then
  mkdir -p "\$3/bin"
  printf '#!/usr/bin/env bash\\nexit 0\\n' > "\$3/bin/python"
  printf '#!/usr/bin/env bash\\necho "pip \$*" >> "\$STUB_LOG"\\nexit 0\\n' > "\$3/bin/pip"
  chmod +x "\$3/bin/python" "\$3/bin/pip"
  exit 0
fi
exec "$REAL_PY" "\$@"
STUB
  cat > "$ws/bin/docker" <<'STUB'
#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
exit 0
STUB
  printf '#!/usr/bin/env bash\necho "apt-get $*" >> "$STUB_LOG"\nexit 0\n' > "$ws/bin/apt-get"
  for p in ffmpeg ffplay pipewire pipewire-pulse wireplumber wpctl pw-dump journalctl sleep; do
    printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/$p"
  done
  chmod +x "$ws/bin/"*
  echo "$ws"
}

# run_room <workspace> [VAR=val ...] ; echoes the exit code. Output in out.log, calls in stub.log.
# ROOM_SINK=keep leaves the sound output alone: test_room_headless.sh covers it.
run_room() {
  local ws="$1"; shift
  : > "$ws/stub.log"
  ( env ROOM_YES=1 ROOM_SPEECH=node ROOM_SINK=keep ROOM_APP_DIR="$ws/app" ROOM_SND_DIR="$ws/snd" ROOM_RUNTIME_ROOT="$ws/run" \
      ROOM_KIOSK_CONF="$ws/etc/kiosk.conf" HOME="$ws/home/$ROOM" STUB_HOME="$ws/home/$ROOM" ROOM_SETTLE_SECONDS=0 \
      STUB_LOG="$ws/stub.log" STUB_STATE="$ws/state" PATH="$ws/bin:$PATH" "$@" \
      sh "$SCRIPT" > "$ws/out.log" 2>&1 < /dev/null )
  echo $?
}

snapshot() { ( cd "$1" && find home app -type f | sort | while read -r f; do printf '%s %s\n' "$(cksum < "$f")" "$f"; done ); }

# settings_value FILE KEY: one value of settings.json.
settings_value() { "$REAL_PY" -c 'import json,sys; print(json.load(open(sys.argv[1])).get(sys.argv[2]))' "$1" "$2" 2>/dev/null | tr -d '\r'; }

echo "(1) a first run"
WS="$(make_workspace)"
HOME_DIR="$WS/home/$ROOM"
SETTINGS="$HOME_DIR/.config/statecraft-voice/settings.json"
DROPIN="$HOME_DIR/.config/systemd/user/statecraft-voice.service.d/statecraft-paired.conf"
ENV_BEFORE="$(cksum < "$WS/app/.env")"
rc=$(run_room "$WS")
assert_eq "the first run ends with exit 0" "$rc" "0"
assert_contains "the wake word requirements are installed" "$WS/stub.log" "pip install --no-cache-dir -q -r $WS/app/voice-assistant/requirements-satellite.txt"
assert_absent "requirements.txt is not installed" "$WS/stub.log" "-r $WS/app/voice-assistant/requirements.txt"
assert_absent "no docker call" "$WS/stub.log" "docker "
assert_eq ".env is not changed" "$(cksum < "$WS/app/.env")" "$ENV_BEFORE"
assert_eq "settings.json says satellite" "$(settings_value "$SETTINGS" mode)" "satellite"
assert_eq "settings.json names the node" "$(settings_value "$SETTINGS" api_url)" "$NODE/api/v1/assistant/voice"
assert_contains "the unit runs the loop as a satellite" "$DROPIN" "Environment=STATECRAFT_VOICE_MODE=satellite"
assert_contains "the unit starts only on a paired box" "$DROPIN" "ConditionPathExists=$HOME_DIR/.config/statecraft-voice/api_key"
assert_contains "the node is asked once with no key" "$NODE_STATE/calls" "/api/v1/assistant/satellite/hello auth=None"
assert_contains "the node is said to answer" "$WS/out.log" "The node answers its voice calls and asks for the key of a paired device."
assert_contains "no speech service is installed here" "$WS/out.log" "No speech service is installed on this box"
assert_contains "the model is the node's" "$WS/out.log" "the assistant model is the one set on the node"
assert_contains "the pairing step is listed" "$WS/out.log" "python -m statecraft_voice.pair"
assert_contains "the voice needs its own pairing" "$WS/out.log" "the voice needs its own pairing"
assert_absent "no address is built in" "$WS/out.log" "192.168."

echo "(2) a second run changes nothing"
before="$(snapshot "$WS")"
rc=$(run_room "$WS")
assert_eq "the second run ends with exit 0" "$rc" "0"
assert_eq "the same files" "$(snapshot "$WS")" "$before"
assert_absent "no pip on the second run" "$WS/stub.log" "pip install"
assert_absent "no restart on the second run" "$WS/stub.log" "systemctl --user restart"

echo "(3) other values of the settings stay"
# A paired box whose voice loop runs: a settings change starts the loop again.
printf 'cga_test_key\n' > "$HOME_DIR/.config/statecraft-voice/api_key"
echo statecraft-voice.service >> "$WS/state/active"
printf '{"mode": "full", "room": "Living room", "wake_cutoff": 0.7, "api_url": "http://old.example:8080/api/v1/assistant/voice"}\n' > "$SETTINGS"
rc=$(run_room "$WS")
assert_eq "the run ends with exit 0" "$rc" "0"
assert_eq "mode changes to satellite" "$(settings_value "$SETTINGS" mode)" "satellite"
assert_eq "api_url changes to the node" "$(settings_value "$SETTINGS" api_url)" "$NODE/api/v1/assistant/voice"
assert_eq "the room stays" "$(settings_value "$SETTINGS" room)" "Living room"
assert_eq "the wake cutoff stays" "$(settings_value "$SETTINGS" wake_cutoff)" "0.7"
assert_contains "the loop starts again because its settings changed" "$WS/stub.log" "systemctl --user restart statecraft-voice.service"

echo "(4) no node address"
WS4="$(make_workspace)"
rm -f "$WS4/etc/kiosk.conf"
rc=$(run_room "$WS4")
assert_eq "exit 2" "$rc" "2"
assert_contains "the reason is said" "$WS4/out.log" "reads the node address from $WS4/etc/kiosk.conf, and that file is absent"
assert_absent "nothing is changed" "$WS4/stub.log" "loginctl"
printf 'KIOSK_USER=%s\n' "$ROOM" > "$WS4/etc/kiosk.conf"
rc=$(run_room "$WS4")
assert_eq "a settings file with no NODE_URL: exit 2" "$rc" "2"
assert_contains "the reason is said" "$WS4/out.log" "NODE_URL is not set in $WS4/etc/kiosk.conf"

echo "(5) a bad address"
WS5="$(make_workspace)"
printf 'NODE_URL=%s/pair\n' "$NODE" > "$WS5/etc/kiosk.conf"
rc=$(run_room "$WS5")
assert_eq "exit 2" "$rc" "2"
assert_contains "the reason is said" "$WS5/out.log" "with no path"
rc=$(run_room "$WS5" ROOM_SPEECH=cloud)
assert_eq "an unknown ROOM_SPEECH: exit 2" "$rc" "2"
assert_contains "the reason is said" "$WS5/out.log" "ROOM_SPEECH must be box or node"

echo "(6) ROOM_NODE_URL takes the place of NODE_URL"
WS6="$(make_workspace)"
rm -f "$WS6/etc/kiosk.conf"
rc=$(run_room "$WS6" ROOM_NODE_URL="$NODE/")
assert_eq "exit 0" "$rc" "0"
assert_eq "settings.json names the node, with no double slash" "$(settings_value "$WS6/home/$ROOM/.config/statecraft-voice/settings.json" api_url)" "$NODE/api/v1/assistant/voice"

echo "(7) the node does not answer"
WS7="$(make_workspace)"
# A port of this machine where nothing listens: a second server is started and stopped to find one.
DEAD_PORT=$("$REAL_PY" -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()' | tr -d '\r')
rc=$(run_room "$WS7" ROOM_NODE_URL="http://127.0.0.1:$DEAD_PORT")
assert_eq "exit 1" "$rc" "1"
assert_contains "said in plain words" "$WS7/out.log" "the node at http://127.0.0.1:$DEAD_PORT did not answer"
assert_contains "the settings are still written" "$WS7/home/$ROOM/.config/statecraft-voice/settings.json" "\"mode\": \"satellite\""

echo "(8) a node with no voice calls"
WS8="$(make_workspace)"
echo 404 > "$NODE_STATE/status"
rc=$(run_room "$WS8")
echo 401 > "$NODE_STATE/status"
assert_eq "exit 1" "$rc" "1"
assert_contains "said in plain words" "$WS8/out.log" "has no voice calls for a small box (answer 404). Update the node."

echo "(9) box mode keeps the speech services"
WS9="$(make_workspace)"
rc=$(run_room "$WS9" ROOM_SPEECH=box)
assert_contains "the full requirements are installed" "$WS9/stub.log" "pip install --no-cache-dir -q -r $WS9/app/voice-assistant/requirements.txt"
assert_contains "the speech services are started" "$WS9/stub.log" "docker compose up -d"
assert_contains "the unit runs the loop in full mode" "$WS9/home/$ROOM/.config/systemd/user/statecraft-voice.service.d/statecraft-paired.conf" "Environment=STATECRAFT_VOICE_MODE=full"
[[ -f "$WS9/home/$ROOM/.config/statecraft-voice/settings.json" ]] && fail "box mode writes no settings.json" || pass "box mode writes no settings.json"

# ---------------------------------------------------------------- the room proof on a satellite box
PROOF="$REPO/scripts/ops/room_proof.sh"
KEY="cga_test_satellite_key_0123456789"

echo "(10) the lines of a satellite turn"
J10="$(mktemp -d)"
cat > "$J10/turn.txt" <<'TXT'
2026-12-17T10:00:01.200000+0000 discovery python[811]: wake word heard (hey_jarvis)
2026-12-17T10:00:01.650000+0000 discovery python[811]: record: speech above 300, quiet below 210 (noise floor 15)
2026-12-17T10:00:05.000000+0000 discovery python[811]: speech to text finished 0.0 s after you stopped
2026-12-17T10:00:08.200000+0000 discovery python[811]: satellite turn took 3.2 s
2026-12-17T10:00:08.210000+0000 discovery python[811]: transcript: what time is it
2026-12-17T10:00:09.010000+0000 discovery python[811]: answer sent to the speaker: 5 words
TXT
out=$(sh "$PROOF" --file "$J10/turn.txt" --played '2026-12-17 10:00:00.000'); rc=$?
printf '%s\n' "$out" > "$J10/out.txt"
assert_eq "a satellite turn passes: exit 0" "$rc" "0"
assert_eq "it prints PASS last" "$(tail -n 1 "$J10/out.txt")" "PASS"
assert_contains "the counts" "$J10/out.txt" "1 wake word, 1 transcript, 1 spoken answer lines."
assert_contains "the node's call is named" "$J10/out.txt" "speech to text and answer on the node: 3.2 s"
assert_contains "the answer of the node to speech" "$J10/out.txt" "answer of the node to speech: 0.80 s"
assert_contains "play to spoken answer" "$J10/out.txt" "play to spoken answer: 9.01 s"
assert_absent "the local recording line is not called speech to text" "$J10/out.txt" "speech to text: 0.0 s"
assert_absent "no words of the request" "$J10/out.txt" "what time"
assert_absent "no brain is named when the line names none" "$J10/out.txt" "answered by"

echo "(10b) the brain that answered"
sed 's/satellite turn took 3.2 s$/satellite turn took 3.2 s, answered by program/' "$J10/turn.txt" > "$J10/turn_by.txt"
out=$(sh "$PROOF" --file "$J10/turn_by.txt" --played '2026-12-17 10:00:00.000'); rc=$?
printf '%s\n' "$out" > "$J10/out_by.txt"
assert_eq "a satellite turn with the brain passes: exit 0" "$rc" "0"
assert_eq "it prints PASS last" "$(tail -n 1 "$J10/out_by.txt")" "PASS"
assert_contains "the node's call keeps its time" "$J10/out_by.txt" "speech to text and answer on the node: 3.2 s"
assert_contains "the brain is printed" "$J10/out_by.txt" "answered by: program"
assert_absent "no words of the request" "$J10/out_by.txt" "what time"
cat > "$J10/full.txt" <<'TXT'
2026-12-17T10:00:01.200000+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-17T10:00:03.210000+0000 voyager python[811]: transcript: what time is it
2026-12-17T10:00:04.000000+0000 voyager python[811]: route: model, 5 words
2026-12-17T10:00:04.010000+0000 voyager python[811]: route took 0.8 s, answered by node
2026-12-17T10:00:05.010000+0000 voyager python[811]: answer sent to the speaker: 5 words
TXT
out=$(sh "$PROOF" --file "$J10/full.txt" --since '2026-12-17 10:00:00'); rc=$?
printf '%s\n' "$out" > "$J10/out_full.txt"
assert_eq "a full box turn with the brain passes: exit 0" "$rc" "0"
assert_contains "the brain of a full box is printed" "$J10/out_full.txt" "answered by: node"
assert_absent "no words of the request on a full box" "$J10/out_full.txt" "what time"

# make_feed_ws: a box that runs the voice loop in satellite mode, with the PipeWire stubs of
# test_room_headless.sh (15). The venv python is the python3 of this machine, and the code folder is
# this repository, so the real statecraft_voice package makes the call to the fake node.
make_feed_ws() {
  local ws; ws="$(make_workspace)"
  local B="$ws/bin" ST="$ws/state"
  mkdir -p "$ws/cgroup/user.slice/test/statecraft-voice.service" "$ws/venv/bin" "$ws/home/$ROOM/.config/statecraft-voice"
  printf '811\n812\n' > "$ws/cgroup/user.slice/test/statecraft-voice.service/cgroup.procs"
  printf '%s\n' "$KEY" > "$ws/home/$ROOM/.config/statecraft-voice/api_key"
  printf '{"mode": "satellite", "api_url": "%s/api/v1/assistant/voice"}\n' "$NODE" > "$ws/home/$ROOM/.config/statecraft-voice/settings.json"
  # Python on Windows (Git Bash) reads the home folder from USERPROFILE, not HOME: the settings folder is
  # named there by STATECRAFT_VOICE_DIR, in the form Windows reads. On Linux HOME is enough.
  printf '#!/usr/bin/env bash\ncommand -v cygpath >/dev/null 2>&1 && export STATECRAFT_VOICE_DIR="$(cygpath -m "$HOME/.config/statecraft-voice")"\nexec "%s" "$@"\n' "$REAL_PY" > "$ws/venv/bin/python"
  cat > "$B/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
case "$*" in
  "--user is-active --quiet statecraft-voice.service") exit 0;;
  "--user show -p ControlGroup --value statecraft-voice.service") echo /user.slice/test/statecraft-voice.service;;
  "--user show -p Environment --value statecraft-voice.service") cat "$STUB_STATE/unit_env" 2>/dev/null;;
esac
exit 0
STUB
  cat > "$B/pw-dump" <<'STUB'
#!/usr/bin/env bash
links='{"id": 80, "type": "PipeWire:Interface:Link", "info": {"output-node-id": 50, "output-port-id": 51, "input-node-id": 70, "input-port-id": 71}}'
while read -r o i; do links="$links, {\"id\": 99, \"type\": \"PipeWire:Interface:Link\", \"info\": {\"output-node-id\": 90, \"output-port-id\": $o, \"input-node-id\": 70, \"input-port-id\": $i}}"; done < <(cat "$STUB_STATE/links" 2>/dev/null)
sink=""
if [[ -s "$STUB_STATE/sink_name" ]]; then
  n=$(cat "$STUB_STATE/sink_name")
  sink=", {\"id\": 90, \"type\": \"PipeWire:Interface:Node\", \"info\": {\"props\": {\"media.class\": \"Audio/Sink\", \"node.name\": \"$n\"}}},
 {\"id\": 91, \"type\": \"PipeWire:Interface:Port\", \"info\": {\"props\": {\"node.id\": 90, \"port.direction\": \"out\", \"port.monitor\": true, \"port.name\": \"monitor_MONO\", \"audio.channel\": \"MONO\"}}}"
fi
cat <<JSON
[
 {"id": 70, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Stream/Input/Audio", "node.name": "ffmpeg", "application.process.id": 812}}},
 {"id": 71, "type": "PipeWire:Interface:Port", "info": {"props": {"node.id": 70, "port.direction": "in", "audio.channel": "MONO"}}},
 $links $sink
]
JSON
STUB
  cat > "$B/pw-cli" <<'STUB'
#!/usr/bin/env bash
echo "pw-cli $*" >> "$STUB_LOG"
case "$1" in
  create-node) [[ "$*" =~ node\.name=([^ ]+) ]] && echo "${BASH_REMATCH[1]}" > "$STUB_STATE/sink_name";;
  destroy) : > "$STUB_STATE/sink_name"; : > "$STUB_STATE/links";;
esac
exit 0
STUB
  cat > "$B/pw-link" <<'STUB'
#!/usr/bin/env bash
echo "pw-link $*" >> "$STUB_LOG"
echo "$1 $2" >> "$STUB_STATE/links"
STUB
  cat > "$B/pw-play" <<'STUB'
#!/usr/bin/env bash
echo "pw-play $*" >> "$STUB_LOG"
[[ -s "${!#}" ]] || exit 1
head -c 4 "${!#}" > "$STUB_STATE/played_head"
date +%s.%N > "$STUB_STATE/played_epoch"
STUB
  # journalctl: the lines of one satellite turn after the play. "--user" finds no journal files, as on
  # Discovery (journal in memory only); the system journal holds the lines.
  cat > "$B/journalctl" <<'STUB'
#!/usr/bin/env bash
echo "journalctl $*" >> "$STUB_LOG"
if [[ " $* " == *" --user "* ]]; then echo "No journal files were found." >&2; exit 0; fi
if [[ -e "$STUB_STATE/journal_sudo_only" && "${SUDO_RAN:-}" != 1 ]]; then echo "No journal files were found." >&2; exit 0; fi
[[ -e "$STUB_STATE/journal_empty" ]] && exit 0
[[ -s "$STUB_STATE/played_epoch" ]] || exit 0
p=$(cat "$STUB_STATE/played_epoch")
at() { date -d "@$(awk -v p="$p" -v d="$1" 'BEGIN { printf "%.6f", p + d }')" '+%Y-%m-%dT%H:%M:%S.%6N%z'; }
echo "$(at 1.20) box python[812]: wake word heard (hey_jarvis)"
echo "$(at 1.65) box python[812]: record: speech above 300, quiet below 210 (noise floor 15)"
echo "$(at 5.00) box python[812]: speech to text finished 0.0 s after you stopped"
echo "$(at 7.50) box python[812]: satellite turn took 2.5 s"
echo "$(at 7.51) box python[812]: transcript: what time is it"
echo "$(at 8.11) box python[812]: answer sent to the speaker: 5 words"
STUB
  cat > "$B/sudo" <<'STUB'
#!/usr/bin/env bash
echo "sudo $*" >> "$STUB_LOG"
[[ "$1" == "-n" ]] && shift
SUDO_RAN=1 exec "$@"
STUB
  chmod +x "$B"/* "$ws/venv/bin/python"
  echo "$ws"
}

# run_feed <workspace> ; echoes the exit code. Output in feed.txt, calls in stub.log.
run_feed() {
  local ws="$1"
  : > "$ws/stub.log"; : > "$NODE_STATE/calls"
  ( env PATH="$ws/bin:$PATH" STUB_LOG="$ws/stub.log" STUB_STATE="$ws/state" STUB_HOME="$ws/home/$ROOM" HOME="$ws/home/$ROOM" \
      ROOM_RUNTIME_ROOT="$ws/run" ROOM_CGROUP_ROOT="$ws/cgroup" ROOM_VENV="$ws/venv" ROOM_APP_DIR="$REPO" ROOM_PROOF_WAIT_SECONDS=5 \
      sh "$PROOF" --feed > "$ws/feed.txt" 2>&1 < /dev/null )
  echo $?
}

echo "(11) --feed on a satellite box: the node makes the phrase"
WS11="$(make_feed_ws)"
rc=$(run_feed "$WS11")
assert_eq "the feed proof passes: exit 0" "$rc" "0"
assert_eq "it prints PASS last" "$(tail -n 1 "$WS11/feed.txt" | tr -d '\r')" "PASS"
assert_contains "the node made the wake phrase" "$NODE_STATE/calls" "POST /api/v1/assistant/satellite/speak text=Hey Jarvis auth=Bearer $KEY"
assert_contains "the node made the request" "$NODE_STATE/calls" "POST /api/v1/assistant/satellite/speak text=What time is it auth=Bearer $KEY"
assert_contains "it says the node made it" "$WS11/feed.txt" "The phrase was made by the node at $NODE, as this box is a voice satellite."
assert_absent "the piper of the box is not used" "$WS11/feed.txt" "piper"
assert_contains "the phrase is long enough" "$WS11/feed.txt" "The phrase is 3.00 s long."
assert_eq "a WAV file is played" "$(cat "$WS11/state/played_head" 2>/dev/null)" "RIFF"
assert_contains "the phrase is played to the null output" "$WS11/stub.log" "pw-play --target statecraft-proof-feed-"
assert_contains "the node's call is timed" "$WS11/feed.txt" "speech to text and answer on the node: 2.5 s"
assert_contains "the answer of the node to speech" "$WS11/feed.txt" "answer of the node to speech: 0.60 s"
assert_contains "the system journal is read by the user unit" "$WS11/stub.log" "journalctl _SYSTEMD_USER_UNIT=statecraft-voice.service _UID=$ROOM_UID"
assert_absent "the key is never printed" "$WS11/feed.txt" "$KEY"
assert_absent "no words of the request in the result" "$WS11/feed.txt" "what time"

echo "(12) --feed: the unit sets satellite mode, settings.json says full"
WS12="$(make_feed_ws)"
printf '{"mode": "full", "api_url": "%s/api/v1/assistant/voice"}\n' "$NODE" > "$WS12/home/$ROOM/.config/statecraft-voice/settings.json"
echo "STATECRAFT_VOICE_MODE=satellite OTHER=1" > "$WS12/state/unit_env"
rc=$(run_feed "$WS12")
assert_eq "exit 0" "$rc" "0"
assert_contains "the node made the phrase" "$WS12/feed.txt" "The phrase was made by the node at $NODE"

echo "(13) --feed: the node refuses the key"
WS13="$(make_feed_ws)"
echo 401 > "$NODE_STATE/speak_status"
rc=$(run_feed "$WS13")
rm -f "$NODE_STATE/speak_status"
assert_eq "exit 1" "$rc" "1"
assert_contains "the reason is said" "$WS13/feed.txt" "the node refused to make the phrase (answer 401). Is this box still paired with Voice?"
assert_contains "the step is named" "$WS13/feed.txt" "the node did not make the phrase"
assert_absent "the key is never printed" "$WS13/feed.txt" "$KEY"
assert_absent "nothing is played" "$WS13/stub.log" "pw-play"

echo "(14) the journal of a box with the journal in memory only"
WS14="$(make_feed_ws)"
: > "$WS14/state/journal_sudo_only"
rc=$(run_feed "$WS14")
assert_eq "the lines are read through sudo -n: exit 0" "$rc" "0"
assert_contains "sudo -n reads the system journal" "$WS14/stub.log" "sudo -n journalctl _SYSTEMD_USER_UNIT=statecraft-voice.service _UID=$ROOM_UID"
rm -f "$WS14/state/journal_sudo_only"; : > "$WS14/state/journal_empty"
rc=$(run_feed "$WS14")
assert_eq "no line anywhere: exit 1" "$rc" "1"
assert_contains "it says where it looked" "$WS14/feed.txt" "no line of statecraft-voice.service since"
assert_contains "it says how to read it" "$WS14/feed.txt" "Run with sudo: sudo sh"
assert_contains "the FAIL line" "$WS14/feed.txt" "FAIL: no wake word; no transcript; no spoken answer"

rm -rf "$J10" "$WS11" "$WS12" "$WS13" "$WS14"
rm -rf "$WS" "$WS4" "$WS5" "$WS6" "$WS7" "$WS8" "$WS9"
echo
if [[ "$FAILS" -gt 0 ]]; then echo "$FAILS FAILED"; exit 1; fi
echo "ALL PASSED"
exit 0
