#!/usr/bin/env bash
# build-live.sh - makes the live system of the Statecraft stick (W-0814).
#
# The live system is a small Debian 13 that starts from the stick and runs in the memory of the
# PC. It holds Docker and the screen programs (packages.list) and the script live-start.sh. It
# writes nothing to a disk of the PC. The container images and the code are in one compressed file,
# store.squashfs (live-store.sh makes it), and stay on the stick. build-usb.sh adds it to the image when its files are in the
# work folder, with a second line in the boot menu: "Try Statecraft (no change to this PC)".
#
#   bash scripts/install/usb/build-live.sh             make the live system files
#   bash scripts/install/usb/build-live.sh --dry-run   print every step; change nothing
#
# Settings (environment):
#   CGA_USB_STAGE          the work folder (default dist/usb/stage). The files go to <stage>/live:
#                          vmlinuz, initrd.img, filesystem.squashfs, store.squashfs, LIVE.sha256.
#                          <stage>/statecraft holds the files of the stick (build-usb.sh wrote them)
#   CGA_USB_DEBIAN_IMAGE   the container image that makes the system (default debian:13)
#   CGA_USB_ACCOUNT        the Linux account of the live system (default statecraft)
#   CGA_LIVE_SUITE         the Debian release (default trixie)
#
# The work needs the network of this box (the Debian packages are downloaded). A finished live
# system is kept: a second run does nothing. Exit codes: 2 a setting or a program is missing,
# 7 the live system could not be made.
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="${CGA_USB_SRC:-$(cd "$HERE/../../.." && pwd)}"
DRY=0
for a in "$@"; do case "$a" in --dry-run) DRY=1 ;; esac; done
STAGE="${CGA_USB_STAGE:-$REPO/dist/usb/stage}"
DEB_IMAGE="${CGA_USB_DEBIAN_IMAGE:-debian:13}"
ACCOUNT="${CGA_USB_ACCOUNT:-statecraft}"
SUITE="${CGA_LIVE_SUITE:-trixie}"
LIVE="$STAGE/live"
T0=$(date +%s)

say() { printf '%s\n' "$*"; }
step() { say "[live $1/3] $2 ($(( ($(date +%s) - T0) / 60 )) min)"; }
die() { printf 'build-live: %s\n' "$2" >&2; exit "$1"; }
sha() { sha256sum "$1" | cut -d' ' -f1; }

[[ $ACCOUNT =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || die 2 "CGA_USB_ACCOUNT is not a plain account name"
[[ $SUITE =~ ^[a-z]{3,20}$ ]] || die 2 "CGA_LIVE_SUITE is not a plain release name"
[[ $DEB_IMAGE =~ ^[A-Za-z0-9._/:@-]{1,200}$ ]] || die 2 "CGA_USB_DEBIAN_IMAGE is not a plain image name"

step 1 "Checking the programs"
for tool in docker sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || die 2 "the program $tool is missing"
done
for f in live-root.sh live-store.sh live-start.sh statecraft-live.service packages.list; do
  [ -f "$HERE/$f" ] || die 2 "the file $f is missing beside this script"
done

[ "$DRY" = 1 ] || grep -Eq "$(printf '\t')(light|both)\$" "$STAGE/statecraft/images/images.list" 2>/dev/null \
  || die 2 "the stick files hold no image of the light install. Run build-usb.sh with CGA_USB_LIVE=1 (it runs this script)"

step 2 "Making the live system in a Debian container (the packages are downloaded)"
# The mark names the stick files and the scripts the live system was made from.
FROM_NOW="$( { cat "$STAGE/statecraft/images/images.list" "$HERE/live-root.sh" "$HERE/live-store.sh" "$HERE/live-start.sh" "$HERE/statecraft-live.service" "$HERE/packages.list"; cat "$STAGE/statecraft/code/statecraft-code.tar.gz"; } 2>/dev/null | tr -d '\r' | sha256sum | cut -d' ' -f1)"
if [ -f "$LIVE/filesystem.squashfs" ] && [ -f "$LIVE/store.squashfs" ] && [ -f "$LIVE/vmlinuz" ] && [ -f "$LIVE/initrd.img" ] && [ -f "$LIVE/LIVE.sha256" ] \
   && [ "$(cat "$STAGE/marks/live.from" 2>/dev/null)" = "$FROM_NOW" ]; then
  say "      The live system is already made. Nothing to do."
  exit 0
fi
if [ "$DRY" = 1 ]; then
  say "[dry run] \$ docker run --rm --privileged -v $LIVE/work:/out -v <files>:/usb:ro $DEB_IMAGE sh /usb/live-root.sh"
  say "[dry run] \$ docker run --rm --privileged -v /work -v $STAGE/statecraft:/payload:ro -v $LIVE/work:/out -v <files>:/usb:ro $DEB_IMAGE sh /usb/live-store.sh"
  say "[dry run] the live system would be written under $LIVE"
  exit 0
fi
rm -rf "$LIVE"
mkdir -p "$LIVE/work" "$LIVE/files" "$STAGE/marks"
for f in live-root.sh live-store.sh live-start.sh statecraft-live.service packages.list; do
  tr -d '\r' < "$HERE/$f" > "$LIVE/files/$f"
done
docker run --rm --privileged -e "LIVE_ACCOUNT=$ACCOUNT" -e "LIVE_SUITE=$SUITE" -v "$LIVE/work:/out" -v "$LIVE/files:/usb:ro" "$DEB_IMAGE" sh /usb/live-root.sh \
  || die 7 "the live system could not be made"
say "      Making the program store: the container images and the code in one compressed file ($(( ($(date +%s) - T0) / 60 )) min)"
docker run --rm --privileged -v /work -v "$STAGE/statecraft:/payload:ro" -v "$LIVE/work:/out" -v "$LIVE/files:/usb:ro" "$DEB_IMAGE" sh /usb/live-store.sh \
  || die 7 "the program store of the live system could not be made"
for f in vmlinuz initrd.img filesystem.squashfs store.squashfs; do
  [ -s "$LIVE/work/$f" ] || die 7 "the live system has no $f"
done

step 3 "Writing the checksum list of the live system"
for f in vmlinuz initrd.img filesystem.squashfs store.squashfs; do
  mv -f "$LIVE/work/$f" "$LIVE/$f" || die 7 "the file $f could not be moved"
done
( cd "$LIVE" && for f in filesystem.squashfs initrd.img store.squashfs vmlinuz; do printf '%s  %s\n' "$(sha "$f")" "$f"; done ) > "$LIVE/LIVE.sha256.new" \
  && mv -f "$LIVE/LIVE.sha256.new" "$LIVE/LIVE.sha256"
rm -rf "$LIVE/work" "$LIVE/files"
printf '%s\n' "$FROM_NOW" > "$STAGE/marks/live.from"
say "The live system is at $LIVE. Run build-usb.sh to put it in the image."
exit 0
