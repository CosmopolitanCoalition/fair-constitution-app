#!/bin/sh
# ready-install.sh DISK [LANGUAGE] - copies the finished Statecraft system from the stick to one
# disk of this PC. The installer page starts it (ready-server.py). It runs on a PC that was
# started from the stick.
#
#   1 disk     a new partition table on DISK: a start area for old PCs, an EFI partition, swap,
#              and the rest for Statecraft. EVERYTHING on DISK is erased.
#   2 copy     the system and the database go from the stick to the disk. Nothing is installed,
#              loaded or checked: the files are copied as they are.
#   3 start    the table of file systems, and the start program of the disk. It is written to
#              the default place of the disk, so a PC starts it with or without a saved start
#              entry, and with Secure Boot on (the start program is signed).
#
# The state is in files under READY_STATE (default /run/statecraft-install): phase holds
# disk, copying, finishing, done or failed; error holds the reason of a failure.
set -eu
DISK="${1:?usage: ready-install.sh DISK [LANGUAGE] [KIND] [MAP]}"
LANGUAGE="${2:-}"
# KIND: full, light, or auto (the first start chooses by the memory of the PC). MAP: here (the map of Earth
# is on this box) or none (this box holds no map; it uses the map of a linked box, or gets one later).
KIND="${3:-auto}"; MAP="${4:-here}"
case "$KIND" in full|light) ;; *) KIND=auto ;; esac
MEDIUM="${READY_MEDIUM:-/run/live/medium}"
STATE="${READY_STATE:-/run/statecraft-install}"
T="${READY_TARGET:-/mnt/statecraft-target}"
# The stick holds two systems, one for each processor type. This PC runs the one it can run, and gets that one.
case "$(uname -m)" in aarch64|arm64) SYS="$MEDIUM/live-arm64/filesystem.squashfs" ;; *) SYS="$MEDIUM/live/filesystem.squashfs" ;; esac
CONF="$MEDIUM/statecraft/ready.conf"
mkdir -p "$STATE" "$T"
LOG="$STATE/install.log"
phase() { printf '%s\n' "$1" > "$STATE/phase.new"; mv -f "$STATE/phase.new" "$STATE/phase"; printf '%s %s\n' "$(date '+%T')" "$1" >> "$LOG"; }
STEP="start"
ended() {
  code=$?
  if [ "$code" != 0 ]; then
    printf '%s\n' "$STEP" > "$STATE/error"
    phase failed
    for m in run sys proc dev boot/efi; do umount -R "$T/$m" 2>/dev/null || umount -Rl "$T/$m" 2>/dev/null || true; done
    umount "$T" 2>/dev/null || true
  fi
}
trap ended EXIT
rm -f "$STATE/error"

STEP="check"
[ -b "$DISK" ] || exit 2
[ "$(lsblk -dno TYPE "$DISK")" = disk ] || exit 2
[ -f "$SYS" ] || exit 2
stick="$(lsblk -no PKNAME "$(findmnt -no SOURCE "$MEDIUM")" 2>/dev/null | head -n 1)"
[ "/dev/$stick" != "$DISK" ] || exit 2
conf() { sed -n "s/^$1=//p" "$CONF" 2>/dev/null | tail -n 1 | tr -d '\r'; }
part() { case "$DISK" in *[0-9]) printf '%sp%s' "$DISK" "$1" ;; *) printf '%s%s' "$DISK" "$1" ;; esac; }

phase disk
STEP="disk"
swapoff -a 2>/dev/null || true
for p in $(lsblk -lnpo NAME "$DISK" | tail -n +2); do umount -f "$p" 2>/dev/null || true; wipefs -af "$p" >/dev/null 2>&1 || true; done
wipefs -af "$DISK" >> "$LOG" 2>&1
ram_mb="$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)"
swap_mb="$ram_mb"; [ "$swap_mb" -ge 1024 ] || swap_mb=1024; [ "$swap_mb" -le 4096 ] || swap_mb=4096
sfdisk --wipe always --wipe-partitions always "$DISK" >> "$LOG" 2>&1 <<EOF
label: gpt
size=1MiB, type=21686148-6449-6E6F-744E-656564454649, name="start"
size=512MiB, type=C12A7328-F81F-11D2-BA4B-00A0C93EC93B, name="EFI System"
size=${swap_mb}MiB, type=0657FD6D-A4AB-43C4-84E5-0933C84B4F4F, name="swap"
type=4F68BCE3-E8CD-4DB1-96E7-FBCAF984B709, name="statecraft"
EOF
partprobe "$DISK" 2>/dev/null || true
udevadm settle 2>/dev/null || sleep 3
i=0; while [ ! -b "$(part 4)" ] && [ "$i" -lt 20 ]; do i=$((i + 1)); sleep 1; done
mkfs.vfat -F 32 -n EFI "$(part 2)" >> "$LOG" 2>&1
mkswap -L swap "$(part 3)" >> "$LOG" 2>&1
mkfs.ext4 -q -F -L statecraft "$(part 4)" >> "$LOG" 2>&1
mount "$(part 4)" "$T"

phase copying
STEP="copy"
unsquashfs -f -n -d "$T" "$SYS" >> "$LOG" 2>&1
# The database is on the stick as one stream in pieces (data.00, data.01, ...), because a stick
# written file by file holds no file of 4 GB or more. The pieces are read one after the other,
# straight to the disk: nothing is joined first.
pieces=data
if [ "$MAP" = none ] && [ -f "$MEDIUM/statecraft/nomap.00" ]; then pieces=nomap; else MAP=here; fi
if [ -f "$MEDIUM/statecraft/$pieces.00" ]; then
  folder="$(cat "$T/opt/statecraft-ready/data.folder")"
  case "$folder" in /var/lib/docker/volumes/*/_data) ;; *) exit 3 ;; esac
  mkdir -p "$T$folder"
  cat "$MEDIUM"/statecraft/$pieces.[0-9][0-9] | zstd -dc | tar -x --numeric-owner -p -C "$T$folder" >> "$LOG" 2>&1
  owner="$(conf DATA_OWNER)"; mode="$(conf DATA_MODE)"
  [ -z "$owner" ] || chown "$owner" "$T$folder"
  [ -z "$mode" ] || chmod "$mode" "$T$folder"
fi

phase finishing
STEP="start files"
uuid() { blkid -s UUID -o value "$1"; }
cat > "$T/etc/fstab" <<EOF
# The installer of the stick wrote this file for the disk of this PC.
UUID=$(uuid "$(part 4)") / ext4 errors=remount-ro 0 1
UUID=$(uuid "$(part 2)") /boot/efi vfat umask=0077 0 1
UUID=$(uuid "$(part 3)") none swap sw 0 0
EOF
: > "$T/opt/statecraft-ready/box.conf"
case "$LANGUAGE" in
  ""|*[!A-Za-z-]*) ;;
  *) printf 'LANGUAGE=%s\n' "$LANGUAGE" >> "$T/opt/statecraft-ready/box.conf" ;;
esac
[ "$MAP" != none ] || printf 'MAP_DATA=leave_out\n' >> "$T/opt/statecraft-ready/box.conf"
# The kind the person chose. With no choice, the first start chooses by the memory of the PC.
if [ "$KIND" != auto ]; then mkdir -p "$T/var/lib/statecraft-ready"; printf '%s\n' "$KIND" > "$T/var/lib/statecraft-ready/kind"; fi
mkdir -p "$T/boot/efi"
mount "$(part 2)" "$T/boot/efi"
for m in dev proc sys run; do mount --rbind "/$m" "$T/$m"; done
arch="$(chroot "$T" dpkg --print-architecture)"
case "$arch" in arm64) efi=arm64 ;; *) efi=x86_64 ;; esac
chroot "$T" grub-install --target="$efi-efi" --efi-directory=/boot/efi --bootloader-id=debian --uefi-secure-boot \
  --force-extra-removable --no-nvram --recheck >> "$LOG" 2>&1
# A PC without UEFI starts the disk from its first sectors. A fault here stops nothing: a PC with UEFI does not need it.
[ "$arch" != amd64 ] || chroot "$T" grub-install --target=i386-pc --recheck "$DISK" >> "$LOG" 2>&1 || true
chroot "$T" update-grub >> "$LOG" 2>&1
# The saved start entry is an extra. A PC whose store for entries is full starts the disk from
# the default place, so a fault here stops nothing.
if [ -d /sys/firmware/efi/efivars ]; then
  efibootmgr -c -d "$DISK" -p 2 -L Statecraft -l "\\EFI\\debian\\shim$( [ "$arch" = arm64 ] && echo aa64 || echo x64 ).efi" >> "$LOG" 2>&1 || true
fi
cp "$LOG" "$T/var/log/statecraft-install.log" 2>/dev/null || true
STEP="close"
for m in run sys proc dev; do umount -R "$T/$m" 2>/dev/null || umount -Rl "$T/$m"; done
umount "$T/boot/efi"
umount "$T"
sync
phase done
