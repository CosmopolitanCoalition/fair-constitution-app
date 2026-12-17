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
#   3. turns on the PipeWire, pipewire-pulse and WirePlumber user services of the room account.
#   4. looks for a microphone and a speaker.
#   5. makes the Python environment of the voice loop and installs voice-assistant/requirements.txt.
#   6. writes the voice and the device control user services with the real paths of this box, and turns them on.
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
#   ROOM_SND_DIR            the sound device folder (default /dev/snd)
#   ROOM_RUNTIME_ROOT       the folder of the session folders (default /run/user)
#   ROOM_KIOSK_CONF         the screen settings file (default /etc/statecraft-kiosk/kiosk.conf)
#   ROOM_INSTALL_PACKAGES   yes (default) or no
#   ROOM_APT_LOCK_SECONDS   how long apt-get waits for another package program to end (default 300)
#   ROOM_NO_DOCKER=1        leave the speech services and .env alone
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
  - $*"; note "Not done: $*"; }
later() { LATER="$LATER
  - $*"; }

HERE=$(cd "$(dirname "$0")" && pwd)
APP_DIR="${ROOM_APP_DIR:-$(cd "$HERE/../.." && pwd)}"
VOICE_DIR="$APP_DIR/voice-assistant"
RUNTIME_ROOT="${ROOM_RUNTIME_ROOT:-/run/user}"
SND_DIR="${ROOM_SND_DIR:-/dev/snd}"
KIOSK_CONF="${ROOM_KIOSK_CONF:-/etc/statecraft-kiosk/kiosk.conf}"
INSTALL_PACKAGES="${ROOM_INSTALL_PACKAGES:-yes}"

[ -f "$VOICE_DIR/requirements.txt" ] || { say "room-headless: no voice-assistant folder at $VOICE_DIR. Run this script from the code folder."; exit 2; }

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
printf '%s' "$USER_NAME" | grep -Eq '^[a-z_][a-z0-9_-]{0,30}$' || { say "room-headless: not a valid account name: $USER_NAME"; exit 2; }
[ "$USER_NAME" != root ] || { say "room-headless: the room account cannot be root. Set ROOM_USER to the account that runs the voice and the screen."; exit 2; }
USER_UID=$(id -u "$USER_NAME" 2>/dev/null) || { say "room-headless: there is no account $USER_NAME on this box."; exit 2; }
HOME_DIR=""
if command -v getent >/dev/null 2>&1; then HOME_DIR=$(getent passwd "$USER_NAME" | cut -d: -f6); fi
if [ -z "$HOME_DIR" ] && [ "$USER_NAME" = "$ME" ]; then HOME_DIR="$HOME"; fi
[ -n "$HOME_DIR" ] && [ -d "$HOME_DIR" ] || { say "room-headless: the home folder of $USER_NAME is not found."; exit 2; }
RUNTIME="$RUNTIME_ROOT/$USER_UID"
VENV="${ROOM_VENV:-$HOME_DIR/statecraft-voice/venv}"
UNIT_DIR="$HOME_DIR/.config/systemd/user"
KEY_FILE="$HOME_DIR/.config/statecraft-voice/api_key"

if [ "$USER_NAME" != "$ME" ] && [ "$MY_UID" != 0 ]; then
  say "room-headless: run this as $USER_NAME, or as root with ROOM_USER=$USER_NAME."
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

say "Room voice for the account $USER_NAME (home $HOME_DIR), code folder $APP_DIR."
if [ "${ROOM_YES:-0}" != 1 ]; then
  # /dev/tty exists with no terminal too (nohup, a service), and opening it fails there. The
  # test opens it in a subshell, so a box with no terminal prints no error.
  if ( : < /dev/tty ) 2>/dev/null && ( : > /dev/tty ) 2>/dev/null; then
    printf 'Set up the room voice for %s on this box? [Y/n] ' "$USER_NAME" > /dev/tty
    read -r answer < /dev/tty || answer=n
    case "$answer" in ""|y|Y|yes|Yes) ;; *) say "Nothing was changed."; exit 0 ;; esac
  else
    say "No terminal to ask. With no terminal the answer is no, so nothing was changed. Run again with ROOM_YES=1 to set up without a question."
    exit 2
  fi
fi

# ---------------------------------------------------------------- 1. programs
step "1. Programs"
missing_pkgs=""
need() { command -v "$1" >/dev/null 2>&1 || missing_pkgs="$missing_pkgs $2"; }
need python3 python3
need ffmpeg ffmpeg
need ffplay ffmpeg
need pipewire pipewire
need pipewire-pulse pipewire-pulse
need wireplumber wireplumber
if command -v python3 >/dev/null 2>&1 && ! python3 -c "import venv, ensurepip" >/dev/null 2>&1; then missing_pkgs="$missing_pkgs python3-venv"; fi
missing_pkgs=$(printf '%s\n' $missing_pkgs | sort -u | tr '\n' ' ' | sed 's/ *$//')
if [ -z "$missing_pkgs" ]; then
  note "All programs are there."
elif [ "$INSTALL_PACKAGES" = yes ] && command -v apt-get >/dev/null 2>&1; then
  # Another package program can hold the package lock (the daily update of the box, or a
  # second install). apt-get waits for it: ROOM_APT_LOCK_SECONDS, default 300. A box that
  # updates itself holds the lock for some minutes at most; a longer wait is set by the variable.
  apt_wait="${ROOM_APT_LOCK_SECONDS:-300}"
  case "$apt_wait" in ''|*[!0-9]*) apt_wait=300 ;; esac
  note "Installing: $missing_pkgs (waits at most $apt_wait seconds when another package program runs)"
  apt_log=$(mktemp 2>/dev/null || echo "/tmp/room-headless-apt.$$")
  # shellcheck disable=SC2086
  if as_root env DEBIAN_FRONTEND=noninteractive apt-get -o "DPkg::Lock::Timeout=$apt_wait" install -y $missing_pkgs >"$apt_log" 2>&1; then
    note "Installed."
  else
    # The real words of apt-get: its error lines, or its last lines when it gave no error line.
    apt_err=$(grep -E '^(E|W):' "$apt_log" 2>/dev/null | head -n 8)
    [ -n "$apt_err" ] || apt_err=$(tail -n 8 "$apt_log" 2>/dev/null)
    note "apt-get said:"
    printf '%s\n' "$apt_err" | while IFS= read -r line; do [ -n "$line" ] && note "  $line"; done
    case "$apt_err" in
      *"Could not get lock"*|*"Unable to acquire"*|*"is held by process"*)
        not_done "the programs $missing_pkgs could not be installed: another package program held the package lock for more than $apt_wait seconds. Wait until it ends, then install them: sudo apt-get install $missing_pkgs" ;;
      *)
        not_done "the programs $missing_pkgs could not be installed. apt-get said why in the lines above. Install them: sudo apt-get install $missing_pkgs" ;;
    esac
  fi
  rm -f "$apt_log"
else
  not_done "these programs are absent: $missing_pkgs. Install them with the package program of this box."
fi

# ---------------------------------------------------------------- 2. linger
step "2. Services of $USER_NAME run with nobody signed in (linger)"
linger=$(loginctl show-user "$USER_NAME" --property=Linger --value 2>/dev/null || true)
if [ "$linger" = yes ]; then
  note "Linger is already on."
elif as_root loginctl enable-linger "$USER_NAME"; then
  note "Linger is on."
else
  not_done "linger could not be turned on. Run: sudo loginctl enable-linger $USER_NAME"
fi
i=0
while [ ! -d "$RUNTIME" ] && [ "$i" -lt 10 ]; do sleep 1; i=$((i + 1)); done
[ -d "$RUNTIME" ] || not_done "the session of $USER_NAME did not start ($RUNTIME is absent). Restart the box, then run this script again."

# ---------------------------------------------------------------- 3. sound session
step "3. Sound session of $USER_NAME (PipeWire, pipewire-pulse, WirePlumber)"
for u in pipewire.socket pipewire-pulse.socket wireplumber.service; do
  state=$(as_user systemctl --user is-enabled "$u" 2>/dev/null || true)
  case "$state" in
    enabled|enabled-runtime|static|indirect|alias) note "$u is on." ;;
    *)
      if as_user systemctl --user enable --now "$u" >/dev/null 2>&1; then note "$u turned on."
      else not_done "$u could not be turned on. Run as $USER_NAME: systemctl --user enable --now $u"
      fi
      ;;
  esac
done

# ---------------------------------------------------------------- 4. microphone and speaker
step "4. Microphone and speaker"
mic_found=""; speaker_found=""
for f in "$SND_DIR"/pcmC*D*c; do [ -e "$f" ] && mic_found="$f"; done
for f in "$SND_DIR"/pcmC*D*p; do [ -e "$f" ] && speaker_found="$f"; done
if [ -n "${ROOM_MIC:-}" ]; then
  if command -v pactl >/dev/null 2>&1; then
    if as_user env PULSE_SERVER="unix:$RUNTIME/pulse/native" pactl list short sources 2>/dev/null | cut -f2 | grep -Fxq "$ROOM_MIC"; then
      # A Bluetooth or network microphone has no capture device in the sound device folder. The sound session is enough.
      mic_found="$ROOM_MIC"
      note "The microphone $ROOM_MIC is there."
    else
      mic_found=""
      not_done "the microphone $ROOM_MIC is not in the sound session. Plug it in, or check the name: pactl list short sources"
    fi
  else
    note "pactl is absent, so the name $ROOM_MIC is not checked. A sound input device is checked instead."
  fi
fi
if [ -z "$mic_found" ]; then
  case "$NOT_DONE" in *"the microphone"*) ;; *) not_done "no microphone found in $SND_DIR. Plug in a USB microphone, then run this script again." ;; esac
else
  note "A microphone is there."
fi
if [ -z "$speaker_found" ]; then not_done "no speaker found in $SND_DIR. Connect the TV or a speaker, then run this script again."
else note "A speaker is there."
fi

# ---------------------------------------------------------------- 5. Python environment
step "5. Python environment of the voice loop ($VENV)"
req_sum=$(cksum < "$VOICE_DIR/requirements.txt" | cut -d' ' -f1-2)
stamp="$VENV/.statecraft-requirements"
if [ -x "$VENV/bin/python" ] && [ "$(cat "$stamp" 2>/dev/null)" = "$req_sum" ]; then
  note "Already made, with the current requirements."
elif ! command -v python3 >/dev/null 2>&1; then
  not_done "the Python environment was not made: python3 is absent."
elif as_user python3 -m venv "$VENV" \
     && as_user "$VENV/bin/pip" install --no-cache-dir -q -r "$VOICE_DIR/requirements.txt" \
     && printf '%s\n' "$req_sum" | as_user sh -c 'cat > "$1"' _ "$stamp"; then
  note "Made, and the requirements are installed."
else
  not_done "the Python environment could not be made. Run as $USER_NAME: python3 -m venv $VENV && $VENV/bin/pip install -r $VOICE_DIR/requirements.txt"
fi

# ---------------------------------------------------------------- 6. user services
step "6. Voice and device control services of $USER_NAME"
# fill: the text of a unit with the paths of this box in place of the paths in the code folder.
fill() {
  sed -e "s#%h/statecraft-voice/venv#$VENV#g" -e "s#%h/statecraft-voice/app#$APP_DIR#g" -e "s#%h#$HOME_DIR#g" "$1"
}
changed=0
write_unit() {
  src="$1"; name=$(basename "$1"); dest="$UNIT_DIR/$name"
  [ -f "$src" ] || { not_done "the unit $src is absent in the code folder."; return 1; }
  text="# Written by scripts/install/room-headless.sh for $USER_NAME. Run the script again after a move of the code folder.
$(fill "$src")"
  if [ -f "$dest" ] && [ "$(cat "$dest")" = "$text" ]; then
    note "$name is up to date."
    return 0
  fi
  if as_user mkdir -p "$UNIT_DIR" && printf '%s\n' "$text" | as_user sh -c 'cat > "$1"' _ "$dest"; then
    note "$name written: $dest"
    changed=1
  else
    not_done "$name could not be written to $UNIT_DIR."
    return 1
  fi
}
voice_ok=0; device_ok=0
write_unit "$VOICE_DIR/statecraft-voice.service" && voice_ok=1
write_unit "$APP_DIR/device-control/statecraft-device.service" && device_ok=1
if [ "$changed" = 1 ]; then as_user systemctl --user daemon-reload >/dev/null 2>&1 || true; fi
turn_on() {
  unit="$1"; now="$2"
  state=$(as_user systemctl --user is-enabled "$unit" 2>/dev/null || true)
  if [ "$state" = enabled ] && { [ -z "$now" ] || as_user systemctl --user is-active --quiet "$unit"; }; then
    [ "$changed" = 0 ] || as_user systemctl --user try-restart "$unit" >/dev/null 2>&1 || true
    note "$unit is on."
    return 0
  fi
  # shellcheck disable=SC2086
  if as_user systemctl --user enable $now "$unit" >/dev/null 2>&1; then note "$unit turned on."
  else not_done "$unit could not be turned on. Run as $USER_NAME: systemctl --user enable --now $unit"
  fi
}
[ "$device_ok" = 1 ] && turn_on statecraft-device.service --now
if [ "$voice_ok" = 1 ]; then
  if [ -f "$KEY_FILE" ]; then
    turn_on statecraft-voice.service --now
  else
    # With no key the loop stops at its start. It is turned on now and starts at the next start of the box.
    turn_on statecraft-voice.service ""
    later "pair the voice with a person: cd $VOICE_DIR && $VENV/bin/python -m statecraft_voice.pair \"Living room\". Type the code on the node under Settings, Apps and devices, and allow Voice. Then: systemctl --user start statecraft-voice"
  fi
fi

# ---------------------------------------------------------------- 7. speech services
step "7. Speech to text and speech output (docker-compose.voice-assistant.yml)"
ENV_FILE="$APP_DIR/.env"
if [ "${ROOM_NO_DOCKER:-0}" = 1 ]; then
  note "Skipped (ROOM_NO_DOCKER=1)."
elif [ ! -f "$ENV_FILE" ]; then
  not_done "there is no .env in $APP_DIR. Run ./get-started.sh first."
else
  cfile=$(grep -E '^[[:space:]]*COMPOSE_FILE=' "$ENV_FILE" | tail -n 1 | cut -d= -f2- | tr -d '"' | tr -d "'" | tr -d '\r')
  case ":$cfile:" in
    *:docker-compose.voice-assistant.yml:*) note "COMPOSE_FILE already holds docker-compose.voice-assistant.yml." ;;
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
        note "COMPOSE_FILE is now $cfile"
      else
        not_done "COMPOSE_FILE in $ENV_FILE could not be changed. Set it to: $cfile"
      fi
      rm -f "$tmp"
      ;;
  esac
  if ! command -v docker >/dev/null 2>&1; then
    not_done "docker is absent, so whisper, whisper-live and piper do not run."
  else
    dc() { (cd "$APP_DIR" && docker compose "$@") || (cd "$APP_DIR" && as_root docker compose "$@"); }
    running=$(dc ps --services --status running 2>/dev/null | tr '\n' ' ')
    absent=""
    for s in whisper whisper-live piper; do case " $running " in *" $s "*) ;; *) absent="$absent $s" ;; esac; done
    if [ -z "$absent" ]; then
      note "whisper, whisper-live and piper run."
    # shellcheck disable=SC2086
    elif dc up -d $absent >/dev/null 2>&1; then
      note "Started:$absent. The models download once, on the first start."
    else
      not_done "could not start$absent. Run in $APP_DIR: docker compose up -d$absent"
    fi
  fi
fi

# ---------------------------------------------------------------- 8. assistant model
step "8. Assistant model"
# Only whether each value is set is read. No value is printed or kept.
has_value() {
  [ -f "$ENV_FILE" ] || return 1
  grep -E "^[[:space:]]*$1=" "$ENV_FILE" | tail -n 1 | cut -d= -f2- | sed -e 's/[[:space:]]#.*$//' -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's/^["'"'"']//' -e 's/["'"'"']$//' | grep -q .
}
# The app takes a model from two places: first the model saved on the node settings page, then
# ASSISTANT_ENDPOINT and ASSISTANT_MODEL in .env. The key is not needed (a local model server has none).
# This check reads .env only. It cannot see a model saved in the app.
if has_value ASSISTANT_ENDPOINT && has_value ASSISTANT_MODEL; then
  note "A model is set in .env, so the assistant answers with it. A model saved on the node settings page is used first."
else
  note "No model is set in .env (ASSISTANT_ENDPOINT and ASSISTANT_MODEL). This check cannot see a model saved on the node settings page. With no model in either place, the assistant answers by phrase only."
fi

# ---------------------------------------------------------------- 9. the screen
step "9. Screen and sound in one session"
if [ -r "$KIOSK_CONF" ]; then
  kuser=$(sed -n 's/^[[:space:]]*KIOSK_USER[[:space:]]*=[[:space:]]*//p' "$KIOSK_CONF" | tail -n 1 | tr -d '\r"'"'"' ')
  [ -n "$kuser" ] || kuser=statecraft-kiosk
  if [ "$kuser" = "$USER_NAME" ]; then
    note "The screen runs as $USER_NAME, so the screen and the voice share one sound session."
  else
    not_done "the screen runs as $kuser, not as $USER_NAME, so its sound is in another session. Set KIOSK_USER=$USER_NAME in $KIOSK_CONF, then run: sudo sh $APP_DIR/scripts/install-kiosk-display.sh"
  fi
else
  later "the screen: run  sudo KIOSK_YES=1 KIOSK_USER=$USER_NAME sh $APP_DIR/scripts/install-kiosk-display.sh  (it writes the screen settings from this box and asks nothing), then restart the box"
fi

# ---------------------------------------------------------------- the end
say ""
step "Finished."
if [ -n "$LATER" ]; then
  say "Steps for a person:$LATER"
fi
say "Check it: note the time (date '+%Y-%m-%d %H:%M:%S'), say the wake word and one request, then run:"
say "  sh $APP_DIR/scripts/ops/room_proof.sh --user $USER_NAME --since '<that time>'"
if [ -n "$NOT_DONE" ]; then
  say "Could not do:$NOT_DONE"
  exit 1
fi
say "Every step is done."
exit 0
