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

# The words of this script ride with it: setup_txt.sh and the setup_text files, in the language the
# maker of the stick chose (the line CGA_SETUP_LANG of usb.conf; none = English).
SETUP_TXT_DIR="$PAYLOAD"; SETUP_TXT_ENV="$PAYLOAD/usb.conf"
# shellcheck source=scripts/install/setup_txt.sh
if [ -f "$PAYLOAD/setup_txt.sh" ]; then . "$PAYLOAD/setup_txt.sh"; else _txt_lang=""; txt() { local t="$2"; shift 2; while [ $# -ge 2 ]; do t="${t//"$1"/"$2"}"; shift 2; done; printf '%s' "$t"; }; fi
[ -z "$_txt_lang" ] || export CGA_SETUP_LANG="$_txt_lang"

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
elapsed() { txt S0_1_minutes "{N} min" '{N}' "$(( ($(date +%s) - T0) / 60 ))"; }
# A stop line stays on the first screen: the login line that follows prints this file.
ISSUE="$ROOT/etc/issue.d/statecraft.issue"
rm -f "$ISSUE" 2>/dev/null
stop_screen() { mkdir -p "$ROOT/etc/issue.d" && printf '\n%s\n%s\n\n' "$(txt S0_1_stopped_screen "Statecraft stopped: {REASON}" '{REASON}' "$1")" "$2" > "$ISSUE"; }
stop() {
  local next; next="$(txt S0_1_live_next_start "Nothing was written to a disk of this PC. Switch the PC off, or restart it from the stick. The log: {LOG}" '{LOG}' "$LOG")"
  say "$(txt S0_1_stopped "STOPPED: {REASON}" '{REASON}' "$2")"; say "$next"; stop_screen "$2" "$next"; exit "$1"
}
as_account() { ( cd "$APP" && runuser -u "$ACCOUNT" -- "$@" ); }

if [ -f "$STATE/done" ]; then say "$(txt S0_1_live_statecraft_already_runs_in "Statecraft already runs in live mode. Nothing to do.")"; exit 0; fi

# -- 1 guard ------------------------------------------------------------------------------------
say "[1/$STEPS] $(txt S0_1_live_checking_system_runs_from "Checking that this system runs from the stick, in memory")"
grep -Eq '(^| )boot=live( |$)' "$ROOT/proc/cmdline" 2>/dev/null || stop 2 "$(txt S0_1_live_system_was_not_started "this system was not started in live mode. This script runs only from the stick")"
[ -d "$PAYLOAD" ] || stop 2 "$(txt S0_1_usb_files_stick_not_at "the files of the stick are not at {FOLDER}" '{FOLDER}' "$PAYLOAD")"

# -- 2 disks ------------------------------------------------------------------------------------
say "[2/$STEPS] $(txt S0_1_live_checking_no_disk_pc "Checking that no disk of this PC is in use")"
swapoff -a >> "$LOG" 2>&1 || true
if [ -n "$(swapon --noheadings --show=NAME 2>/dev/null | tr -d '[:space:]')" ]; then
  stop 7 "$(txt S0_1_live_swap_area_disk_in "a swap area of a disk is in use and could not be switched off")"
fi
# The stick itself is the one device that may be mounted (read only, by live-boot).
stick="$(awk -v m="/run/live/medium" '$2 == m { print $1; exit }' "$ROOT/proc/mounts" 2>/dev/null)"
used="$(awk '$1 ~ /^\/dev\/(sd|nvme|vd|hd|mmcblk|xvd)/ { print $1 }' "$ROOT/proc/mounts" 2>/dev/null | sort -u | while IFS= read -r dev; do
  [ -n "$stick" ] && [ "$dev" = "$stick" ] && continue
  printf '%s ' "$dev"
done)"
[ -z "$used" ] || stop 7 "$(txt S0_1_live_disk_pc_mounted_live "a disk of this PC is mounted: {DISKS}. Live mode does not go on" '{DISKS}' "$used")"

# -- 3 memory -----------------------------------------------------------------------------------
# The parts of the light install, the browser of the screen, and what they write. The images and the
# code stay on the stick.
need_mb="${LIVE_NEED_MB:-1800}"
case "$need_mb" in ''|*[!0-9]*) need_mb=1800 ;; esac
have_kb="$(awk '$1 == "MemAvailable:" { print $2; exit }' "$ROOT/proc/meminfo" 2>/dev/null)"
have_kb="${have_kb:-0}"
say "[3/$STEPS] $(txt S0_1_live_memory_live_mode_needs "Memory: live mode needs {NEED_MB} MB, this PC has {FREE_MB} MB free" '{NEED_MB}' "$need_mb" '{FREE_MB}' "$(( have_kb / 1024 ))")"
[ "$(( have_kb / 1024 ))" -ge "$need_mb" ] || stop 6 "$(txt S0_1_live_pc_has_too_little "this PC has too little memory for live mode. Statecraft can still be installed on it from the stick")"

# -- 4 check ------------------------------------------------------------------------------------
STORE="$MEDIUM/live/store.squashfs"
[ -f "$PAYLOAD/PAYLOAD.sha256" ] && [ -f "$MEDIUM/live/LIVE.sha256" ] || stop 5 "$(txt S0_1_live_checksum_list_stick_missing "a checksum list of the stick is missing")"
{ grep -E '  store\.squashfs$' "$MEDIUM/live/LIVE.sha256" | sed "s|  |  live/|"; grep -E '  (release/|usb\.conf$)' "$PAYLOAD/PAYLOAD.sha256" | sed "s|  |  statecraft/|"; } > "$STATE/check.list"
grep -q 'store.squashfs$' "$STATE/check.list" || stop 5 "$(txt S0_1_live_checksum_list_does_not "the checksum list does not name the program store")"
total=$(grep -c . "$STATE/check.list")
say "[4/$STEPS] $(txt S0_1_live_checking_files_stick_live "Checking the {TOTAL} files of the stick that live mode reads" '{TOTAL}' "$total")"
n=0
while read -r want name <&3; do
  n=$((n + 1))
  case "$name" in *..*) stop 5 "$(txt S0_1_live_file_name_checksum_list "a file name of the checksum list is not plain")" ;; esac
  [ -f "$MEDIUM/$name" ] || stop 5 "$(txt S0_1_usb_file_stick_missing "a file of the stick is missing: {NAME}" '{NAME}' "$name")"
  got=$(sha256sum "$MEDIUM/$name" | cut -d' ' -f1)
  [ "$got" = "$want" ] || stop 5 "$(txt S0_1_usb_file_stick_changed "a file of the stick changed: {NAME}" '{NAME}' "$name")"
  say "[4/$STEPS] $(txt S0_1_usb_checked "checked {N} of {TOTAL}: {NAME}" '{N}' "$n" '{TOTAL}' "$total" '{NAME}' "$name") ($(elapsed))"
done 3< "$STATE/check.list"

# -- 5 images -----------------------------------------------------------------------------------
# Docker cannot keep its layers on the file system of a live system, and the layers do not fit in
# memory. So its data folder is a memory file system that holds the lists only, and the files of
# each layer are a link to the store. The store is read-only; a container writes to memory.
VIEW="$ROOT/run/statecraft-live/store"
DOCKER_DIR="$ROOT/var/lib/docker"
if [ ! -f "$STATE/images.done" ]; then
  say "[5/$STEPS] $(txt S0_1_live_opening_container_images_on "Opening the container images on the stick") ($(elapsed))"
  mkdir -p "$VIEW" "$DOCKER_DIR"
  mount -t squashfs -o loop,ro,nodev "$STORE" "$VIEW" || stop 3 "$(txt S0_1_live_program_store_stick_could "the program store of the stick could not be opened")"
  mount -t tmpfs -o mode=710,size=80% tmpfs "$DOCKER_DIR" || stop 3 "$(txt S0_1_live_memory_folder_docker_could "the memory folder of Docker could not be made")"
  ( cd "$VIEW/docker" && tar --exclude='./overlay2/*/diff' -cf - . ) | tar -xf - -C "$DOCKER_DIR" || stop 3 "$(txt S0_1_live_image_lists_could_not "the image lists could not be put in memory")"
  for layer in "$VIEW"/docker/overlay2/*/diff; do
    [ -d "$layer" ] || continue
    id="$(basename "$(dirname "$layer")")"
    ln -s "/run/statecraft-live/store/docker/overlay2/$id/diff" "$DOCKER_DIR/overlay2/$id/diff" || stop 3 "$(txt S0_1_live_image_layer_could_not "an image layer could not be linked")"
  done
  systemctl start docker >> "$LOG" 2>&1 || stop 3 "$(txt S0_1_usb_docker_did_not_start "Docker did not start")"
  : > "$STATE/images.done"
fi

# -- 6 code -------------------------------------------------------------------------------------
if [ ! -f "$STATE/code.done" ]; then
  say "[6/$STEPS] $(txt S0_1_live_opening_statecraft_code_every "Opening the Statecraft code; every change stays in memory") ($(elapsed))"
  mkdir -p "$APP" "$ROOT/run/statecraft-code/up" "$ROOT/run/statecraft-code/work"
  chown "$ACCOUNT:$ACCOUNT" "$ROOT/run/statecraft-code/up"
  mount -t overlay -o "lowerdir=$VIEW/code,upperdir=$ROOT/run/statecraft-code/up,workdir=$ROOT/run/statecraft-code/work" overlay "$APP" || stop 3 "$(txt S0_1_live_code_could_not_opened "the code could not be opened")"
  # The settings file of the live system is made from the defaults, with the mark of live mode.
  [ ! -f "$APP/.env.example" ] || grep -q '^CGA_LIVE_MODE=' "$APP/.env.example" || printf '\nCGA_LIVE_MODE=1\n' >> "$APP/.env.example"
  : > "$STATE/code.done"
fi

# -- 7 start ------------------------------------------------------------------------------------
if [ ! -f "$STATE/start.done" ]; then
  say "[7/$STEPS] $(txt S0_1_live_starting_every_part_statecraft "Starting every part of Statecraft (some minutes)") ($(elapsed))"
  version="$(sed -n 's/^LIGHT_VERSION=\(usb-[0-9a-f]*\)[[:space:]]*$/\1/p' "$PAYLOAD/usb.conf" | head -n 1)"
  [ -n "$version" ] || stop 3 "$(txt S0_1_live_stick_does_not_carry "the stick does not carry the light install")"
  as_account env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_LIVE_MODE=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no \
    CGA_OFFLINE=1 "CGA_VERSION=$version" "CGA_RELEASE_BASE=file://$PAYLOAD/release" bash get-started.sh --no-pull --light >> "$LOG" 2>&1 \
    || stop 3 "$(txt S0_1_usb_statecraft_did_not_start "Statecraft did not start. The lines of get-started.sh are in the log")"
  : > "$STATE/start.done"
fi

# -- 8 screen -----------------------------------------------------------------------------------
say "[8/$STEPS] $(txt S0_1_live_opening_screen "Opening the screen") ($(elapsed))"
KIOSK_YES=1 KIOSK_USER="$ACCOUNT" sh "$APP/scripts/install-kiosk-display.sh" >> "$LOG" 2>&1 || stop 3 "$(txt S0_1_usb_screen_could_not_set "the screen could not be set up")"
: > "$STATE/done"
say "$(txt S0_1_live_statecraft_runs_in_live "Statecraft runs in live mode. It runs in the memory of this PC: nothing is written to its disks, and everything is gone at power off.")"
say "$(txt S0_1_live_install_statecraft_on_pc "To install Statecraft on this PC, restart it from the stick and choose the install line. The install erases the first disk.") ($(elapsed))"
exit 0
