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
#   CGA_DEBIAN_ISO          the Debian 13 installer image to start from (the DVD-1 image: it holds
#                           the packages of the base system). Required.
#   CGA_DEBIAN_ISO_SHA256   the sha256 of that file, read from the SHA256SUMS of debian.org.
#                           Required. A file that differs is refused.
#   CGA_BASELINE_OUT        the folder of the map baseline files and MANIFEST.tsv
#                           (default storage/app/baseline/out)
#   CGA_USB_OUT             the image to write (default dist/usb/statecraft-usb.iso)
#   CGA_USB_STAGE           the work folder (default dist/usb/stage). A finished unit is kept:
#                           a second run goes on after the last finished unit.
#   CGA_USB_IMAGES          the container images, separated by spaces (default: the images of
#                           "docker compose config --images")
#   CGA_USB_DEBS_DIR        a folder of .deb files to carry (default: downloaded in a Debian 13
#                           container, the packages of packages.list with what they need)
#   CGA_USB_DEBIAN_IMAGE    the container image for that download (default debian:13)
#   CGA_USB_ACCOUNT         the Linux account of the box (default statecraft)
#   CGA_USB_HOSTNAME        the host name of the box (default statecraft)
#   CGA_USB_APP_DIR         the code folder on the box (default /srv/statecraft/app)
#   CGA_USB_SUDO            firstboot (default) or keep: see firstboot.sh
#   CGA_USB_ARCH_DIR        the installer folder of the Debian image (default install.amd)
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
APP_DIR_BOX="${CGA_USB_APP_DIR:-/srv/statecraft/app}"
SUDO_MODE="${CGA_USB_SUDO:-firstboot}"
ARCH_DIR="${CGA_USB_ARCH_DIR:-install.amd}"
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
[[ $APP_DIR_BOX =~ ^/[A-Za-z0-9._/-]{1,200}$ && $APP_DIR_BOX != *..* ]] || die 2 "CGA_USB_APP_DIR is not a plain folder"
[[ $SUDO_MODE == firstboot || $SUDO_MODE == keep ]] || die 2 "CGA_USB_SUDO is firstboot or keep"
[[ $ARCH_DIR =~ ^install\.[a-z0-9]{1,8}$ ]] || die 2 "CGA_USB_ARCH_DIR is not an installer folder name"

# -- 1. the programs and the Debian image -------------------------------------------------------
step 1 "Checking the programs and the Debian image"
[ -n "$ISO" ] || die 2 "set CGA_DEBIAN_ISO to the Debian 13 installer image"
[[ $ISO_SHA =~ ^[0-9a-f]{64}$ ]] || die 2 "set CGA_DEBIAN_ISO_SHA256 to the sha256 of the Debian image (64 hex digits, from the SHA256SUMS of debian.org)"
for tool in xorriso docker git tar sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || die 2 "the program $tool is missing"
done
[ -f "$ISO" ] || die 2 "no Debian image at $ISO"
[ "$(sha "$ISO")" = "$ISO_SHA" ] || die 3 "the Debian image differs from CGA_DEBIAN_ISO_SHA256: refused"

# -- 2. the code must be ready ------------------------------------------------------------------
step 2 "Checking that the code is ready: the libraries and the built interface"
[ -f "$REPO/public/build/manifest.json" ] || die 4 "the interface is not built (public/build/manifest.json). Run get-started.sh on this box first"
[ -f "$REPO/public/i18n/en.json" ] || die 4 "the texts of the interface are not built (public/i18n/en.json). Run get-started.sh on this box first"
[ -f "$REPO/vendor/autoload.php" ] || die 4 "the libraries are not installed (vendor/autoload.php). Run get-started.sh on this box first"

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
if [ "$DRY" != 1 ]; then
  sed -e "s/^d-i passwd\/username string .*/d-i passwd\/username string $ACCOUNT/" \
      -e "s/^d-i netcfg\/get_hostname string .*/d-i netcfg\/get_hostname string $HOSTNAME_BOX/" \
      -e "s/^d-i netcfg\/hostname string .*/d-i netcfg\/hostname string $HOSTNAME_BOX/" \
      "$HERE/preseed.cfg" > "$P/preseed.cfg"
  for f in pick-disk.sh late.sh firstboot.sh statecraft-firstboot.service packages.list; do
    tr -d '\r' < "$HERE/$f" > "$P/$f"
  done
  printf 'ACCOUNT=%s\nAPP_DIR=%s\nSUDO_MODE=%s\n' "$ACCOUNT" "$APP_DIR_BOX" "$SUDO_MODE" > "$P/usb.conf"
  # The code: the tracked files of this commit, the installed libraries and the built interface.
  # .env, storage/app and every other untracked file stay on this box.
  if [ ! -f "$STAGE/marks/code-$(cd "$REPO" && git rev-parse HEAD).done" ]; then
    rm -rf "$STAGE/code-tree"; mkdir -p "$STAGE/code-tree"
    ( cd "$REPO" && git archive --format=tar HEAD ) | tar -xf - -C "$STAGE/code-tree" || die 4 "the tracked files could not be read (git archive)"
    ( cd "$REPO" && tar -cf - vendor public/build public/i18n ) | tar -xf - -C "$STAGE/code-tree" || die 4 "the libraries and the interface could not be copied"
    ( cd "$REPO" && git rev-parse HEAD ) > "$STAGE/code-tree/.usb-commit"
    tar -czf "$P/code/statecraft-code.tar.gz" -C "$STAGE/code-tree" . || die 4 "the code file could not be written"
    rm -rf "$STAGE/code-tree"
    : > "$STAGE/marks/code-$(cd "$REPO" && git rev-parse HEAD).done"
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
IMAGES="${CGA_USB_IMAGES:-}"
if [ -z "$IMAGES" ]; then
  IMAGES="$(cd "$REPO" && docker compose config --images 2>/dev/null | tr -d '\r' | sort -u | tr '\n' ' ')"
fi
[ -n "${IMAGES// /}" ] || die 6 "no container image is named (docker compose config --images gave none)"
n=0; total=$(printf '%s\n' $IMAGES | grep -c .)
[ "$DRY" = 1 ] || : > "$P/images/images.list.new"
for image in $IMAGES; do
  n=$((n + 1))
  [[ $image =~ ^[A-Za-z0-9._/:@-]{1,200}$ ]] || die 6 "an image name is not plain: image $n"
  file="$(printf '%02d' "$n")-$(printf '%s' "$image" | tr -c 'A-Za-z0-9._-' '_').tar"
  if [ "$DRY" = 1 ]; then say "[dry run] \$ docker save -o images/$file $image"; continue; fi
  printf '%s\t%s\n' "$file" "$image" >> "$P/images/images.list.new"
  if [ -f "$P/images/$file" ] && [ -f "$STAGE/marks/$file.done" ]; then continue; fi
  docker image inspect "$image" >/dev/null 2>&1 || die 6 "the container image $image is not on this box. Build or pull it first"
  say "      image $n of $total: $image"
  docker save -o "$P/images/$file.part" "$image" && mv -f "$P/images/$file.part" "$P/images/$file" || die 6 "the container image $image could not be saved"
  : > "$STAGE/marks/$file.done"
done
[ "$DRY" = 1 ] || mv -f "$P/images/images.list.new" "$P/images/images.list"

# -- 6. the Debian packages ---------------------------------------------------------------------
step 6 "Collecting the Debian packages the box installs with no network"
PKGS="$(grep -Ev '^[[:space:]]*(#|$)' "$HERE/packages.list" | tr -d '\r' | tr '\n' ' ')"
if [ -n "${CGA_USB_DEBS_DIR:-}" ]; then
  [ -f "$CGA_USB_DEBS_DIR/Packages" ] || [ -f "$CGA_USB_DEBS_DIR/Packages.gz" ] || die 2 "CGA_USB_DEBS_DIR holds no package list (Packages)"
  run cp -R "$CGA_USB_DEBS_DIR/." "$P/debs/"
elif [ "$DRY" = 1 ] || [ ! -f "$P/debs/Packages" ]; then
  # A Debian 13 container downloads the packages and what they need, and writes the package list.
  # shellcheck disable=SC2086
  run docker run --rm -v "$P/debs:/out" "$DEB_IMAGE" sh -c "apt-get update && apt-get install -y --no-install-recommends apt-utils && apt-get install -y --download-only --no-install-recommends -o Dir::Cache::archives=/out $PKGS && cd /out && rm -rf lock partial && apt-ftparchive packages . > Packages" \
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
if [ -f "$LIVE/filesystem.squashfs" ] && [ -f "$LIVE/vmlinuz" ] && [ -f "$LIVE/initrd.img" ] && [ -f "$LIVE/LIVE.sha256" ]; then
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
  ( cd "$P" && find . -type f ! -name PAYLOAD.sha256 | sed 's|^\./||' | LC_ALL=C sort | while IFS= read -r f; do
      printf '%s  %s\n' "$(sha "$f")" "$f"
    done ) > "$STAGE/PAYLOAD.sha256.new" && mv -f "$STAGE/PAYLOAD.sha256.new" "$P/PAYLOAD.sha256"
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
    printf "menuentry '%s' {\n    linux /live/vmlinuz %s quiet\n    initrd /live/initrd.img\n}\n" "$LIVE_TITLE" "$LIVE_LINE" >> "$STAGE/boot/grub.cfg"
    printf 'label live\n  menu label %s\n  kernel /live/vmlinuz\n  append %s initrd=/live/initrd.img quiet\n' "$LIVE_TITLE" "$LIVE_LINE" >> "$STAGE/boot/isolinux.cfg"
    printf 'label install\n  menu label %s\n  kernel /%s/vmlinuz\n  append %s initrd=/%s/initrd.gz --- quiet\n' "$TITLE" "$ARCH_DIR" "$LINE" "$ARCH_DIR" >> "$STAGE/boot/isolinux.cfg"
    # With two lines, the line that changes nothing is the one that starts by itself (after 30
    # seconds). The install line erases a disk, so the person chooses it.
    sed -i -e 's/^set default=0$/set default=1/' -e 's/^set timeout=10$/set timeout=30/' "$STAGE/boot/grub.cfg"
    sed -i -e 's/^default statecraft$/default live/' -e 's/^prompt 0$/prompt 1/' -e 's/^timeout 100$/timeout 300/' "$STAGE/boot/isolinux.cfg"
    printf 'say Statecraft: press Enter to try Statecraft with no change to this PC.\nsay To install, type the word install and press Enter. The install erases the first disk of this PC.\n' >> "$STAGE/boot/isolinux.cfg"
  fi
fi
[ "$DRY" = 1 ] || rm -f "$OUT"
# The boot records of the Debian image are kept as they are (replay); only files are added.
LIVE_MAP=()
[ "$HAS_LIVE" = 1 ] && LIVE_MAP=(-map "$LIVE" /live)
run xorriso -indev "$ISO" -outdev "$OUT" -boot_image any replay -volid STATECRAFT \
  -map "$P" /statecraft \
  -map "$STAGE/boot/grub.cfg" /boot/grub/grub.cfg \
  -map "$STAGE/boot/isolinux.cfg" /isolinux/isolinux.cfg \
  ${LIVE_MAP[@]+"${LIVE_MAP[@]}"} \
  || die 2 "the image could not be written (xorriso)"
if [ "$DRY" != 1 ]; then
  [ -f "$OUT" ] && printf '%s  %s\n' "$(sha "$OUT")" "$(basename "$OUT")" > "$OUT.sha256"
  say "The image is at $OUT. Write it to a stick, or start a virtual machine from it."
  say "A PC started from it erases its first disk and installs Statecraft with no question."
  [ "$HAS_LIVE" = 1 ] && say "The boot menu also has the line \"Try Statecraft (no change to this PC)\": Statecraft runs in memory and no disk is written."
fi
exit 0
