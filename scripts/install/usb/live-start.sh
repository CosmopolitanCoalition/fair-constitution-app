#!/usr/bin/env bash
# live-start.sh - starts Statecraft in live mode (W-0814).
#
# The PC was started from the stick with the boot line "Try Statecraft (no change to this PC)".
# The system runs in the memory of the PC (live-boot). The container images and the code stay on the
# stick, in one compressed read-only file (live/store.squashfs, made by live-store.sh). Only what a
# program writes goes to memory. This script writes NOTHING to a disk of the PC: it mounts no disk,
# it switches off every swap area, and every file it writes is in the memory file system of the live
# system. After power off the PC is as it was. To install, the person restarts the PC from the
# stick and chooses the install line.
#
#   1 guard     this is a live system (boot=live on the kernel line); else stop (exit 2)
#   2 disks     no swap area is in use; no partition of a disk of the PC is mounted (exit 7)
#   3 memory    the PC has the memory the light install and the screen need (exit 6)
#   4 check     the files live mode reads, against the checksum lists of the stick (exit 5)
#   5 images    the store is opened read-only; the data folder of Docker goes to memory, with a link
#               to each image layer on the stick; Docker starts
#   6 code      the code of the store, with every change in memory
#   7 start     get-started.sh starts the light install (no download, no build, no question)
#   8 screen    the full-screen display: the Statecraft shell
#
# The map baseline of the stick is not loaded in live mode: it does not fit in memory. The shell
# and the first start show; the map shows after an install.
#   LIVE_NEED_MB  the free memory live mode asks for (default 1800)
#   LIVE_ROOT     every path under this folder (for the tests)
#   LIVE_MEDIUM   the folder of the stick (default /run/live/medium)
set -uo pipefail

ROOT="${LIVE_ROOT:-}"
MEDIUM="${LIVE_MEDIUM:-$ROOT/run/live/medium}"
PAYLOAD="$MEDIUM/statecraft"
STATE="$ROOT/run/statecraft-live"
STEPS=8
mkdir -p "$STATE"
LOG="$STATE/live.log"
T0=$(date +%s)

ACCOUNT=statecraft
APP_DIR=/srv/statecraft/app
if [ -f "$ROOT/opt/statecraft-live/live.conf" ]; then
  while IFS='=' read -r key value; do
    value="$(printf '%s' "$value" | tr -d '\r')"
    case "$key" in
      ACCOUNT) [[ $value =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] && ACCOUNT="$value" ;;
    esac
  done < "$ROOT/opt/statecraft-live/live.conf"
fi
APP="$ROOT$APP_DIR"

say() {
  local line
  line="$(date '+%F %T') $*"
  printf '%s\n' "$line" >> "$LOG"
  printf '%s\n' "$line"
}
elapsed() { echo "$(( ($(date +%s) - T0) / 60 )) min"; }
# A stop line stays on the first screen: the login line that follows prints this file.
ISSUE="$ROOT/etc/issue.d/statecraft.issue"
rm -f "$ISSUE" 2>/dev/null
stop_screen() { mkdir -p "$ROOT/etc/issue.d" && printf '\nStatecraft stopped: %s\n%s\n\n' "$1" "$2" > "$ISSUE"; }
stop() {
  local next="Nothing was written to a disk of this PC. Switch the PC off, or restart it from the stick. The log: $LOG"
  say "STOPPED: $2"; say "$next"; stop_screen "$2" "$next"; exit "$1"
}
as_account() { ( cd "$APP" && runuser -u "$ACCOUNT" -- "$@" ); }

if [ -f "$STATE/done" ]; then say "Statecraft already runs in live mode. Nothing to do."; exit 0; fi

# -- 1 guard ------------------------------------------------------------------------------------
say "[1/$STEPS] Checking that this system runs from the stick, in memory"
grep -Eq '(^| )boot=live( |$)' "$ROOT/proc/cmdline" 2>/dev/null || stop 2 "this system was not started in live mode. This script runs only from the stick"
[ -d "$PAYLOAD" ] || stop 2 "the files of the stick are not at $PAYLOAD"

# -- 2 disks ------------------------------------------------------------------------------------
say "[2/$STEPS] Checking that no disk of this PC is in use"
swapoff -a >> "$LOG" 2>&1 || true
if [ -n "$(swapon --noheadings --show=NAME 2>/dev/null | tr -d '[:space:]')" ]; then
  stop 7 "a swap area of a disk is in use and could not be switched off"
fi
# The stick itself is the one device that may be mounted (read only, by live-boot).
stick="$(awk -v m="/run/live/medium" '$2 == m { print $1; exit }' "$ROOT/proc/mounts" 2>/dev/null)"
used="$(awk '$1 ~ /^\/dev\/(sd|nvme|vd|hd|mmcblk|xvd)/ { print $1 }' "$ROOT/proc/mounts" 2>/dev/null | sort -u | while IFS= read -r dev; do
  [ -n "$stick" ] && [ "$dev" = "$stick" ] && continue
  printf '%s ' "$dev"
done)"
[ -z "$used" ] || stop 7 "a disk of this PC is mounted: $used. Live mode does not go on"

# -- 3 memory -----------------------------------------------------------------------------------
# The parts of the light install, the browser of the screen, and what they write. The images and the
# code stay on the stick.
need_mb="${LIVE_NEED_MB:-1800}"
case "$need_mb" in ''|*[!0-9]*) need_mb=1800 ;; esac
have_kb="$(awk '$1 == "MemAvailable:" { print $2; exit }' "$ROOT/proc/meminfo" 2>/dev/null)"
have_kb="${have_kb:-0}"
say "[3/$STEPS] Memory: live mode needs $need_mb MB, this PC has $(( have_kb / 1024 )) MB free"
[ "$(( have_kb / 1024 ))" -ge "$need_mb" ] || stop 6 "this PC has too little memory for live mode. Statecraft can still be installed on it from the stick"

# -- 4 check ------------------------------------------------------------------------------------
STORE="$MEDIUM/live/store.squashfs"
[ -f "$PAYLOAD/PAYLOAD.sha256" ] && [ -f "$MEDIUM/live/LIVE.sha256" ] || stop 5 "a checksum list of the stick is missing"
{ grep -E '  store\.squashfs$' "$MEDIUM/live/LIVE.sha256" | sed "s|  |  live/|"; grep -E '  (release/|usb\.conf$)' "$PAYLOAD/PAYLOAD.sha256" | sed "s|  |  statecraft/|"; } > "$STATE/check.list"
grep -q 'store.squashfs$' "$STATE/check.list" || stop 5 "the checksum list does not name the program store"
total=$(grep -c . "$STATE/check.list")
say "[4/$STEPS] Checking the $total files of the stick that live mode reads"
n=0
while read -r want name <&3; do
  n=$((n + 1))
  case "$name" in *..*) stop 5 "a file name of the checksum list is not plain" ;; esac
  [ -f "$MEDIUM/$name" ] || stop 5 "a file of the stick is missing: $name"
  got=$(sha256sum "$MEDIUM/$name" | cut -d' ' -f1)
  [ "$got" = "$want" ] || stop 5 "a file of the stick changed: $name"
  say "[4/$STEPS] checked $n of $total: $name ($(elapsed))"
done 3< "$STATE/check.list"

# -- 5 images -----------------------------------------------------------------------------------
# Docker cannot keep its layers on the file system of a live system, and the layers do not fit in
# memory. So its data folder is a memory file system that holds the lists only, and the files of
# each layer are a link to the store. The store is read-only; a container writes to memory.
VIEW="$ROOT/run/statecraft-live/store"
DOCKER_DIR="$ROOT/var/lib/docker"
if [ ! -f "$STATE/images.done" ]; then
  say "[5/$STEPS] Opening the container images on the stick ($(elapsed))"
  mkdir -p "$VIEW" "$DOCKER_DIR"
  mount -t squashfs -o loop,ro,nodev "$STORE" "$VIEW" || stop 3 "the program store of the stick could not be opened"
  mount -t tmpfs -o mode=710,size=80% tmpfs "$DOCKER_DIR" || stop 3 "the memory folder of Docker could not be made"
  ( cd "$VIEW/docker" && tar --exclude='./overlay2/*/diff' -cf - . ) | tar -xf - -C "$DOCKER_DIR" || stop 3 "the image lists could not be put in memory"
  for layer in "$VIEW"/docker/overlay2/*/diff; do
    [ -d "$layer" ] || continue
    id="$(basename "$(dirname "$layer")")"
    ln -s "/run/statecraft-live/store/docker/overlay2/$id/diff" "$DOCKER_DIR/overlay2/$id/diff" || stop 3 "an image layer could not be linked"
  done
  systemctl start docker >> "$LOG" 2>&1 || stop 3 "Docker did not start"
  : > "$STATE/images.done"
fi

# -- 6 code -------------------------------------------------------------------------------------
if [ ! -f "$STATE/code.done" ]; then
  say "[6/$STEPS] Opening the Statecraft code; every change stays in memory ($(elapsed))"
  mkdir -p "$APP" "$ROOT/run/statecraft-code/up" "$ROOT/run/statecraft-code/work"
  chown "$ACCOUNT:$ACCOUNT" "$ROOT/run/statecraft-code/up"
  mount -t overlay -o "lowerdir=$VIEW/code,upperdir=$ROOT/run/statecraft-code/up,workdir=$ROOT/run/statecraft-code/work" overlay "$APP" || stop 3 "the code could not be opened"
  # The settings file of the live system is made from the defaults, with the mark of live mode.
  [ ! -f "$APP/.env.example" ] || grep -q '^CGA_LIVE_MODE=' "$APP/.env.example" || printf '\nCGA_LIVE_MODE=1\n' >> "$APP/.env.example"
  : > "$STATE/code.done"
fi

# -- 7 start ------------------------------------------------------------------------------------
if [ ! -f "$STATE/start.done" ]; then
  say "[7/$STEPS] Starting every part of Statecraft (some minutes) ($(elapsed))"
  version="$(sed -n 's/^LIGHT_VERSION=\(usb-[0-9a-f]*\)[[:space:]]*$/\1/p' "$PAYLOAD/usb.conf" | head -n 1)"
  [ -n "$version" ] || stop 3 "the stick does not carry the light install"
  as_account env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_LIVE_MODE=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no \
    CGA_OFFLINE=1 "CGA_VERSION=$version" "CGA_RELEASE_BASE=file://$PAYLOAD/release" bash get-started.sh --no-pull --light >> "$LOG" 2>&1 \
    || stop 3 "Statecraft did not start. The lines of get-started.sh are in the log"
  : > "$STATE/start.done"
fi

# -- 8 screen -----------------------------------------------------------------------------------
say "[8/$STEPS] Opening the screen ($(elapsed))"
KIOSK_YES=1 KIOSK_USER="$ACCOUNT" sh "$APP/scripts/install-kiosk-display.sh" >> "$LOG" 2>&1 || stop 3 "the screen could not be set up"
: > "$STATE/done"
say "Statecraft runs in live mode. It runs in the memory of this PC: nothing is written to its disks, and everything is gone at power off."
say "To install Statecraft on this PC, restart it from the stick and choose the install line. The install erases the first disk. ($(elapsed))"
exit 0
