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
#   (11) a dead unit       a unit that is turned on and does not run is started, not called "on"
#                          (Voyager and Vinculum 2026-12-17: PipeWire enabled and dead).
#   (12) not staying up    a started unit that stops again is named with the last lines of its journal.
#   (13) the sound output  analog default and a TV on HDMI: the HDMI output becomes the default, the
#                          marker is written, the output is said; a second run changes nothing; a
#                          person's choice is kept; ROOM_SINK=keep; HDMI with no display; the kernel
#                          says a display is connected when PipeWire cannot tell; a card with an
#                          HDMI setting that is not on is switched to it; a set-default is checked on
#                          the configured default, so a late effective default is not a failure; a
#                          person's choice that is not plugged in is kept.
#   (14) room_proof.sh --played   the times of one turn from a journal with fractions of a second.
#   (15) room_proof.sh --feed     the phrase is made by the box's piper (a stub), a null output is
#                          linked to the input of the loop next to the microphone, the phrase is
#                          played there, the times are printed, and the null output is removed.
#   (16) the realtime service  rtkit gets a drop-in that bounds the service, not its user number
#                          (Voyager 2026-12-22: the nginx container has the same number, rtkit could
#                          not start, each sound command waited); a second run changes nothing; a
#                          failed start is reported; a box without rtkit gets no drop-in.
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
# The python3 stub makes the venv; every other call goes to the python3 of this machine (the sound
# helper of the script reads pw-dump with it). With no python3 here the sound checks are skipped.
REAL_PY="$(command -v python3 2>/dev/null || true)"
if [[ -n "$REAL_PY" ]] && ! "$REAL_PY" -c 'import json' >/dev/null 2>&1; then REAL_PY=""; fi

# The sound session of a box with a TV on HDMI: an analog output (40, the default), an HDMI output
# (41) whose port says a display is there (__HDMI_AVAIL__), a USB microphone (50). The default and
# the configured default come from the state of the wpctl stub.
write_pw_template() {
  cat > "$1" <<'JSON'
[
 {"id": 30, "type": "PipeWire:Interface:Device", "info": {"props": {"media.class": "Audio/Device", "device.name": "alsa_card.pci-0000_00_1f.3"},
  "params": {"Profile": [{"index": 1, "name": "__PROFILE__"}],
   "EnumProfile": [{"index": 1, "name": "output:analog-stereo+input:analog-stereo", "available": "yes", "priority": 6565},
                   {"index": 2, "name": "output:hdmi-stereo+input:analog-stereo", "available": "__HDMI_AVAIL__", "priority": 5965},
                   {"index": 3, "name": "output:hdmi-stereo", "available": "__HDMI_AVAIL__", "priority": 5900}],
   "EnumRoute": [{"index": 0, "direction": "Output", "name": "analog-output-speaker", "available": "unknown", "devices": [0]},
                 {"index": 1, "direction": "Output", "name": "hdmi-output-0", "available": "__HDMI_AVAIL__", "devices": [3]}]}}},
 {"id": 40, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Audio/Sink", "node.name": "alsa_output.pci-0000_00_1f.3.analog-stereo", "node.description": "Built-in Audio Analog Stereo", "device.id": 30, "card.profile.device": 0, "priority.session": 1009}}},
 __HDMI_NODE__
 {"id": 50, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Audio/Source", "node.name": "alsa_input.usb-Test_Mic-00.mono-fallback", "node.description": "USB Microphone"}}},
 {"id": 60, "type": "PipeWire:Interface:Metadata", "props": {"metadata.name": "default"}, "metadata": [
   {"subject": 0, "key": "default.audio.sink", "type": "Spa:String:JSON", "value": {"name": "__EFFECTIVE__"}}
   __CONFIGURED__
 ]}
]
JSON
}

# make_workspace: a code folder, a home folder, a sound device folder, a session folder and the stubs.
make_workspace() {
  local ws; ws="$(mktemp -d)"
  mkdir -p "$ws/app/voice-assistant" "$ws/app/device-control" "$ws/home/$ROOM" "$ws/bin" "$ws/state" \
    "$ws/snd" "$ws/run/$ROOM_UID" "$ws/etc"
  cp "$REPO/voice-assistant/requirements.txt" "$ws/app/voice-assistant/requirements.txt"
  cp "$REPO/voice-assistant/statecraft-voice.service" "$ws/app/voice-assistant/statecraft-voice.service"
  cp "$REPO/device-control/statecraft-device.service" "$ws/app/device-control/statecraft-device.service"
  # The part for USB drives and Bluetooth has its own test (test_box_devices.sh). Here it only logs its call.
  mkdir -p "$ws/app/scripts/install"
  printf '#!/bin/sh\necho "box-devices $* packages=$BOXDEV_INSTALL_PACKAGES" >> "$STUB_LOG"\n' > "$ws/app/scripts/install/box-devices.sh"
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
  # systemctl: enabled and active units in state files. A unit in the file broken starts and
  # stops again at once: it is not active after the start and its restart count grows.
  cat > "$ws/bin/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
args=("$@"); unit="${args[-1]}"
start() {
  if grep -Fxq "$unit" "$STUB_STATE/broken" 2>/dev/null; then
    n=$(cat "$STUB_STATE/restarts.$unit" 2>/dev/null || echo 0); echo $((n + 1)) > "$STUB_STATE/restarts.$unit"
  else
    grep -Fxq "$unit" "$STUB_STATE/active" 2>/dev/null || echo "$unit" >> "$STUB_STATE/active"
  fi
}
case "$*" in
  "restart rtkit-daemon.service") [[ ! -e "$STUB_STATE/rtkit_broken" ]]; exit $?;;
  "--user is-enabled "*) if grep -Fxq "$unit" "$STUB_STATE/enabled" 2>/dev/null; then echo enabled; exit 0; fi; echo disabled; exit 1;;
  "--user is-active "*)  grep -Fxq "$unit" "$STUB_STATE/active" 2>/dev/null; exit $?;;
  "--user enable --now "*) echo "$unit" >> "$STUB_STATE/enabled"; start;;
  "--user enable "*)       echo "$unit" >> "$STUB_STATE/enabled";;
  "--user start "*|"--user restart "*) start;;
  "--user show -p NRestarts --value "*) cat "$STUB_STATE/restarts.$unit" 2>/dev/null || echo 0;;
  "--user show -p StartLimitIntervalUSec --value "*) echo "${STUB_START_WINDOW:-10s}";;
esac
exit 0
STUB
  # python3 -m venv DIR makes DIR/bin/python and DIR/bin/pip (which logs its call).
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
[[ -n "$REAL_PY" ]] && exec "$REAL_PY" "\$@"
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
  # journalctl: two lines of a unit, so a unit that does not stay up has lines to show.
  cat > "$ws/bin/journalctl" <<'STUB'
#!/usr/bin/env bash
echo "journalctl $*" >> "$STUB_LOG"
args=" $* "; unit=""
[[ "$args" =~ \ -u\ ([^ ]+) ]] && unit="${BASH_REMATCH[1]}"
[[ -n "$unit" ]] || exit 0
echo "2026-12-17T06:00:00+0000 box $unit[1]: test line one of $unit"
echo "2026-12-17T06:00:01+0000 box $unit[1]: test line two of $unit: it stopped"
STUB
  # pw-dump: the template with the state of the wpctl stub filled in.
  write_pw_template "$ws/state/pw.tmpl"
  echo "alsa_output.pci-0000_00_1f.3.analog-stereo" > "$ws/state/effective"
  echo "output:analog-stereo+input:analog-stereo" > "$ws/state/profile"
  echo yes > "$ws/state/hdmi_avail"
  echo yes > "$ws/state/hdmi_node"
  cat > "$ws/bin/pw-dump" <<'STUB'
#!/usr/bin/env bash
echo "pw-dump $*" >> "$STUB_LOG"
eff=$(cat "$STUB_STATE/effective"); conf=$(cat "$STUB_STATE/configured" 2>/dev/null)
av=$(cat "$STUB_STATE/hdmi_avail"); prof=$(cat "$STUB_STATE/profile")
node=""
if [[ "$(cat "$STUB_STATE/hdmi_node")" == yes ]]; then
  node='{"id": 41, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Audio/Sink", "node.name": "alsa_output.pci-0000_00_1f.3.hdmi-stereo", "node.description": "Built-in Audio Digital Stereo (HDMI)", "device.id": 30, "card.profile.device": 3, "priority.session": 952}}},'
fi
c=""; [[ -n "$conf" ]] && c=", {\"subject\": 0, \"key\": \"default.configured.audio.sink\", \"type\": \"Spa:String:JSON\", \"value\": {\"name\": \"$conf\"}}"
sed -e "s|__EFFECTIVE__|$eff|" -e "s|__CONFIGURED__|$c|" -e "s|__HDMI_AVAIL__|$av|g" -e "s|__PROFILE__|$prof|" -e "s|__HDMI_NODE__|$node|" "$STUB_STATE/pw.tmpl"
STUB
  cat > "$ws/bin/wpctl" <<'STUB'
#!/usr/bin/env bash
echo "wpctl $*" >> "$STUB_LOG"
case "$1" in
  set-default)
    case "$2" in 40) n=alsa_output.pci-0000_00_1f.3.analog-stereo;; 41) n=alsa_output.pci-0000_00_1f.3.hdmi-stereo;; *) exit 1;; esac
    # WirePlumber changes the effective default a moment after the configured one. With the file
    # lag, the effective default does not change yet (the pw-dump right after set-default).
    echo "$n" > "$STUB_STATE/configured"; [[ -e "$STUB_STATE/lag" ]] || echo "$n" > "$STUB_STATE/effective";;
  set-profile)
    [[ "$2" == 30 ]] || exit 1
    case "$3" in 2) echo "output:hdmi-stereo+input:analog-stereo" > "$STUB_STATE/profile"; echo yes > "$STUB_STATE/hdmi_node";;
                 3) echo "output:hdmi-stereo" > "$STUB_STATE/profile"; echo yes > "$STUB_STATE/hdmi_node";; esac;;
esac
exit 0
STUB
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
      ROOM_DRM_DIR="$ws/drm" ROOM_SYSTEMD_DIR="$ws/etc/systemd" ROOM_RTKIT_UNIT="$ws/etc/rtkit-daemon.service" STUB_LOG="$ws/stub.log" STUB_STATE="$ws/state" PATH="$ws/bin:$PATH" "$@" \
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
assert_contains "PipeWire is turned on as a user unit"  "$WS/stub.log" "systemctl --user enable pipewire.socket"
assert_contains "PipeWire is started"                   "$WS/stub.log" "systemctl --user start pipewire.socket"
assert_contains "pipewire-pulse is turned on"           "$WS/stub.log" "systemctl --user start pipewire-pulse.socket"
assert_contains "WirePlumber is turned on"              "$WS/stub.log" "systemctl --user start wireplumber.service"
assert_contains "a started unit is checked after systemd's start window" "$WS/out.log" "Checking that the started services stay up (10 seconds)..."
assert_contains "the started units stay up"             "$WS/out.log" "wireplumber.service runs."
assert_contains "the venv is made in the real home"     "$WS/stub.log" "python3 -m venv $HOME_DIR/statecraft-voice/venv"
assert_contains "the requirements are installed"        "$WS/stub.log" "pip install --no-cache-dir -q -r $WS/app/voice-assistant/requirements.txt"
assert_contains "the voice unit runs the real venv"     "$UNITS/statecraft-voice.service" "ExecStart=$HOME_DIR/statecraft-voice/venv/bin/python -u -m statecraft_voice"
assert_contains "the voice unit runs in the code folder" "$UNITS/statecraft-voice.service" "WorkingDirectory=$WS/app/voice-assistant"
assert_contains "the device unit runs the real code"    "$UNITS/statecraft-device.service" "$WS/app/device-control/device_control.py"
assert_absent   "no unit keeps a %h path (voice)"       "$UNITS/statecraft-voice.service" "%h"
assert_absent   "no unit keeps a %h path (device)"      "$UNITS/statecraft-device.service" "%h"
assert_contains "the device control is turned on"       "$WS/stub.log" "systemctl --user enable statecraft-device.service"
assert_contains "the device control is started"         "$WS/stub.log" "systemctl --user start statecraft-device.service"
assert_contains "an unpaired voice is turned on for the next start" "$WS/stub.log" "systemctl --user enable statecraft-voice.service"
assert_absent   "an unpaired voice is not started"      "$WS/stub.log" "start statecraft-voice.service"
assert_contains "an unpaired voice is said to wait for pairing" "$WS/out.log" "statecraft-voice.service is turned on. It starts when the box is paired."
assert_absent   "an unpaired voice is not called on"    "$WS/out.log" "statecraft-voice.service is on."
assert_contains "the voice loop starts only with the key file" "$UNITS/statecraft-voice.service.d/statecraft-paired.conf" "ConditionPathExists=$HOME_DIR/.config/statecraft-voice/api_key"
assert_contains "the feed proof is named at the end"    "$WS/out.log" "room_proof.sh --feed --user $ROOM"
assert_contains "the pairing step is printed"           "$WS/out.log" "python -m statecraft_voice.pair"
assert_contains "COMPOSE_FILE gets the voice file"      "$WS/app/.env" "COMPOSE_FILE=docker-compose.yml:docker-compose.voice-assistant.yml"
assert_contains "the speech services start"             "$WS/stub.log" "docker compose up -d whisper whisper-live piper"
assert_contains "no model: by phrase only, in one line" "$WS/out.log" "With no model in either place, the assistant answers by phrase only."
assert_contains "it says the check cannot see a model saved in the app" "$WS/out.log" "This check cannot see a model saved on the node settings page."
assert_contains "each step shows its time"              "$WS/out.log" "s] 1. Programs"
assert_contains "USB drives, Bluetooth and the headset buttons are set up for the room account" "$WS/stub.log" "box-devices --user $ROOM packages=yes"
assert_absent   "nothing is installed when all is there" "$WS/stub.log" "apt-get"

echo "(2) a second run changes nothing"
before="$(snapshot "$WS")"
rc=$(run_room "$WS")
after="$(snapshot "$WS")"
assert_eq "the second run ends with exit 0" "$rc" "0"
assert_eq "no file changed" "$after" "$before"
assert_absent "linger is not asked again"     "$WS/stub.log" "enable-linger"
assert_absent "no unit is enabled again"      "$WS/stub.log" " enable "
assert_absent "no unit is started again"      "$WS/stub.log" " start "
assert_absent "no unit is restarted"          "$WS/stub.log" "restart"
assert_absent "no stay-up wait"               "$WS/out.log" "Checking that the started services stay up"
assert_contains "a running unit is said to run" "$WS/out.log" "pipewire.socket runs."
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
rm -f "$WS4B/bin/pw-dump"   # a box with pactl and no pw-dump: pactl reads the names
rc=$(run_room "$WS4B" ROOM_MIC=bluez_input.test_headset ROOM_SINK=keep)
assert_eq "the named microphone is enough: exit 0" "$rc" "0"
assert_contains "it says the microphone is there" "$WS4B/out.log" "The microphone bluez_input.test_headset is there."
assert_absent   "it does not say no microphone" "$WS4B/out.log" "no microphone found"
rc=$(run_room "$WS4B" ROOM_MIC=no_such_source)
assert_ne "a named microphone that is absent: exit not zero" "$rc" "0"
assert_contains "it names the absent microphone" "$WS4B/out.log" "the microphone no_such_source is not in the sound session"
if [[ -n "$REAL_PY" ]]; then
  echo "(4c) a named microphone read with pw-dump (no pactl, Debian 13 minimal)"
  WS4C="$(make_workspace)"
  rm -f "$WS4C/snd/pcmC1D0c"
  rc=$(run_room "$WS4C" ROOM_MIC=alsa_input.usb-Test_Mic-00.mono-fallback)
  assert_eq "the named microphone is in the sound session: exit 0" "$rc" "0"
  assert_contains "it says the microphone is there" "$WS4C/out.log" "The microphone alsa_input.usb-Test_Mic-00.mono-fallback is there."
  rc=$(run_room "$WS4C" ROOM_MIC=no_such_source)
  assert_contains "an absent one is named, with the wpctl check" "$WS4C/out.log" "the microphone no_such_source is not in the sound session. Plug it in, or check the name: wpctl status"
  rm -rf "$WS4C"
fi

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
# Work row W-0629: a word with no wake word during a live session (--step), and the same word with no session (--nothing).
cat > "$J/step.txt" <<'TXT'
2026-12-16T10:00:04+0000 voyager python[811]: workout step heard without the wake word: 1 words
2026-12-16T10:00:05+0000 voyager python[811]: answer sent to the speaker: 6 words
TXT
out=$(sh "$PROOF" --file "$J/step.txt" --since '2026-12-16 10:00:00' --step); rc=$?
assert_eq "a step without the wake word: exit 0" "$rc" "0"
assert_eq "it prints PASS for the step" "$(printf '%s\n' "$out" | tail -n 1)" "PASS"
assert_contains "it prints the step count" <(printf '%s\n' "$out") "0 wake word, 0 transcript, 1 step without the wake word, 1 spoken answer lines"
out=$(sh "$PROOF" --file "$J/good.txt" --since '2026-12-16 10:00:00' --step); rc=$?
assert_eq "a turn with the wake word is not a step: exit 1" "$rc" "1"
out=$(sh "$PROOF" --file "$J/step.txt" --since '2026-12-16 10:00:00' --nothing); rc=$?
assert_eq "a step is not nothing: exit 1" "$rc" "1"
assert_eq "it says the words did something" "$(printf '%s\n' "$out" | tail -n 1)" "FAIL: the words did something"
out=$(sh "$PROOF" --file "$J/step.txt" --since '2026-12-16 10:00:30' --nothing); rc=$?
assert_eq "no line after the start: the words did nothing, exit 0" "$rc" "0"
assert_eq "it prints PASS for nothing" "$(printf '%s\n' "$out" | tail -n 1)" "PASS"

echo "(7) room_capture.sh"
WS7="$(make_workspace)"
mkdir -p "$WS7/nogrim"
for p in id sudo; do cp "$WS7/bin/$p" "$WS7/nogrim/$p"; done
# The search path holds no system folder: a real box has grim in /usr/bin (Discovery, 2026-12-22),
# and the case "grim absent" then found it. The script uses no outside program before this check.
out=$(env PATH="$WS7/nogrim" STUB_LOG="$WS7/stub.log" /bin/sh "$CAPTURE" 2>&1); rc=$?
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

echo "(11) a unit that is turned on and does not run"
WS11="$(make_workspace)"
printf '%s\n' pipewire.socket pipewire-pulse.socket wireplumber.service statecraft-device.service > "$WS11/state/enabled"
rc=$(run_room "$WS11")
assert_eq "the run ends with exit 0" "$rc" "0"
assert_contains "it is started"                 "$WS11/stub.log" "systemctl --user start pipewire.socket"
assert_absent   "it is not enabled again"       "$WS11/stub.log" "systemctl --user enable pipewire.socket"
assert_contains "it is said in plain words"     "$WS11/out.log" "pipewire.socket was turned on but did not run. It is started now."
assert_absent   "it is not called on"           "$WS11/out.log" "pipewire.socket is on."
assert_contains "the device control is started" "$WS11/out.log" "statecraft-device.service was turned on but did not run. It is started now."

echo "(12) a unit that does not stay up"
WS12="$(make_workspace)"
echo wireplumber.service > "$WS12/state/broken"
rc=$(run_room "$WS12" STUB_START_WINDOW="1min 30s")
assert_ne "the exit code is not zero" "$rc" "0"
assert_contains "the wait is the start window of the unit" "$WS12/out.log" "Checking that the started services stay up (90 seconds)..."
assert_contains "it is named"                   "$WS12/out.log" "wireplumber.service does not stay up. The last lines of its journal:"
assert_contains "the last lines of its journal are shown" "$WS12/out.log" "test line two of wireplumber.service: it stopped"
assert_contains "it is in the list of what was not done" "$WS12/out.log" "journalctl --user -u wireplumber.service -n 50"
assert_contains "the other units run"           "$WS12/out.log" "pipewire.socket runs."
rc=$(run_room "$WS12" ROOM_SETTLE_SECONDS=3 ROOM_JOURNAL_LINES=4)
assert_contains "ROOM_SETTLE_SECONDS sets the wait" "$WS12/out.log" "Checking that the started services stay up (3 seconds)..."
assert_contains "ROOM_JOURNAL_LINES sets the lines" "$WS12/stub.log" "journalctl --user -u wireplumber.service -n 4"

echo "(13) the sound output"
if [[ -z "$REAL_PY" ]]; then
  echo "  SKIP: this machine has no python3, so the sound helper cannot run"
else
  PICK=alsa_output.pci-0000_00_1f.3.hdmi-stereo
  WS13="$(make_workspace)"
  MARK="$WS13/home/$ROOM/.config/statecraft-voice/sound-output"
  rc=$(run_room "$WS13")
  assert_eq "the run ends with exit 0" "$rc" "0"
  assert_contains "the HDMI output becomes the default" "$WS13/stub.log" "wpctl set-default 41"
  assert_contains "it is said, with the output before" "$WS13/out.log" "Sound now plays on Built-in Audio Digital Stereo (HDMI): it is HDMI and a display is connected. Before, it played on Built-in Audio Analog Stereo."
  assert_contains "the output in use is said" "$WS13/out.log" "Sound plays on: Built-in Audio Digital Stereo (HDMI)."
  assert_eq "the marker holds the output this script set" "$(tr -d '\r' < "$MARK")" "$PICK"
  assert_absent "pactl is not used" "$WS13/stub.log" "pactl"
  rc=$(run_room "$WS13")
  assert_absent "a second run does not set it again" "$WS13/stub.log" "set-default"
  assert_contains "a second run says the output" "$WS13/out.log" "Sound plays on: Built-in Audio Digital Stereo (HDMI)."

  WS13B="$(make_workspace)"
  echo alsa_output.pci-0000_00_1f.3.analog-stereo > "$WS13B/state/configured"
  rc=$(run_room "$WS13B")
  assert_absent "a person's choice is kept" "$WS13B/stub.log" "set-default"
  assert_contains "it says the choice stays" "$WS13B/out.log" "A person chose this output, so it stays. To play sound on the TV, run as $ROOM: wpctl set-default 41"
  assert_contains "it says the output in use" "$WS13B/out.log" "Sound plays on: Built-in Audio Analog Stereo."
  mkdir -p "$(dirname "$WS13B/home/$ROOM/.config/statecraft-voice/sound-output")"
  echo alsa_output.pci-0000_00_1f.3.analog-stereo > "$WS13B/home/$ROOM/.config/statecraft-voice/sound-output"
  rc=$(run_room "$WS13B")
  assert_contains "a default this script set is not a person's choice" "$WS13B/stub.log" "wpctl set-default 41"

  WS13C="$(make_workspace)"
  rc=$(run_room "$WS13C" ROOM_SINK=keep)
  assert_absent "ROOM_SINK=keep changes nothing" "$WS13C/stub.log" "set-default"
  assert_contains "it says so" "$WS13C/out.log" "ROOM_SINK=keep, so the sound output is not changed."
  rc=$(run_room "$WS13C" ROOM_SINK=no_such_output)
  assert_ne "a ROOM_SINK that is not there: exit not zero" "$rc" "0"
  assert_contains "it names it" "$WS13C/out.log" "ROOM_SINK=no_such_output is not a sound output of this box."

  WS13D="$(make_workspace)"
  echo no > "$WS13D/state/hdmi_avail"
  mkdir -p "$WS13D/drm/card1-HDMI-A-1"; echo connected > "$WS13D/drm/card1-HDMI-A-1/status"
  rc=$(run_room "$WS13D")
  assert_absent "HDMI with no display: not set" "$WS13D/stub.log" "set-default"
  assert_contains "it says no HDMI output with a display" "$WS13D/out.log" "No HDMI output with a connected display was found. The sound output is not changed."
  assert_contains "and the output in use" "$WS13D/out.log" "Sound plays on: Built-in Audio Analog Stereo."
  echo unknown > "$WS13D/state/hdmi_avail"
  rc=$(run_room "$WS13D")
  assert_contains "PipeWire cannot tell, the kernel sees a display: set" "$WS13D/stub.log" "wpctl set-default 41"
  WS13E="$(make_workspace)"
  echo unknown > "$WS13E/state/hdmi_avail"
  rc=$(run_room "$WS13E")
  assert_absent "PipeWire cannot tell, no display in the kernel: not set" "$WS13E/stub.log" "set-default"

  WS13F="$(make_workspace)"
  echo no > "$WS13F/state/hdmi_node"
  rc=$(run_room "$WS13F")
  assert_contains "a card with an HDMI setting keeps its input" "$WS13F/stub.log" "wpctl set-profile 30 2"
  assert_contains "the setting is said" "$WS13F/out.log" "The sound card is switched to its HDMI setting: output:hdmi-stereo+input:analog-stereo."
  assert_contains "then the HDMI output becomes the default" "$WS13F/stub.log" "wpctl set-default 41"
  WS13G="$(make_workspace)"
  touch "$WS13G/state/lag"
  rc=$(run_room "$WS13G")
  assert_eq "WirePlumber has not yet changed the effective default: exit 0" "$rc" "0"
  assert_absent "it is not said to have failed" "$WS13G/out.log" "The sound output could not be set"
  assert_eq "the marker is written" "$(tr -d '\r' < "$WS13G/home/$ROOM/.config/statecraft-voice/sound-output")" "$PICK"

  WS13H="$(make_workspace)"
  echo alsa_output.usb-speaker-00.analog-stereo > "$WS13H/state/configured"
  rc=$(run_room "$WS13H")
  assert_absent "a person's choice that is not plugged in is kept" "$WS13H/stub.log" "set-default"
  assert_contains "it is said" "$WS13H/out.log" "A person chose the output alsa_output.usb-speaker-00.analog-stereo. It is not connected now. The choice stays."
  assert_contains "with how to use the TV" "$WS13H/out.log" "To play sound on the TV, run as $ROOM: wpctl set-default 41"
  assert_absent "the marker is not written" "$WS13H/home/$ROOM/.config/statecraft-voice/sound-output" "usb"
  rm -rf "$WS13" "$WS13B" "$WS13C" "$WS13D" "$WS13E" "$WS13F" "$WS13G" "$WS13H"
fi
rm -rf "$WS11" "$WS12"

echo "(14) room_proof.sh --played: the times of one turn"
J14="$(mktemp -d)"
cat > "$J14/turn.txt" <<'TXT'
2026-12-16T10:00:00.900000+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-16T10:00:02.100000+0000 voyager python[811]: wake word heard (hey_jarvis)
2026-12-16T10:00:02.550000+0000 voyager python[811]: record: speech above 300, quiet below 210 (noise floor 15)
2026-12-16T10:00:06.800000+0000 voyager python[811]: speech to text finished 0.8 s after you stopped
2026-12-16T10:00:06.820000+0000 voyager python[811]: transcript: what time is it
2026-12-16T10:00:07.900000+0000 voyager python[811]: route: chat, 6 words
2026-12-16T10:00:08.500000+0000 voyager python[811]: answer sent to the speaker: 6 words
TXT
out=$(sh "$PROOF" --file "$J14/turn.txt" --played '2026-12-16 10:00:01.000'); rc=$?
printf '%s\n' "$out" > "$J14/out.txt"
assert_eq "a full turn after the play: exit 0" "$rc" "0"
assert_contains "play to wake word (a wake word before the play does not count)" "$J14/out.txt" "play to wake word: 1.10 s"
assert_contains "wake word to start of recording" "$J14/out.txt" "wake word to start of recording: 0.45 s"
assert_contains "speech to text, the measure of the loop" "$J14/out.txt" "speech to text: 0.8 s after the speech ended"
assert_contains "answer to speech, from the answer of the node" "$J14/out.txt" "answer to speech: 0.60 s"
assert_contains "play to spoken answer" "$J14/out.txt" "play to spoken answer: 7.50 s"
assert_absent "no words of the request" "$J14/out.txt" "what time"
grep -v '^.*route: ' "$J14/turn.txt" > "$J14/local.txt"
out=$(sh "$PROOF" --file "$J14/local.txt" --played '2026-12-16 10:00:01.000'); printf '%s\n' "$out" > "$J14/out2.txt"
assert_contains "an answer of the box itself counts from the transcript" "$J14/out2.txt" "answer to speech: 1.68 s"
out=$(sh "$PROOF" --file "$J14/turn.txt" --played 'soon' 2>&1); rc=$?
assert_eq "a play time it cannot read: exit 2" "$rc" "2"

echo "(15) room_proof.sh --feed"
if [[ -z "$REAL_PY" ]]; then
  echo "  SKIP: this machine has no python3, so the PipeWire helper cannot run"
else
  WS15="$(make_workspace)"
  B="$WS15/bin"; ST="$WS15/state"
  echo statecraft-voice.service >> "$ST/active"
  mkdir -p "$WS15/cgroup/user.slice/test/statecraft-voice.service"
  printf '811\n812\n' > "$WS15/cgroup/user.slice/test/statecraft-voice.service/cgroup.procs"
  cat > "$B/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
case "$*" in
  "--user is-active --quiet statecraft-voice.service") exit 0;;
  "--user show -p ControlGroup --value statecraft-voice.service") echo /user.slice/test/statecraft-voice.service;;
esac
exit 0
STUB
  # The session: the input stream of the loop (node 70, process 812, ports 71 FL and 72 FR) linked
  # to the microphone (node 50). pw-cli makes the null output (node 90, monitors 91 FL and 92 FR).
  cat > "$B/pw-dump" <<'STUB'
#!/usr/bin/env bash
echo "pw-dump $*" >> "$STUB_LOG"
links='{"id": 80, "type": "PipeWire:Interface:Link", "info": {"output-node-id": 50, "output-port-id": 51, "input-node-id": 70, "input-port-id": 71}},
 {"id": 81, "type": "PipeWire:Interface:Link", "info": {"output-node-id": 50, "output-port-id": 52, "input-node-id": 70, "input-port-id": 72}}'
k=90
while read -r o i; do k=$((k + 10)); links="$links, {\"id\": $k, \"type\": \"PipeWire:Interface:Link\", \"info\": {\"output-node-id\": 90, \"output-port-id\": $o, \"input-node-id\": 70, \"input-port-id\": $i}}"; done < <(cat "$STUB_STATE/links" 2>/dev/null)
sink=""
if [[ -s "$STUB_STATE/sink_name" ]]; then
  n=$(cat "$STUB_STATE/sink_name")
  sink=", {\"id\": 90, \"type\": \"PipeWire:Interface:Node\", \"info\": {\"props\": {\"media.class\": \"Audio/Sink\", \"node.name\": \"$n\"}}},
 {\"id\": 91, \"type\": \"PipeWire:Interface:Port\", \"info\": {\"props\": {\"node.id\": 90, \"port.direction\": \"out\", \"port.monitor\": true, \"port.name\": \"monitor_FL\", \"audio.channel\": \"FL\"}}},
 {\"id\": 92, \"type\": \"PipeWire:Interface:Port\", \"info\": {\"props\": {\"node.id\": 90, \"port.direction\": \"out\", \"port.monitor\": true, \"port.name\": \"monitor_FR\", \"audio.channel\": \"FR\"}}},
 {\"id\": 93, \"type\": \"PipeWire:Interface:Port\", \"info\": {\"props\": {\"node.id\": 90, \"port.direction\": \"in\", \"port.name\": \"playback_FL\", \"audio.channel\": \"FL\"}}}"
fi
cat <<JSON
[
 {"id": 50, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Audio/Source", "node.name": "alsa_input.usb-Test_Mic-00.mono-fallback"}}},
 {"id": 70, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Stream/Input/Audio", "node.name": "ffmpeg", "application.process.id": 812}}},
 {"id": 71, "type": "PipeWire:Interface:Port", "info": {"props": {"node.id": 70, "port.direction": "in", "audio.channel": "FL"}}},
 {"id": 72, "type": "PipeWire:Interface:Port", "info": {"props": {"node.id": 70, "port.direction": "in", "audio.channel": "FR"}}},
 {"id": 73, "type": "PipeWire:Interface:Node", "info": {"props": {"media.class": "Stream/Input/Audio", "node.name": "other-recorder", "application.process.id": 999}}},
 $links $sink
]
JSON
STUB
  cat > "$B/pw-cli" <<'STUB'
#!/usr/bin/env bash
echo "pw-cli $*" >> "$STUB_LOG"
case "$1" in
  create-node) [[ "$*" =~ node\.name=([^ ]+) ]] && echo "${BASH_REMATCH[1]}" > "$STUB_STATE/sink_name";;
  destroy) [[ "$2" == 90 ]] && : > "$STUB_STATE/sink_name" && : > "$STUB_STATE/links";;
esac
exit 0
STUB
  cat > "$B/pw-link" <<'STUB'
#!/usr/bin/env bash
echo "pw-link $*" >> "$STUB_LOG"
[[ "$1" == -* ]] && exit 1
echo "$1 $2" >> "$STUB_STATE/links"
STUB
  cat > "$B/pw-play" <<'STUB'
#!/usr/bin/env bash
echo "pw-play $*" >> "$STUB_LOG"
[[ -s "${!#}" ]] || exit 1
date +%s.%N > "$STUB_STATE/played_epoch"
STUB
  # journalctl: the lines of one turn, at fixed times after the play.
  cat > "$B/journalctl" <<'STUB'
#!/usr/bin/env bash
echo "journalctl $*" >> "$STUB_LOG"
[[ -s "$STUB_STATE/played_epoch" ]] || exit 0
p=$(cat "$STUB_STATE/played_epoch")
at() { date -d "@$(awk -v p="$p" -v d="$1" 'BEGIN { printf "%.6f", p + d }')" '+%Y-%m-%dT%H:%M:%S.%6N%z'; }
echo "$(at 1.20) box python[812]: wake word heard (hey_jarvis)"
echo "$(at 1.65) box python[812]: record: speech above 300, quiet below 210 (noise floor 15)"
echo "$(at 5.00) box python[812]: speech to text finished 0.7 s after you stopped"
echo "$(at 5.01) box python[812]: transcript: what time is it"
echo "$(at 6.00) box python[812]: route: chat, 5 words"
echo "$(at 6.40) box python[812]: answer sent to the speaker: 5 words"
STUB
  mkdir -p "$WS15/venv/bin"
  cat > "$WS15/venv/bin/python" <<'STUB'
#!/usr/bin/env bash
echo "venv-python $* PYTHONPATH=$PYTHONPATH" >> "$STUB_LOG"
cat > /dev/null
printf 'RIFFfake' > "$2"
echo 3.40
STUB
  chmod +x "$B"/* "$WS15/venv/bin/python"
  : > "$WS15/stub.log"
  out=$(env PATH="$B:$PATH" STUB_LOG="$WS15/stub.log" STUB_STATE="$ST" STUB_HOME="$WS15/home/$ROOM" HOME="$WS15/home/$ROOM" \
        ROOM_RUNTIME_ROOT="$WS15/run" ROOM_CGROUP_ROOT="$WS15/cgroup" ROOM_VENV="$WS15/venv" ROOM_APP_DIR="$WS15/app" \
        sh "$PROOF" --feed 2>&1); rc=$?
  printf '%s\n' "$out" > "$WS15/feed.txt"
  assert_eq "the feed proof passes: exit 0" "$rc" "0"
  assert_eq "it prints PASS last" "$(tail -n 1 "$WS15/feed.txt")" "PASS"
  assert_contains "the phrase is made by the piper of the box" "$WS15/stub.log" "venv-python - "
  assert_contains "from the wake phrase and the request" "$WS15/stub.log" "Hey Jarvis What time is it 2 PYTHONPATH=$WS15/app/voice-assistant"
  assert_contains "the null output has the channels of the input of the loop" "$WS15/stub.log" "audio.position=[ FL FR ]"
  assert_contains "its left monitor feeds the left input of the loop" "$WS15/stub.log" "pw-link 91 71"
  assert_contains "its right monitor feeds the right input" "$WS15/stub.log" "pw-link 92 72"
  assert_absent   "the other recorder is not fed" "$WS15/stub.log" " 73"
  assert_absent   "no link is removed" "$WS15/stub.log" "pw-link -d"
  assert_contains "the microphone stays linked" "$WS15/feed.txt" "had 2 links. It has 4 now: the microphone and 2 from the null output."
  assert_contains "the phrase is played to the null output" "$WS15/stub.log" "pw-play --target statecraft-proof-feed-"
  assert_contains "the null output is removed" "$WS15/stub.log" "pw-cli destroy 90"
  # The stub stamps the play when its process runs, a moment after the script took the time.
  pw=$(sed -n 's/^  play to wake word: \([0-9.]*\) s$/\1/p' "$WS15/feed.txt")
  awk -v v="$pw" 'BEGIN { exit !(v != "" && v >= 1.2 && v < 5) }' && pass "play to wake word ($pw s)" || fail "play to wake word (got '$pw')"
  assert_contains "wake word to start of recording" "$WS15/feed.txt" "wake word to start of recording: 0.45 s"
  assert_contains "speech to text" "$WS15/feed.txt" "speech to text: 0.7 s after the speech ended"
  assert_contains "answer to speech" "$WS15/feed.txt" "answer to speech: 0.40 s"
  assert_absent   "no words of the request" "$WS15/feed.txt" "what time"
  # The loop does not run: the feed stops before it makes anything.
  cat > "$B/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
[[ "$*" == "--user is-active --quiet statecraft-voice.service" ]] && exit 3
exit 0
STUB
  : > "$WS15/stub.log"
  out=$(env PATH="$B:$PATH" STUB_LOG="$WS15/stub.log" STUB_STATE="$ST" STUB_HOME="$WS15/home/$ROOM" HOME="$WS15/home/$ROOM" \
        ROOM_RUNTIME_ROOT="$WS15/run" ROOM_CGROUP_ROOT="$WS15/cgroup" ROOM_VENV="$WS15/venv" ROOM_APP_DIR="$WS15/app" \
        sh "$PROOF" --feed 2>&1); rc=$?
  assert_eq "a loop that does not run: exit 1" "$rc" "1"
  printf '%s\n' "$out" > "$WS15/feed2.txt"
  assert_contains "it says so in plain words" "$WS15/feed2.txt" "the voice loop does not run. Start it as $ROOM: systemctl --user start statecraft-voice.service"
  assert_absent "nothing is made" "$WS15/stub.log" "pw-cli"
  rm -rf "$WS15"
fi
rm -rf "$J14"

echo "(16) the realtime service of the sound"
WS16="$(make_workspace)"
RT="$WS16/etc/systemd/rtkit-daemon.service.d/statecraft-own-limit.conf"
rc=$(run_room "$WS16")
assert_eq "a box without rtkit ends with exit 0" "$rc" "0"
assert_eq "a box without rtkit gets no drop-in" "$([[ -e "$RT" ]] && echo there || echo absent)" "absent"
printf '[Service]\nExecStart=/usr/libexec/rtkit-daemon\nType=dbus\n' > "$WS16/etc/rtkit-daemon.service"
rc=$(run_room "$WS16")
assert_eq "the run with rtkit ends with exit 0" "$rc" "0"
assert_contains "rtkit does not limit its user number" "$RT" "ExecStart=/usr/libexec/rtkit-daemon --no-limit-resources"
assert_contains "the packaged start line is cleared first" "$RT" "ExecStart="
assert_contains "the service itself stays bounded" "$RT" "TasksMax=8"
assert_contains "rtkit is started again" "$WS16/stub.log" "systemctl restart rtkit-daemon.service"
rc=$(run_room "$WS16")
assert_absent "a second run does not restart rtkit" "$WS16/stub.log" "restart rtkit-daemon.service"
assert_contains "a second run says it is set" "$WS16/out.log" "The realtime service of the sound is set for a box with containers."
rm -f "$RT"; : > "$WS16/state/rtkit_broken"
rc=$(run_room "$WS16")
assert_ne "an rtkit that does not start gives an exit code that is not zero" "$rc" "0"
assert_contains "an rtkit that does not start is reported" "$WS16/out.log" "the realtime service of the sound (rtkit) did not start"

rm -rf "$WS" "$WS16" "$WS3" "$WS4" "$WS4B" "$WS5" "$WS7" "$J" "$WS8" "$WS10"
echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED" >&2
exit 1
