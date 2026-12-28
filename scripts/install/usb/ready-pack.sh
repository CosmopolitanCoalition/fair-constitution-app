#!/bin/sh
# ready-pack.sh - runs inside a Debian container and makes the image of the Statecraft stick from
# the finished system (build-ready.sh starts it).
#
#   /work/root   the system tree (ready-root.sh made it)
#   /pgdata      the database, shut down cleanly (ready-db.sh made it), read only
#   /img         the folder the image goes to
#
# The image is a plain disk image with two partitions. A writing program has one way to write it,
# and no file size limit applies, so no file is cut.
#   1  a small start partition (FAT): the signed start programs (Secure Boot), the kernel of the stick
#   2  the stick's files: live/filesystem.squashfs (the system; the stick starts from it, and the
#      installer copies it to the disk), statecraft/data.squashfs (the database), statecraft/ready.conf
#
# Settings (environment): READY_NAME (file name of the image), READY_LEVEL (zstd level, default 15),
# READY_VERSION (a line of ready.conf).
set -eu
name="${READY_NAME:-statecraft.img}"
level="${READY_LEVEL:-15}"
R=/work/root
O=/work/out
M=/work/marks
export DEBIAN_FRONTEND=noninteractive
say() { printf '%s %s\n' "$(date '+%T')" "$*"; }
apt-get update -qq
apt-get install -y -qq --no-install-recommends squashfs-tools mtools dosfstools e2fsprogs fdisk zstd >/dev/null
mkdir -p "$O/p2/live" "$O/p2/statecraft" "$M"

if [ ! -f "$M/pack-system" ] || [ "$M/docker" -nt "$M/pack-system" ] || [ /work/root.kb -nt "$M/pack-system" ]; then
  say "[pack 1/4] The system as one compressed file"
  mksquashfs "$R" "$O/p2/live/filesystem.squashfs" -noappend -no-progress -comp zstd -Xcompression-level "$level" -b 1M >/dev/null
  : > "$M/pack-system"
fi
if [ ! -f "$M/pack-data" ] || [ "$M/db" -nt "$M/pack-data" ]; then
  say "[pack 2/4] The database as one compressed file"
  mksquashfs /pgdata "$O/p2/statecraft/data.squashfs" -noappend -no-progress -comp zstd -Xcompression-level "$level" -b 1M >/dev/null
  du -sk /pgdata | cut -f1 > /work/data.kb
  : > "$M/pack-data"
fi
{
  printf 'TOTAL_KB=%s\n' "$(( $(cat /work/root.kb) + $(cat /work/data.kb) ))"
  printf 'DATA_OWNER=%s\nDATA_MODE=%s\n' "$(stat -c '%u:%g' /pgdata)" "$(stat -c '%a' /pgdata)"
  printf 'VERSION=%s\n' "${READY_VERSION:-}"
} > "$O/p2/statecraft/ready.conf"

say "[pack 3/4] The start partition"
kernel="$(ls "$R"/boot/vmlinuz-* | sort -V | tail -n 1)"
initrd="$(ls "$R"/boot/initrd.img-* | sort -V | tail -n 1)"
shim="$R/usr/lib/shim/shimx64.efi.signed"
mok="$R/usr/lib/shim/mmx64.efi.signed"
grub="$R/usr/lib/grub/x86_64-efi-signed/grubx64.efi.signed"
for f in "$kernel" "$initrd" "$shim" "$mok" "$grub"; do [ -s "$f" ] || { echo "ready-pack: $f is missing" >&2; exit 1; }; done
esp_mb=$(( ( $(stat -c %s "$kernel") + $(stat -c %s "$initrd") ) / 1048576 + 48 ))
[ "$esp_mb" -ge 128 ] || esp_mb=128
rm -f "$O/esp.img"
truncate -s "${esp_mb}M" "$O/esp.img"
mkfs.vfat -F 32 -n SC-START "$O/esp.img" >/dev/null
cat > "$O/grub.cfg" <<'CFG'
set timeout=3
set default=0
menuentry 'Install Statecraft on this PC' {
  linux /boot/vmlinuz boot=live quiet loglevel=3
  initrd /boot/initrd.img
}
CFG
mmd -i "$O/esp.img" ::/EFI ::/EFI/BOOT ::/EFI/debian ::/boot
mcopy -i "$O/esp.img" "$shim" ::/EFI/BOOT/BOOTX64.EFI
mcopy -i "$O/esp.img" "$grub" ::/EFI/BOOT/grubx64.efi
mcopy -i "$O/esp.img" "$mok" ::/EFI/BOOT/mmx64.efi
mcopy -i "$O/esp.img" "$O/grub.cfg" ::/EFI/debian/grub.cfg
mcopy -i "$O/esp.img" "$O/grub.cfg" ::/EFI/BOOT/grub.cfg
mcopy -i "$O/esp.img" "$kernel" ::/boot/vmlinuz
mcopy -i "$O/esp.img" "$initrd" ::/boot/initrd.img

say "[pack 4/4] The image"
p2_kb=$(( $(du -sk "$O/p2" | cut -f1) * 102 / 100 + 131072 ))
p2_kb=$(( (p2_kb + 1023) / 1024 * 1024 ))
esp_sectors=$(( esp_mb * 2048 ))
p2_start=$(( 2048 + esp_sectors ))
p2_sectors=$(( p2_kb * 2 ))
total_sectors=$(( p2_start + p2_sectors + 2048 ))
img="$O/$name"
rm -f "$img"
truncate -s "$(( total_sectors * 512 ))" "$img"
sfdisk -q "$img" <<EOF
label: gpt
start=2048, size=$esp_sectors, type=C12A7328-F81F-11D2-BA4B-00A0C93EC93B, name="SC-START"
start=$p2_start, size=$p2_sectors, type=0FC63DAF-8483-4772-8E79-3D69D8477DE4, name="STATECRAFT"
EOF
dd if="$O/esp.img" of="$img" bs=1M seek=1 conv=notrunc status=none
mke2fs -q -t ext4 -L STATECRAFT -m 0 -O ^has_journal -E "offset=$(( p2_start * 512 )),root_owner=0:0" -d "$O/p2" "$img" "${p2_kb}k"
rm -f "$O/esp.img"
if [ -d /img ]; then
  say "      copying the image to its folder"
  cp "$img" "/img/$name.part" && mv -f "/img/$name.part" "/img/$name" \
    || { rm -f "/img/$name.part"; echo "ready-pack: the image could not be copied to its folder (is the drive full?). It stays at $img" >&2; exit 1; }
  ( cd /img && sha256sum "$name" > "$name.sha256" )
  rm -f "$img"
fi
say "The image is ready: $name, $(( total_sectors / 2048 )) MB"
