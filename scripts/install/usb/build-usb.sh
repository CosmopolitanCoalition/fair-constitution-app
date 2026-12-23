#!/usr/bin/env bash
# build-usb.sh - makes the Statecraft USB installer image (W-0813).
#
# The image is a Debian 13 installer with the answer file, the install script, the container
# images, the Statecraft code and the map baseline inside. A blank PC started from a stick that
# holds this image installs Debian and Statecraft with no question and with no network. THE
# INSTALL ERASES THE FIRST DISK OF THAT PC THAT IS NOT THE STICK.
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
#   CGA_USB_OUT             the image to write (default dist/usb/statecraft-usb.iso)
#   CGA_USB_STAGE           the work folder (default dist/usb/stage). A finished unit is kept:
#                           a second run goes on after the last finished unit.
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
#   CGA_USB_ACCOUNT         the Linux account of the box (default statecraft)
#   CGA_USB_HOSTNAME        the host name of the box (default statecraft)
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
DEB_IMAGE="${CGA_USB_DEBIAN_IMAGE:-debian:13}"
P="$STAGE/statecraft"
STEPS=7
T0=$(date +%s)

say() { printf '%s\n' "$*"; }
step() { say "[$1/$STEPS] $2 ($(( ($(date +%s) - T0) / 60 )) min)"; }
die() { printf 'build-usb: %s\n' "$2" >&2; exit "$1"; }
run() { if [ "$DRY" = 1 ]; then say "[dry run] \$ $*"; return 0; fi; "$@"; }
sha() { sha256sum "$1" | cut -d' ' -f1; }

[[ $ACCOUNT =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || die 2 "CGA_USB_ACCOUNT is not a plain account name"
[[ $HOSTNAME_BOX =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ ]] || die 2 "CGA_USB_HOSTNAME is not a plain host name"
[[ $ARCH == amd64 || $ARCH == arm64 ]] || die 2 "CGA_USB_ARCH is amd64 or arm64"
[[ $SUDO_MODE == firstboot || $SUDO_MODE == keep ]] || die 2 "CGA_USB_SUDO is firstboot or keep"
[[ $ARCH_DIR =~ ^install\.[a-z0-9]{1,8}$ ]] || die 2 "CGA_USB_ARCH_DIR is not an installer folder name"
[[ -z $BOARD || $BOARD == pi ]] || die 2 "CGA_USB_BOARD is pi or empty"

# -- 1. the programs and the Debian image -------------------------------------------------------
step 1 "Checking the programs and the Debian image"
if [ "$PAYLOAD_ONLY" != 1 ]; then
  [ -n "$ISO" ] || die 2 "set CGA_DEBIAN_ISO to the Debian 13 installer image"
  [[ $ISO_SHA =~ ^[0-9a-f]{64}$ ]] || die 2 "set CGA_DEBIAN_ISO_SHA256 to the sha256 of the Debian image (64 hex digits, from the SHA256SUMS of debian.org)"
fi
for tool in docker git tar sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || die 2 "the program $tool is missing"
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
[[ $APP_DIR_BOX =~ ^/[A-Za-z0-9._/-]{1,200}$ && $APP_DIR_BOX != *..* ]] || die 2 "CGA_USB_APP_DIR is not a plain folder"
if [ "$PAYLOAD_ONLY" != 1 ]; then
  [ -f "$ISO" ] || die 2 "no Debian image at $ISO"
  [ "$(sha "$ISO")" = "$ISO_SHA" ] || die 3 "the Debian image differs from CGA_DEBIAN_ISO_SHA256: refused"
fi

# -- 2. the code must be ready ------------------------------------------------------------------
step 2 "Checking that the code is ready: the libraries and the built interface"
[ -f "$REPO/public/build/manifest.json" ] || die 4 "the interface is not built (public/build/manifest.json). Run get-started.sh on this box first"
[ -f "$REPO/public/i18n/en.json" ] || die 4 "the texts of the interface are not built (public/i18n/en.json). Run get-started.sh on this box first"
# On a box the libraries are in a volume of the app container, not in the code folder.
LIBS=folder
if [ ! -f "$REPO/vendor/autoload.php" ]; then
  docker exec "$APP_CONTAINER" test -f /var/www/html/vendor/autoload.php >/dev/null 2>&1 \
    || die 4 "the libraries are not installed (vendor/autoload.php). Run get-started.sh on this box first"
  LIBS=container
fi
libs_tar() { if [ "$LIBS" = folder ]; then ( cd "$REPO" && tar -cf - vendor ); else docker exec "$APP_CONTAINER" tar -C /var/www/html -cf - vendor; fi; }

# -- 3. the map baseline ------------------------------------------------------------------------
step 3 "Checking every map baseline file against its manifest"
[ -f "$BASE_OUT/MANIFEST.tsv" ] || die 5 "no map baseline manifest at $BASE_OUT"
if [ "$DRY" = 1 ]; then
  say "[dry run] \$ CHECK_ONLY=1 OUT=$BASE_OUT bash scripts/baseline/load_baseline.sh"
else
  mkdir -p "$STAGE/check"
  B="$STAGE/check" OUT="$BASE_OUT" L="$STAGE/check/load" CHECK_ONLY=1 bash "$REPO/scripts/baseline/load_baseline.sh" > "$STAGE/check/check.log" 2>&1 \
    || { tail -n 3 "$STAGE/check/check.log" >&2; die 5 "a map baseline file differs from the manifest: refused"; }
fi

if [ "$DRY" = 1 ]; then
  say "[dry run] the stick files would be written under $P, then the image $OUT"
fi

# -- 4. the files of the stick ------------------------------------------------------------------
step 4 "Writing the answer file, the install scripts, the code and the map baseline"
run mkdir -p "$P/code" "$P/images" "$P/debs" "$P/baseline/out" "$STAGE/marks"
COMMIT="$(cd "$REPO" && git rev-parse HEAD)"
VERSION="usb-${COMMIT:0:12}"
LIGHT_IMAGE="${CGA_USB_LIGHT_IMAGE:-statecraft-app:$VERSION}"
if [ "$DRY" != 1 ]; then
  sed -e "s/^d-i passwd\/username string .*/d-i passwd\/username string $ACCOUNT/" \
      -e "s/^d-i netcfg\/get_hostname string .*/d-i netcfg\/get_hostname string $HOSTNAME_BOX/" \
      -e "s/^d-i netcfg\/hostname string .*/d-i netcfg\/hostname string $HOSTNAME_BOX/" \
      "$HERE/preseed.cfg" > "$P/preseed.cfg"
  for f in pick-disk.sh late.sh firstboot.sh statecraft-firstboot.service packages.list; do
    tr -d '\r' < "$HERE/$f" > "$P/$f"
  done
  tr -d '\r' < "$HERE/../light_lib.sh" > "$P/light_lib.sh" || die 4 "the file light_lib.sh is missing"
  printf 'ACCOUNT=%s\nAPP_DIR=%s\nSUDO_MODE=%s\nHOSTNAME=%s\n' "$ACCOUNT" "$APP_DIR_BOX" "$SUDO_MODE" "$HOSTNAME_BOX" > "$P/usb.conf"
  [ "$LIGHT" != 1 ] || printf 'LIGHT_VERSION=%s\n' "$VERSION" >> "$P/usb.conf"
  [ -z "$BOARD" ] || printf 'BOARD=%s\n' "$BOARD" >> "$P/usb.conf"
  # The code: the tracked files of this commit, the installed libraries and the built interface.
  # .env, storage/app and every other untracked file stay on this box.
  if [ ! -f "$STAGE/marks/code-$COMMIT.done" ] || { [ "$LIGHT" = 1 ] && [ ! -f "$STAGE/marks/light-$COMMIT.done" ]; }; then
    rm -rf "$STAGE/code-tree"; mkdir -p "$STAGE/code-tree"
    ( cd "$REPO" && git archive --format=tar HEAD ) | tar -xf - -C "$STAGE/code-tree" || die 4 "the tracked files could not be read (git archive)"
    printf '%s\n' "$COMMIT" > "$STAGE/code-tree/.usb-commit"
    # The light install: the app image of this commit and its interface files, laid out as a release
    # (scripts/release/build-release.sh), so light-install.sh reads the stick in place of the network.
    if [ "$LIGHT" = 1 ] && [ ! -f "$STAGE/marks/light-$COMMIT.done" ]; then
      [ -z "${CGA_USB_LIGHT_IMAGE:-}" ] || docker image inspect "$LIGHT_IMAGE" >/dev/null 2>&1 || die 6 "the container image $LIGHT_IMAGE is not on this box"
      say "      Making the light install (its app image is built once for each version)"
      rm -rf "$P/release"
      CGA_LOCAL_CODE="$STAGE/code-tree" CGA_LOCAL_PUBLIC="$REPO" bash "$HERE/../../release/build-local.sh" "$VERSION" "$P/release" --image "$LIGHT_IMAGE" > "$STAGE/light-build.log" 2>&1 \
        || { tail -n 5 "$STAGE/light-build.log" >&2; die 6 "the light install could not be made (the log: $STAGE/light-build.log)"; }
      : > "$STAGE/marks/light-$COMMIT.done"
    fi
    if [ ! -f "$STAGE/marks/code-$COMMIT.done" ]; then
      libs_tar | tar -xf - -C "$STAGE/code-tree" || die 4 "the libraries could not be copied"
      pub=(public/build); [ ! -d "$REPO/public/i18n" ] || pub+=(public/i18n)
      ( cd "$REPO" && tar -cf - "${pub[@]}" ) | tar -xf - -C "$STAGE/code-tree" || die 4 "the interface could not be copied"
      # The start program of the app compares this mark with the code and installs the libraries from
      # the network when they differ. The box has no network, so a difference is refused here.
      if [ -f "$STAGE/code-tree/composer.json" ]; then
        want="$(cat "$STAGE/code-tree/composer.json" "$STAGE/code-tree/composer.lock" 2>/dev/null | sha256sum | cut -d' ' -f1)"
        [ "$(cat "$STAGE/code-tree/vendor/.installed-hash" 2>/dev/null)" = "$want" ] \
          || die 4 "the installed libraries are not the libraries of this code (vendor/.installed-hash). Run get-started.sh on this box first"
      fi
      tar -czf "$P/code/statecraft-code.tar.gz" -C "$STAGE/code-tree" . || die 4 "the code file could not be written"
      : > "$STAGE/marks/code-$COMMIT.done"
    fi
    rm -rf "$STAGE/code-tree"
  fi
  # The map baseline: one unit for each file; a file that is here with the same size is kept.
  n=0; total=$(find "$BASE_OUT" -maxdepth 1 -type f | wc -l | tr -d ' ')
  for f in "$BASE_OUT"/*; do
    [ -f "$f" ] || continue
    n=$((n + 1)); b=$(basename "$f")
    if [ -f "$P/baseline/out/$b" ] && [ "$(wc -c < "$f")" = "$(wc -c < "$P/baseline/out/$b")" ]; then continue; fi
    cp "$f" "$P/baseline/out/$b.part" && mv -f "$P/baseline/out/$b.part" "$P/baseline/out/$b" || die 5 "the map baseline file $b could not be copied"
    say "      map baseline file $n of $total: $b"
  done
fi

# -- 5. the container images --------------------------------------------------------------------
step 5 "Saving the container images"
[ -n "${IMAGES// /}" ] || die 6 "no container image is named (docker compose config --images gave none)"
# Each image has the install kinds that start it: full, light or both. A box loads only its own.
LIGHT_SET=""
if [ "$LIGHT" = 1 ]; then
  LIGHT_SET=" $LIGHT_IMAGE "
  for image in $IMAGES; do case "$image" in *postgis*|nginx:*|redis:*) LIGHT_SET="$LIGHT_SET$image " ;; esac; done
  IMAGES="$IMAGES $LIGHT_IMAGE"
fi
kind_of() { case "$LIGHT_SET" in *" $1 "*) if [ "$1" = "$LIGHT_IMAGE" ]; then echo light; else echo both; fi ;; *) echo full ;; esac; }
# Images with the same layers (the web app, its clock and its workers) go to one file, so the layers
# are on the stick one time.
total=0; files=(); names=(); layers=(); MISSING=""
for image in $IMAGES; do
  [[ $image =~ ^[A-Za-z0-9._/:@-]{1,200}$ ]] || die 6 "an image name is not plain: image $((total + 1))"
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
  [ "$first" != "${MISSING:-}" ] || die 6 "the container image $first is not on this box. Build or pull it first"
  out="$file"; [ "$ZST" = 0 ] || out="$file.zst"
  for image in $set; do printf '%s\t%s\t%s\n' "$out" "$image" "$(kind_of "$image")" >> "$P/images/images.list.new"; done
  keep="$keep$out "
  # The mark holds the checksums of the images, so an image that was built again is saved again.
  ids="$(for image in $set; do docker image inspect -f '{{.Id}}' "$image" 2>/dev/null; done | tr -d '\r' | tr '\n' ' ')"
  if [ -f "$P/images/$out" ] && [ "$(cat "$STAGE/marks/$out.done" 2>/dev/null)" = "$ids" ]; then continue; fi
  say "      image file $((i + 1)) of $total: $set"
  # shellcheck disable=SC2086
  docker save -o "$P/images/$file.part" $set && mv -f "$P/images/$file.part" "$P/images/$file" || die 6 "the container image $set could not be saved"
  if [ "$ZST" = 1 ]; then zstd -q -T0 -3 --rm -f "$P/images/$file" -o "$P/images/$out" || die 6 "the image file $file could not be compressed"; fi
  printf '%s' "$ids" > "$STAGE/marks/$out.done"
done
if [ "$DRY" != 1 ]; then
  mv -f "$P/images/images.list.new" "$P/images/images.list"
  # A file of an earlier run that this stick does not name is removed.
  for f in "$P"/images/*; do case "$keep" in *" $(basename "$f") "*) ;; *) rm -f "$f" ;; esac; done
fi

# -- 6. the Debian packages ---------------------------------------------------------------------
step 6 "Collecting the Debian packages the box installs with no network"
PKGS="$(grep -Ev '^[[:space:]]*(#|$)' "$HERE/packages.list" | tr -d '\r' | tr '\n' ' ')"
if [ -n "${CGA_USB_DEBS_DIR:-}" ]; then
  [ "$DRY" = 1 ] || [ -f "$CGA_USB_DEBS_DIR/Packages" ] || [ -f "$CGA_USB_DEBS_DIR/Packages.gz" ] || die 2 "CGA_USB_DEBS_DIR holds no package list (Packages)"
  run cp -R "$CGA_USB_DEBS_DIR/." "$P/debs/"
elif [ "$DRY" = 1 ] || [ ! -f "$P/debs/Packages" ]; then
  # A Debian 13 container downloads the packages and what they need, and writes the package list.
  # shellcheck disable=SC2086
  run docker run --rm -v "$P/debs:/out" "$DEB_IMAGE" sh -c "apt-get update && apt-get install -y --no-install-recommends apt-utils && mkdir -p /out/partial && apt-get install -y --download-only --no-install-recommends -o Dir::Cache::archives=/out -o APT::Sandbox::User=root $PKGS && cd /out && rm -rf lock partial && apt-ftparchive packages . > Packages" \
    || die 2 "the Debian packages could not be collected"
fi

# -- the live system (W-0814) -------------------------------------------------------------------
LIVE="$STAGE/live"
if [ "${CGA_USB_LIVE:-0}" = 1 ]; then
  if [ "$DRY" = 1 ]; then
    CGA_USB_STAGE="$STAGE" CGA_USB_ACCOUNT="$ACCOUNT" bash "$HERE/build-live.sh" --dry-run || die 7 "the live system could not be made"
  else
    CGA_USB_STAGE="$STAGE" CGA_USB_ACCOUNT="$ACCOUNT" bash "$HERE/build-live.sh" || die 7 "the live system could not be made"
  fi
fi
HAS_LIVE=0
if [ -f "$LIVE/filesystem.squashfs" ] && [ -f "$LIVE/store.squashfs" ] && [ -f "$LIVE/vmlinuz" ] && [ -f "$LIVE/initrd.img" ] && [ -f "$LIVE/LIVE.sha256" ]; then
  if [ "$DRY" = 1 ] || ( cd "$LIVE" && sha256sum -c --quiet LIVE.sha256 ) >/dev/null 2>&1; then
    HAS_LIVE=1
  else
    die 7 "a file of the live system differs from its checksum list: refused. Remove $LIVE and run build-live.sh again"
  fi
fi

# -- 7. the checksum list and the image ---------------------------------------------------------
step 7 "Writing the checksum list and the image"
if [ "$DRY" != 1 ]; then
  rm -f "$P/images/"*.part "$P/baseline/out/"*.part
  chmod 644 "$P/images/"* 2>/dev/null || true
  ( cd "$P" && find . -type f ! -name PAYLOAD.sha256 | sed 's|^\./||' | LC_ALL=C sort | while IFS= read -r f; do
      printf '%s  %s\n' "$(sha "$f")" "$f"
    done ) > "$STAGE/PAYLOAD.sha256.new" && mv -f "$STAGE/PAYLOAD.sha256.new" "$P/PAYLOAD.sha256"
fi
if [ "$PAYLOAD_ONLY" = 1 ]; then
  [ "$DRY" = 1 ] && say "[dry run] the files would be written under $P; no image is made (CGA_USB_PAYLOAD_ONLY=1)" \
    || say "The files are at $P, with the checksum list PAYLOAD.sha256. No image is made (CGA_USB_PAYLOAD_ONLY=1)."
  exit 0
fi
if [ "$DRY" != 1 ]; then
  mkdir -p "$STAGE/boot" "$(dirname "$OUT")"
  LINE="auto=true priority=critical locale=en_US.UTF-8 keymap=us preseed/file=/cdrom/statecraft/preseed.cfg"
  TITLE="Install Statecraft (erases the first disk of this PC)"
  printf "set default=0\nset timeout=10\nmenuentry '%s' {\n    linux /%s/vmlinuz %s --- quiet\n    initrd /%s/initrd.gz\n}\n" "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" > "$STAGE/boot/grub.cfg"
  printf 'default statecraft\nprompt 0\ntimeout 100\nlabel statecraft\n  menu label %s\n  kernel /%s/vmlinuz\n  append %s initrd=/%s/initrd.gz --- quiet\n' "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" > "$STAGE/boot/isolinux.cfg"
  if [ "$HAS_LIVE" = 1 ]; then
    # Live mode (W-0814): the system runs in memory. No saved state on a disk, no swap area of a
    # disk, no partition of a disk mounted by itself.
    LIVE_LINE="boot=live live-media-path=/live nopersistence noswap systemd.swap=0 systemd.gpt_auto=0"
    LIVE_TITLE="Try Statecraft (no change to this PC)"
    printf "menuentry '%s' {\n    linux /live/vmlinuz %s quiet\n    initrd /live/initrd.img\n}\n" "$LIVE_TITLE" "$LIVE_LINE" > "$STAGE/boot/live.cfg"
    # The line that changes nothing is the first line of the menu too.
    { sed -n '1,2p' "$STAGE/boot/grub.cfg"; cat "$STAGE/boot/live.cfg"; sed '1,2d' "$STAGE/boot/grub.cfg"; } > "$STAGE/boot/grub.new" && mv "$STAGE/boot/grub.new" "$STAGE/boot/grub.cfg"
    printf 'label live\n  menu label %s\n  kernel /live/vmlinuz\n  append %s initrd=/live/initrd.img quiet\n' "$LIVE_TITLE" "$LIVE_LINE" >> "$STAGE/boot/isolinux.cfg"
    printf 'label install\n  menu label %s\n  kernel /%s/vmlinuz\n  append %s initrd=/%s/initrd.gz --- quiet\n' "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" >> "$STAGE/boot/isolinux.cfg"
    # With two lines, the line that changes nothing is the one that starts by itself (after 30
    # seconds). The install line erases a disk, so the person chooses it.
    sed -i -e 's/^set timeout=10$/set timeout=30/' "$STAGE/boot/grub.cfg"
    sed -i -e 's/^default statecraft$/default live/' -e 's/^prompt 0$/prompt 1/' -e 's/^timeout 100$/timeout 300/' "$STAGE/boot/isolinux.cfg"
    printf 'say Statecraft: press Enter to try Statecraft with no change to this PC.\nsay To install, type the word install and press Enter. The install erases the first disk of this PC.\n' >> "$STAGE/boot/isolinux.cfg"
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
    case "$ARCH" in arm64) EFI_FILE=/EFI/debian/grubaa64.efi ;; *) EFI_FILE=/EFI/debian/grubx64.efi ;; esac
    sed "s|EFI_FILE|$EFI_FILE|g" <<'GRUB'
search --no-floppy --file --set=box /boot/statecraft-box
search --no-floppy --file --set=boxstart EFI_FILE
if [ -n "$box" -a -n "$boxstart" ]; then
  set timeout=10
  menuentry 'Start Statecraft (it is installed on this PC)' {
    set root=$boxstart
    chainloader EFI_FILE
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
  || die 2 "the image could not be written (xorriso)"
if [ "$DRY" != 1 ]; then
  [ -f "$OUT" ] && printf '%s  %s\n' "$(sha "$OUT")" "$(basename "$OUT")" > "$OUT.sha256"
  say "The image is at $OUT. Write it to a stick, or start a virtual machine from it."
  say "A PC started from it erases its first disk and installs Statecraft with no question."
  [ "$HAS_LIVE" = 1 ] && say "The boot menu also has the line \"Try Statecraft (no change to this PC)\": Statecraft runs in memory and no disk is written."
fi
exit 0
