#!/bin/sh
# late.sh - the last step of the Debian installer on the Statecraft stick (W-0813).
#
# Runs inside the Debian installer (busybox sh), with the new system at /target and the stick at
# /cdrom. It copies the Statecraft files of the stick to the disk and arms the first start of the
# box (statecraft-firstboot.service). Nothing is installed here: firstboot.sh does that on the
# first start of the new system.
#   LATE_CDROM, LATE_TARGET   other folders, for the tests
set -eu
cdrom="${LATE_CDROM:-/cdrom}"
target="${LATE_TARGET:-/target}"
src="$cdrom/statecraft"
dest="$target/opt/statecraft-usb"

[ -f "$src/firstboot.sh" ] || { echo "late.sh: no Statecraft files at $src" >&2; exit 1; }
mkdir -p "$dest" "$target/etc/systemd/system"
cp -a "$src/." "$dest/"
cp "$src/statecraft-firstboot.service" "$target/etc/systemd/system/statecraft-firstboot.service"
chmod 644 "$target/etc/systemd/system/statecraft-firstboot.service"
in-target systemctl enable statecraft-firstboot.service
