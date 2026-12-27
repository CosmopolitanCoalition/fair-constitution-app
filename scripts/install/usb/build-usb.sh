#!/usr/bin/env bash
# build-usb.sh - makes the Statecraft USB installer image (W-0813).
#
# The image is a Debian 13 installer with the answer file, the install script, the container
# images, the Statecraft code and the map baseline inside. A PC started from a stick that holds this
# image asks the usual questions of the Debian installer (language, keyboard, name, account, password,
# disk) and then installs Debian and Statecraft with no network. The person chooses the disk.
#
# Run it on a box that holds a working full install (the images built, the libraries installed,
# the interface built) and the map baseline files:
#   bash scripts/install/usb/build-usb.sh             make the image
#   bash scripts/install/usb/build-usb.sh --dry-run   print every step; change nothing
#
# Settings (environment):
#   CGA_DEBIAN_ISO          the Debian 13 installer image to start from, of the same processor type
#                           as this box (the small netinst image holds the base system; every other
#                           package is carried by the stick). Required.
#   CGA_DEBIAN_ISO_SHA256   the sha256 of that file, read from the SHA256SUMS of debian.org.
#                           Required. A file that differs is refused.
#   CGA_BASELINE_OUT        the folder of the map baseline files and MANIFEST.tsv
#                           (default storage/app/baseline/out)
#   CGA_USB_BASELINE        1 (default): the stick carries the map baseline. 0: a small stick with no
#                           map files; the box downloads them in the background when it has a network
#   CGA_USB_OUT             the image to write (default dist/usb/statecraft-usb.iso)
#   CGA_USB_STAGE           the work folder (default dist/usb/stage). A finished unit is kept:
#                           a second run goes on after the last finished unit.
#   CGA_USB_VOICE=0         leaves out the voice of the box (default: on, when this box holds it)
#   CGA_USB_IMAGES          the container images, separated by spaces (default: the images a new box
#                           starts, "docker compose config --images" with the default settings)
#   CGA_USB_LIGHT           1 (default): carry the light install too, for a PC with little memory:
#                           its app image (docker/php/Dockerfile.release, built here once) and its
#                           interface files, as a release folder on the stick. 0: leave it out
#   CGA_USB_LIGHT_IMAGE     the app image of the light install, when it is already built on this box
#   CGA_USB_COMPRESS        1 (default): the image files are compressed when zstd is on this box
#   CGA_USB_APP_CONTAINER   the running app container (default fc_app). The PHP libraries are read
#                           from it when they are not in the code folder (they are in a volume)
#   CGA_USB_DEBS_DIR        a folder of .deb files to carry (default: downloaded in a Debian 13
#                           container, the packages of packages.list with what they need)
#   CGA_USB_DEBIAN_IMAGE    the container image for that download (default debian:13)
#   CGA_USB_ACCOUNT         the Linux account of live mode and of a Raspberry Pi card (default
#                           statecraft). On a PC the installer asks for the account
#   CGA_USB_HOSTNAME        the name the installer proposes for the PC (default statecraft)
#   CGA_USB_CUT_MB          a file of the stick above this size is stored in pieces (default 3500).
#                           Rufus and other programs write a stick as FAT32, which holds no file of
#                           4 GB or more; a stick with a larger file then does not start
#   CGA_USB_APP_DIR         the code folder on the box (default /srv/statecraft/<project>, so the
#                           names of the container images on the stick are the names Compose asks for)
#   CGA_USB_SUDO            firstboot (default) or keep: see firstboot.sh
#   CGA_USB_ARCH            the processor type, amd64 or arm64 (default: the type of this box). The
#                           stick starts only a PC of that type
#   CGA_USB_ARCH_DIR        the installer folder of the Debian image (default install.amd, and
#                           install.a64 for arm64)
#   CGA_USB_PAYLOAD_ONLY    1: write only the files of the stick (<stage>/statecraft, with their
#                           checksum list) and no image. No Debian image is asked. The Raspberry
#                           Pi card (scripts/install/pi/build-pi.sh, W-0815) carries the same files
#   CGA_USB_BOARD           pi: the files are for a Raspberry Pi card. The first start then leaves
#                           the network and the package sources of Raspberry Pi OS as they are
#   CGA_USB_LIVE            1: make the live system first (build-live.sh). The live system is added
#                           to the image whenever its files are in <stage>/live, with a second
#                           line in the boot menu: "Try Statecraft (no change to this PC)" (W-0814)
#
# The image holds no password, no key and no settings file of this box: .env and storage/app are
# never copied. Exit codes: 2 a setting or a program is missing, 3 the Debian image differs from
# its sha256, 4 the code is not ready (no built interface or no libraries), 5 a map baseline file
# differs from the manifest, 6 a container image is not on this box, 7 the live system could not be
# made or differs from its checksum list.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="${CGA_USB_SRC:-$(cd "$HERE/../../.." && pwd)}"

# The words of this script (scripts/install/setup_text*.env), in the language CGA_SETUP_LANG.
SETUP_TXT_DIR="$HERE/.."; SETUP_TXT_ENV="$REPO/.env"
# shellcheck source=scripts/install/setup_txt.sh
. "$HERE/../setup_txt.sh"
DRY=0
for a in "$@"; do case "$a" in --dry-run) DRY=1 ;; esac; done

ISO="${CGA_DEBIAN_ISO:-}"
ISO_SHA="${CGA_DEBIAN_ISO_SHA256:-}"
BASE_OUT="${CGA_BASELINE_OUT:-$REPO/storage/app/baseline/out}"
OUT="${CGA_USB_OUT:-$REPO/dist/usb/statecraft-usb.iso}"
STAGE="${CGA_USB_STAGE:-$REPO/dist/usb/stage}"
ACCOUNT="${CGA_USB_ACCOUNT:-statecraft}"
HOSTNAME_BOX="${CGA_USB_HOSTNAME:-statecraft}"
APP_DIR_BOX="${CGA_USB_APP_DIR:-}"
SUDO_MODE="${CGA_USB_SUDO:-firstboot}"
case "$(uname -m)" in aarch64|arm64) ARCH=arm64 ;; *) ARCH=amd64 ;; esac
ARCH="${CGA_USB_ARCH:-$ARCH}"
case "$ARCH" in arm64) ARCH_DIR=install.a64 ;; *) ARCH_DIR=install.amd ;; esac
ARCH_DIR="${CGA_USB_ARCH_DIR:-$ARCH_DIR}"
APP_CONTAINER="${CGA_USB_APP_CONTAINER:-fc_app}"
LIGHT="${CGA_USB_LIGHT:-1}"
PAYLOAD_ONLY="${CGA_USB_PAYLOAD_ONLY:-0}"
BOARD="${CGA_USB_BOARD:-}"
CUT_MB="${CGA_USB_CUT_MB:-3500}"
WITH_BASELINE=1
[ "${CGA_USB_BASELINE:-1}" != 0 ] || WITH_BASELINE=0
DEB_IMAGE="${CGA_USB_DEBIAN_IMAGE:-debian:13}"
P="$STAGE/statecraft"
STEPS=7
T0=$(date +%s)

say() { printf '%s\n' "$*"; }
# menu_title KEY "English": a line of the boot menu. A quote mark would end the title in the menu file.
menu_title() { txt_plain "$1" "$2" | tr -d "'\\\\"; }
step() { say "[$1/$STEPS] $2 ($(txt S0_1_minutes "{N} min" '{N}' "$(( ($(date +%s) - T0) / 60 ))"))"; }
die() { printf 'build-usb: %s\n' "$2" >&2; exit "$1"; }
run() { if [ "$DRY" = 1 ]; then say "[dry run] \$ $*"; return 0; fi; "$@"; }
sha() { sha256sum "$1" | cut -d' ' -f1; }

[[ $ACCOUNT =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || die 2 "$(txt S0_1_stick_cga_usb_account_not "CGA_USB_ACCOUNT is not a plain account name")"
[[ $HOSTNAME_BOX =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ ]] || die 2 "$(txt S0_1_stick_cga_usb_hostname_not "CGA_USB_HOSTNAME is not a plain host name")"
[[ $ARCH == amd64 || $ARCH == arm64 ]] || die 2 "$(txt S0_1_stick_cga_usb_arch_amd64 "CGA_USB_ARCH is amd64 or arm64")"
[[ $SUDO_MODE == firstboot || $SUDO_MODE == keep ]] || die 2 "$(txt S0_1_stick_cga_usb_sudo_firstboot "CGA_USB_SUDO is firstboot or keep")"
[[ $ARCH_DIR =~ ^install\.[a-z0-9]{1,8}$ ]] || die 2 "$(txt S0_1_stick_cga_usb_arch_dir "CGA_USB_ARCH_DIR is not an installer folder name")"
[[ -z $BOARD || $BOARD == pi ]] || die 2 "$(txt S0_1_stick_cga_usb_board_pi "CGA_USB_BOARD is pi or empty")"

# -- 1. the programs and the Debian image -------------------------------------------------------
LOCALE="${CGA_USB_LOCALE:-}"
[[ $CUT_MB =~ ^[1-9][0-9]{0,3}$ && $CUT_MB -le 4000 ]] || CUT_MB=3500
[[ -z $LOCALE || $LOCALE =~ ^[a-z]{2,3}_[A-Z]{2}\.UTF-8$ ]] || die 2 "$(txt S0_1_stick_locale_not_plain "CGA_USB_LOCALE is a name such as es_ES.UTF-8")"

step 1 "$(txt S0_1_stick_checking_programs_and_debian "Checking the programs and the Debian image")"
if [ "$PAYLOAD_ONLY" != 1 ]; then
  [ -n "$ISO" ] || die 2 "$(txt S0_1_stick_set_cga_debian_iso "set CGA_DEBIAN_ISO to the Debian 13 installer image")"
  [[ $ISO_SHA =~ ^[0-9a-f]{64}$ ]] || die 2 "$(txt S0_1_stick_set_cga_debian_iso_sha256 "set CGA_DEBIAN_ISO_SHA256 to the sha256 of the Debian image (64 hex digits, from the SHA256SUMS of debian.org)")"
fi
for tool in docker git tar sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || die 2 "$(txt S0_1_stick_program_missing "the program {TOOL} is missing" '{TOOL}' "$tool")"
done
# The container images a new box starts: the default settings (.env.example), never the settings of
# this box, which can switch on parts that a new box does not have. On arm64 the database image is
# the one get-started.sh chooses there.
IMAGES="${CGA_USB_IMAGES:-}"
if [ -z "$IMAGES" ]; then
  IMAGES="$(cd "$REPO" && { [ "$ARCH" != arm64 ] || export POSTGIS_IMAGE=imresamu/postgis:17-3.5; }
    unset COMPOSE_PROFILES COMPOSE_FILE; COMPOSE_ENV_FILES=.env.example docker compose config --images 2>/dev/null | tr -d '\r' | sort -u | tr '\n' ' ')"
fi
# Compose names the images it builds <project>-<service>, and the project is the name of the code
# folder. The folder on the box gets that name, so Compose finds the images and builds nothing.
if [ -z "$APP_DIR_BOX" ]; then
  project="$(printf '%s\n' $IMAGES | sed -n 's/^\([a-z0-9][a-z0-9_-]*\)-app$/\1/p' | head -n 1)"
  APP_DIR_BOX="/srv/statecraft/${project:-app}"
fi
[[ $APP_DIR_BOX =~ ^/[A-Za-z0-9._/-]{1,200}$ && $APP_DIR_BOX != *..* ]] || die 2 "$(txt S0_1_stick_cga_usb_app_dir "CGA_USB_APP_DIR is not a plain folder")"
if [ "$PAYLOAD_ONLY" != 1 ]; then
  [ -f "$ISO" ] || die 2 "$(txt S0_1_stick_no_debian_image_at "no Debian image at {PATH}" '{PATH}' "$ISO")"
  [ "$(sha "$ISO")" = "$ISO_SHA" ] || die 3 "$(txt S0_1_stick_debian_image_differs_from "the Debian image differs from CGA_DEBIAN_ISO_SHA256: refused")"
fi

# -- 2. the code must be ready ------------------------------------------------------------------
step 2 "$(txt S0_1_stick_checking_code_ready_libraries "Checking that the code is ready: the libraries and the built interface")"
[ -f "$REPO/public/build/manifest.json" ] || die 4 "$(txt S0_1_stick_interface_not_built_public "the interface is not built (public/build/manifest.json). Run get-started.sh on this box first")"
[ -f "$REPO/public/i18n/en.json" ] || die 4 "$(txt S0_1_stick_texts_interface_not_built "the texts of the interface are not built (public/i18n/en.json). Run get-started.sh on this box first")"
# On a box the libraries are in a volume of the app container, not in the code folder.
LIBS=folder
if [ ! -f "$REPO/vendor/autoload.php" ]; then
  docker exec "$APP_CONTAINER" test -f /var/www/html/vendor/autoload.php >/dev/null 2>&1 \
    || die 4 "$(txt S0_1_stick_libraries_not_installed_vendor "the libraries are not installed (vendor/autoload.php). Run get-started.sh on this box first")"
  LIBS=container
fi
libs_tar() { if [ "$LIBS" = folder ]; then ( cd "$REPO" && tar -cf - vendor ); else docker exec "$APP_CONTAINER" tar -C /var/www/html -cf - vendor; fi; }

# -- 3. the map baseline ------------------------------------------------------------------------
step 3 "$(txt S0_1_stick_checking_every_map_baseline "Checking every map baseline file against its manifest")"
if [ "$WITH_BASELINE" = 0 ]; then
  say "      $(txt S0_1_stick_map_data_left_out "The map data is left out (CGA_USB_BASELINE=0). The box downloads it in the background when it has a network.")"
elif [ ! -f "$BASE_OUT/MANIFEST.tsv" ]; then
  die 5 "$(txt S0_1_stick_no_map_baseline_manifest "no map baseline manifest at {FOLDER}" '{FOLDER}' "$BASE_OUT")"
fi
if [ "$WITH_BASELINE" = 0 ]; then :
elif [ "$DRY" = 1 ]; then
  say "[dry run] \$ CHECK_ONLY=1 OUT=$BASE_OUT bash scripts/baseline/load_baseline.sh"
else
  mkdir -p "$STAGE/check"
  B="$STAGE/check" OUT="$BASE_OUT" L="$STAGE/check/load" CHECK_ONLY=1 bash "$REPO/scripts/baseline/load_baseline.sh" > "$STAGE/check/check.log" 2>&1 \
    || { tail -n 3 "$STAGE/check/check.log" >&2; die 5 "$(txt S0_1_stick_map_baseline_file_differs "a map baseline file differs from the manifest: refused")"; }
fi

if [ "$DRY" = 1 ]; then
  say "$(txt S0_1_stick_dry_run_stick_files "[dry run] the stick files would be written under {FOLDER}, then the image {PATH}" '{FOLDER}' "$P" '{PATH}' "$OUT")"
fi

# -- 4. the files of the stick ------------------------------------------------------------------
step 4 "$(txt S0_1_stick_writing_answer_file_install "Writing the answer file, the install scripts, the code and the map baseline")"
run mkdir -p "$P/code" "$P/images" "$P/debs" "$STAGE/marks"
if [ "$WITH_BASELINE" = 1 ]; then run mkdir -p "$P/baseline/out"; else run rm -rf "$P/baseline"; fi
COMMIT="$(cd "$REPO" && git rev-parse HEAD)"
VERSION="usb-${COMMIT:0:12}"
LIGHT_IMAGE="${CGA_USB_LIGHT_IMAGE:-statecraft-app:$VERSION}"
if [ "$DRY" != 1 ]; then
  rm -f "$P/pick-disk.sh"
  for f in preseed.cfg ask-name.sh boot-disk.sh late.sh firstboot.sh statecraft-firstboot.service packages.list; do
    tr -d '\r' < "$HERE/$f" > "$P/$f"
  done
  [ "$ARCH" != arm64 ] || sed -i 's/grub-efi-amd64-signed/grub-efi-arm64-signed/' "$P/preseed.cfg"
  for f in setup_txt.sh setup_text.env; do tr -d '\r' < "$HERE/../$f" > "$P/$f" || die 4 "$(txt S0_1_stick_file_missing "the file {FILE} is missing" '{FILE}' "$f")"; done
  # The first start of the box speaks the language the person chose in the installer (late.sh). On a
  # card, where no installer asks, it is CGA_SETUP_LANG of this run, else English.
  for f in "$HERE"/../setup_text.*.env; do [ ! -f "$f" ] || tr -d '\r' < "$f" > "$P/$(basename "$f")"; done
  tr -d '\r' < "$HERE/../light_lib.sh" > "$P/light_lib.sh" || die 4 "$(txt S0_1_stick_file_light_lib_sh "the file light_lib.sh is missing")"
  printf 'ACCOUNT=%s\nAPP_DIR=%s\nSUDO_MODE=%s\nHOSTNAME=%s\n' "$ACCOUNT" "$APP_DIR_BOX" "$SUDO_MODE" "$HOSTNAME_BOX" > "$P/usb.conf"
  [ "$WITH_BASELINE" = 1 ] || printf 'BASELINE=0\n' >> "$P/usb.conf"
  [ "$LIGHT" != 1 ] || printf 'LIGHT_VERSION=%s\n' "$VERSION" >> "$P/usb.conf"
  [ -z "$_txt_own" ] || printf 'CGA_SETUP_LANG=%s\n' "$_txt_lang" >> "$P/usb.conf"
  [ -z "$BOARD" ] || printf 'BOARD=%s\n' "$BOARD" >> "$P/usb.conf"
  # The code: the tracked files of this commit, the installed libraries and the built interface.
  # .env, storage/app and every other untracked file stay on this box.
  if [ ! -f "$STAGE/marks/code-$COMMIT.done" ] || { [ "$LIGHT" = 1 ] && [ ! -f "$STAGE/marks/light-$COMMIT.done" ]; }; then
    rm -rf "$STAGE/code-tree"; mkdir -p "$STAGE/code-tree"
    ( cd "$REPO" && git archive --format=tar HEAD ) | tar -xf - -C "$STAGE/code-tree" || die 4 "$(txt S0_1_stick_tracked_files_could_not "the tracked files could not be read (git archive)")"
    printf '%s\n' "$COMMIT" > "$STAGE/code-tree/.usb-commit"
    # The light install: the app image of this commit and its interface files, laid out as a release
    # (scripts/release/build-release.sh), so light-install.sh reads the stick in place of the network.
    if [ "$LIGHT" = 1 ] && [ ! -f "$STAGE/marks/light-$COMMIT.done" ]; then
      [ -z "${CGA_USB_LIGHT_IMAGE:-}" ] || docker image inspect "$LIGHT_IMAGE" >/dev/null 2>&1 || die 6 "$(txt S0_1_stick_container_image_not_on "the container image {IMAGE} is not on this box" '{IMAGE}' "$LIGHT_IMAGE")"
      say "      $(txt S0_1_stick_making_light_install_its "Making the light install (its app image is built once for each version)")"
      rm -rf "$P/release"
      CGA_LOCAL_CODE="$STAGE/code-tree" CGA_LOCAL_PUBLIC="$REPO" bash "$HERE/../../release/build-local.sh" "$VERSION" "$P/release" --image "$LIGHT_IMAGE" > "$STAGE/light-build.log" 2>&1 \
        || { tail -n 5 "$STAGE/light-build.log" >&2; die 6 "$(txt S0_1_stick_light_install_could_not "the light install could not be made (the log: {FOLDER}/light-build.log)" '{FOLDER}' "$STAGE")"; }
      : > "$STAGE/marks/light-$COMMIT.done"
    fi
    if [ ! -f "$STAGE/marks/code-$COMMIT.done" ]; then
      libs_tar | tar -xf - -C "$STAGE/code-tree" || die 4 "$(txt S0_1_stick_libraries_could_not_copied "the libraries could not be copied")"
      pub=(public/build); [ ! -d "$REPO/public/i18n" ] || pub+=(public/i18n)
      ( cd "$REPO" && tar -cf - "${pub[@]}" ) | tar -xf - -C "$STAGE/code-tree" || die 4 "$(txt S0_1_stick_interface_could_not_copied "the interface could not be copied")"
      # The start program of the app compares this mark with the code and installs the libraries from
      # the network when they differ. The box has no network, so a difference is refused here.
      if [ -f "$STAGE/code-tree/composer.json" ]; then
        want="$(cat "$STAGE/code-tree/composer.json" "$STAGE/code-tree/composer.lock" 2>/dev/null | sha256sum | cut -d' ' -f1)"
        [ "$(cat "$STAGE/code-tree/vendor/.installed-hash" 2>/dev/null)" = "$want" ] \
          || die 4 "$(txt S0_1_stick_installed_libraries_not_libraries "the installed libraries are not the libraries of this code (vendor/.installed-hash). Run get-started.sh on this box first")"
      fi
      tar -czf "$P/code/statecraft-code.tar.gz" -C "$STAGE/code-tree" . || die 4 "$(txt S0_1_stick_code_file_could_not "the code file could not be written")"
      : > "$STAGE/marks/code-$COMMIT.done"
    fi
    rm -rf "$STAGE/code-tree"
  fi
  # The map baseline: one unit for each file; a file that is here with the same size is kept.
  n=0; total=$(find "$BASE_OUT" -maxdepth 1 -type f 2>/dev/null | wc -l | tr -d ' ')
  for f in "$BASE_OUT"/*; do
    [ "$WITH_BASELINE" = 1 ] && [ -f "$f" ] || continue
    n=$((n + 1)); b=$(basename "$f")
    if [ -f "$P/baseline/out/$b" ] && [ "$(wc -c < "$f")" = "$(wc -c < "$P/baseline/out/$b")" ]; then continue; fi
    if [ "$(wc -c < "$f")" -gt $((CUT_MB * 1048576)) ]; then
      # The mark says that every piece of this file is written.
      [ "$(cat "$STAGE/marks/$b.cut" 2>/dev/null)" = "$(wc -c < "$f") $CUT_MB" ] && [ -f "$P/baseline/out/$b.cut00" ] && continue
      rm -f "$P/baseline/out/$b".cut[0-9][0-9]
      split -b "${CUT_MB}M" -d -a 2 "$f" "$P/baseline/out/$b.cut" || die 5 "$(txt S0_1_stick_map_baseline_file_could "the map baseline file {FILE} could not be copied" '{FILE}' "$b")"
      printf '%s %s' "$(wc -c < "$f")" "$CUT_MB" > "$STAGE/marks/$b.cut"
      say "      $(txt S0_1_stick_map_baseline_file "map baseline file {N} of {TOTAL}: {FILE}" '{N}' "$n" '{TOTAL}' "$total" '{FILE}' "$b")"
      continue
    fi
    cp "$f" "$P/baseline/out/$b.part" && mv -f "$P/baseline/out/$b.part" "$P/baseline/out/$b" || die 5 "$(txt S0_1_stick_map_baseline_file_could "the map baseline file {FILE} could not be copied" '{FILE}' "$b")"
    say "      $(txt S0_1_stick_map_baseline_file "map baseline file {N} of {TOTAL}: {FILE}" '{N}' "$n" '{TOTAL}' "$total" '{FILE}' "$b")"
  done
fi

# -- 5. the container images --------------------------------------------------------------------
step 5 "$(txt S0_1_stick_saving_container_images "Saving the container images")"
[ -n "${IMAGES// /}" ] || die 6 "$(txt S0_1_stick_no_container_image_named "no container image is named (docker compose config --images gave none)")"
# Each image has the install kinds that start it: full, light or both. A box loads only its own.
LIGHT_SET=""
if [ "$LIGHT" = 1 ]; then
  LIGHT_SET=" $LIGHT_IMAGE "
  for image in $IMAGES; do case "$image" in *postgis*|nginx:*|redis:*) LIGHT_SET="$LIGHT_SET$image " ;; esac; done
  IMAGES="$IMAGES $LIGHT_IMAGE"
fi
# The voice of the box: the text to speech service and the voice a new full install speaks with
# (cga_piper_voice). They come from this box and nothing is downloaded: a box that does not hold both
# makes a stick with no voice, and the setup then shows its words only. CGA_USB_VOICE=0 leaves it out.
VOICE_IMAGE=rhasspy/wyoming-piper:latest
if [ "${CGA_USB_VOICE:-1}" = 1 ] && [ "$DRY" != 1 ]; then
  voice="$(bash -c '. "$1"; cga_piper_voice 8192' _ "$REPO/scripts/install/light_lib.sh" 2>/dev/null)"
  rm -rf "$P/voice"
  # No voice goes on an image that people pass on without a row in voice_licences.tsv.
  bash -c '. "$1"; cga_voice_licensed "$2" "$3"' _ "$REPO/scripts/install/light_lib.sh" "$voice" "$REPO/scripts/install/voice_licences.tsv" \
    || die 6 "$(txt S0_1_stick_voice_no_licence "the voice {VOICE} has no licence row in scripts/install/voice_licences.tsv, so it does not go on the image" '{VOICE}' "$voice")"
  if [[ $voice =~ ^[A-Za-z0-9_-]{3,60}$ ]] && docker image inspect "$VOICE_IMAGE" >/dev/null 2>&1; then
    mkdir -p "$P/voice"
    if docker run --rm --network none --entrypoint tar -v "$(basename "$APP_DIR_BOX")_voice_piper:/d:ro" "$VOICE_IMAGE" -C /d -cf - "$voice.onnx" "$voice.onnx.json" 2>/dev/null | tar -xf - -C "$P/voice" 2>/dev/null \
      && [ -s "$P/voice/$voice.onnx" ] && [ -s "$P/voice/$voice.onnx.json" ]; then
      IMAGES="$IMAGES $VOICE_IMAGE"
    else rm -rf "$P/voice"; fi
  fi
fi
kind_of() { case "$LIGHT_SET" in *" $1 "*) if [ "$1" = "$LIGHT_IMAGE" ]; then echo light; else echo both; fi ;; *) echo full ;; esac; }
# Images with the same layers (the web app, its clock and its workers) go to one file, so the layers
# are on the stick one time.
total=0; files=(); names=(); layers=(); MISSING=""
for image in $IMAGES; do
  [[ $image =~ ^[A-Za-z0-9._/:@-]{1,200}$ ]] || die 6 "$(txt S0_1_stick_image_name_not_plain "an image name is not plain: image {N}" '{N}' "$((total + 1))")"
  key=""
  if [ "$DRY" != 1 ]; then
    docker image inspect "$image" >/dev/null 2>&1 || { MISSING="$image"; }
    [ -n "${MISSING:-}" ] || key="$(docker image inspect -f '{{json .RootFS.Layers}}' "$image" 2>/dev/null | sha256sum | cut -d' ' -f1)-$(kind_of "$image")"
    [ "$(docker image inspect -f '{{json .RootFS.Layers}}' "$image" 2>/dev/null)" ] || key=""
  fi
  found=""
  if [ -n "$key" ]; then for i in "${!layers[@]}"; do [ "${layers[$i]}" = "$key" ] && found=$i; done; fi
  if [ -n "$found" ]; then names[found]="${names[$found]} $image"; continue; fi
  total=$((total + 1))
  files+=("$(printf '%02d' "$total")-$(printf '%s' "$image" | tr -c 'A-Za-z0-9._-' '_').tar"); names+=("$image"); layers+=("$key")
  [ -z "${MISSING:-}" ] || break
done
ZST=0
[ "${CGA_USB_COMPRESS:-1}" = 1 ] && command -v zstd >/dev/null 2>&1 && ZST=1
[ "$DRY" = 1 ] || : > "$P/images/images.list.new"
keep=" images.list images.list.new "
for i in "${!files[@]}"; do
  file="${files[$i]}"; set="${names[$i]}"; first="${set%% *}"
  if [ "$DRY" = 1 ]; then say "[dry run] \$ docker save -o images/$file $set"; continue; fi
  [ "$first" != "${MISSING:-}" ] || die 6 "$(txt S0_1_stick_container_image_not_on_box "the container image {IMAGE} is not on this box. Build or pull it first" '{IMAGE}' "$first")"
  out="$file"; [ "$ZST" = 0 ] || out="$file.zst"
  for image in $set; do printf '%s\t%s\t%s\n' "$out" "$image" "$(kind_of "$image")" >> "$P/images/images.list.new"; done
  keep="$keep$out "
  # The mark holds the checksums of the images, so an image that was built again is saved again.
  ids="$(for image in $set; do docker image inspect -f '{{.Id}}' "$image" 2>/dev/null; done | tr -d '\r' | tr '\n' ' ')"
  if [ -f "$P/images/$out" ] && [ "$(cat "$STAGE/marks/$out.done" 2>/dev/null)" = "$ids" ]; then continue; fi
  say "      $(txt S0_1_stick_image_file "image file {N} of {TOTAL}: {IMAGES}" '{N}' "$((i + 1))" '{TOTAL}' "$total" '{IMAGES}' "$set")"
  # shellcheck disable=SC2086
  docker save -o "$P/images/$file.part" $set && mv -f "$P/images/$file.part" "$P/images/$file" || die 6 "$(txt S0_1_stick_container_image_could_not "the container image {IMAGES} could not be saved" '{IMAGES}' "$set")"
  if [ "$ZST" = 1 ]; then zstd -q -T0 -3 --rm -f "$P/images/$file" -o "$P/images/$out" || die 6 "$(txt S0_1_stick_image_file_could_not "the image file {FILE} could not be compressed" '{FILE}' "$file")"; fi
  printf '%s' "$ids" > "$STAGE/marks/$out.done"
done
if [ "$DRY" != 1 ]; then
  mv -f "$P/images/images.list.new" "$P/images/images.list"
  # A file of an earlier run that this stick does not name is removed.
  for f in "$P"/images/*; do case "$keep" in *" $(basename "$f") "*) ;; *) rm -f "$f" ;; esac; done
fi

# -- 6. the Debian packages ---------------------------------------------------------------------
step 6 "$(txt S0_1_stick_collecting_debian_packages_box "Collecting the Debian packages the box installs with no network")"
PKGS="$(grep -Ev '^[[:space:]]*(#|$)' "$HERE/packages.list" | tr -d '\r' | tr '\n' ' ')"
if [ -n "${CGA_USB_DEBS_DIR:-}" ]; then
  [ "$DRY" = 1 ] || [ -f "$CGA_USB_DEBS_DIR/Packages" ] || [ -f "$CGA_USB_DEBS_DIR/Packages.gz" ] || die 2 "$(txt S0_1_stick_cga_usb_debs_dir "CGA_USB_DEBS_DIR holds no package list (Packages)")"
  run cp -R "$CGA_USB_DEBS_DIR/." "$P/debs/"
elif [ "$DRY" = 1 ] || [ ! -f "$P/debs/Packages" ]; then
  # A Debian 13 container downloads the packages and what they need, and writes the package list. Its own
  # packages can be newer than those of the installer image, so nothing counts as installed (an empty
  # status file) and the base packages of Debian are in the set too. Without that, the installed PC missed
  # parts with a fixed version and refused every program (virtual PC, 2026-12-26). The last line installs
  # the set for trial on an empty system: a set with a part missing stops the build.
  # shellcheck disable=SC2086
  run docker run --rm -v "$P/debs:/out" "$DEB_IMAGE" sh -c "apt-get update && apt-get install -y --no-install-recommends apt-utils && mkdir -p /out/partial && : > /tmp/none && apt-get install -y --download-only --no-install-recommends -o Dir::State::status=/tmp/none -o Dir::Cache::archives=/out -o APT::Sandbox::User=root $PKGS '?priority(required)' '?priority(important)' '?priority(standard)' && cd /out && rm -rf lock partial && apt-ftparchive packages . > /tmp/Packages && cp /tmp/Packages Packages && echo 'deb [trusted=yes] file:/out ./' > /tmp/own.list && set -- -o Dir::State::status=/tmp/none -o Dir::Etc::sourcelist=/tmp/own.list -o Dir::Etc::sourceparts=- && apt-get \"\$@\" update && apt-get \"\$@\" -s install --no-install-recommends $PKGS > /dev/null || { rm -f /out/Packages; exit 1; }" \
    || die 2 "$(txt S0_1_stick_debian_packages_could_not "the Debian packages could not be collected")"
fi

# -- the live system (W-0814) -------------------------------------------------------------------
LIVE="$STAGE/live"
if [ "${CGA_USB_LIVE:-0}" = 1 ]; then
  if [ "$DRY" = 1 ]; then
    CGA_USB_STAGE="$STAGE" CGA_USB_ACCOUNT="$ACCOUNT" bash "$HERE/build-live.sh" --dry-run || die 7 "$(txt S0_1_stick_live_system_could_not "the live system could not be made")"
  else
    CGA_USB_STAGE="$STAGE" CGA_USB_ACCOUNT="$ACCOUNT" bash "$HERE/build-live.sh" || die 7 "$(txt S0_1_stick_live_system_could_not "the live system could not be made")"
  fi
fi
HAS_LIVE=0
if [ -f "$LIVE/filesystem.squashfs" ] && [ -f "$LIVE/store.squashfs" ] && [ -f "$LIVE/vmlinuz" ] && [ -f "$LIVE/initrd.img" ] && [ -f "$LIVE/LIVE.sha256" ]; then
  if [ "$DRY" = 1 ] || ( cd "$LIVE" && sha256sum -c --quiet LIVE.sha256 ) >/dev/null 2>&1; then
    HAS_LIVE=1
  else
    die 7 "$(txt S0_1_stick_file_live_system_differs "a file of the live system differs from its checksum list: refused. Remove {FOLDER} and run build-live.sh again" '{FOLDER}' "$LIVE")"
  fi
fi

# -- 7. the checksum list and the image ---------------------------------------------------------
step 7 "$(txt S0_1_stick_writing_checksum_list_and "Writing the checksum list and the image")"
if [ "$DRY" != 1 ]; then
  rm -f "$P/images/"*.part "$P/baseline/out/"*.part
  chmod 644 "$P/images/"* 2>/dev/null || true
  ( cd "$P" && find . -type f ! -name PAYLOAD.sha256 | sed 's|^\./||' | LC_ALL=C sort | while IFS= read -r f; do
      printf '%s  %s\n' "$(sha "$f")" "$f"
    done ) > "$STAGE/PAYLOAD.sha256.new" && mv -f "$STAGE/PAYLOAD.sha256.new" "$P/PAYLOAD.sha256"
fi
if [ "$PAYLOAD_ONLY" = 1 ]; then
  [ "$DRY" = 1 ] && say "$(txt S0_1_stick_dry_run_files_would "[dry run] the files would be written under {FOLDER}; no image is made (CGA_USB_PAYLOAD_ONLY=1)" '{FOLDER}' "$P")" \
    || say "$(txt S0_1_stick_files_at_with_checksum "The files are at {FOLDER}, with the checksum list PAYLOAD.sha256. No image is made (CGA_USB_PAYLOAD_ONLY=1)." '{FOLDER}' "$P")"
  exit 0
fi
if [ "$DRY" != 1 ]; then
  mkdir -p "$STAGE/boot" "$(dirname "$OUT")"
  # No file of the stick may be 4 GB or more: a FAT32 stick cannot hold it (CGA_USB_CUT_MB).
  big="$(find "$P" ${LIVE:+"$LIVE"} -type f -size +4095M 2>/dev/null | head -n 1)"
  [ -z "$big" ] || die 2 "$(txt S0_1_stick_file_too_large "the file {FILE} is too large for a FAT32 stick (4 GB)" '{FILE}' "$(basename "$big")")"
  LINE="${LOCALE:+locale=$LOCALE }preseed/file=/cdrom/statecraft/preseed.cfg"
  # A boot menu has no other letters than ASCII, so a title in another script stays English there.
  TITLE="$(menu_title S0_1_stick_menu_install_asks "Install Statecraft (you choose the disk)")"
  printf "set default=0\nset timeout=10\nmenuentry '%s' {\n    linux /%s/vmlinuz %s --- quiet\n    initrd /%s/initrd.gz\n}\n" "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" > "$STAGE/boot/grub.cfg"
  printf 'default statecraft\nprompt 0\ntimeout 100\nlabel statecraft\n  menu label %s\n  kernel /%s/vmlinuz\n  append %s initrd=/%s/initrd.gz --- quiet\n' "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" > "$STAGE/boot/isolinux.cfg"
  if [ "$HAS_LIVE" = 1 ]; then
    # Live mode (W-0814): the system runs in memory. No saved state on a disk, no swap area of a
    # disk, no partition of a disk mounted by itself.
    LIVE_LINE="boot=live live-media-path=/live nopersistence noswap systemd.swap=0 systemd.gpt_auto=0"
    LIVE_TITLE="$(menu_title S0_1_stick_menu_try "Try Statecraft (no change to this PC)")"
    printf "menuentry '%s' {\n    linux /live/vmlinuz %s quiet\n    initrd /live/initrd.img\n}\n" "$LIVE_TITLE" "$LIVE_LINE" > "$STAGE/boot/live.cfg"
    # The line that changes nothing is the first line of the menu too.
    { sed -n '1,2p' "$STAGE/boot/grub.cfg"; cat "$STAGE/boot/live.cfg"; sed '1,2d' "$STAGE/boot/grub.cfg"; } > "$STAGE/boot/grub.new" && mv "$STAGE/boot/grub.new" "$STAGE/boot/grub.cfg"
    printf 'label live\n  menu label %s\n  kernel /live/vmlinuz\n  append %s initrd=/live/initrd.img quiet\n' "$LIVE_TITLE" "$LIVE_LINE" >> "$STAGE/boot/isolinux.cfg"
    printf 'label install\n  menu label %s\n  kernel /%s/vmlinuz\n  append %s initrd=/%s/initrd.gz --- quiet\n' "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" >> "$STAGE/boot/isolinux.cfg"
    # With two lines, the line that changes nothing is the one that starts by itself (after 30
    # seconds). The install line erases a disk, so the person chooses it.
    sed -i -e 's/^set timeout=10$/set timeout=30/' "$STAGE/boot/grub.cfg"
    sed -i -e 's/^default statecraft$/default live/' -e 's/^prompt 0$/prompt 1/' -e 's/^timeout 100$/timeout 300/' "$STAGE/boot/isolinux.cfg"
    printf 'say %s\nsay %s\n' "$(menu_title S0_1_stick_prompt_try "Statecraft: press Enter to try Statecraft with no change to this PC.")" \
      "$(menu_title S0_1_stick_prompt_install_asks "To install, type the word install and press Enter. You choose the disk.")" >> "$STAGE/boot/isolinux.cfg"
  fi
fi
# The stick stays in the PC after the install, and the PC may start from it again. When a disk holds a
# system this stick installed (late.sh leaves the file), the first line starts that system by itself.
# The other lines stay, so a person can still install again. A BIOS PC starts from the first device
# of its own list; there the person takes the stick out when the installer restarts the PC.
if [ "$DRY" != 1 ]; then
  { sed -n '1,2p' "$STAGE/boot/grub.cfg"
    # The start program of the disk is started, not its menu file: the menu file under the start
    # program of the stick stopped with an exception (virtual PC, 2026-12-22).
    # shim first: Secure Boot accepts it. A disk of an older stick may hold only grub.
    case "$ARCH" in arm64) E=aa64 ;; *) E=x64 ;; esac
    START_TITLE="$(menu_title S0_1_stick_menu_start "Start Statecraft (it is installed on this PC)")"
    awk -v arch="$E" -v title="$START_TITLE" '{ gsub(/EFI_ARCH/, arch); if ((n = index($0, "START_TITLE")) > 0) $0 = substr($0, 1, n - 1) title substr($0, n + 11); print }' <<'GRUB'
search --no-floppy --file --set=box /boot/statecraft-box
set boxfile=/EFI/debian/shimEFI_ARCH.efi
search --no-floppy --file --set=boxstart $boxfile
if [ -z "$boxstart" ]; then
  set boxfile=/EFI/debian/grubEFI_ARCH.efi
  search --no-floppy --file --set=boxstart $boxfile
fi
if [ -n "$box" -a -n "$boxstart" ]; then
  set timeout=10
  menuentry 'START_TITLE' {
    set root=$boxstart
    chainloader $boxfile
  }
fi
GRUB
    sed '1,2d' "$STAGE/boot/grub.cfg"; } > "$STAGE/boot/grub.new" && mv "$STAGE/boot/grub.new" "$STAGE/boot/grub.cfg"
fi
[ "$DRY" = 1 ] || rm -f "$OUT"
# The boot records of the Debian image are kept as they are (replay); only files are added.
# An arm64 image of Debian has no BIOS menu (isolinux): its PCs start by UEFI only.
MENU_MAP=(-map "$STAGE/boot/grub.cfg" /boot/grub/grub.cfg)
[ "$ARCH" != amd64 ] || MENU_MAP+=(-map "$STAGE/boot/isolinux.cfg" /isolinux/isolinux.cfg)
# With no xorriso on this box it runs in a Debian container, with the same paths.
xorriso_run() {
  if command -v xorriso >/dev/null 2>&1; then xorriso "$@"; return; fi
  docker run --rm -e "OUT_FILE=$OUT" -v "$STAGE:$STAGE:ro" -v "$ISO:$ISO:ro" -v "$(dirname "$OUT"):$(dirname "$OUT")" "$DEB_IMAGE" \
    sh -c 'apt-get update -qq && apt-get install -y -qq --no-install-recommends xorriso >/dev/null && u="$1" && shift && xorriso "$@" && chown "$u" "$OUT_FILE"' _ "$(id -u):$(id -g)" "$@"
}
run_iso() { if [ "$DRY" = 1 ]; then say "[dry run] \$ xorriso $*"; else xorriso_run "$@"; fi; }
LIVE_MAP=()
[ "$HAS_LIVE" = 1 ] && LIVE_MAP=(-map "$LIVE" /live)
run_iso -indev "$ISO" -outdev "$OUT" -boot_image any replay -volid STATECRAFT \
  -map "$P" /statecraft \
  "${MENU_MAP[@]}" \
  ${LIVE_MAP[@]+"${LIVE_MAP[@]}"} \
  || die 2 "$(txt S0_1_stick_image_could_not_written "the image could not be written (xorriso)")"
if [ "$DRY" != 1 ]; then
  [ -f "$OUT" ] && printf '%s  %s\n' "$(sha "$OUT")" "$(basename "$OUT")" > "$OUT.sha256"
  say "$(txt S0_1_stick_image_at_write_stick "The image is at {PATH}. Write it to a stick, or start a virtual machine from it." '{PATH}' "$OUT")"
  say "$(txt S0_1_stick_pc_started_from_asks "A PC started from it asks for the language, the account and the disk, and then installs Statecraft.")"
  [ "$HAS_LIVE" = 1 ] && say "$(txt S0_1_stick_boot_menu_also_has "The boot menu also has the line \"Try Statecraft (no change to this PC)\": Statecraft runs in memory and no disk is written.")"
fi
exit 0
