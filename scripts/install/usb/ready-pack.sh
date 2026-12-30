#!/bin/sh
# ready-pack.sh - runs inside a Debian container and makes the ISO image of the Statecraft stick
# from the finished system (build-ready.sh starts it).
#
#   /work/root   the system tree (ready-root.sh made it)
#   /pgdata      the database, shut down cleanly (ready-db.sh made it), read only
#   /base.iso    the Debian installer image of the same release. Only its start programs are used:
#                the signed ones for Secure Boot (UEFI) and the ones for an older PC (BIOS). They
#                are the start programs that every Debian stick has.
#   /img         the folder the image goes to
#
# What the image holds:
#   live/vmlinuz, live/initrd.img, live/filesystem.squashfs   the system. The stick starts from it,
#                                                             and the installer copies it to the disk
#   statecraft/data.00, data.01, ...   the database: one compressed stream in pieces under 4 GB,
#                                      because a stick written file by file (FAT32) holds no larger
#                                      file. The installer reads the pieces one after the other.
#   statecraft/ready.conf              TOTAL_KB (the size on the disk), DATA_OWNER, DATA_MODE
# Both ways to write the stick work: as a whole image, and file by file ("ISO mode").
#
# Settings (environment): READY_NAME (file name of the image), READY_LEVEL (zstd level, default 12),
# READY_PIECE_MB (size of a piece of the database, default 3500), READY_VERSION (a line of ready.conf).
set -eu
name="${READY_NAME:-statecraft.iso}"
level="${READY_LEVEL:-12}"
piece="${READY_PIECE_MB:-3500}"
R=/work/root
O=/work/out
I="$O/iso"
M=/work/marks
export DEBIAN_FRONTEND=noninteractive
say() { printf '%s %s\n' "$(date '+%T')" "$*"; }
[ -s /base.iso ] || { echo "ready-pack: the Debian installer image is missing (/base.iso)" >&2; exit 1; }
apt-get update -qq
apt-get install -y -qq --no-install-recommends squashfs-tools xorriso zstd >/dev/null
mkdir -p "$I/live" "$I/statecraft" "$I/boot" "$M"

if [ ! -f "$M/pack-system" ] || [ ! -s "$I/live/filesystem.squashfs" ] || [ /work/root.kb -nt "$M/pack-system" ]; then
  say "[pack 1/3] The system as one compressed file"
  mksquashfs "$R" "$I/live/filesystem.squashfs" -noappend -no-progress -comp zstd -Xcompression-level "$level" -b 1M >/dev/null
  [ "$(stat -c %s "$I/live/filesystem.squashfs")" -lt 4294967295 ] || { echo "ready-pack: the system file is 4 GB or more. A stick written file by file cannot hold it" >&2; exit 1; }
  : > "$M/pack-system"
fi
# The database of a box that holds no map: small, one piece. /pgdata-nomap holds it (ready-db.sh, READY_DB_MAP=no).
if [ -d /pgdata-nomap/base ] && { [ ! -s "$I/statecraft/nomap.00" ] || [ "$M/db-nomap" -nt "$M/pack-nomap" ]; }; then
  say "[pack] The database with no map"
  find "$I/statecraft" -name 'nomap.[0-9][0-9]' -delete
  tar -C /pgdata-nomap --numeric-owner -cf - . | zstd -q -T0 "-$level" | split -b "${piece}M" -d -a 2 - "$I/statecraft/nomap."
  du -sk /pgdata-nomap | cut -f1 > /work/nomap.kb
  : > "$M/pack-nomap"
fi
if [ ! -f "$M/pack-data" ] || [ ! -s "$I/statecraft/data.00" ] || [ "$M/db" -nt "$M/pack-data" ]; then
  say "[pack 2/3] The database as one compressed stream in pieces"
  find "$I/statecraft" -name 'data.[0-9][0-9]' -delete
  tar -C /pgdata --numeric-owner -cf - . | zstd -q -T0 "-$level" | split -b "${piece}M" -d -a 2 - "$I/statecraft/data."
  du -sk /pgdata | cut -f1 > /work/data.kb
  stat -c '%u:%g %a' /pgdata > /work/data.owner
  : > "$M/pack-data"
fi
{
  printf 'TOTAL_KB=%s\n' "$(( $(cat /work/root.kb) + $(cat /work/data.kb) ))"
  printf 'SYS_KB=%s\nDATA_KB=%s\n' "$(cat /work/root.kb)" "$(cat /work/data.kb)"
  [ ! -s "$I/statecraft/nomap.00" ] || printf 'NOMAP_KB=%s\n' "$(cat /work/nomap.kb)"
  printf 'DATA_OWNER=%s\nDATA_MODE=%s\n' "$(cut -d' ' -f1 /work/data.owner)" "$(cut -d' ' -f2 /work/data.owner)"
  printf 'VERSION=%s\n' "${READY_VERSION:-}"
} > "$I/statecraft/ready.conf"

say "[pack 3/3] The image"
kernel="$(ls "$R"/boot/vmlinuz-* | sort -V | tail -n 1)"
initrd="$(ls "$R"/boot/initrd.img-* | sort -V | tail -n 1)"
cp "$kernel" "$I/live/vmlinuz"; cp "$initrd" "$I/live/initrd.img"
# The seal shows from the first second (boot-picture.sh). The start needs no answer and shows no line of text.
words="$(cat "$R/opt/statecraft-ready/boot.words")"
cp /usb/picture/menu.png "$I/boot/statecraft.png"
cat > "$I/boot/grub.cfg" <<CFG
set default=0
set timeout_style=hidden
set timeout=0
insmod all_video
insmod gfxterm
insmod png
set gfxmode=auto
set gfxpayload=keep
terminal_output gfxterm
background_image /boot/grub/statecraft.png
menuentry 'Statecraft' {
    background_image /boot/grub/statecraft.png
    linux /live/vmlinuz boot=live $words
    initrd /live/initrd.img
}
CFG
cat > "$I/boot/isolinux.cfg" <<CFG
ui vesamenu.c32
prompt 0
timeout 10
menu background statecraft.png
menu title
menu autoboot
menu tabmsg
menu color screen 0 #00000000 #00000000 none
menu color border 0 #00000000 #00000000 none
menu color title 0 #00000000 #00000000 none
menu color sel 0 #00000000 #00000000 none
menu color unsel 0 #00000000 #00000000 none
menu color timeout_msg 0 #00000000 #00000000 none
menu color timeout 0 #00000000 #00000000 none
menu color tabmsg 0 #00000000 #00000000 none
default statecraft
label statecraft
  kernel /live/vmlinuz
  append boot=live initrd=/live/initrd.img $words
CFG
# The parts of the Debian installer that this stick does not use are left out.
drop=""
for d in $(xorriso -indev /base.iso -find / -maxdepth 1 -type d 2>/dev/null | tr -d "'"); do
  case "$d" in /pool|/dists|/install.amd|/install|/firmware|/doc|/pics|/css|/tools) drop="$drop $d" ;; esac
done
# With an image folder the image is written straight there, so the work volume needs no room for it.
if [ -d /img ]; then img="/img/$name.part"; else img="$O/$name"; fi
rm -f "$img"
# shellcheck disable=SC2086
xorriso -indev /base.iso -outdev "$img" -boot_image any replay -volid STATECRAFT \
  ${drop:+-rm_r $drop --} \
  -map "$I/boot/grub.cfg" /boot/grub/grub.cfg \
  -map "$I/boot/statecraft.png" /boot/grub/statecraft.png \
  -map "$I/boot/statecraft.png" /isolinux/statecraft.png \
  -map "$I/boot/isolinux.cfg" /isolinux/isolinux.cfg \
  -map "$I/live" /live \
  -map "$I/statecraft" /statecraft >/work/xorriso.log 2>&1 || { tail -n 8 /work/xorriso.log >&2; echo "ready-pack: the image could not be written (xorriso)" >&2; exit 1; }
if [ -d /img ]; then
  mv -f "$img" "/img/$name"
  ( cd /img && sha256sum "$name" > "$name.sha256" )
fi
say "The image is ready: $name"
