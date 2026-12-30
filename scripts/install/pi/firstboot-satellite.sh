#!/usr/bin/env bash
# firstboot-satellite.sh - the first start of a Raspberry Pi 3B+ from the Statecraft card, set pi3
# (W-0815). On the card it has the name firstboot.sh.
#
# statecraft-firstboot.service runs this once, as root, at the first start. The files of the card
# are in /opt/statecraft-usb (build-pi.sh put them there). This Pi has 1 GB of memory: it runs the
# screen and the voice satellite. It runs no Docker, no database, no map data and no assistant.
# These come from the Statecraft node of the household. Each step is one unit of work with a mark
# in /var/lib/statecraft-firstboot: a run that was stopped goes on after its last finished step.
#
#   1 check     every file of the card against PAYLOAD.sha256; a changed file stops the run (exit 5)
#   2 packages  the Debian packages of the card (the screen and sound programs), from the card only
#   3 code      the scripts of the screen and of the voice, to the code folder
#   4 node      the address of the node: the first line that is an address in statecraft-node.txt,
#               on the part of the card every PC can open. No address stops the run (exit 6) with
#               the words on the screen; the Pi reads the file again at its next start.
#   5 screen    the full-screen display. It opens the node: the first page is the one the node
#               gives a new screen, then the home page of the node.
#   6 voice     the voice satellite: the wake word on this Pi, the speech on the node. It starts
#               once the Pi is paired on the node. A Pi with no microphone still ends well.
#   7 finish    the files of the card leave the disk
#
# Settings come from usb.conf beside this file: ACCOUNT, APP_DIR.
#   FIRSTBOOT_ROOT   every path under this folder (for the tests)
set -uo pipefail

ROOT="${FIRSTBOOT_ROOT:-}"
PAYLOAD="$ROOT/opt/statecraft-usb"
STATE="$ROOT/var/lib/statecraft-firstboot"
WHEELS_KEEP="$ROOT/var/lib/statecraft-firstboot/wheels"
STEPS=7
mkdir -p "$STATE"
LOG="$STATE/firstboot.log"
T0=$(date +%s)

# The words of this script ride with it: setup_txt.sh and the setup_text files, in the language the
# maker of the card chose (the line CGA_SETUP_LANG of usb.conf; none = English).
SETUP_TXT_DIR="$PAYLOAD"; SETUP_TXT_ENV="$PAYLOAD/usb.conf"
# shellcheck source=scripts/install/setup_txt.sh
if [ -f "$PAYLOAD/setup_txt.sh" ]; then . "$PAYLOAD/setup_txt.sh"; else _txt_lang=""; txt() { local t="$2"; shift 2; while [ $# -ge 2 ]; do t="${t//"$1"/"$2"}"; shift 2; done; printf '%s' "$t"; }; fi
[ -z "$_txt_lang" ] || export CGA_SETUP_LANG="$_txt_lang"

ACCOUNT=statecraft
APP_DIR=/srv/statecraft/app
if [ -f "$PAYLOAD/usb.conf" ]; then
  while IFS='=' read -r key value; do
    value="$(printf '%s' "$value" | tr -d '\r')"
    case "$key" in
      ACCOUNT) [[ $value =~ ^[a-z][a-z0-9-]{0,30}$ ]] && ACCOUNT="$value" ;;
      APP_DIR) [[ $value =~ ^/[A-Za-z0-9._/-]{1,200}$ && $value != *..* ]] && APP_DIR="$value" ;;
    esac
  done < "$PAYLOAD/usb.conf"
fi
APP="$ROOT$APP_DIR"
APT_LIST="$ROOT/etc/apt/sources.list.d/statecraft-usb.list"
NODE_FILE=""
for f in "$ROOT/boot/firmware/statecraft-node.txt" "$ROOT/boot/statecraft-node.txt"; do [ -f "$f" ] && { NODE_FILE="$f"; break; }; done

say() {
  local line
  line="$(date '+%F %T') $*"
  printf '%s\n' "$line" >> "$LOG"
  printf '%s\n' "$line"
}
elapsed() { txt S0_1_minutes "{N} min" '{N}' "$(( ($(date +%s) - T0) / 60 ))"; }
ISSUE="$ROOT/etc/issue.d/statecraft.issue"
rm -f "$ISSUE" 2>/dev/null
stop_screen() { mkdir -p "$ROOT/etc/issue.d" && printf '\n%s\n%s\n\n' "$(txt S0_1_stopped_screen "Statecraft stopped: {REASON}" '{REASON}' "$1")" "$2" > "$ISSUE"; }
stop() {
  local next="${3:-}"
  [ -n "$next" ] || next="$(txt S0_1_pi_next_start "The Pi runs this again at its next start and goes on after the last finished step. The log: {LOG}" '{LOG}' "$LOG")"
  say "$(txt S0_1_stopped "STOPPED: {REASON}" '{REASON}' "$2")"; say "$next"; stop_screen "$2" "$next"; exit "$1"
}
done_mark() { [ -f "$STATE/$1.done" ]; }
mark() { : > "$STATE/$1.done"; }
apt_local() {
  DEBIAN_FRONTEND=noninteractive apt-get -o "Dir::Etc::sourcelist=$APT_LIST" -o "Dir::Etc::sourceparts=-" \
    -o "APT::Get::List-Cleanup=0" -o "Acquire::Retries=0" "$@"
}

if [ -f "$STATE/done" ]; then say "$(txt S0_1_pi_first_start_pi_finished "The first start of this Pi is finished. Nothing to do.")"; exit 0; fi

# -- 1 check ------------------------------------------------------------------------------------
if ! done_mark check; then
  [ -d "$PAYLOAD" ] || stop 2 "$(txt S0_1_pi_files_card_not_at "the files of the card are not at {FOLDER}" '{FOLDER}' "$PAYLOAD")"
  [ -f "$PAYLOAD/PAYLOAD.sha256" ] || stop 5 "$(txt S0_1_usb_checksum_list_payload_sha256 "the checksum list PAYLOAD.sha256 is missing")"
  total=$(grep -c . "$PAYLOAD/PAYLOAD.sha256")
  say "[1/$STEPS] $(txt S0_1_pi_checking_files_card "Checking the {TOTAL} files of the card" '{TOTAL}' "$total")"
  n=0
  while read -r want name <&3; do
    [ -n "$want" ] || continue
    name="${name#\*}"
    n=$((n + 1))
    case "$name" in /*|*..*) stop 5 "$(txt S0_1_usb_file_name_checksum_list "a file name of the checksum list is not plain: file {N}" '{N}' "$n")" ;; esac
    [ -f "$PAYLOAD/$name" ] || stop 5 "$(txt S0_1_pi_file_card_missing "a file of the card is missing: {NAME}" '{NAME}' "$name")"
    got=$(sha256sum "$PAYLOAD/$name" | cut -d' ' -f1)
    [ "$got" = "$want" ] || stop 5 "$(txt S0_1_pi_file_card_changed "a file of the card changed: {NAME}" '{NAME}' "$name")"
    [ $((n % 25)) != 0 ] && [ "$n" != "$total" ] || say "[1/$STEPS] $(txt S0_1_pi_checked "checked {N} of {TOTAL}" '{N}' "$n" '{TOTAL}' "$total") ($(elapsed))"
  done 3< "$PAYLOAD/PAYLOAD.sha256"
  mark check
fi

# -- 2 packages ---------------------------------------------------------------------------------
if ! done_mark packages; then
  say "[2/$STEPS] $(txt S0_1_pi_installing_programs_card_screen "Installing the programs of the card (the screen and the sound). No network is used.") ($(elapsed))"
  mkdir -p "$(dirname "$APT_LIST")"
  printf 'deb [trusted=yes] file:%s ./\n' "/opt/statecraft-usb/debs" > "$APT_LIST"
  pkgs=$(grep -Ev '^[[:space:]]*(#|$)' "$PAYLOAD/packages.list" | tr -d '\r' | tr '\n' ' ')
  apt_local update || stop 3 "$(txt S0_1_pi_package_list_card_could "the package list of the card could not be read")"
  dpkg --force-confdef --force-confold --configure -a >> "$LOG" 2>&1 || true
  apt_local install -y --no-install-recommends --fix-broken >> "$LOG" 2>&1 || true
  # shellcheck disable=SC2086
  apt_local install -y --no-install-recommends $pkgs >> "$LOG" 2>&1 || stop 3 "$(txt S0_1_pi_programs_card_could_not "the programs of the card could not be installed")"
  rm -f "$APT_LIST"
  mark packages
fi

# -- 3 code -------------------------------------------------------------------------------------
if ! done_mark code; then
  say "[3/$STEPS] $(txt S0_1_pi_putting_scripts_screen_and "Putting the scripts of the screen and the voice in {APP_DIR}" '{APP_DIR}' "$APP_DIR") ($(elapsed))"
  mkdir -p "$APP" "$WHEELS_KEEP"
  tar -xzf "$PAYLOAD/code/statecraft-code.tar.gz" -C "$APP" || stop 3 "$(txt S0_1_usb_code_could_not_unpacked "the code could not be unpacked")"
  cp -R "$PAYLOAD/wheels/." "$WHEELS_KEEP/" || stop 3 "$(txt S0_1_pi_python_packages_could_not "the Python packages could not be copied")"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP" || stop 3 "$(txt S0_1_usb_code_folder_could_not "the code folder could not be given to {ACCOUNT}" '{ACCOUNT}' "$ACCOUNT")"
  mark code
fi

# -- 4 node -------------------------------------------------------------------------------------
NODE_URL=""
if [ -n "$NODE_FILE" ]; then
  NODE_URL="$(tr -d '\r' < "$NODE_FILE" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's|/*$||' | grep -E '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$' | head -n 1)"
fi
if [ -z "$NODE_URL" ]; then
  stop 6 "$(txt S0_1_pi_pi_does_not_know "this Pi does not know the address of its Statecraft node")" \
    "$(txt S0_1_pi_write_node_address "Take the power away, put the card in a PC, open the file statecraft-node.txt on the card, write the address of the node in one line (such as http://192.0.2.10:8080), save, and start the Pi with the card again.")"
fi
say "[4/$STEPS] $(txt S0_1_pi_node_pi "The node of this Pi: {NODE_URL}" '{NODE_URL}' "$NODE_URL") ($(elapsed))"

# -- remote login, only when the owner asked for it on the card -----------------------------------
# The line "remote-login=on" in statecraft-node.txt. This Pi makes the password now and shows it on its
# own screen. It is in no file and not in the log: a password on the card would be the same for every Pi.
if [ -n "$NODE_FILE" ] && tr -d '\r' < "$NODE_FILE" | grep -qiE '^[[:space:]]*remote-login[[:space:]]*=[[:space:]]*on[[:space:]]*$' && ! done_mark login; then
  pass="$(LC_ALL=C tr -dc 'a-hjkmnp-z2-9' < /dev/urandom 2>/dev/null | head -c 16 | sed 's/..../&-/g; s/-$//')"
  if [ "${#pass}" = 19 ] && printf '%s:%s\n' "$ACCOUNT" "$pass" | chpasswd; then
    mkdir -p "$ROOT/etc/ssh/sshd_config.d" "$ROOT/etc/sudoers.d"
    printf 'PasswordAuthentication yes\nPermitRootLogin no\nAllowUsers %s\n' "$ACCOUNT" > "$ROOT/etc/ssh/sshd_config.d/10-statecraft.conf"
    printf '%s ALL=(ALL) ALL\n' "$ACCOUNT" > "$ROOT/etc/sudoers.d/statecraft-owner"; chmod 440 "$ROOT/etc/sudoers.d/statecraft-owner"
    ssh-keygen -A >> "$LOG" 2>&1 || true
    systemctl unmask ssh.service >> "$LOG" 2>&1 || true
    systemctl enable ssh.service >> "$LOG" 2>&1 || true
    systemctl restart ssh.service >> "$LOG" 2>&1 || true
    # The network can be a few seconds late.
    addr=""; i=0
    while [ -z "$addr" ] && [ "$i" -lt "${FIRSTBOOT_ADDR_WAIT:-40}" ]; do
      addr="$(hostname -I 2>/dev/null | tr ' ' '\n' | grep -m 1 '\.')"
      [ -n "$addr" ] || { i=$((i + 1)); sleep 1; }
    done
    say "$(txt S0_1_pi_login_on "Remote login is on.")"
    printf '\n    ssh %s@%s\n    %s\n\n' "$ACCOUNT" "${addr:-?}" "$(txt S0_1_pi_login_password "Password: {PASSWORD}" '{PASSWORD}' "$pass")"
    printf '%s\n' "$(txt S0_1_pi_login_photo "Take a photo of these lines now. They are not shown again. Press OK or Enter to go on. This Pi goes on by itself after {N} minutes." '{N}' "$(( ${FIRSTBOOT_LOGIN_WAIT:-1800} / 60 ))")"
    # shellcheck disable=SC2034
    { read -r -t "${FIRSTBOOT_LOGIN_WAIT:-1800}" _enter < "${FIRSTBOOT_TTY:-/dev/tty1}"; } 2>/dev/null || true
    pass=""
    printf '\033c' 2>/dev/null || true
    mark login
  else
    say "$(txt S0_1_pi_login_failed "Remote login could not be switched on. The Pi goes on without it.")"
  fi
fi

# -- 5 screen -----------------------------------------------------------------------------------
if ! done_mark screen || [ "$(cat "$STATE/node" 2>/dev/null)" != "$NODE_URL" ]; then
  say "[5/$STEPS] $(txt S0_1_pi_setting_up_screen_pi "Setting up the screen of the Pi") ($(elapsed))"
  conf="$ROOT/etc/statecraft-kiosk/kiosk.conf"
  # A changed address in statecraft-node.txt is written again. A screen that is set up but cannot open now
  # (the TV is off, or no cable) stops nothing: it opens at the next start of the Pi.
  [ ! -f "$conf" ] || sed -i "s|^NODE_URL=.*|NODE_URL=$NODE_URL|" "$conf"
  KIOSK_YES=1 KIOSK_USER="$ACCOUNT" KIOSK_NODE_URL="$NODE_URL" sh "$APP/scripts/install-kiosk-display.sh" >> "$LOG" 2>&1 \
    || [ -L "$ROOT/etc/systemd/system/graphical.target.wants/statecraft-kiosk.service" ] || stop 3 "$(txt S0_1_usb_screen_could_not_set "the screen could not be set up")"
  printf '%s\n' "$NODE_URL" > "$STATE/node"
  mark screen
fi

# -- 6 voice ------------------------------------------------------------------------------------
if ! done_mark voice; then
  say "[6/$STEPS] $(txt S0_1_pi_setting_up_voice_satellite "Setting up the voice satellite: the wake word on this Pi, the speech on the node") ($(elapsed))"
  # The Python packages come from the card only.
  if PIP_NO_INDEX=1 PIP_FIND_LINKS="/var/lib/statecraft-firstboot/wheels" PIP_DISABLE_PIP_VERSION_CHECK=1 \
     ROOM_YES=1 ROOM_USER="$ACCOUNT" ROOM_SPEECH=node ROOM_NODE_URL="$NODE_URL" ROOM_INSTALL_PACKAGES=no ROOM_NO_DOCKER=1 ROOM_APP_DIR="$APP" \
     sh "$APP/scripts/install/room-headless.sh" >> "$LOG" 2>&1; then
    say "[6/$STEPS] $(txt S0_1_pi_voice_satellite_set_up "The voice satellite is set up. It starts when this Pi is paired on the node.")"
  else
    # A Pi with no microphone yet, or a node that is off: the screen still works.
    say "[6/$STEPS] $(txt S0_1_pi_voice_satellite_not_complete "The voice satellite is not complete (a microphone or the node may be absent). The screen works. The lines are in the log. To run it again: sudo ROOM_SPEECH=node sh {APP_DIR}/scripts/install/room-headless.sh" '{APP_DIR}' "$APP_DIR")"
  fi
  mark voice
fi

# -- 7 finish -----------------------------------------------------------------------------------
say "[7/$STEPS] $(txt S0_1_usb_finishing "Finishing") ($(elapsed))"
: > "$STATE/done"
systemctl disable statecraft-firstboot.service >> "$LOG" 2>&1 || true
ready="$(txt S0_1_pi_pi_ready_screen_shows "This Pi is ready. The screen shows the Statecraft node at {NODE_URL}." '{NODE_URL}' "$NODE_URL") ($(elapsed))"
rm -rf "$PAYLOAD"
say "$ready"
exit 0
