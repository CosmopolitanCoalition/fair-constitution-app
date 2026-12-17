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
import os, sys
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

rm -rf "$WS" "$WS4" "$WS5" "$WS6" "$WS7" "$WS8" "$WS9"
echo
if [[ "$FAILS" -gt 0 ]]; then echo "$FAILS FAILED"; exit 1; fi
echo "ALL PASSED"
exit 0
