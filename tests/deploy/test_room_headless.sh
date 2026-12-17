#!/usr/bin/env bash
#
# test_room_headless.sh - the room voice on a box with no desktop (W-0797).
#
# Runs the REAL scripts/install/room-headless.sh, scripts/ops/room_proof.sh and
# scripts/ops/room_capture.sh in temp folders with every outside program stubbed on PATH:
# systemctl, loginctl, sudo, id, getent, python3 (and the pip of the venv it makes), docker,
# apt-get, the sound programs and grim. The stubs log each call and keep their state in files.
# No systemd, no Docker, no sound card, no screen and no network is used.
#
#   (1) a first run        linger is asked for the room account; the sound units and both user
#                          units are turned on; the units hold the real home and code paths;
#                          the venv is made; COMPOSE_FILE gets the voice file; the speech services
#                          start; the model line says "by phrase only"; exit 0.
#   (2) a second run       changes nothing: same files, no enable, no linger, no pip, no up -d.
#   (3) no microphone      it is reported in plain words and the exit code is not zero.
#   (4) a model is set     one plain line says so; the key is never printed.
#   (5) the screen account a screen of another account is reported (two sound sessions).
#   (6) room_proof.sh      a sample journal: PASS with one of each after the start time; FAIL when
#                          one is absent, when the lines are before the start time, or out of order.
#   (7) room_capture.sh    grim absent: says so and how to install it, exit 3. grim present: runs
#                          in the session found at run time and prints the path of the PNG.
#   (8) the package lock   another package program holds the lock (Voyager 2026-12-16): apt-get is
#                          told to wait (DPkg::Lock::Timeout, ROOM_APT_LOCK_SECONDS), and when it
#                          still fails the real words of apt-get are printed with the reason.
#   (9) another apt error  the real words of apt-get are printed; the lock is not blamed.
#   (10) no terminal       with no terminal and no ROOM_YES the answer is no, said in plain words,
#                          and no "/dev/tty: No such device or address" line is printed.
#
# Run from the repo:  bash tests/deploy/test_room_headless.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
SCRIPT="$REPO/scripts/install/room-headless.sh"
PROOF="$REPO/scripts/ops/room_proof.sh"
CAPTURE="$REPO/scripts/ops/room_capture.sh"
for f in "$SCRIPT" "$PROOF" "$CAPTURE"; do [[ -f "$f" ]] || { echo "FATAL: $f not found" >&2; exit 2; }; done

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }
assert_ne()       { [[ "$2" != "$3" ]] && pass "$1" || fail "$1 (got '$2', want anything else)"; }

ROOM=roomtester
ROOM_UID=1000

# make_workspace: a code folder, a home folder, a sound device folder, a session folder and the stubs.
make_workspace() {
  local ws; ws="$(mktemp -d)"
  mkdir -p "$ws/app/voice-assistant" "$ws/app/device-control" "$ws/home/$ROOM" "$ws/bin" "$ws/state" \
    "$ws/snd" "$ws/run/$ROOM_UID" "$ws/etc"
  cp "$REPO/voice-assistant/requirements.txt" "$ws/app/voice-assistant/requirements.txt"
  cp "$REPO/voice-assistant/statecraft-voice.service" "$ws/app/voice-assistant/statecraft-voice.service"
  cp "$REPO/device-control/statecraft-device.service" "$ws/app/device-control/statecraft-device.service"
  printf 'APP_KEY=base64:test\nASSISTANT_ENDPOINT=\nASSISTANT_MODEL=\nASSISTANT_API_KEY=\n' > "$ws/app/.env"
  : > "$ws/snd/pcmC1D0c"   # a microphone
  : > "$ws/snd/pcmC0D3p"   # a speaker (the TV)
  : > "$ws/snd/controlC0"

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
case "$*" in
  "--user is-enabled "*) if grep -Fxq "$unit" "$STUB_STATE/enabled" 2>/dev/null; then echo enabled; exit 0; fi; echo disabled; exit 1;;
  "--user is-active "*)  grep -Fxq "$unit" "$STUB_STATE/active" 2>/dev/null; exit $?;;
  "--user enable --now "*) echo "$unit" >> "$STUB_STATE/enabled"; echo "$unit" >> "$STUB_STATE/active";;
  "--user enable "*)       echo "$unit" >> "$STUB_STATE/enabled";;
esac
exit 0
STUB
  # python3 -m venv DIR makes DIR/bin/python and DIR/bin/pip (which logs its call).
  cat > "$ws/bin/python3" <<'STUB'
#!/usr/bin/env bash
echo "python3 $*" >> "$STUB_LOG"
if [[ "$1" == "-m" && "$2" == "venv" ]]; then
  mkdir -p "$3/bin"
  printf '#!/usr/bin/env bash\nexit 0\n' > "$3/bin/python"
  printf '#!/usr/bin/env bash\necho "pip $*" >> "$STUB_LOG"\nexit 0\n' > "$3/bin/pip"
  chmod +x "$3/bin/python" "$3/bin/pip"
fi
exit 0
STUB
  cat > "$ws/bin/docker" <<'STUB'
#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
case "$*" in
  "compose ps --services --status running") cat "$STUB_STATE/running" 2>/dev/null;;
  "compose up -d "*) shift 3; printf '%s\n' "$@" >> "$STUB_STATE/running";;
esac
exit 0
STUB
  printf '#!/usr/bin/env bash\necho "apt-get $*" >> "$STUB_LOG"\nexit 0\n' > "$ws/bin/apt-get"
  for p in ffmpeg ffplay pipewire pipewire-pulse wireplumber sleep; do
    printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/$p"
  done
  chmod +x "$ws/bin/"*
  echo "$ws"
}

# run_room <workspace> [VAR=val ...] ; echoes the exit code. Output in out.log, calls in stub.log.
run_room() {
  local ws="$1"; shift
  : > "$ws/stub.log"
  ( env ROOM_YES=1 ROOM_APP_DIR="$ws/app" ROOM_SND_DIR="$ws/snd" ROOM_RUNTIME_ROOT="$ws/run" \
      ROOM_KIOSK_CONF="$ws/etc/kiosk.conf" HOME="$ws/home/$ROOM" STUB_HOME="$ws/home/$ROOM" \
      STUB_LOG="$ws/stub.log" STUB_STATE="$ws/state" PATH="$ws/bin:$PATH" "$@" \
      sh "$SCRIPT" > "$ws/out.log" 2>&1 < /dev/null )
  echo $?
}

snapshot() {
  local ws="$1"
  ( cd "$ws" && find home app -type f | sort | while read -r f; do printf '%s %s\n' "$(cksum < "$f")" "$f"; done )
}

echo "(1) a first run"
WS="$(make_workspace)"
HOME_DIR="$WS/home/$ROOM"
UNITS="$HOME_DIR/.config/systemd/user"
rc=$(run_room "$WS")
assert_eq "the first run ends with exit 0" "$rc" "0"
assert_contains "linger is asked for the room account" "$WS/stub.log" "loginctl enable-linger $ROOM"
assert_contains "PipeWire is turned on as a user unit"  "$WS/stub.log" "systemctl --user enable --now pipewire.socket"
assert_contains "pipewire-pulse is turned on"           "$WS/stub.log" "systemctl --user enable --now pipewire-pulse.socket"
assert_contains "WirePlumber is turned on"              "$WS/stub.log" "systemctl --user enable --now wireplumber.service"
assert_contains "the venv is made in the real home"     "$WS/stub.log" "python3 -m venv $HOME_DIR/statecraft-voice/venv"
assert_contains "the requirements are installed"        "$WS/stub.log" "pip install --no-cache-dir -q -r $WS/app/voice-assistant/requirements.txt"
assert_contains "the voice unit runs the real venv"     "$UNITS/statecraft-voice.service" "ExecStart=$HOME_DIR/statecraft-voice/venv/bin/python -u -m statecraft_voice"
assert_contains "the voice unit runs in the code folder" "$UNITS/statecraft-voice.service" "WorkingDirectory=$WS/app/voice-assistant"
assert_contains "the device unit runs the real code"    "$UNITS/statecraft-device.service" "$WS/app/device-control/device_control.py"
assert_absent   "no unit keeps a %h path (voice)"       "$UNITS/statecraft-voice.service" "%h"
assert_absent   "no unit keeps a %h path (device)"      "$UNITS/statecraft-device.service" "%h"
assert_contains "the device control is turned on"       "$WS/stub.log" "systemctl --user enable --now statecraft-device.service"
assert_contains "an unpaired voice is turned on for the next start" "$WS/stub.log" "systemctl --user enable statecraft-voice.service"
assert_contains "the pairing step is printed"           "$WS/out.log" "python -m statecraft_voice.pair"
assert_contains "COMPOSE_FILE gets the voice file"      "$WS/app/.env" "COMPOSE_FILE=docker-compose.yml:docker-compose.voice-assistant.yml"
assert_contains "the speech services start"             "$WS/stub.log" "docker compose up -d whisper whisper-live piper"
assert_contains "no model: by phrase only, in one line" "$WS/out.log" "With no model in either place, the assistant answers by phrase only."
assert_contains "it says the check cannot see a model saved in the app" "$WS/out.log" "This check cannot see a model saved on the node settings page."
assert_contains "each step shows its time"              "$WS/out.log" "s] 1. Programs"
assert_absent   "nothing is installed when all is there" "$WS/stub.log" "apt-get"

echo "(2) a second run changes nothing"
before="$(snapshot "$WS")"
rc=$(run_room "$WS")
after="$(snapshot "$WS")"
assert_eq "the second run ends with exit 0" "$rc" "0"
assert_eq "no file changed" "$after" "$before"
assert_absent "linger is not asked again"     "$WS/stub.log" "enable-linger"
assert_absent "no unit is enabled again"      "$WS/stub.log" " enable "
assert_absent "no daemon-reload"              "$WS/stub.log" "daemon-reload"
assert_absent "the venv is not made again"    "$WS/stub.log" "-m venv"
assert_absent "pip does not run again"        "$WS/stub.log" "pip install"
assert_absent "the services are not started again" "$WS/stub.log" "up -d"
assert_contains "the run says the units are current" "$WS/out.log" "statecraft-voice.service is up to date."

echo "(3) no microphone"
WS3="$(make_workspace)"
rm -f "$WS3/snd/pcmC1D0c"
rc=$(run_room "$WS3")
assert_ne "the exit code is not zero" "$rc" "0"
assert_contains "the missing microphone is said" "$WS3/out.log" "no microphone found in $WS3/snd"
assert_contains "it is in the list of what was not done" "$WS3/out.log" "Could not do:"

echo "(4) a model is set"
WS4="$(make_workspace)"
FAKE_KEY="test-only-value-not-a-key-$$"
printf 'ASSISTANT_ENDPOINT=http://127.0.0.1:11434/v1\nASSISTANT_MODEL=small-test\nASSISTANT_API_KEY=%s\n' "$FAKE_KEY" > "$WS4/app/.env"
rc=$(run_room "$WS4")
assert_eq "the run ends with exit 0" "$rc" "0"
assert_contains "a plain line says a model is set" "$WS4/out.log" "A model is set in .env, so the assistant answers with it."
assert_absent   "the key is never printed" "$WS4/out.log" "$FAKE_KEY"
assert_absent   "the key is never in a call" "$WS4/stub.log" "$FAKE_KEY"
assert_contains "the key stays where it was" "$WS4/app/.env" "ASSISTANT_API_KEY=$FAKE_KEY"
printf 'ASSISTANT_ENDPOINT=http://127.0.0.1:11434/v1\nASSISTANT_MODEL=small-test\nASSISTANT_API_KEY=\n' > "$WS4/app/.env"
rc=$(run_room "$WS4")
assert_contains "a model with no key (a local model server) is a model" "$WS4/out.log" "A model is set in .env, so the assistant answers with it."

echo "(4b) a named microphone with no capture device (Bluetooth or network)"
WS4B="$(make_workspace)"
rm -f "$WS4B/snd/pcmC1D0c"
cat > "$WS4B/bin/pactl" <<'STUB'
#!/usr/bin/env bash
[[ "$*" == "list short sources" ]] && printf '1\tbluez_input.test_headset\tPipeWire\ts16le 1ch 16000Hz\tSUSPENDED\n'
exit 0
STUB
chmod +x "$WS4B/bin/pactl"
rc=$(run_room "$WS4B" ROOM_MIC=bluez_input.test_headset)
assert_eq "the named microphone is enough: exit 0" "$rc" "0"
assert_contains "it says the microphone is there" "$WS4B/out.log" "The microphone bluez_input.test_headset is there."
assert_absent   "it does not say no microphone" "$WS4B/out.log" "no microphone found"
rc=$(run_room "$WS4B" ROOM_MIC=no_such_source)
assert_ne "a named microphone that is absent: exit not zero" "$rc" "0"
assert_contains "it names the absent microphone" "$WS4B/out.log" "the microphone no_such_source is not in the sound session"

echo "(5) the screen account"
WS5="$(make_workspace)"
printf 'NODE_URL=http://192.0.2.10:8080\nKIOSK_USER=statecraft-kiosk\n' > "$WS5/etc/kiosk.conf"
rc=$(run_room "$WS5")
assert_ne "a screen of another account is not done" "$rc" "0"
assert_contains "it says how to share one session" "$WS5/out.log" "Set KIOSK_USER=$ROOM"
printf 'NODE_URL=http://192.0.2.10:8080\nKIOSK_USER=%s\n' "$ROOM" > "$WS5/etc/kiosk.conf"
rc=$(run_room "$WS5")
assert_eq "a screen of the room account passes" "$rc" "0"
assert_contains "it says one sound session" "$WS5/out.log" "share one sound session"

echo "(6) room_proof.sh"
J="$(mktemp -d)"
cat > "$J/good.txt" <<'TXT'
-- Journal begins at Wed 2026-12-16 09:00:00 UTC. --
2026-12-16T09:59:58+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-16T10:00:02+0000 voyager python[811]: statecraft voice loop starting (wake words hey_jarvis, cutoff 0.80, microphone default)
2026-12-16T10:00:09+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-16T10:00:09+0000 voyager python[811]: record: speech above 300, quiet below 210 (noise floor 15)
2026-12-16T10:00:12+0000 voyager python[811]: transcript: what is on my calendar today
2026-12-16T10:00:13+0000 voyager python[811]: route: chat, 12 words
2026-12-16T10:00:13+0000 voyager python[811]: answer sent to the speaker: 12 words
TXT
out=$(sh "$PROOF" --file "$J/good.txt" --since '2026-12-16 10:00:00'); rc=$?
assert_eq "one of each after the start: exit 0" "$rc" "0"
assert_eq "it prints PASS last" "$(printf '%s\n' "$out" | tail -n 1)" "PASS"
assert_contains "it prints the counts" <(printf '%s\n' "$out") "1 wake word, 1 transcript, 1 spoken answer lines"
printf '%s\n' "$out" > "$J/out.txt"
assert_absent "it prints no words of the request" "$J/out.txt" "calendar"
out=$(sh "$PROOF" --file "$J/good.txt" --since '2026-12-16T10:00'); rc=$?
assert_eq "a T and no seconds are taken" "$rc" "0"
grep -v "answer sent" "$J/good.txt" > "$J/noanswer.txt"
out=$(sh "$PROOF" --file "$J/noanswer.txt" --since '2026-12-16 10:00:00'); rc=$?
assert_eq "no spoken answer: exit 1" "$rc" "1"
assert_eq "it says what is absent" "$(printf '%s\n' "$out" | tail -n 1)" "FAIL: no spoken answer"
out=$(sh "$PROOF" --file "$J/good.txt" --since '2026-12-16 10:00:10'); rc=$?
assert_eq "a wake word before the start does not count" "$rc" "1"
assert_eq "it says no wake word" "$(printf '%s\n' "$out" | tail -n 1)" "FAIL: no wake word"
cat > "$J/order.txt" <<'TXT'
2026-12-16T10:00:09+0000 voyager python[811]: answer sent to the speaker: 3 words
2026-12-16T10:00:10+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-16T10:00:12+0000 voyager python[811]: transcript: hello
TXT
out=$(sh "$PROOF" --file "$J/order.txt" --since '2026-12-16 10:00:00'); rc=$?
assert_eq "lines out of order: exit 1" "$rc" "1"
cat > "$J/late.txt" <<'TXT'
2026-12-16T10:00:01+0000 voyager python[811]: answer sent to the speaker: 3 words
2026-12-16T10:00:05+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-16T10:00:07+0000 voyager python[811]: transcript: hello
2026-12-16T10:00:08+0000 voyager python[811]: answer sent to the speaker: 2 words
TXT
out=$(sh "$PROOF" --file "$J/late.txt" --since '2026-12-16 10:00:00'); rc=$?
assert_eq "an earlier answer before a full sequence: exit 0" "$rc" "0"
assert_eq "it prints PASS" "$(printf '%s\n' "$out" | tail -n 1)" "PASS"
out=$(sh "$PROOF" --file "$J/good.txt" --since 'yesterday' 2>&1); rc=$?
assert_eq "a start time it cannot read: exit 2" "$rc" "2"

echo "(7) room_capture.sh"
WS7="$(make_workspace)"
mkdir -p "$WS7/nogrim"
for p in id sudo; do cp "$WS7/bin/$p" "$WS7/nogrim/$p"; done
out=$(env PATH="$WS7/nogrim:/usr/bin:/bin" STUB_LOG="$WS7/stub.log" sh "$CAPTURE" 2>&1); rc=$?
assert_eq "grim absent: exit 3" "$rc" "3"
printf '%s\n' "$out" > "$WS7/cap.txt"
assert_contains "it says grim is absent" "$WS7/cap.txt" "grim is not installed"
assert_contains "it says how to install it" "$WS7/cap.txt" "sudo apt install grim"
cat > "$WS7/bin/grim" <<'STUB'
#!/usr/bin/env bash
echo "grim $* XDG_RUNTIME_DIR=$XDG_RUNTIME_DIR WAYLAND_DISPLAY=$WAYLAND_DISPLAY" >> "$STUB_LOG"
printf '\211PNG\r\n\032\nfake'
STUB
chmod +x "$WS7/bin/grim"
: > "$WS7/run/$ROOM_UID/wayland-0.lock"
: > "$WS7/run/$ROOM_UID/wayland-0"
: > "$WS7/stub.log"
printf 'KIOSK_USER=%s\n' "$ROOM" > "$WS7/etc/kiosk.conf"
out=$(env PATH="$WS7/bin:$PATH" STUB_LOG="$WS7/stub.log" KIOSK_CONF="$WS7/etc/kiosk.conf" ROOM_RUNTIME_ROOT="$WS7/run" \
      ROOM_CAPTURE_DIR="$WS7" sh "$CAPTURE"); rc=$?
assert_eq "grim present: exit 0" "$rc" "0"
case "$out" in "$WS7"/room-capture-*.png) pass "it prints the path of the PNG";; *) fail "it prints the path of the PNG (got '$out')";; esac
[[ -s "$out" ]] && pass "the PNG is written" || fail "the PNG is written ($out)"
assert_contains "grim runs in the session found at run time" "$WS7/stub.log" "XDG_RUNTIME_DIR=$WS7/run/$ROOM_UID WAYLAND_DISPLAY=wayland-0"
rm -f "$WS7/run/$ROOM_UID/wayland-0" "$WS7/run/$ROOM_UID/wayland-0.lock"
out=$(env PATH="$WS7/bin:$PATH" STUB_LOG="$WS7/stub.log" KIOSK_CONF="$WS7/etc/kiosk.conf" ROOM_RUNTIME_ROOT="$WS7/run" \
      ROOM_CAPTURE_DIR="$WS7" sh "$CAPTURE" 2>&1); rc=$?
assert_eq "no screen session: exit 1" "$rc" "1"

echo "(8) another package program holds the package lock"
WS8="$(make_workspace)"
rm -f "$WS8/bin/wireplumber"
cat > "$WS8/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "apt-get $*" >> "$STUB_LOG"
echo "Reading package lists..."
echo "E: Could not get lock /var/lib/dpkg/lock-frontend. It is held by process 4242 (apt-get)" >&2
echo "E: Unable to acquire the dpkg frontend lock (/var/lib/dpkg/lock-frontend), is another process using it?" >&2
exit 100
STUB
chmod +x "$WS8/bin/apt-get"
if command -v wireplumber >/dev/null 2>&1; then
  echo "  SKIP: this machine has wireplumber, so nothing is absent for apt-get to install"
else
  rc=$(run_room "$WS8")
  assert_ne "the exit code is not zero" "$rc" "0"
  assert_contains "apt-get is told to wait for the lock" "$WS8/stub.log" "apt-get -o DPkg::Lock::Timeout=300 install -y wireplumber"
  assert_contains "the wait is said before the install" "$WS8/out.log" "waits at most 300 seconds when another package program runs"
  assert_contains "the real words of apt-get are printed" "$WS8/out.log" "E: Could not get lock /var/lib/dpkg/lock-frontend. It is held by process 4242 (apt-get)"
  assert_contains "the reason is said in plain words" "$WS8/out.log" "another package program held the package lock for more than 300 seconds"
  assert_contains "the command to run is given" "$WS8/out.log" "sudo apt-get install wireplumber"
  rc=$(run_room "$WS8" ROOM_APT_LOCK_SECONDS=7)
  assert_contains "the wait follows ROOM_APT_LOCK_SECONDS" "$WS8/stub.log" "apt-get -o DPkg::Lock::Timeout=7 install -y wireplumber"

  echo "(9) another apt-get error"
  cat > "$WS8/bin/apt-get" <<'STUB'
#!/usr/bin/env bash
echo "apt-get $*" >> "$STUB_LOG"
echo "E: Unable to locate package wireplumber" >&2
exit 100
STUB
  rc=$(run_room "$WS8")
  assert_ne "the exit code is not zero" "$rc" "0"
  assert_contains "the real words of apt-get are printed" "$WS8/out.log" "E: Unable to locate package wireplumber"
  assert_absent   "the lock is not blamed" "$WS8/out.log" "held the package lock"
  assert_contains "it points at the words of apt-get" "$WS8/out.log" "apt-get said why in the lines above"
fi

echo "(10) no terminal and no ROOM_YES"
WS10="$(make_workspace)"
: > "$WS10/stub.log"
# setsid (when the machine has it) runs the script with no terminal at all, as nohup and a service do.
NOTTY=""; command -v setsid >/dev/null 2>&1 && NOTTY="setsid"
( env ROOM_APP_DIR="$WS10/app" ROOM_SND_DIR="$WS10/snd" ROOM_RUNTIME_ROOT="$WS10/run" \
    ROOM_KIOSK_CONF="$WS10/etc/kiosk.conf" HOME="$WS10/home/$ROOM" STUB_HOME="$WS10/home/$ROOM" \
    STUB_LOG="$WS10/stub.log" STUB_STATE="$WS10/state" PATH="$WS10/bin:$PATH" \
    $NOTTY sh "$SCRIPT" > "$WS10/out.log" 2>&1 < /dev/null ); rc=$?
if ( : < /dev/tty ) 2>/dev/null && [[ -z "$NOTTY" ]]; then
  echo "  SKIP: this run has a terminal and no setsid, so the no-terminal case cannot be made"
else
  assert_eq "the exit code is 2" "$rc" "2"
  assert_contains "the default answer is said" "$WS10/out.log" "With no terminal the answer is no, so nothing was changed."
  assert_contains "the way to run without a question is said" "$WS10/out.log" "ROOM_YES=1"
  assert_absent   "no terminal error line" "$WS10/out.log" "No such device or address"
  assert_absent   "nothing was changed" "$WS10/stub.log" "enable"
fi

rm -rf "$WS" "$WS3" "$WS4" "$WS4B" "$WS5" "$WS7" "$J" "$WS8" "$WS10"
echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED" >&2
exit 1
