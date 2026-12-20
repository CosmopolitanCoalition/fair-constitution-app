#!/usr/bin/env bash
# live-start.sh - starts Statecraft in live mode (W-0814).
#
# The PC was started from the stick with the boot line "Try Statecraft (no change to this PC)".
# The system runs in the memory of the PC (live-boot). This script reads the container images and
# the code from the stick, puts them in memory, starts Statecraft and opens the screen. It writes
# NOTHING to a disk of the PC: it mounts no disk, it switches off every swap area, and every file
# it writes is under the memory file system of the live system. After power off the PC is as it
# was. To install, the person restarts the PC from the stick and chooses the install line.
#
#   1 guard     this is a live system (boot=live on the kernel line); else stop (exit 2)
#   2 disks     no swap area is in use; no partition of a disk of the PC is mounted (exit 7)
#   3 memory    the PC has the memory the images and the code need (exit 6)
#   4 check     the images and the code against PAYLOAD.sha256 of the stick (exit 5)
#   5 images    docker load, one unit for each file
#   6 code      the code, with its libraries and its built interface, to memory
#   7 start     get-started.sh starts every part (no code update, no interface build, no question)
#   8 screen    the full-screen display: the Statecraft shell
#
# The map baseline of the stick is not loaded in live mode: it does not fit in memory. The shell
# and the first start show; the map shows after an install.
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
stop() { say "STOPPED: $2"; say "Nothing was written to a disk of this PC. Switch the PC off, or restart it from the stick. The log: $LOG"; exit "$1"; }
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
# What live mode holds in memory: each image two times while it loads (the file is read from the
# stick, the layers go to memory), and the code two times (the file and the unpacked folder).
need_kb=0
for f in "$PAYLOAD"/images/*.tar "$PAYLOAD/code/statecraft-code.tar.gz"; do
  [ -f "$f" ] || continue
  need_kb=$(( need_kb + $(wc -c < "$f") / 512 ))
done
have_kb="$(awk '$1 == "MemAvailable:" { print $2; exit }' "$ROOT/proc/meminfo" 2>/dev/null)"
have_kb="${have_kb:-0}"
say "[3/$STEPS] Memory: live mode needs $(( need_kb / 1024 )) MB, this PC has $(( have_kb / 1024 )) MB free"
[ "$have_kb" -ge "$need_kb" ] || stop 6 "this PC has too little memory for live mode. Statecraft can still be installed on it from the stick"

# -- 4 check ------------------------------------------------------------------------------------
[ -f "$PAYLOAD/PAYLOAD.sha256" ] || stop 5 "the checksum list PAYLOAD.sha256 is missing"
total=$(grep -Ec '  (images|code)/' "$PAYLOAD/PAYLOAD.sha256")
say "[4/$STEPS] Checking the $total files of the stick that live mode reads"
n=0
while read -r want name <&3; do
  [ -n "$want" ] || continue
  name="${name#\*}"
  case "$name" in images/*|code/*) ;; *) continue ;; esac
  case "$name" in *..*) stop 5 "a file name of the checksum list is not plain" ;; esac
  n=$((n + 1))
  [ -f "$PAYLOAD/$name" ] || stop 5 "a file of the stick is missing: $name"
  got=$(sha256sum "$PAYLOAD/$name" | cut -d' ' -f1)
  [ "$got" = "$want" ] || stop 5 "a file of the stick changed: $name"
  say "[4/$STEPS] checked $n of $total: $name ($(elapsed))"
done 3< "$PAYLOAD/PAYLOAD.sha256"

# -- 5 images -----------------------------------------------------------------------------------
total=$(find "$PAYLOAD/images" -maxdepth 1 -name '*.tar' 2>/dev/null | wc -l | tr -d ' ')
n=0
for f in "$PAYLOAD"/images/*.tar; do
  [ -f "$f" ] || continue
  n=$((n + 1))
  b=$(basename "$f")
  [ -f "$STATE/image-$b.done" ] && continue
  say "[5/$STEPS] Loading container image $n of $total to memory: $b ($(elapsed))"
  docker load -i "$f" >> "$LOG" 2>&1 || stop 3 "the container image $b could not be loaded"
  : > "$STATE/image-$b.done"
done

# -- 6 code -------------------------------------------------------------------------------------
if [ ! -f "$STATE/code.done" ]; then
  say "[6/$STEPS] Putting the Statecraft code in memory ($(elapsed))"
  mkdir -p "$APP"
  tar -xzf "$PAYLOAD/code/statecraft-code.tar.gz" -C "$APP" || stop 3 "the code could not be unpacked"
  # The settings file of the live system is made from the defaults, with the mark of live mode.
  [ ! -f "$APP/.env.example" ] || grep -q '^CGA_LIVE_MODE=' "$APP/.env.example" || printf '\nCGA_LIVE_MODE=1\n' >> "$APP/.env.example"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP" || stop 3 "the code folder could not be given to $ACCOUNT"
  : > "$STATE/code.done"
fi

# -- 7 start ------------------------------------------------------------------------------------
if [ ! -f "$STATE/start.done" ]; then
  say "[7/$STEPS] Starting every part of Statecraft (some minutes) ($(elapsed))"
  as_account env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_LIVE_MODE=1 bash get-started.sh --no-pull >> "$LOG" 2>&1 \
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
