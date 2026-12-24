#!/bin/sh
# Room voice on a box with no desktop (W-0797). The TV shows the shell, and a spoken request gets a spoken answer.
#
#   sh scripts/install/room-headless.sh                 set up the room voice for this account
#   ROOM_YES=1 sh scripts/install/room-headless.sh      the same, with no question
#   sudo ROOM_USER=anna sh scripts/install/room-headless.sh   as root, for the account anna
#
# What it does, for one room account (ROOM_USER, default the account that runs it, or SUDO_USER under sudo):
#   1. checks the programs: python3 with venv, ffmpeg, ffplay, PipeWire, pipewire-pulse, WirePlumber.
#      It installs the absent ones with apt-get when apt-get is there (ROOM_INSTALL_PACKAGES=no turns this off).
#   2. turns on linger for the room account, so its services and its sound run with nobody signed in.
#      It also repairs the realtime service of the sound (rtkit) for a box with containers: see
#      the section "the realtime service" below.
#   3. turns on the PipeWire, pipewire-pulse and WirePlumber user services of the room account. A unit
#      counts as on only when it runs. A unit that is turned on and does not run is started. A started
#      unit is checked again after a wait, and a unit that does not stay up is named with the last
#      lines of its journal.
#   4. looks for a microphone and a speaker. When an HDMI output has a connected display (the TV), it
#      becomes the default sound output, unless a person chose another output. It says which output
#      is used.
#   5. makes the Python environment of the voice loop and installs voice-assistant/requirements.txt.
#   6. writes the voice and the device control user services with the real paths of this box, turns them
#      on and starts them. The voice loop starts only on a paired box (the key file is there).
#   7. adds docker-compose.voice-assistant.yml to COMPOSE_FILE in .env and starts whisper, whisper-live and piper.
#   8. says in one line whether the assistant has a model or answers by phrase only.
#   9. checks that the screen runs as the room account, so the screen and the voice share one sound session.
#
# The screen and the voice share sound only when both run as the same account: PipeWire is a session of one
# account, and the voice loop reads /run/user/<uid>/pulse/native of its own account (statecraft_voice/audio.py).
# So the screen runs as the room account: KIOSK_USER=<room account> in /etc/statecraft-kiosk/kiosk.conf, then
# sudo sh scripts/install-kiosk-display.sh again.
#
# Safe to run again: a step that is already done is skipped, and a file is written only when its text changes.
# Every path, account and device comes from this box or from a variable below. Nothing is built in.
#   ROOM_USER               the room account
#   ROOM_VENV               the Python environment (default <home of the room account>/statecraft-voice/venv)
#   ROOM_APP_DIR            the code folder (default the folder this script is in, two levels up)
#   ROOM_MIC                the PipeWire name of the microphone to require (default: any microphone)
#   ROOM_SYSTEMD_DIR        the folder of the system units of this box (default /etc/systemd/system)
#   ROOM_RTKIT_UNIT         the unit file of rtkit (default: looked for in /usr/lib and /lib)
#   ROOM_SND_DIR            the sound device folder (default /dev/snd)
#   ROOM_RUNTIME_ROOT       the folder of the session folders (default /run/user)
#   ROOM_KIOSK_CONF         the screen settings file (default /etc/statecraft-kiosk/kiosk.conf)
#   ROOM_INSTALL_PACKAGES   yes (default) or no
#   ROOM_APT_LOCK_SECONDS   how long apt-get waits for another package program to end (default 300)
#   ROOM_NO_DOCKER=1        leave the speech services and .env alone
#   ROOM_SINK               the PipeWire name of the sound output to use, or keep to never change it
#   ROOM_SETTLE_SECONDS     the wait before a started unit is checked again (default: the start
#                           window of systemd for the unit, StartLimitIntervalUSec)
#   ROOM_JOURNAL_LINES      the journal lines shown for a unit that does not stay up (default 10)
#   ROOM_DRM_DIR            the display connector folder (default /sys/class/drm)
#   ROOM_SPEECH             box (default): this box runs speech to text and speech output (step 7).
#                           node: a small box that runs only the wake word, the microphone and the speaker.
#                           The node does speech to text and speech output through its own calls, with the
#                           paired voice key of this box (voice-assistant/statecraft_voice/satellite.py).
#                           No speech service and no large Python package is installed. The node address
#                           is NODE_URL in the screen settings file (ROOM_KIOSK_CONF).
#   ROOM_NODE_URL           with ROOM_SPEECH=node: the node address, in place of NODE_URL of the screen settings file
# It prints each step with the seconds since the start, and at the end the steps it could not do.
# The exit code is 0 only when every step is done.
set -u

T0=$(date +%s)
NOT_DONE=""
LATER=""

say() { printf '%s\n' "$*"; }
step() { say "[$(( $(date +%s) - T0 ))s] $*"; }
note() { say "      $*"; }
not_done() { NOT_DONE="$NOT_DONE
  - $*"; note "$(txt S0_1_room_not_done "Not done: {WORDS}" '{WORDS}' "$*")"; }
later() { LATER="$LATER
  - $*"; }

HERE=$(cd "$(dirname "$0")" && pwd)
APP_DIR="${ROOM_APP_DIR:-$(cd "$HERE/../.." && pwd)}"

# The words (txt KEY "fallback"), in the language of this box: scripts/install/setup_txt.sh.
SETUP_TXT_DIR="$HERE"; SETUP_TXT_ENV="$APP_DIR/.env"
# shellcheck source=scripts/install/setup_txt.sh
. "$HERE/setup_txt.sh"
VOICE_DIR="$APP_DIR/voice-assistant"
RUNTIME_ROOT="${ROOM_RUNTIME_ROOT:-/run/user}"
SND_DIR="${ROOM_SND_DIR:-/dev/snd}"
KIOSK_CONF="${ROOM_KIOSK_CONF:-/etc/statecraft-kiosk/kiosk.conf}"
INSTALL_PACKAGES="${ROOM_INSTALL_PACKAGES:-yes}"

[ -f "$VOICE_DIR/requirements.txt" ] || { say "room-headless: $(txt S0_1_room_no_voice_assistant_folder "no voice-assistant folder at {VOICE_DIR}. Run this script from the code folder." '{VOICE_DIR}' "$VOICE_DIR")"; exit 2; }

# ---------------------------------------------------------------- where speech runs
# box: on this box (whisper, whisper-live and piper in Docker). node: on the node this box is paired to.
SPEECH="${ROOM_SPEECH:-box}"
case "$SPEECH" in box|node) ;; *) say "room-headless: $(txt S0_1_room_room_speech_must_box "ROOM_SPEECH must be box or node. It is: {SPEECH}" '{SPEECH}' "$SPEECH")"; exit 2 ;; esac
REQ_FILE="$VOICE_DIR/requirements.txt"
VOICE_MODE=full
NODE_URL=""
if [ "$SPEECH" = node ]; then
  REQ_FILE="$VOICE_DIR/requirements-satellite.txt"
  VOICE_MODE=satellite
  [ -f "$REQ_FILE" ] || { say "room-headless: $(txt S0_1_room_absent_update_code_folder "{REQ_FILE} is absent. Update the code folder." '{REQ_FILE}' "$REQ_FILE")"; exit 2; }
  NODE_URL="${ROOM_NODE_URL:-}"
  if [ -z "$NODE_URL" ]; then
    [ -r "$KIOSK_CONF" ] || { say "room-headless: $(txt S0_1_room_room_speech_node_reads "ROOM_SPEECH=node reads the node address from {KIOSK_CONF}, and that file is absent. Set up the screen first (sudo sh {APP_DIR}/scripts/install-kiosk-display.sh), or set ROOM_NODE_URL." '{KIOSK_CONF}' "$KIOSK_CONF" '{APP_DIR}' "$APP_DIR")"; exit 2; }
    # The same reading as install-kiosk-display.sh: the file is read as text and never run.
    NODE_URL=$(sed -n 's/^[[:space:]]*NODE_URL[[:space:]]*=[[:space:]]*//p' "$KIOSK_CONF" | tail -n 1 | tr -d '\r' | sed -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/")
    [ -n "$NODE_URL" ] || { say "room-headless: $(txt S0_1_room_node_url_not_set "NODE_URL is not set in {KIOSK_CONF}. Set it, or set ROOM_NODE_URL." '{KIOSK_CONF}' "$KIOSK_CONF")"; exit 2; }
  fi
  NODE_URL="${NODE_URL%/}"
  printf '%s' "$NODE_URL" | grep -Eq '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$' || { say "room-headless: $(txt S0_1_room_node_address_must_look "the node address must look like https://node.example or http://192.0.2.10:8080, with no path. It is: {NODE_URL}" '{NODE_URL}' "$NODE_URL")"; exit 2; }
fi

# ---------------------------------------------------------------- the room account
ME=$(id -un)
MY_UID=$(id -u)
if [ -n "${ROOM_USER:-}" ]; then
  USER_NAME="$ROOM_USER"
elif [ "$MY_UID" = 0 ] && [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != root ]; then
  USER_NAME="$SUDO_USER"
else
  USER_NAME="$ME"
fi
printf '%s' "$USER_NAME" | grep -Eq '^[a-z_][a-z0-9_-]{0,30}$' || { say "room-headless: $(txt S0_1_room_not_valid_account_name "not a valid account name: {USER_NAME}" '{USER_NAME}' "$USER_NAME")"; exit 2; }
[ "$USER_NAME" != root ] || { say "room-headless: $(txt S0_1_room_room_account_cannot_root "the room account cannot be root. Set ROOM_USER to the account that runs the voice and the screen.")"; exit 2; }
USER_UID=$(id -u "$USER_NAME" 2>/dev/null) || { say "room-headless: $(txt S0_1_room_there_no_account_on "there is no account {USER_NAME} on this box." '{USER_NAME}' "$USER_NAME")"; exit 2; }
HOME_DIR=""
if command -v getent >/dev/null 2>&1; then HOME_DIR=$(getent passwd "$USER_NAME" | cut -d: -f6); fi
if [ -z "$HOME_DIR" ] && [ "$USER_NAME" = "$ME" ]; then HOME_DIR="$HOME"; fi
[ -n "$HOME_DIR" ] && [ -d "$HOME_DIR" ] || { say "room-headless: $(txt S0_1_room_home_folder_not_found "the home folder of {USER_NAME} is not found." '{USER_NAME}' "$USER_NAME")"; exit 2; }
RUNTIME="$RUNTIME_ROOT/$USER_UID"
VENV="${ROOM_VENV:-$HOME_DIR/statecraft-voice/venv}"
UNIT_DIR="$HOME_DIR/.config/systemd/user"
KEY_FILE="$HOME_DIR/.config/statecraft-voice/api_key"

if [ "$USER_NAME" != "$ME" ] && [ "$MY_UID" != 0 ]; then
  say "room-headless: $(txt S0_1_room_run_as_or_as "run this as {USER_NAME}, or as root with ROOM_USER={USER_NAME}." '{USER_NAME}' "$USER_NAME")"
  exit 2
fi

# as_user: a command as the room account, in its own session (its systemd user manager and its sound).
as_user() {
  if [ "$USER_NAME" = "$ME" ]; then
    env XDG_RUNTIME_DIR="$RUNTIME" DBUS_SESSION_BUS_ADDRESS="unix:path=$RUNTIME/bus" "$@"
  else
    runuser -u "$USER_NAME" -- env HOME="$HOME_DIR" XDG_RUNTIME_DIR="$RUNTIME" DBUS_SESSION_BUS_ADDRESS="unix:path=$RUNTIME/bus" "$@"
  fi
}
# as_root: a command that changes the system. sudo asks for a password only when ROOM_YES is not 1.
as_root() {
  if [ "$MY_UID" = 0 ]; then "$@"
  elif [ "${ROOM_YES:-0}" = 1 ]; then sudo -n "$@"
  else sudo "$@"
  fi
}

say "$(txt S0_1_room_room_voice_for_account "Room voice for the account {USER_NAME} (home {HOME_DIR}), code folder {APP_DIR}." '{USER_NAME}' "$USER_NAME" '{HOME_DIR}' "$HOME_DIR" '{APP_DIR}' "$APP_DIR")"
[ "$SPEECH" != node ] || say "$(txt S0_1_room_speech_text_and_speech "Speech to text and speech output run on the node at {NODE_URL}. This box runs the wake word, the microphone and the speaker." '{NODE_URL}' "$NODE_URL")"
if [ "${ROOM_YES:-0}" != 1 ]; then
  # /dev/tty exists with no terminal too (nohup, a service), and opening it fails there. The
  # test opens it in a subshell, so a box with no terminal prints no error.
  if ( : < /dev/tty ) 2>/dev/null && ( : > /dev/tty ) 2>/dev/null; then
    printf '%s ' "$(txt S0_1_room_ask "Set up the room voice for {USER} on this box? [Y/n]" '{USER}' "$USER_NAME")" > /dev/tty
    read -r answer < /dev/tty || answer=n
    case "$answer" in ""|y|Y|yes|Yes) ;; *) say "$(txt S0_1_room_nothing_was_changed "Nothing was changed.")"; exit 0 ;; esac
  else
    say "$(txt S0_1_room_no_terminal_ask_with "No terminal to ask. With no terminal the answer is no, so nothing was changed. Run again with ROOM_YES=1 to set up without a question.")"
    exit 2
  fi
fi

# ---------------------------------------------------------------- 1. programs
step "$(txt S0_1_room_1_programs "1. Programs")"
missing_pkgs=""
need() { command -v "$1" >/dev/null 2>&1 || missing_pkgs="$missing_pkgs $2"; }
need python3 python3
need ffmpeg ffmpeg
need ffplay ffmpeg
need pipewire pipewire
need pipewire-pulse pipewire-pulse
need wireplumber wireplumber
need wpctl wireplumber
need pw-dump pipewire-bin
if command -v python3 >/dev/null 2>&1 && ! python3 -c "import venv, ensurepip" >/dev/null 2>&1; then missing_pkgs="$missing_pkgs python3-venv"; fi
missing_pkgs=$(printf '%s\n' $missing_pkgs | sort -u | tr '\n' ' ' | sed 's/ *$//')
if [ -z "$missing_pkgs" ]; then
  note "$(txt S0_1_room_all_programs_there "All programs are there.")"
elif [ "$INSTALL_PACKAGES" = yes ] && command -v apt-get >/dev/null 2>&1; then
  # Another package program can hold the package lock (the daily update of the box, or a
  # second install). apt-get waits for it: ROOM_APT_LOCK_SECONDS, default 300. A box that
  # updates itself holds the lock for some minutes at most; a longer wait is set by the variable.
  apt_wait="${ROOM_APT_LOCK_SECONDS:-300}"
  case "$apt_wait" in ''|*[!0-9]*) apt_wait=300 ;; esac
  note "$(txt S0_1_room_installing_waits_at_most "Installing: {PACKAGES} (waits at most {SECONDS} seconds when another package program runs)" '{PACKAGES}' "$missing_pkgs" '{SECONDS}' "$apt_wait")"
  apt_log=$(mktemp 2>/dev/null || echo "/tmp/room-headless-apt.$$")
  # shellcheck disable=SC2086
  if as_root env DEBIAN_FRONTEND=noninteractive apt-get -o "DPkg::Lock::Timeout=$apt_wait" install -y $missing_pkgs >"$apt_log" 2>&1; then
    note "$(txt S0_1_room_installed "Installed.")"
  else
    # The real words of apt-get: its error lines, or its last lines when it gave no error line.
    apt_err=$(grep -E '^(E|W):' "$apt_log" 2>/dev/null | head -n 8)
    [ -n "$apt_err" ] || apt_err=$(tail -n 8 "$apt_log" 2>/dev/null)
    note "$(txt S0_1_room_apt_get_said "apt-get said:")"
    printf '%s\n' "$apt_err" | while IFS= read -r line; do [ -n "$line" ] && note "  $line"; done
    case "$apt_err" in
      *"Could not get lock"*|*"Unable to acquire"*|*"is held by process"*)
        not_done "$(txt S0_1_room_programs_could_not_installed "the programs {PACKAGES} could not be installed: another package program held the package lock for more than {SECONDS} seconds. Wait until it ends, then install them: sudo apt-get install {PACKAGES}" '{PACKAGES}' "$missing_pkgs" '{SECONDS}' "$apt_wait")" ;;
      *)
        not_done "$(txt S0_1_room_programs_could_not_installed_apt "the programs {PACKAGES} could not be installed. apt-get said why in the lines above. Install them: sudo apt-get install {PACKAGES}" '{PACKAGES}' "$missing_pkgs")" ;;
    esac
  fi
  rm -f "$apt_log"
else
  not_done "$(txt S0_1_room_these_programs_absent_install "these programs are absent: {PACKAGES}. Install them with the package program of this box." '{PACKAGES}' "$missing_pkgs")"
fi

# ---------------------------------------------------------------- 2. linger
step "$(txt S0_1_room_2_services_run_with "2. Services of {USER_NAME} run with nobody signed in (linger)" '{USER_NAME}' "$USER_NAME")"
linger=$(loginctl show-user "$USER_NAME" --property=Linger --value 2>/dev/null || true)
if [ "$linger" = yes ]; then
  note "$(txt S0_1_room_linger_already_on "Linger is already on.")"
elif as_root loginctl enable-linger "$USER_NAME"; then
  note "$(txt S0_1_room_linger_on "Linger is on.")"
else
  not_done "$(txt S0_1_room_linger_could_not_turned "linger could not be turned on. Run: sudo loginctl enable-linger {USER_NAME}" '{USER_NAME}' "$USER_NAME")"
fi
i=0
while [ ! -d "$RUNTIME" ] && [ "$i" -lt 10 ]; do sleep 1; i=$((i + 1)); done
[ -d "$RUNTIME" ] || not_done "$(txt S0_1_room_session_did_not_start "the session of {USER_NAME} did not start ({RUNTIME} is absent). Restart the box, then run this script again." '{USER_NAME}' "$USER_NAME" '{RUNTIME}' "$RUNTIME")"

# ---------------------------------------------------------------- the realtime service (rtkit)
# Each sound program asks rtkit for realtime priority when it starts, and waits up to 25 seconds for
# the answer. rtkit limits its own user number to 3 processes (RLIMIT_NPROC). The kernel counts every
# process of that number on the box, in containers too. The nginx container runs as 101, and on some
# boxes rtkit is also 101: rtkit then cannot start, and every sound command waits (Voyager
# 2026-12-22, W-1032). The drop-in keeps the bound on rtkit alone: systemd counts the tasks of the
# service itself (TasksMax), not those of the user number.
RTKIT_DIR="${ROOM_SYSTEMD_DIR:-/etc/systemd/system}/rtkit-daemon.service.d"
RTKIT_FILE="$RTKIT_DIR/statecraft-own-limit.conf"
RTKIT_UNIT="${ROOM_RTKIT_UNIT:-}"
if [ -z "$RTKIT_UNIT" ]; then
  for f in /usr/lib/systemd/system/rtkit-daemon.service /lib/systemd/system/rtkit-daemon.service; do
    if [ -f "$f" ]; then RTKIT_UNIT="$f"; break; fi
  done
fi
if [ -n "$RTKIT_UNIT" ] && [ -f "$RTKIT_UNIT" ]; then
  rtkit_exec=$(sed -n 's/^ExecStart=//p' "$RTKIT_UNIT" | head -n 1)
  rtkit_text="[Service]
ExecStart=
ExecStart=$rtkit_exec --no-limit-resources
TasksMax=8
LimitNOFILE=50"
  if [ -z "$rtkit_exec" ]; then
    :
  elif [ "$(cat "$RTKIT_FILE" 2>/dev/null)" = "$rtkit_text" ]; then
    note "$(txt S0_1_room_realtime_service_sound_set "The realtime service of the sound is set for a box with containers.")"
  elif as_root mkdir -p "$RTKIT_DIR" \
    && as_root sh -c 'printf "%s\n" "$1" > "$2" && chmod 644 "$2"' _ "$rtkit_text" "$RTKIT_FILE" \
    && as_root systemctl daemon-reload && as_root systemctl reset-failed rtkit-daemon.service \
    && as_root systemctl restart rtkit-daemon.service; then
    note "$(txt S0_1_room_realtime_service_sound_rtkit "The realtime service of the sound (rtkit) is set for a box with containers and started.")"
  else
    not_done "$(txt S0_1_room_realtime_service_sound_rtkit_did "the realtime service of the sound (rtkit) did not start, so a sound command can wait up to 25 seconds. Look at: sudo systemctl status rtkit-daemon.service")"
  fi
fi

# ---------------------------------------------------------------- user units: run, start, stay up
# A unit counts as on only when it runs (is-active). A unit that is turned on (enabled) and does not
# run is started. Each unit started in this run is checked again after a wait: it stays up when it
# still runs and systemd did not start it again in the wait. A unit that does not stay up is named
# with the last lines of its journal.
STARTED=""
unit_restarts() { as_user systemctl --user show -p NRestarts --value "$1" 2>/dev/null | tr -d '\r'; }
# secs_of "1min 30s": whole seconds of a systemd time span, rounded up; empty when it cannot be read.
secs_of() {
  printf '%s\n' "$1" | awk '{
    t = 0; ok = 1
    for (i = 1; i <= NF; i++) {
      v = $i; m = 0
      if (v ~ /^[0-9.]+us$/) m = 0.000001; else if (v ~ /^[0-9.]+ms$/) m = 0.001
      else if (v ~ /^[0-9.]+min$/) m = 60; else if (v ~ /^[0-9.]+h$/) m = 3600
      else if (v ~ /^[0-9.]+s$/) m = 1
      if (!m) { ok = 0; break }
      sub(/[a-z]+$/, "", v); t += v * m
    }
    if (ok && t > 0) printf "%d\n", (t == int(t)) ? t : int(t) + 1
  }'
}
# The wait of the stay-up check: ROOM_SETTLE_SECONDS, else the window in which systemd counts the
# starts of a unit (StartLimitIntervalUSec of each started unit, the largest). A unit that fails
# and is started again by systemd inside that window is the restart loop this check looks for.
# When systemd gives no window, its own default is used: DefaultStartLimitIntervalSec=10s.
settle_seconds() {
  case "${ROOM_SETTLE_SECONDS:-}" in ''|*[!0-9]*) ;; *) printf '%s' "$ROOM_SETTLE_SECONDS"; return ;; esac
  _ss_max=0
  for _ss_e in $STARTED; do
    _ss_w=$(secs_of "$(as_user systemctl --user show -p StartLimitIntervalUSec --value "${_ss_e%%=*}" 2>/dev/null | tr -d '\r')")
    [ -n "$_ss_w" ] || _ss_w=10
    [ "$_ss_w" -le "$_ss_max" ] || _ss_max=$_ss_w
  done
  [ "$_ss_max" -gt 0 ] || _ss_max=10
  printf '%s' "$_ss_max"
}
# unit_journal UNIT: the last lines of the journal of a user unit (ROOM_JOURNAL_LINES, default 10).
# The journal of the account is read first. A box that keeps no journal per account has the lines
# in the journal of the system, which root and the groups adm and systemd-journal can read.
unit_journal() {
  _uj_n="${ROOM_JOURNAL_LINES:-10}"
  case "$_uj_n" in ''|*[!0-9]*) _uj_n=10 ;; esac
  _uj=$(as_user journalctl --user -u "$1" -n "$_uj_n" --no-pager -o short-iso 2>/dev/null | grep -v -e '^-- ' -e '^No journal files')
  [ -n "$_uj" ] || _uj=$(journalctl --user-unit "$1" "_UID=$USER_UID" -n "$_uj_n" --no-pager -o short-iso 2>/dev/null | grep -v -e '^-- ' -e '^No journal files')
  if [ -n "$_uj" ]; then
    printf '%s\n' "$_uj" | while IFS= read -r line; do note "  $line"; done
  else
    note "  $(txt S0_1_room_unit_no_journal "No journal lines of {UNIT} were found." '{UNIT}' "$1")"
  fi
}
# run_unit UNIT: turn the unit on when it is off, start it when it does not run.
run_unit() {
  _ru_new=0
  case "$(as_user systemctl --user is-enabled "$1" 2>/dev/null | tr -d '\r')" in
    enabled|enabled-runtime|static|indirect|alias|linked|linked-runtime|generated) ;;
    *)
      if ! as_user systemctl --user enable "$1" >/dev/null 2>&1; then
        not_done "$(txt S0_1_room_unit_no_enable "{UNIT} could not be turned on. Run as {USER}: systemctl --user enable --now {UNIT}" '{UNIT}' "$1" '{USER}' "$USER_NAME")"
        return 1
      fi
      _ru_new=1 ;;
  esac
  if as_user systemctl --user is-active --quiet "$1"; then
    note "$(txt S0_1_room_unit_runs "{UNIT} runs." '{UNIT}' "$1")"
    return 0
  fi
  _ru_r=$(unit_restarts "$1")
  if as_user systemctl --user start "$1" >/dev/null 2>&1; then
    if [ "$_ru_new" = 1 ]; then note "$(txt S0_1_room_unit_turned_on "{UNIT} is turned on and started." '{UNIT}' "$1")"
    else note "$(txt S0_1_room_unit_started "{UNIT} was turned on but did not run. It is started now." '{UNIT}' "$1")"
    fi
    STARTED="$STARTED $1=${_ru_r:-0}"
  else
    not_done "$(txt S0_1_room_unit_no_start "{UNIT} could not be started. Run as {USER}: systemctl --user start {UNIT}" '{UNIT}' "$1" '{USER}' "$USER_NAME")"
    unit_journal "$1"
    return 1
  fi
}
# settle: one wait for every unit started since the last check, then the check of each.
settle() {
  [ -n "$STARTED" ] || return 0
  _st_w=$(settle_seconds)
  note "$(txt S0_1_room_settle "Checking that the started services stay up ({SECONDS} seconds)..." '{SECONDS}' "$_st_w")"
  _st_i=0
  while [ "$_st_i" -lt "$_st_w" ]; do sleep 1; _st_i=$((_st_i + 1)); done
  for _st_e in $STARTED; do
    _st_u="${_st_e%%=*}"; _st_r0="${_st_e#*=}"
    _st_r1=$(unit_restarts "$_st_u")
    if as_user systemctl --user is-active --quiet "$_st_u" && [ "${_st_r1:-0}" = "$_st_r0" ]; then
      note "$(txt S0_1_room_unit_runs "{UNIT} runs." '{UNIT}' "$_st_u")"
    else
      note "$(txt S0_1_room_unit_not_up "{UNIT} does not stay up. The last lines of its journal:" '{UNIT}' "$_st_u")"
      unit_journal "$_st_u"
      not_done "$(txt S0_1_room_unit_not_up_short "{UNIT} does not stay up. The lines of its journal are above. Read more as {USER}: journalctl --user -u {UNIT} -n 50" '{UNIT}' "$_st_u" '{USER}' "$USER_NAME")"
    fi
  done
  STARTED=""
}

# ---------------------------------------------------------------- 3. sound session
step "$(txt S0_1_room_3_sound_session_pipewire "3. Sound session of {USER_NAME} (PipeWire, pipewire-pulse, WirePlumber)" '{USER_NAME}' "$USER_NAME")"
for u in pipewire.socket pipewire-pulse.socket wireplumber.service; do
  run_unit "$u"
done
settle

# ---------------------------------------------------------------- the sound output
# sound_helper sources DUMP: the PipeWire names of the microphones (Audio/Source) in a pw-dump file.
# sound_helper plan DUMP MARKER WANT DRM: what to do with the default output, as KEY=value lines.
#   MARKER  the output this script set before (the marker file), or empty
#   WANT    ROOM_SINK, the output a person names, or empty
#   DRM     the numbers of the HDMI connectors with a display (1 for HDMI-A-1), from /sys/class/drm
# A person's choice is the configured default (wpctl set-default) when it is not the one in the
# marker file: this script set that one. The choice is kept, also while that output is not plugged in.
# sound_helper configured DUMP: the configured default output. A set-default is checked with this key:
# WirePlumber changes the effective key (default.audio.sink) a moment after it.
# An output is HDMI with a display when PipeWire says its HDMI port is available, or when PipeWire
# cannot tell and the kernel says an HDMI connector has a display.
# The Python code is one single-quoted shell word, so it holds no single quote. A heredoc is not
# used: a heredoc above 4 KB reaches python3 empty under the dash of Git for Windows (the tests).
SOUND_PY='import json, re, sys
mode, path = sys.argv[1], sys.argv[2]
try:
    with open(path) as f:
        objs = json.load(f)
except Exception:
    print("action=nosession")
    sys.exit(0)
nodes, devices, meta = {}, {}, {}
for o in objs if isinstance(objs, list) else []:
    t = o.get("type", "")
    info = o.get("info") or {}
    if t.endswith("Interface:Node"):
        nodes[o.get("id")] = info.get("props") or {}
    elif t.endswith("Interface:Device"):
        devices[o.get("id")] = info
    elif t.endswith("Interface:Metadata"):
        props = o.get("props") or info.get("props") or {}
        if props.get("metadata.name") != "default":
            continue
        for m in o.get("metadata") or []:
            v = m.get("value")
            if isinstance(v, str):
                try:
                    v = json.loads(v)
                except ValueError:
                    pass
            if isinstance(v, dict):
                v = v.get("name", "")
            meta[m.get("key")] = v or ""
if mode == "configured":
    print(meta.get("default.configured.audio.sink", ""))
    sys.exit(0)
if mode == "sources":
    for p in nodes.values():
        if p.get("media.class") == "Audio/Source":
            print(p.get("node.name", ""))
    sys.exit(0)
marker, want, drm = sys.argv[3], sys.argv[4], set(sys.argv[5].split())
def desc(p):
    return p.get("node.description") or p.get("node.nick") or p.get("node.name", "")
def hdmi(p):
    return "hdmi" in " ".join(str(p.get(k, "")) for k in ("node.name", "node.description", "api.alsa.path", "device.profile.name")).lower()
def card_port(p):
    """The HDMI connector of an output, 1 for HDMI-A-1, when the card name says it (vc4-hdmi-0). Else None."""
    m = re.search(r"hdmi-?(\d)\b", " ".join(str(p.get(k, "")) for k in ("alsa.card_name", "api.alsa.card.name", "alsa.id")).lower())
    return str(int(m.group(1)) + 1) if m else None
def available(p):
    try:
        dev = devices.get(int(p.get("device.id"))) or {}
    except (TypeError, ValueError):
        dev = {}
    cpd = p.get("card.profile.device")
    seen = []
    for r in (dev.get("params") or {}).get("EnumRoute") or []:
        if r.get("direction") != "Output" or "hdmi" not in str(r.get("name", "")).lower():
            continue
        if cpd is not None and r.get("devices") and int(cpd) not in [int(x) for x in r.get("devices")]:
            continue
        seen.append(str(r.get("available", "unknown")))
    if "yes" in seen:
        return "yes"
    if seen and all(s == "no" for s in seen):
        return "no"
    return "unknown"
def connected(p):
    a = available(p)
    if a == "yes":
        return True
    if a == "no":
        return False
    port = card_port(p)
    return bool(drm) and (port is None or port in drm)
sinks = {i: p for i, p in nodes.items() if p.get("media.class") == "Audio/Sink"}
by_name = {p.get("node.name"): (i, p) for i, p in sinks.items()}
configured = meta.get("default.configured.audio.sink", "")
effective = meta.get("default.audio.sink", "") or configured
def out(**kv):
    for k, v in kv.items():
        print("%s=%s" % (k, v))
cur = by_name.get(effective)
out(cur_name=effective, cur_desc=desc(cur[1]) if cur else effective)
if not sinks:
    out(action="nosinks")
    sys.exit(0)
if want:
    if want not in by_name:
        out(action="missing")
    elif effective == want:
        out(action="none", reason="env")
    else:
        i, p = by_name[want]
        out(action="set", reason="env", target_id=i, target_name=want, target_desc=desc(p))
    sys.exit(0)
if cur and hdmi(cur[1]) and connected(cur[1]):
    out(action="none")
    sys.exit(0)
good = [(available(p) == "yes", int(p.get("priority.session", 0) or 0), i) for i, p in sinks.items() if hdmi(p) and connected(p)]
good.sort(reverse=True)
if configured and configured != marker:
    out(action="keep", hdmi_id=good[0][2] if good else "", chosen=configured, chosen_here="yes" if configured in by_name else "no")
    sys.exit(0)
if good:
    good.sort(reverse=True)
    i = good[0][2]
    out(action="set", target_id=i, target_name=sinks[i].get("node.name", ""), target_desc=desc(sinks[i]))
    sys.exit(0)
# No HDMI output: a sound card can have an HDMI setting (profile) that is not on. The setting that
# keeps the input of the current setting comes first, then the priority of the card.
for di, info in devices.items():
    if (info.get("props") or {}).get("media.class") != "Audio/Device":
        continue
    params = info.get("params") or {}
    active = ((params.get("Profile") or [{}])[0] or {}).get("name", "")
    inp = re.search(r"(input:[^+]+)", active)
    cands = []
    for pr in params.get("EnumProfile") or []:
        name = str(pr.get("name", ""))
        if "hdmi" not in name or name == active or name.startswith("pro-"):
            continue
        av = str(pr.get("available", "unknown"))
        if av == "no" or (av != "yes" and not drm):
            continue
        cands.append((bool(inp) and inp.group(1) in name, av == "yes", int(pr.get("priority", 0) or 0), pr.get("index"), name))
    if cands:
        cands.sort(reverse=True)
        out(action="profile", dev_id=di, prof_index=cands[0][3], prof_name=cands[0][4])
        sys.exit(0)
out(action="nohdmi")'
sound_helper() { python3 -c "$SOUND_PY" "$@"; }
pv() { sed -n "s/^$1=//p" "$2" | head -n 1; }
# sound_output: make an HDMI output with a connected display the default, keep a person's choice,
# and say which output is used. The marker file holds the output this script set.
sound_output() {
  if [ "${ROOM_SINK:-}" = keep ]; then
    note "$(txt S0_1_room_sound_env_keep "ROOM_SINK=keep, so the sound output is not changed.")"
    return 0
  fi
  if ! command -v pw-dump >/dev/null 2>&1 || ! command -v wpctl >/dev/null 2>&1 || ! command -v python3 >/dev/null 2>&1; then
    not_done "$(txt S0_1_room_sound_no_tools "pw-dump, wpctl or python3 is absent, so the sound output is not checked. Install pipewire-bin and wireplumber.")"
    return 1
  fi
  _so_marker_file="$HOME_DIR/.config/statecraft-voice/sound-output"
  _so_marker=$(cat "$_so_marker_file" 2>/dev/null | tr -d '\r\n')
  _so_drm=""
  for _so_f in "${ROOM_DRM_DIR:-/sys/class/drm}"/card*-HDMI-A-*/status; do
    [ -r "$_so_f" ] || continue
    [ "$(cat "$_so_f" 2>/dev/null | tr -d '\r\n ')" = connected ] || continue
    _so_c=$(basename "$(dirname "$_so_f")"); _so_drm="$_so_drm ${_so_c##*-}"
  done
  _so_plan="$SOUND_DUMP.plan"
  _so_pass=0
  while :; do
    _so_pass=$((_so_pass + 1))
    if ! read_sound; then
      not_done "$(txt S0_1_room_sound_no_session "The sound session of {USER} does not answer, so the sound output is not checked." '{USER}' "$USER_NAME")"
      return 1
    fi
    sound_helper plan "$SOUND_DUMP" "$_so_marker" "${ROOM_SINK:-}" "$_so_drm" | tr -d '\r' > "$_so_plan"
    _so_action=$(pv action "$_so_plan")
    [ "$_so_action" = profile ] && [ "$_so_pass" = 1 ] || break
    # Switch the card to its HDMI setting, then wait for the HDMI output to appear (at most the settle wait).
    if as_user wpctl set-profile "$(pv dev_id "$_so_plan")" "$(pv prof_index "$_so_plan")" >/dev/null 2>&1; then
      note "$(txt S0_1_room_sound_profile "The sound card is switched to its HDMI setting: {PROFILE}." '{PROFILE}' "$(pv prof_name "$_so_plan")")"
      _so_w=$(settle_seconds); _so_i=0
      while [ "$_so_i" -lt "$_so_w" ]; do
        read_sound && sound_helper plan "$SOUND_DUMP" "$_so_marker" "" "$_so_drm" | tr -d '\r' | grep -qx 'action=set' && break
        sleep 1; _so_i=$((_so_i + 1))
      done
    fi
  done
  _so_cur=$(pv cur_desc "$_so_plan"); [ -n "$_so_cur" ] || _so_cur=$(pv cur_name "$_so_plan")
  case "$_so_action" in
    set)
      _so_id=$(pv target_id "$_so_plan"); _so_name=$(pv target_name "$_so_plan"); _so_desc=$(pv target_desc "$_so_plan")
      # The configured key is read again until it names the output, at most the settle wait.
      _so_ok=0
      if as_user wpctl set-default "$_so_id" >/dev/null 2>&1; then
        _so_w=$(settle_seconds); _so_i=0
        while :; do
          if read_sound && [ "$(sound_helper configured "$SOUND_DUMP" | tr -d '\r')" = "$_so_name" ]; then _so_ok=1; break; fi
          [ "$_so_i" -lt "$_so_w" ] || break
          sleep 1; _so_i=$((_so_i + 1))
        done
      fi
      if [ "$_so_ok" = 1 ]; then
        if [ "$(pv reason "$_so_plan")" = env ]; then
          note "$(txt S0_1_room_sound_env "ROOM_SINK is set, so this output is used.")"
        fi
        printf '%s\n' "$_so_name" | as_user sh -c 'mkdir -p "$(dirname "$1")" && cat > "$1"' _ "$_so_marker_file" || true
        note "$(txt S0_1_room_sound_set "Sound now plays on {NAME}: it is HDMI and a display is connected. Before, it played on {OLD}." '{NAME}' "$_so_desc" '{OLD}' "${_so_cur:-no output}")"
        note "$(txt S0_1_room_sound_used "Sound plays on: {NAME}." '{NAME}' "$_so_desc")"
      else
        not_done "$(txt S0_1_room_sound_failed "The sound output could not be set to {NAME}. Run as {USER}: wpctl set-default {ID}" '{NAME}' "$_so_desc" '{USER}' "$USER_NAME" '{ID}' "$_so_id")"
      fi
      ;;
    keep)
      if [ "$(pv chosen_here "$_so_plan")" = no ]; then
        note "$(txt S0_1_room_sound_chosen_absent "A person chose the output {NAME}. It is not connected now. The choice stays." '{NAME}' "$(pv chosen "$_so_plan")")"
      fi
      note "$(txt S0_1_room_sound_used "Sound plays on: {NAME}." '{NAME}' "$_so_cur")"
      _so_id=$(pv hdmi_id "$_so_plan")
      if [ "$(pv chosen_here "$_so_plan")" = no ]; then
        [ -z "$_so_id" ] || note "$(txt S0_1_room_sound_tv_hint "To play sound on the TV, run as {USER}: wpctl set-default {ID}" '{USER}' "$USER_NAME" '{ID}' "$_so_id")"
      else
        [ -z "$_so_id" ] || note "$(txt S0_1_room_sound_kept "A person chose this output, so it stays. To play sound on the TV, run as {USER}: wpctl set-default {ID}" '{USER}' "$USER_NAME" '{ID}' "$_so_id")"
      fi
      ;;
    none)
      [ "$(pv reason "$_so_plan")" != env ] || note "$(txt S0_1_room_sound_env "ROOM_SINK is set, so this output is used.")"
      note "$(txt S0_1_room_sound_used "Sound plays on: {NAME}." '{NAME}' "$_so_cur")"
      ;;
    missing)
      not_done "$(txt S0_1_room_sound_missing "ROOM_SINK={NAME} is not a sound output of this box. To see the outputs, run as {USER}: wpctl status" '{NAME}' "$ROOM_SINK" '{USER}' "$USER_NAME")"
      ;;
    nosinks)
      note "$(txt S0_1_room_sound_none "This box has no sound output in the sound session.")"
      ;;
    nosession)
      not_done "$(txt S0_1_room_sound_no_session "The sound session of {USER} does not answer, so the sound output is not checked." '{USER}' "$USER_NAME")"
      ;;
    *)
      note "$(txt S0_1_room_sound_no_hdmi "No HDMI output with a connected display was found. The sound output is not changed.")"
      [ -z "$_so_cur" ] || note "$(txt S0_1_room_sound_used "Sound plays on: {NAME}." '{NAME}' "$_so_cur")"
      ;;
  esac
}

# ---------------------------------------------------------------- 4. microphone and speaker
step "$(txt S0_1_room_4_microphone_speaker_and "4. Microphone, speaker and sound output")"
mic_found=""; speaker_found=""
for f in "$SND_DIR"/pcmC*D*c; do [ -e "$f" ] && mic_found="$f"; done
for f in "$SND_DIR"/pcmC*D*p; do [ -e "$f" ] && speaker_found="$f"; done
# The sound session is read with pw-dump (pipewire-bin). pactl is not on Debian 13 minimal.
SOUND_DUMP=$(mktemp 2>/dev/null || echo "/tmp/room-headless-pw.$$")
read_sound() { as_user pw-dump > "$SOUND_DUMP" 2>/dev/null && [ -s "$SOUND_DUMP" ]; }
if [ -n "${ROOM_MIC:-}" ]; then
  if command -v pw-dump >/dev/null 2>&1 && command -v python3 >/dev/null 2>&1 && read_sound; then
    if sound_helper sources "$SOUND_DUMP" | tr -d '\r' | grep -Fxq "$ROOM_MIC"; then
      mic_found="$ROOM_MIC"
      note "$(txt S0_1_room_microphone_there "The microphone {ROOM_MIC} is there." '{ROOM_MIC}' "$ROOM_MIC")"
    else
      mic_found=""
      not_done "$(txt S0_1_room_microphone_not_in_sound "the microphone {ROOM_MIC} is not in the sound session. Plug it in, or check the name: wpctl status" '{ROOM_MIC}' "$ROOM_MIC")"
    fi
  elif command -v pactl >/dev/null 2>&1; then
    if as_user env PULSE_SERVER="unix:$RUNTIME/pulse/native" pactl list short sources 2>/dev/null | cut -f2 | grep -Fxq "$ROOM_MIC"; then
      # A Bluetooth or network microphone has no capture device in the sound device folder. The sound session is enough.
      mic_found="$ROOM_MIC"
      note "$(txt S0_1_room_microphone_there "The microphone {ROOM_MIC} is there." '{ROOM_MIC}' "$ROOM_MIC")"
    else
      mic_found=""
      not_done "$(txt S0_1_room_microphone_not_in_sound_session "the microphone {ROOM_MIC} is not in the sound session. Plug it in, or check the name: pactl list short sources" '{ROOM_MIC}' "$ROOM_MIC")"
    fi
  else
    note "$(txt S0_1_room_pw_dump_and_pactl "pw-dump and pactl are absent, so the name {ROOM_MIC} is not checked. A sound input device is checked instead." '{ROOM_MIC}' "$ROOM_MIC")"
  fi
fi
if [ -z "$mic_found" ]; then
  case "$NOT_DONE" in *"the microphone"*) ;; *) not_done "$(txt S0_1_room_no_microphone_found_in "no microphone found in {SND_DIR}. Plug in a USB microphone, then run this script again." '{SND_DIR}' "$SND_DIR")" ;; esac
else
  note "$(txt S0_1_room_microphone_there_2 "A microphone is there.")"
fi
if [ -z "$speaker_found" ]; then not_done "$(txt S0_1_room_no_speaker_found_in "no speaker found in {SND_DIR}. Connect the TV or a speaker, then run this script again." '{SND_DIR}' "$SND_DIR")"
else note "$(txt S0_1_room_speaker_there "A speaker is there.")"
fi
sound_output
rm -f "$SOUND_DUMP" "$SOUND_DUMP.plan"

# ---------------------------------------------------------------- 5. Python environment
step "$(txt S0_1_room_5_python_environment_voice "5. Python environment of the voice loop ({VENV})" '{VENV}' "$VENV")"
# With ROOM_SPEECH=node the requirements are requirements-satellite.txt: the wake word package only.
req_sum=$(cksum < "$REQ_FILE" | cut -d' ' -f1-2)
stamp="$VENV/.statecraft-requirements"
if [ -x "$VENV/bin/python" ] && [ "$(cat "$stamp" 2>/dev/null)" = "$req_sum" ]; then
  note "$(txt S0_1_room_already_made_with_current "Already made, with the current requirements.")"
elif ! command -v python3 >/dev/null 2>&1; then
  not_done "$(txt S0_1_room_python_environment_was_not "the Python environment was not made: python3 is absent.")"
elif as_user python3 -m venv "$VENV" \
     && as_user "$VENV/bin/pip" install --no-cache-dir -q -r "$REQ_FILE" \
     && printf '%s\n' "$req_sum" | as_user sh -c 'cat > "$1"' _ "$stamp"; then
  note "$(txt S0_1_room_made_and_requirements_installed "Made, and the requirements are installed ({FILE})." '{FILE}' "$(basename "$REQ_FILE")")"
else
  not_done "$(txt S0_1_room_python_environment_could_not "the Python environment could not be made. Run as {USER_NAME}: python3 -m venv {VENV} && {VENV}/bin/pip install -r {REQ_FILE}" '{USER_NAME}' "$USER_NAME" '{VENV}' "$VENV" '{REQ_FILE}' "$REQ_FILE")"
fi

# ---------------------------------------------------------------- 6. user services
step "$(txt S0_1_room_6_voice_and_device "6. Voice and device control services of {USER_NAME}" '{USER_NAME}' "$USER_NAME")"
# fill: the text of a unit with the paths of this box in place of the paths in the code folder.
fill() {
  sed -e "s#%h/statecraft-voice/venv#$VENV#g" -e "s#%h/statecraft-voice/app#$APP_DIR#g" -e "s#%h#$HOME_DIR#g" "$1"
}
changed=0; CHANGED_UNITS=""
# write_text DEST LABEL UNIT TEXT: writes TEXT to DEST as the room account, only when it differs.
# UNIT is the unit that starts again when the file changed.
write_text() {
  _wt_text="$4"
  if [ -f "$1" ] && [ "$(cat "$1")" = "$_wt_text" ]; then
    note "$(txt S0_1_room_up_date "{NAME} is up to date." '{NAME}' "$2")"
    return 0
  fi
  if as_user mkdir -p "$(dirname "$1")" && printf '%s\n' "$_wt_text" | as_user sh -c 'cat > "$1"' _ "$1"; then
    note "$(txt S0_1_room_written "{NAME} written: {NAME_2}" '{NAME}' "$2" '{NAME_2}' "$1")"
    changed=1; CHANGED_UNITS="$CHANGED_UNITS $3"
  else
    not_done "$(txt S0_1_room_could_not_written "{NAME} could not be written to {FOLDER}." '{NAME}' "$2" '{FOLDER}' "$(dirname "$1")")"
    return 1
  fi
}
write_unit() {
  [ -f "$1" ] || { not_done "$(txt S0_1_room_unit_absent_in_code "the unit {NAME} is absent in the code folder." '{NAME}' "$1")"; return 1; }
  write_text "$UNIT_DIR/$(basename "$1")" "$(basename "$1")" "$(basename "$1")" "# Written by scripts/install/room-headless.sh for $USER_NAME. Run the script again after a move of the code folder.
$(fill "$1")"
}
# USB drives, Bluetooth and the headset buttons of the box, for this account (W-0741, W-0730). It says
# what it did, and what it could not do. The voice works without them.
if [ -r "$APP_DIR/scripts/install/box-devices.sh" ]; then
  as_root env BOXDEV_INSTALL_PACKAGES="$INSTALL_PACKAGES" sh "$APP_DIR/scripts/install/box-devices.sh" --user "$USER_NAME" \
    || not_done "$(txt S0_1_kiosk_box_devices "USB drives, Bluetooth or the headset buttons are not ready. The lines above say why.")"
fi
voice_ok=0; device_ok=0
write_unit "$VOICE_DIR/statecraft-voice.service" && voice_ok=1
write_unit "$APP_DIR/device-control/statecraft-device.service" && device_ok=1
# The voice loop stops at its start when the box is not paired (no key file), and systemd starts it
# again every RestartSec (5 s) without end: five starts never fall in its 10 s start window. So the
# loop starts only when the key file is there. A box that is paired later starts it by hand or at
# the next start of the box.
if [ "$voice_ok" = 1 ]; then
  write_text "$UNIT_DIR/statecraft-voice.service.d/statecraft-paired.conf" "statecraft-voice.service.d/statecraft-paired.conf" statecraft-voice.service \
    "# Written by scripts/install/room-headless.sh for $USER_NAME. The voice loop starts only on a paired box.
# The mode comes from ROOM_SPEECH: full (box) runs speech on this box, satellite (node) sends it to the node.
[Unit]
ConditionPathExists=$KEY_FILE
[Service]
Environment=STATECRAFT_VOICE_MODE=$VOICE_MODE" || voice_ok=0
fi
# ROOM_SPEECH=node: the settings of the voice loop name the node. The pairing program (statecraft_voice.pair)
# reads the same file, so the code is asked from the node. Other values in the file stay as they are.
SETTINGS_FILE="$HOME_DIR/.config/statecraft-voice/settings.json"
SETTINGS_PY='import json, sys
path, node, mode = sys.argv[1], sys.argv[2], sys.argv[3]
try:
    with open(path) as f:
        d = json.load(f)
    if not isinstance(d, dict):
        d = {}
except (OSError, ValueError):
    d = {}
d["mode"] = mode
d["api_url"] = node + "/api/v1/assistant/voice"
print(json.dumps(d, indent=2, sort_keys=True))'
if [ "$voice_ok" = 1 ] && [ "$SPEECH" = node ]; then
  if settings_text=$(python3 -c "$SETTINGS_PY" "$SETTINGS_FILE" "$NODE_URL" "$VOICE_MODE" 2>/dev/null | tr -d '\r') && [ -n "$settings_text" ]; then
    write_text "$SETTINGS_FILE" "settings.json (mode satellite, node $NODE_URL)" statecraft-voice.service "$settings_text" || voice_ok=0
  else
    not_done "$(txt S0_1_room_voice_settings_could_not "the voice settings could not be made: python3 did not run. Set \"mode\": \"satellite\" and \"api_url\": \"{NODE_URL}/api/v1/assistant/voice\" in {SETTINGS_FILE}" '{NODE_URL}' "$NODE_URL" '{SETTINGS_FILE}' "$SETTINGS_FILE")"
    voice_ok=0
  fi
fi
if [ "$changed" = 1 ]; then as_user systemctl --user daemon-reload >/dev/null 2>&1 || true; fi
# turn_on UNIT: a unit that runs and whose file changed is started again; else run_unit.
turn_on() {
  case " $CHANGED_UNITS " in
    *" $1 "*)
      if as_user systemctl --user is-active --quiet "$1"; then
        _to_r=$(unit_restarts "$1")
        if as_user systemctl --user restart "$1" >/dev/null 2>&1; then
          note "$(txt S0_1_room_unit_restarted "{UNIT} is started again, because its file changed." '{UNIT}' "$1")"
          STARTED="$STARTED $1=${_to_r:-0}"
          return 0
        fi
      fi ;;
  esac
  run_unit "$1"
}
[ "$device_ok" = 1 ] && turn_on statecraft-device.service
if [ "$voice_ok" = 1 ]; then
  if [ -f "$KEY_FILE" ]; then
    turn_on statecraft-voice.service
  else
    # With no key the loop does not start. It is turned on now and starts once the box is paired.
    case "$(as_user systemctl --user is-enabled statecraft-voice.service 2>/dev/null | tr -d '\r')" in
      enabled) ;;
      *) as_user systemctl --user enable statecraft-voice.service >/dev/null 2>&1 \
           || not_done "$(txt S0_1_room_unit_no_enable "{UNIT} could not be turned on. Run as {USER}: systemctl --user enable --now {UNIT}" '{UNIT}' statecraft-voice.service '{USER}' "$USER_NAME")" ;;
    esac
    note "$(txt S0_1_room_voice_waits "statecraft-voice.service is turned on. It starts when the box is paired.")"
    later "$(txt S0_1_room_pair_voice_with_person "pair the voice with a person: cd {VOICE_DIR} && {VENV}/bin/python -m statecraft_voice.pair \"Living room\". Type the code on the node under Settings, Apps and devices, and allow Voice. Then: systemctl --user start statecraft-voice" '{VOICE_DIR}' "$VOICE_DIR" '{VENV}' "$VENV")"
    # A screen paired in its browser keeps its key in the browser, where the voice loop cannot read it.
    [ "$SPEECH" != node ] || later "$(txt S0_1_room_voice_needs_its_own "the voice needs its own pairing, also when the screen of this box is paired: the code above asks the node at {NODE_URL}" '{NODE_URL}' "$NODE_URL")"
  fi
fi
settle

# ---------------------------------------------------------------- 7. speech services
step "$(txt S0_1_room_7_speech_text_and "7. Speech to text and speech output (docker-compose.voice-assistant.yml)")"
ENV_FILE="$APP_DIR/.env"
# NODE_PY URL: the status of one call to the node with no key: a number, or "none" when the node did not answer.
NODE_PY='import sys, urllib.request, urllib.error
req = urllib.request.Request(sys.argv[1], headers={"Accept": "application/json"})
try:
    with urllib.request.urlopen(req, timeout=10) as r:
        print(r.status)
except urllib.error.HTTPError as e:
    print(e.code)
except Exception:
    print("none")'
if [ "$SPEECH" = node ]; then
  # No speech service and no change to .env on this box. The node does speech to text and speech output
  # behind its own calls (/api/v1/assistant/satellite), which take only the key of a paired voice device.
  note "$(txt S0_1_room_no_speech_service_installed "No speech service is installed on this box: the node at {NODE_URL} does speech to text and speech output." '{NODE_URL}' "$NODE_URL")"
  node_status=$(python3 -c "$NODE_PY" "$NODE_URL/api/v1/assistant/satellite/hello" 2>/dev/null | tr -d '\r')
  case "$node_status" in
    401|403) note "$(txt S0_1_room_node_answers_its_voice "The node answers its voice calls and asks for the key of a paired device.")" ;;
    200) note "$(txt S0_1_room_node_answers_its_voice_calls "The node answers its voice calls.")" ;;
    404) not_done "$(txt S0_1_room_node_at_has_no "the node at {NODE_URL} has no voice calls for a small box (answer 404). Update the node." '{NODE_URL}' "$NODE_URL")" ;;
    none|"") not_done "$(txt S0_1_room_node_at_did_not "the node at {NODE_URL} did not answer. Check that the node runs and that this box reaches it, then run this script again." '{NODE_URL}' "$NODE_URL")" ;;
    *) not_done "$(txt S0_1_room_node_at_answered_its "the node at {NODE_URL} answered {STATUS} to its voice call. Check the node." '{NODE_URL}' "$NODE_URL" '{STATUS}' "$node_status")" ;;
  esac
elif [ "${ROOM_NO_DOCKER:-0}" = 1 ]; then
  note "$(txt S0_1_room_skipped_room_no_docker "Skipped (ROOM_NO_DOCKER=1).")"
elif [ ! -f "$ENV_FILE" ]; then
  not_done "$(txt S0_1_room_there_no_env_in "there is no .env in {APP_DIR}. Run ./get-started.sh first." '{APP_DIR}' "$APP_DIR")"
else
  cfile=$(grep -E '^[[:space:]]*COMPOSE_FILE=' "$ENV_FILE" | tail -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'" | tr -d '\r')
  case ":$cfile:" in
    *:docker-compose.voice-assistant.yml:*) note "$(txt S0_1_room_compose_file_already_holds "COMPOSE_FILE already holds docker-compose.voice-assistant.yml.")" ;;
    *)
      if [ -z "$cfile" ]; then
        cfile="docker-compose.yml"
        [ -f "$APP_DIR/docker-compose.override.yml" ] && cfile="$cfile:docker-compose.override.yml"
      fi
      cfile="$cfile:docker-compose.voice-assistant.yml"
      tmp=$(mktemp)
      awk -v v="$cfile" 'BEGIN{d=0} /^[[:space:]]*COMPOSE_FILE=/ {if(!d){print "COMPOSE_FILE="v; d=1}; next} {print} END{if(!d) print "COMPOSE_FILE="v}' "$ENV_FILE" > "$tmp"
      # The file is written in place, so its owner and its mode stay as they are.
      if { [ -w "$ENV_FILE" ] && cat "$tmp" > "$ENV_FILE"; } || as_root sh -c 'cat "$1" > "$2"' _ "$tmp" "$ENV_FILE"; then
        note "$(txt S0_1_room_compose_file_now "COMPOSE_FILE is now {LIST}" '{LIST}' "$cfile")"
      else
        not_done "$(txt S0_1_room_compose_file_in_could "COMPOSE_FILE in {ENV_FILE} could not be changed. Set it to: {LIST}" '{ENV_FILE}' "$ENV_FILE" '{LIST}' "$cfile")"
      fi
      rm -f "$tmp"
      ;;
  esac
  if ! command -v docker >/dev/null 2>&1; then
    not_done "$(txt S0_1_room_docker_absent_so_whisper "docker is absent, so whisper, whisper-live and piper do not run.")"
  else
    dc() { (cd "$APP_DIR" && docker compose "$@") || (cd "$APP_DIR" && as_root docker compose "$@"); }
    running=$(dc ps --services --status running 2>/dev/null | tr '\n' ' ')
    absent=""
    for s in whisper whisper-live piper; do case " $running " in *" $s "*) ;; *) absent="$absent $s" ;; esac; done
    if [ -z "$absent" ]; then
      note "$(txt S0_1_room_whisper_whisper_live_and "whisper, whisper-live and piper run.")"
    # shellcheck disable=SC2086
    elif dc up -d $absent >/dev/null 2>&1; then
      note "$(txt S0_1_room_started_models_download_once "Started:{PARTS}. The models download once, on the first start." '{PARTS}' "$absent")"
    else
      not_done "$(txt S0_1_room_could_not_start_run "could not start{PARTS}. Run in {APP_DIR}: docker compose up -d{PARTS}" '{PARTS}' "$absent" '{APP_DIR}' "$APP_DIR")"
    fi
  fi
fi

# ---------------------------------------------------------------- 8. assistant model
step "$(txt S0_1_room_8_assistant_model "8. Assistant model")"
# Only whether each value is set is read. No value is printed or kept.
has_value() {
  [ -f "$ENV_FILE" ] || return 1
  grep -E "^[[:space:]]*$1=" "$ENV_FILE" | tail -n 1 | cut -d= -f2- | sed -e 's/[[:space:]]#.*$//' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's/^["'"'"']//' -e 's/["'"'"']$//' | grep -q .
}
# The app takes a model from two places: first the model saved on the node settings page, then
# ASSISTANT_ENDPOINT and ASSISTANT_MODEL in .env. The key is not needed (a local model server has none).
# This check reads .env only. It cannot see a model saved in the app.
if [ "$SPEECH" = node ]; then
  note "$(txt S0_1_room_node_answers_each_request "The node answers each request, so the assistant model is the one set on the node.")"
elif has_value ASSISTANT_ENDPOINT && has_value ASSISTANT_MODEL; then
  note "$(txt S0_1_room_model_set_in_env "A model is set in .env, so the assistant answers with it. A model saved on the node settings page is used first.")"
else
  note "$(txt S0_1_room_no_model_set_in "No model is set in .env (ASSISTANT_ENDPOINT and ASSISTANT_MODEL). This check cannot see a model saved on the node settings page. With no model in either place, the assistant answers by phrase only.")"
fi

# ---------------------------------------------------------------- 9. the screen
step "$(txt S0_1_room_9_screen_and_sound "9. Screen and sound in one session")"
if [ -r "$KIOSK_CONF" ]; then
  kuser=$(sed -n 's/^[[:space:]]*KIOSK_USER[[:space:]]*=[[:space:]]*//p' "$KIOSK_CONF" | tail -n 1 | tr -d '\r"'"'"' ')
  [ -n "$kuser" ] || kuser=statecraft-kiosk
  if [ "$kuser" = "$USER_NAME" ]; then
    note "$(txt S0_1_room_screen_runs_as_so "The screen runs as {USER_NAME}, so the screen and the voice share one sound session." '{USER_NAME}' "$USER_NAME")"
  else
    not_done "$(txt S0_1_room_screen_runs_as_not "the screen runs as {SCREEN_USER}, not as {USER_NAME}, so its sound is in another session. Set KIOSK_USER={USER_NAME} in {KIOSK_CONF}, then run: sudo sh {APP_DIR}/scripts/install-kiosk-display.sh" '{SCREEN_USER}' "$kuser" '{USER_NAME}' "$USER_NAME" '{KIOSK_CONF}' "$KIOSK_CONF" '{APP_DIR}' "$APP_DIR")"
  fi
else
  later "$(txt S0_1_room_screen_run_sudo_kiosk "the screen: run  sudo KIOSK_YES=1 KIOSK_USER={USER_NAME} sh {APP_DIR}/scripts/install-kiosk-display.sh  (it writes the screen settings from this box and asks nothing), then restart the box" '{USER_NAME}' "$USER_NAME" '{APP_DIR}' "$APP_DIR")"
fi

# ---------------------------------------------------------------- the end
say ""
step "$(txt S0_1_room_finished "Finished.")"
if [ -n "$LATER" ]; then
  say "$(txt S0_1_room_steps_for_person "Steps for a person:{STEPS}" '{STEPS}' "$LATER")"
fi
say "$(txt S0_1_room_check_note_time_date "Check it: note the time (date '+%Y-%m-%d %H:%M:%S'), say the wake word and one request, then run:")"
say "  sh $APP_DIR/scripts/ops/room_proof.sh --user $USER_NAME --since '<that time>'"
say "$(txt S0_1_room_proof_feed "Or let the box say the wake phrase itself, with no person in the room:  sh {APP_DIR}/scripts/ops/room_proof.sh --feed --user {USER}" '{APP_DIR}' "$APP_DIR" '{USER}' "$USER_NAME")"
if [ -n "$NOT_DONE" ]; then
  say "$(txt S0_1_room_could_not_do "Could not do:{STEPS}" '{STEPS}' "$NOT_DONE")"
  exit 1
fi
say "$(txt S0_1_room_every_step_done "Every step is done.")"
exit 0
