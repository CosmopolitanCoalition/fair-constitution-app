#!/usr/bin/env bash
# build-pi.sh - makes the Statecraft card image for a Raspberry Pi (W-0815).
#
# The image is Raspberry Pi OS Lite (64-bit) with the Statecraft files inside. A blank Pi started
# from a card that holds this image sets itself up with no keyboard, no question and no build on
# the Pi, and its screen opens Statecraft. Two sets:
#
#   pi5   for a Raspberry Pi 5 (and a Pi 4 with 4 GB or more). The card carries the container
#         images, the code with its built interface, and the map baseline: the base with the
#         communities and the maps. The first start is the one of the USB stick
#         (scripts/install/usb/firstboot.sh): a Pi with too little memory for the full install gets
#         the light install. No network is needed.
#   pi3   for a Raspberry Pi 3B+ (1 GB of memory). The card carries the screen and the voice
#         satellite only: no Docker, no database, no map data and no assistant on the Pi. These
#         come from the Statecraft node of the household, over the network. The node address is
#         one line in the file statecraft-node.txt on the card (the part of the card every PC can
#         open). The first start is scripts/install/pi/firstboot-satellite.sh.
#
# Run it on an arm64 box (a Raspberry Pi 5) that holds a working full install:
#   bash scripts/install/pi/build-pi.sh             make the image
#   bash scripts/install/pi/build-pi.sh --dry-run   print every step; change nothing
#
# Settings (environment):
#   CGA_PI_OS_IMAGE     the Raspberry Pi OS Lite (64-bit) image, a .img or .img.xz file. Required.
#   CGA_PI_OS_SHA256    the sha256 of that file, read from the .sha256 file beside it on
#                       raspberrypi.com. Required. A file that differs is refused.
#   CGA_PI_SET          pi5 (default) or pi3
#   CGA_PI_OUT          the image to write (default dist/pi/statecraft-<set>.img)
#   CGA_PI_STAGE        the work folder (default dist/pi/stage-<set>). A finished unit is kept: a
#                       second run goes on after the last finished unit.
#   CGA_BASELINE_OUT    pi5: the folder of the map baseline files and MANIFEST.tsv
#                       (default storage/app/baseline/out)
#   CGA_PI_NODE_URL     pi3: the address of the node, such as http://192.0.2.10:8080. It is written
#                       to statecraft-node.txt on the card. Empty (default): the file holds only
#                       the lines that say what to write.
#   CGA_PI_REMOTE_LOGIN 1: pi3: the file says remote-login=on. The Pi then makes a login password at
#                       its first start and shows it on its screen. No password is on the card (default 0).
#   CGA_PI_ACCOUNT      the Linux account of the Pi (default statecraft). Its password is locked.
#   CGA_PI_HOSTNAME     the host name of the Pi (default statecraft, and statecraft-room for pi3)
#   CGA_PI_SPARE_MB     the free space the image keeps beside the files (default 256). The Pi
#                       grows the card to its full size by itself at the first start.
#   CGA_PI_COMPRESS     1: also write <image>.xz (default 0)
#   CGA_PI_TOOL_IMAGE   the container image the image work runs in (default debian:13)
#   Every setting of scripts/install/usb/build-usb.sh for the files of the pi5 set
#   (CGA_USB_IMAGES, CGA_USB_LIGHT, CGA_USB_APP_CONTAINER, ...).
#
# The image holds no password, no key and no settings file of this box. The SSH service of the Pi
# stays off. Exit codes: 2 a setting or a program is missing, 3 the Raspberry Pi OS image differs
# from its sha256, 4 to 6 as build-usb.sh (the code is not ready, a map baseline file differs, a
# container image is missing), 8 the image could not be made, 9 the finished image failed its check.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="${CGA_PI_SRC:-$(cd "$HERE/../../.." && pwd)}"

# The words of this script (scripts/install/setup_text*.env), in the language CGA_SETUP_LANG.
SETUP_TXT_DIR="$HERE/.."; SETUP_TXT_ENV="$REPO/.env"
# shellcheck source=scripts/install/setup_txt.sh
. "$HERE/../setup_txt.sh"
DRY=0
for a in "$@"; do case "$a" in --dry-run) DRY=1 ;; esac; done

SET="${CGA_PI_SET:-pi5}"
OS_IMG="${CGA_PI_OS_IMAGE:-}"
OS_SHA="${CGA_PI_OS_SHA256:-}"
OUT="${CGA_PI_OUT:-$REPO/dist/pi/statecraft-$SET.img}"
STAGE="${CGA_PI_STAGE:-$REPO/dist/pi/stage-$SET}"
ACCOUNT="${CGA_PI_ACCOUNT:-statecraft}"
NODE_URL="${CGA_PI_NODE_URL:-}"
SPARE_MB="${CGA_PI_SPARE_MB:-256}"
TOOL_IMAGE="${CGA_PI_TOOL_IMAGE:-debian:13}"
case "$SET" in pi3) NAME_DEFAULT=statecraft-room ;; *) NAME_DEFAULT=statecraft ;; esac
HOSTNAME_BOX="${CGA_PI_HOSTNAME:-$NAME_DEFAULT}"
case "$(uname -m)" in aarch64|arm64) HOST_ARCH=arm64 ;; *) HOST_ARCH=other ;; esac
HOST_ARCH="${CGA_PI_HOST_ARCH:-$HOST_ARCH}"
P="$STAGE/statecraft"
STEPS=6
T0=$(date +%s)

say() { printf '%s\n' "$*"; }
step() { say "[$1/$STEPS] $2 ($(txt S0_1_minutes "{N} min" '{N}' "$(( ($(date +%s) - T0) / 60 ))"))"; }
die() { printf 'build-pi: %s\n' "$2" >&2; exit "$1"; }
sha() { sha256sum "$1" | cut -d' ' -f1; }

[[ $SET == pi5 || $SET == pi3 ]] || die 2 "$(txt S0_1_card_cga_pi_set_pi5 "CGA_PI_SET is pi5 or pi3")"
[[ $ACCOUNT =~ ^[a-z][a-z0-9-]{0,30}$ ]] || die 2 "$(txt S0_1_card_cga_pi_account_not "CGA_PI_ACCOUNT is not a plain account name")"
[[ $HOSTNAME_BOX =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ ]] || die 2 "$(txt S0_1_card_cga_pi_hostname_not "CGA_PI_HOSTNAME is not a plain host name")"
[[ $SPARE_MB =~ ^[0-9]{1,6}$ ]] || die 2 "$(txt S0_1_card_cga_pi_spare_mb "CGA_PI_SPARE_MB is a number of MB")"
[[ $TOOL_IMAGE =~ ^[A-Za-z0-9._/:@-]{1,200}$ ]] || die 2 "$(txt S0_1_card_cga_pi_tool_image "CGA_PI_TOOL_IMAGE is not a plain image name")"
[[ -z $NODE_URL || $NODE_URL =~ ^https?://[A-Za-z0-9._-]+(:[0-9]+)?$ ]] || die 2 "$(txt S0_1_card_cga_pi_node_url "CGA_PI_NODE_URL must look like http://192.0.2.10:8080, with no path")"
[[ $SET == pi3 || -z $NODE_URL ]] || die 2 "$(txt S0_1_card_cga_pi_node_url_for "CGA_PI_NODE_URL is for the pi3 set only: a Pi 5 is its own node")"

# -- 1. the programs and the Raspberry Pi OS image ----------------------------------------------
step 1 "$(txt S0_1_card_checking_programs_and_raspberry "Checking the programs and the Raspberry Pi OS image")"
[ "$HOST_ARCH" = arm64 ] || die 2 "$(txt S0_1_card_box_not_arm64_box "this box is not an arm64 box. The packages of the card are read with the programs of the Raspberry Pi OS image itself, so the image is made on an arm64 box (a Raspberry Pi 5)")"
[ -n "$OS_IMG" ] || die 2 "$(txt S0_1_card_set_cga_pi_os "set CGA_PI_OS_IMAGE to the Raspberry Pi OS Lite (64-bit) image")"
[[ $OS_SHA =~ ^[0-9a-f]{64}$ ]] || die 2 "$(txt S0_1_card_set_cga_pi_os_sha256 "set CGA_PI_OS_SHA256 to the sha256 of the Raspberry Pi OS image (64 hex digits, from the .sha256 file on raspberrypi.com)")"
for tool in docker git tar sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || die 2 "$(txt S0_1_stick_program_missing "the program {TOOL} is missing" '{TOOL}' "$tool")"
done
for f in pi-image.sh firstboot-satellite.sh packages-satellite.list; do
  [ -f "$HERE/$f" ] || die 2 "$(txt S0_1_stick_file_missing_beside_script "the file {FILE} is missing beside this script" '{FILE}' "$f")"
done
[ -f "$OS_IMG" ] || die 2 "$(txt S0_1_card_no_raspberry_pi_os "no Raspberry Pi OS image at {PATH}" '{PATH}' "$OS_IMG")"
[ "$(sha "$OS_IMG")" = "$OS_SHA" ] || die 3 "$(txt S0_1_card_raspberry_pi_os_image "the Raspberry Pi OS image differs from CGA_PI_OS_SHA256: refused")"

# tool MODE [docker options...]: one mode of pi-image.sh in a container. The loop devices and the
# mounts of the image work need a privileged container; nothing of this box is mounted but the
# work folder.
tool() {
  local mode="$1"; shift
  if [ "$DRY" = 1 ]; then say "[dry run] \$ docker run --rm --privileged $* $TOOL_IMAGE bash /pi/pi-image.sh $mode"; return 0; fi
  docker run --rm --privileged -e "CGA_SETUP_LANG=$_txt_lang" -v "$STAGE/files:/pi:ro" "$@" "$TOOL_IMAGE" bash /pi/pi-image.sh "$mode"
}
if [ "$DRY" != 1 ]; then
  mkdir -p "$STAGE/files" "$STAGE/marks" "$STAGE/work" || die 2 "$(txt S0_1_card_work_folder_could_not "the work folder {FOLDER} could not be made" '{FOLDER}' "$STAGE")"
  for f in pi-image.sh firstboot-satellite.sh packages-satellite.list; do tr -d '\r' < "$HERE/$f" > "$STAGE/files/$f"; done
  tr -d '\r' < "$HERE/../usb/packages.list" > "$STAGE/files/packages.list" || die 2 "$(txt S0_1_card_file_packages_list_stick "the file packages.list of the stick is missing")"
  tr -d '\r' < "$HERE/../usb/statecraft-firstboot.service" > "$STAGE/files/statecraft-firstboot.service" || die 2 "$(txt S0_1_card_service_file_first_start "the service file of the first start is missing")"
  for f in setup_txt.sh setup_text.env; do tr -d '\r' < "$HERE/../$f" > "$STAGE/files/$f" || die 2 "$(txt S0_1_card_file_missing "the file {FILE} is missing" '{FILE}' "$f")"; done
  # The card speaks one language: CGA_SETUP_LANG of this run, else English.
  [ -z "$_txt_own" ] || tr -d '\r' < "$_txt_own" > "$STAGE/files/$(basename "$_txt_own")"
  tr -d '\r' < "$HERE/../light_lib.sh" > "$STAGE/files/light_lib.sh" || die 2 "$(txt S0_1_stick_file_light_lib_sh "the file light_lib.sh is missing")"
fi

# -- 2. the Raspberry Pi OS image, unpacked -----------------------------------------------------
step 2 "$(txt S0_1_card_unpacking_raspberry_pi_os "Unpacking the Raspberry Pi OS image")"
BASE="$STAGE/work/base.img"
if [ "$DRY" = 1 ]; then
  say "$(txt S0_1_card_dry_run_raspberry_pi "[dry run] the Raspberry Pi OS image would be unpacked to {PATH}" '{PATH}' "$BASE")"
elif [ -f "$BASE" ] && [ "$(cat "$STAGE/marks/base.from" 2>/dev/null)" = "$OS_SHA" ]; then
  say "      $(txt S0_1_card_already_unpacked "Already unpacked.")"
else
  rm -f "$BASE" "$STAGE/marks/base.from"
  case "$OS_IMG" in
    *.xz) command -v xz >/dev/null 2>&1 || die 2 "$(txt S0_1_card_program_xz_missing "the program xz is missing")"
          xz -dc "$OS_IMG" > "$BASE.part" || die 8 "$(txt S0_1_card_raspberry_pi_os_image_could "the Raspberry Pi OS image could not be unpacked")" ;;
    *)    cp "$OS_IMG" "$BASE.part" || die 8 "$(txt S0_1_card_raspberry_pi_os_image_could_not "the Raspberry Pi OS image could not be copied")" ;;
  esac
  mv -f "$BASE.part" "$BASE" && printf '%s\n' "$OS_SHA" > "$STAGE/marks/base.from"
fi

# -- 3. the Debian packages ---------------------------------------------------------------------
# They are read with the package program of the Raspberry Pi OS image itself, from the sources that
# image names, so every package fits the system on the card. The image file is not changed.
step 3 "$(txt S0_1_card_collecting_packages_pi_installs "Collecting the packages the Pi installs with no network")"
case "$SET" in pi3) LIST=packages-satellite.list ;; *) LIST=packages.list ;; esac
DEBS="$STAGE/debs"
LIST_SUM="$( [ "$DRY" = 1 ] || { cat "$STAGE/files/$LIST"; echo "$OS_SHA"; } | sha256sum | cut -d' ' -f1)"
if [ "$DRY" != 1 ] && [ -f "$DEBS/Packages" ] && [ "$(cat "$STAGE/marks/debs.from" 2>/dev/null)" = "$LIST_SUM" ]; then
  say "      $(txt S0_1_card_already_collected_packages "Already collected: {VALUE} packages." '{VALUE}' "$(find "$DEBS" -name '*.deb' | wc -l | tr -d ' ')")"
else
  [ "$DRY" = 1 ] || { rm -rf "$DEBS"; mkdir -p "$DEBS"; }
  tool debs -e "PI_LIST=$LIST" -v "$STAGE/work:/work:ro" -v "$DEBS:/out" || die 8 "$(txt S0_1_card_packages_could_not_collected "the packages could not be collected")"
  [ "$DRY" = 1 ] || { [ -s "$DEBS/Packages" ] || die 8 "$(txt S0_1_card_package_list_card_empty "the package list of the card is empty")"; printf '%s\n' "$LIST_SUM" > "$STAGE/marks/debs.from"; }
fi

# -- 4. the files of the card -------------------------------------------------------------------
step 4 "$(txt S0_1_card_writing_statecraft_files_card "Writing the Statecraft files of the card (set {SET})" '{SET}' "$SET")"
COMMIT="$(cd "$REPO" && git rev-parse HEAD 2>/dev/null)" || die 2 "$(txt S0_1_card_code_folder_not_git "the code folder is not a git folder")"
if [ "$SET" = pi5 ]; then
  # The same files as the USB stick, made by the same program.
  args=(); [ "$DRY" != 1 ] || args=(--dry-run)
  CGA_USB_SRC="$REPO" CGA_USB_PAYLOAD_ONLY=1 CGA_USB_BOARD=pi CGA_USB_ARCH=arm64 CGA_USB_STAGE="$STAGE" CGA_USB_DEBS_DIR="$DEBS" \
    CGA_USB_ACCOUNT="$ACCOUNT" CGA_USB_HOSTNAME="$HOSTNAME_BOX" CGA_USB_LIVE=0 \
    bash "$HERE/../usb/build-usb.sh" ${args[@]+"${args[@]}"} | sed 's/^/      /'
  rc=${PIPESTATUS[0]}
  [ "$rc" = 0 ] || die "$rc" "$(txt S0_1_card_files_not_made "the files of the card could not be made (build-usb.sh, exit {CODE})" '{CODE}' "$rc")"
elif [ "$DRY" = 1 ]; then
  say "$(txt S0_1_card_dry_run_files_screen "[dry run] the files of the screen and the voice satellite would be written under {FOLDER}" '{FOLDER}' "$P")"
else
  mkdir -p "$P/code" "$P/debs" "$P/wheels"
  cp "$STAGE/files/firstboot-satellite.sh" "$P/firstboot.sh"
  cp "$STAGE/files/statecraft-firstboot.service" "$STAGE/files/packages-satellite.list" "$P/"
  cp "$STAGE/files/packages-satellite.list" "$P/packages.list"
  cp "$STAGE/files/setup_txt.sh" "$STAGE"/files/setup_text*.env "$P/"
  printf 'ACCOUNT=%s\nAPP_DIR=/srv/statecraft/app\nHOSTNAME=%s\nBOARD=pi\nSET=pi3\nVERSION=pi-%s\n' "$ACCOUNT" "$HOSTNAME_BOX" "${COMMIT:0:12}" > "$P/usb.conf"
  [ -z "$_txt_own" ] || printf 'CGA_SETUP_LANG=%s\n' "$_txt_lang" >> "$P/usb.conf"
  # The code: only the folders the screen and the voice satellite read. No library, no interface.
  if [ ! -f "$STAGE/marks/code-$COMMIT.done" ]; then
    ( cd "$REPO" && git archive --format=tar.gz HEAD scripts/install scripts/install-kiosk-display.sh scripts/kiosk-display.conf.example kiosk voice-assistant device-control ) > "$P/code/statecraft-code.tar.gz.part" \
      && mv -f "$P/code/statecraft-code.tar.gz.part" "$P/code/statecraft-code.tar.gz" || die 4 "$(txt S0_1_card_code_could_not_read "the code could not be read (git archive)")"
    : > "$STAGE/marks/code-$COMMIT.done"
  fi
  rm -rf "$P/debs"; cp -R "$DEBS" "$P/debs" || die 8 "$(txt S0_1_card_packages_could_not_copied "the packages could not be copied")"
  # The Python packages of the wake word, as files: the Pi installs them with no network.
  REQ_SUM="$(sha "$REPO/voice-assistant/requirements-satellite.txt")"
  if [ "$(cat "$STAGE/marks/wheels.from" 2>/dev/null)" != "$REQ_SUM" ]; then
    rm -rf "$STAGE/wheels"; mkdir -p "$STAGE/wheels"
    tr -d '\r' < "$REPO/voice-assistant/requirements-satellite.txt" > "$STAGE/files/requirements-satellite.txt"
    tool wheels -v "$STAGE/wheels:/out" || die 8 "$(txt S0_1_card_python_packages_wake_word "the Python packages of the wake word could not be collected")"
    printf '%s\n' "$REQ_SUM" > "$STAGE/marks/wheels.from"
  fi
  rm -rf "$P/wheels"; cp -R "$STAGE/wheels" "$P/wheels" || die 8 "$(txt S0_1_pi_python_packages_could_not "the Python packages could not be copied")"
  ( cd "$P" && find . -type f ! -name PAYLOAD.sha256 | sed 's|^\./||' | LC_ALL=C sort | while IFS= read -r f; do
      printf '%s  %s\n' "$(sha "$f")" "$f"
    done ) > "$STAGE/PAYLOAD.sha256.new" && mv -f "$STAGE/PAYLOAD.sha256.new" "$P/PAYLOAD.sha256"
fi
if [ "$DRY" != 1 ]; then
  ( cd "$P" && sha256sum -c --quiet PAYLOAD.sha256 ) >/dev/null 2>&1 || die 8 "$(txt S0_1_card_file_card_differs_from "a file of the card differs from its checksum list")"
fi

# -- 5. the card image --------------------------------------------------------------------------
step 5 "$(txt S0_1_card_writing_card_image_files "Writing the card image: the files go into the Raspberry Pi OS image")"
if [ "$DRY" != 1 ]; then
  mkdir -p "$(dirname "$OUT")" "$STAGE/out"
  rm -f "$OUT" "$OUT.sha256" "$OUT.xz" "$OUT.xz.sha256"
  cp --sparse=always "$BASE" "$STAGE/out/card.img" || die 8 "$(txt S0_1_card_image_could_not_copied "the image could not be copied")"
fi
tool build -e "PI_SET=$SET" -e "PI_ACCOUNT=$ACCOUNT" -e "PI_HOSTNAME=$HOSTNAME_BOX" -e "PI_SPARE_MB=$SPARE_MB" -e "PI_NODE_URL=$NODE_URL" -e "PI_REMOTE_LOGIN=${CGA_PI_REMOTE_LOGIN:-0}" \
  -e "PI_VERSION=${COMMIT:0:12}" -v "$STAGE/out:/work" -v "$P:/payload:ro" || die 8 "$(txt S0_1_card_card_image_could_not "the card image could not be made")"

# -- 6. the check and the checksum --------------------------------------------------------------
step 6 "$(txt S0_1_card_checking_finished_image_and "Checking the finished image and writing its sha256")"
tool check -e "PI_SET=$SET" -e "PI_ACCOUNT=$ACCOUNT" -e "PI_HOSTNAME=$HOSTNAME_BOX" -v "$STAGE/out:/work:ro" || die 9 "$(txt S0_1_card_finished_image_failed_its "the finished image failed its check: it is not given out")"
if [ "$DRY" = 1 ]; then
  say "$(txt S0_1_card_dry_run_image_would "[dry run] the image would be written to {PATH}" '{PATH}' "$OUT")"
  exit 0
fi
mv -f "$STAGE/out/card.img" "$OUT" || die 8 "$(txt S0_1_card_image_could_not_moved "the image could not be moved to {PATH}" '{PATH}' "$OUT")"
( cd "$(dirname "$OUT")" && printf '%s  %s\n' "$(sha "$(basename "$OUT")")" "$(basename "$OUT")" > "$(basename "$OUT").sha256" )
if [ "${CGA_PI_COMPRESS:-0}" = 1 ]; then
  command -v xz >/dev/null 2>&1 || die 2 "$(txt S0_1_card_program_xz_missing_cga "the program xz is missing (CGA_PI_COMPRESS=1)")"
  xz -T0 -3 -k -f "$OUT" || die 8 "$(txt S0_1_card_image_could_not_compressed "the image could not be compressed")"
  ( cd "$(dirname "$OUT")" && printf '%s  %s\n' "$(sha "$(basename "$OUT").xz")" "$(basename "$OUT").xz" > "$(basename "$OUT").xz.sha256" )
fi
say "$(txt S0_1_card_image_at_mb_its "The image is at {PATH} ({SIZE_MB} MB). Its sha256 is in {PATH}.sha256." '{PATH}' "$OUT" '{SIZE_MB}' "$(( $(wc -c < "$OUT") / 1048576 ))")"
say "$(txt S0_1_card_write_card_16_gb "Write it to a card of 16 GB or more (set pi3: 8 GB or more) with Raspberry Pi Imager: Choose OS, Use custom, this file. Change no setting of the Imager.")"
[ "$SET" != pi3 ] || say "$(txt S0_1_card_set_pi3_write_address "Set pi3: write the address of the node in the file statecraft-node.txt on the card, then put the card in the Pi.")"
exit 0
