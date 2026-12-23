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
elapsed() { echo "$(( ($(date +%s) - T0) / 60 )) min"; }
ISSUE="$ROOT/etc/issue.d/statecraft.issue"
rm -f "$ISSUE" 2>/dev/null
stop_screen() { mkdir -p "$ROOT/etc/issue.d" && printf '\nStatecraft stopped: %s\n%s\n\n' "$1" "$2" > "$ISSUE"; }
stop() {
  local next="${3:-The Pi runs this again at its next start and goes on after the last finished step. The log: $LOG}"
  say "STOPPED: $2"; say "$next"; stop_screen "$2" "$next"; exit "$1"
}
done_mark() { [ -f "$STATE/$1.done" ]; }
mark() { : > "$STATE/$1.done"; }
apt_local() {
  DEBIAN_FRONTEND=noninteractive apt-get -o "Dir::Etc::sourcelist=$APT_LIST" -o "Dir::Etc::sourceparts=-" \
    -o "APT::Get::List-Cleanup=0" -o "Acquire::Retries=0" "$@"
}

if [ -f "$STATE/done" ]; then say "The first start of this Pi is finished. Nothing to do."; exit 0; fi

# -- 1 check ------------------------------------------------------------------------------------
if ! done_mark check; then
  [ -d "$PAYLOAD" ] || stop 2 "the files of the card are not at $PAYLOAD"
  [ -f "$PAYLOAD/PAYLOAD.sha256" ] || stop 5 "the checksum list PAYLOAD.sha256 is missing"
  total=$(grep -c . "$PAYLOAD/PAYLOAD.sha256")
  say "[1/$STEPS] Checking the $total files of the card"
  n=0
  while read -r want name <&3; do
    [ -n "$want" ] || continue
    name="${name#\*}"
    n=$((n + 1))
    case "$name" in /*|*..*) stop 5 "a file name of the checksum list is not plain: file $n" ;; esac
    [ -f "$PAYLOAD/$name" ] || stop 5 "a file of the card is missing: $name"
    got=$(sha256sum "$PAYLOAD/$name" | cut -d' ' -f1)
    [ "$got" = "$want" ] || stop 5 "a file of the card changed: $name"
    [ $((n % 25)) != 0 ] && [ "$n" != "$total" ] || say "[1/$STEPS] checked $n of $total ($(elapsed))"
  done 3< "$PAYLOAD/PAYLOAD.sha256"
  mark check
fi

# -- 2 packages ---------------------------------------------------------------------------------
if ! done_mark packages; then
  say "[2/$STEPS] Installing the programs of the card (the screen and the sound). No network is used. ($(elapsed))"
  mkdir -p "$(dirname "$APT_LIST")"
  printf 'deb [trusted=yes] file:%s ./\n' "/opt/statecraft-usb/debs" > "$APT_LIST"
  pkgs=$(grep -Ev '^[[:space:]]*(#|$)' "$PAYLOAD/packages.list" | tr -d '\r' | tr '\n' ' ')
  apt_local update || stop 3 "the package list of the card could not be read"
  dpkg --force-confdef --force-confold --configure -a >> "$LOG" 2>&1 || true
  apt_local install -y --no-install-recommends --fix-broken >> "$LOG" 2>&1 || true
  # shellcheck disable=SC2086
  apt_local install -y --no-install-recommends $pkgs >> "$LOG" 2>&1 || stop 3 "the programs of the card could not be installed"
  rm -f "$APT_LIST"
  mark packages
fi

# -- 3 code -------------------------------------------------------------------------------------
if ! done_mark code; then
  say "[3/$STEPS] Putting the scripts of the screen and the voice in $APP_DIR ($(elapsed))"
  mkdir -p "$APP" "$WHEELS_KEEP"
  tar -xzf "$PAYLOAD/code/statecraft-code.tar.gz" -C "$APP" || stop 3 "the code could not be unpacked"
  cp -R "$PAYLOAD/wheels/." "$WHEELS_KEEP/" || stop 3 "the Python packages could not be copied"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP" || stop 3 "the code folder could not be given to $ACCOUNT"
  mark code
fi

# -- 4 node -------------------------------------------------------------------------------------
NODE_URL=""
if [ -n "$NODE_FILE" ]; then
  NODE_URL="$(tr -d '\r' < "$NODE_FILE" | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e 's|/*$||' | grep -E '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$' | head -n 1)"
fi
if [ -z "$NODE_URL" ]; then
  stop 6 "this Pi does not know the address of its Statecraft node" \
    "Take the power away, put the card in a PC, open the file statecraft-node.txt on the card, write the address of the node in one line (such as http://192.0.2.10:8080), save, and start the Pi with the card again."
fi
say "[4/$STEPS] The node of this Pi: $NODE_URL ($(elapsed))"

# -- 5 screen -----------------------------------------------------------------------------------
if ! done_mark screen || [ "$(cat "$STATE/node" 2>/dev/null)" != "$NODE_URL" ]; then
  say "[5/$STEPS] Setting up the screen of the Pi ($(elapsed))"
  conf="$ROOT/etc/statecraft-kiosk/kiosk.conf"
  # A changed address in statecraft-node.txt is written again.
  [ ! -f "$conf" ] || sed -i "s|^NODE_URL=.*|NODE_URL=$NODE_URL|" "$conf"
  KIOSK_YES=1 KIOSK_USER="$ACCOUNT" KIOSK_NODE_URL="$NODE_URL" sh "$APP/scripts/install-kiosk-display.sh" >> "$LOG" 2>&1 || stop 3 "the screen could not be set up"
  printf '%s\n' "$NODE_URL" > "$STATE/node"
  mark screen
fi

# -- 6 voice ------------------------------------------------------------------------------------
if ! done_mark voice; then
  say "[6/$STEPS] Setting up the voice satellite: the wake word on this Pi, the speech on the node ($(elapsed))"
  # The Python packages come from the card only.
  if PIP_NO_INDEX=1 PIP_FIND_LINKS="/var/lib/statecraft-firstboot/wheels" PIP_DISABLE_PIP_VERSION_CHECK=1 \
     ROOM_YES=1 ROOM_USER="$ACCOUNT" ROOM_SPEECH=node ROOM_NODE_URL="$NODE_URL" ROOM_INSTALL_PACKAGES=no ROOM_NO_DOCKER=1 ROOM_APP_DIR="$APP" \
     sh "$APP/scripts/install/room-headless.sh" >> "$LOG" 2>&1; then
    say "[6/$STEPS] The voice satellite is set up. It starts when this Pi is paired on the node."
  else
    # A Pi with no microphone yet, or a node that is off: the screen still works.
    say "[6/$STEPS] The voice satellite is not complete (a microphone or the node may be absent). The screen works. The lines are in the log. To run it again: sudo ROOM_SPEECH=node sh $APP_DIR/scripts/install/room-headless.sh"
  fi
  mark voice
fi

# -- 7 finish -----------------------------------------------------------------------------------
say "[7/$STEPS] Finishing ($(elapsed))"
: > "$STATE/done"
systemctl disable statecraft-firstboot.service >> "$LOG" 2>&1 || true
rm -rf "$PAYLOAD"
say "This Pi is ready. The screen shows the Statecraft node at $NODE_URL. ($(elapsed))"
exit 0
