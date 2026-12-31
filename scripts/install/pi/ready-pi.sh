#!/usr/bin/env bash
# ready-pi.sh MODE - makes the card image of a FINISHED Statecraft system for a Raspberry Pi 3 and a Raspberry Pi 5.
#
# The card carries what the finished PC image carries (../usb/build-ready.sh): the programs, the code, the
# container images already in Docker, and the database. One card is for every Pi (order of 2026-12-30): at its first
# start a Pi with 1 GB gets the light install and a Pi with 8 GB gets the full one, with the same interface. The
# database holds no map: a small box uses the map of a linked box, a large one gets its own later. The Pi installs, unpacks and loads
# nothing. Its first start makes its own keys and starts Statecraft (../usb/ready-start.sh). There is no
# installer and no question about a disk: the card is the disk.
#
# It runs in a privileged Debian container on an arm64 box, or on a PC whose Docker translates arm64 programs:
#   /base.img  Raspberry Pi OS Lite (64-bit), unpacked   /usb  scripts/install/usb   /pi  scripts/install/pi
#   /lib.sh    scripts/install/light_lib.sh
#   /payload   images/*.tar.zst + images.list (arm64), code/statecraft-code.tar.gz, voice/
#   /work      the work folder. The image is /work/card.img
#
#   root    makes the image (READY_PI_GB, default 14, a card of 16 GB or more) and puts the system in it
#   data    reads the database from standard input (a tar stream) into the image. The data folder of a PC
#           works on a Pi: both store numbers the same way, and the database sorts text by plain bytes.
#   verify  reads the same stream again and compares every file with the card
#   stock   puts the start files of Raspberry Pi OS back (root does this at its end)
#   check   opens the image read-only and checks what must and must not be in it
set -euo pipefail
MODE="${1:?root, data, verify or check}"
IMG=/work/card.img; R=/work/root; GB="${READY_PI_GB:-14}"; ACCOUNT="${READY_ACCOUNT:-statecraft}"
export DEBIAN_FRONTEND=noninteractive
say() { printf '%s %s\n' "$(date '+%T')" "$*"; }
apt-get update -qq >/dev/null; apt-get install -y -qq --no-install-recommends fdisk e2fsprogs zstd python3 cpio >/dev/null 2>&1
part() { sfdisk -d "$IMG" | sed -n "s/^.*[^0-9]$1 : start= *\([0-9]*\), size= *\([0-9]*\).*/\1 \2/p" | head -n 1; }
close() { sync; umount -R "$R/boot/firmware" 2>/dev/null || true; umount -R "$R" 2>/dev/null || true; }
open() { # rw or ro
  local s; mkdir -p "$R"
  read -r -a s <<< "$(part 2)"; mount -o "$1,loop,noatime,offset=$((s[0] * 512)),sizelimit=$((s[1] * 512))" "$IMG" "$R"
  read -r -a s <<< "$(part 1)"; mount -o "$1,loop,offset=$((s[0] * 512)),sizelimit=$((s[1] * 512))" "$IMG" "$R/boot/firmware"
}
trap close EXIT
folder() { local f; f="$(cat "$R/opt/statecraft-ready/data.folder")"; case "$f" in /var/lib/docker/volumes/*/_data) printf '%s' "$R$f" ;; *) echo "ready-pi: no database folder" >&2; exit 3 ;; esac; }

# A start file that is made in a container holds only the drivers of the computer that made it, so a Pi with a
# USB drive or an SSD would not start. The start files of Raspberry Pi OS go back in their place.
stock() {
  local s d=/work/stock; mkdir -p "$d/r" "$d/b"
  read -r -a s <<< "$(IMG=/base.img; part 2)"; mount -o "ro,loop,offset=$((s[0] * 512)),sizelimit=$((s[1] * 512))" /base.img "$d/r"
  read -r -a s <<< "$(IMG=/base.img; part 1)"; mount -o "ro,loop,offset=$((s[0] * 512)),sizelimit=$((s[1] * 512))" /base.img "$d/b"
  cp "$d"/r/boot/initrd.img-* "$R/boot/"; cp "$d"/b/initramfs* "$R/boot/firmware/"
  # The picture of the kernel goes behind them.
  sh /pi/seal-start.sh "$R/boot/firmware" /usb/picture/seal.png
  ( cd "$R/boot/firmware" && sha256sum initramfs* ) > /work/stock.sha256
  umount "$d/r" "$d/b"
}

case "$MODE" in
root)
  if [ ! -f "$IMG" ]; then
    say "The card image: $GB GB"
    cp --sparse=always /base.img "$IMG.part"; truncate -s "${GB}G" "$IMG.part"; mv "$IMG.part" "$IMG"
    echo ', +' | sfdisk --no-reread -N 2 "$IMG" >/dev/null
    read -r -a s <<< "$(part 2)"; L="$(losetup -f --show -o $((s[0] * 512)) --sizelimit $((s[1] * 512)) "$IMG")"
    e2fsck -f -y "$L" >/dev/null || [ $? -le 1 ]; resize2fs "$L" >/dev/null 2>&1; tune2fs -m 1 "$L" >/dev/null; losetup -d "$L"
    rm -rf /work/marks
  fi
  open rw
  if ! grep -q "^$ACCOUNT:" "$R/etc/passwd"; then
    # The account of Raspberry Pi OS gets its name now, with a locked password. The questions of its first start are off.
    first="$(awk -F: '$3 == 1000 { print $1; exit }' "$R/etc/passwd")"
    if [ -n "$first" ]; then
      chroot "$R" usermod -l "$ACCOUNT" "$first"; chroot "$R" usermod -m -d "/home/$ACCOUNT" "$ACCOUNT"; chroot "$R" groupmod -n "$ACCOUNT" "$first" || true
      sed -i "s/^$first:/$ACCOUNT:/" "$R/etc/subuid" "$R/etc/subgid"
    else chroot "$R" useradd -u 1000 -m "$ACCOUNT"; fi
  fi
  chroot "$R" usermod -s /bin/bash -p '!' "$ACCOUNT"
  rm -f "$R/etc/systemd/system/multi-user.target.wants/userconfig.service" "$R/etc/ssh/sshd_config.d/rename_user.conf" "$R/etc/sudoers.d/010_pi-nopasswd"
  ln -sfn /dev/null "$R/etc/systemd/system/userconfig.service"
  [ ! -d "$R/etc/cloud" ] || : > "$R/etc/cloud/cloud-init.disabled"
  rm -f "$R"/boot/firmware/{ssh,ssh.txt,userconf,userconf.txt}
  echo statecraft > "$R/etc/hostname"
  printf '127.0.0.1 localhost\n127.0.1.1 statecraft\n::1 localhost ip6-localhost ip6-loopback\n' > "$R/etc/hosts"
  # Docker sets a memory limit on each part only when the kernel line switches the memory control on.
  . /lib.sh
  line="$(tr -d '\r\n' < "$R/boot/firmware/cmdline.txt")"
  cga_cmdline_has_memory "$line" || printf '%s\n' "$(cga_cmdline_with_memory "$line")" > "$R/boot/firmware/cmdline.txt"
  printf '%s\r\n' "Statecraft card for a Raspberry Pi 3 or a Raspberry Pi 5." "Put the card in the Pi, plug in the screen and the network cable, then the power." > "$R/boot/firmware/statecraft-card.txt"
  READY_BOARD=pi READY_ARCH=arm64 READY_ACCOUNT="$ACCOUNT" sh /usb/ready-root.sh
  stock
  df -h "$R" | tail -n 1 ;;
data)
  open rw; d="$(folder)"; find "$d" -mindepth 1 -delete
  zstd -dc | tar -x --numeric-owner -p -C "$d"
  chown 999:999 "$d"; chmod 700 "$d"; rm -f "$d/postmaster.pid"; sync; df -h "$R" | tail -n 1; say "The database is on the card" ;;
stock) open rw; stock ;;
verify)
  open ro; d="$(folder)"; zstd -dc | tar -d --numeric-owner -C "$d" && say "Every file of the database equals its source" ;;
check)
  open ro; bad=0
  is() { if eval "$2" >/dev/null 2>&1; then echo "  ok: $1"; else echo "  FAILED: $1"; bad=1; fi; }
  A="$R$(sed -n 's/^APP_DIR=//p' "$R/opt/statecraft-ready/ready.conf")"
  is "the database is on the card" '[ "$(cat "$(folder)/PG_VERSION")" = 17 ]'
  is "the first start is armed and has not run" '[ -L "$R/etc/systemd/system/multi-user.target.wants/statecraft-ready.service" ] && [ ! -e "$R/var/lib/statecraft-ready/done" ]'
  is "the screen starts" 'find "$R/etc/systemd/system" -name statecraft-kiosk.service -type l | grep -q .'
  is "the code has the built interface and its libraries" '[ -f "$A/public/build/manifest.json" ] && [ -f "$A/vendor/autoload.php" ]'
  is "no settings file is on the card" '[ ! -e "$A/.env" ]'
  is "no account has a password" '! awk -F: '"'"'$2 != "" && $2 !~ /^[!*]/ { f = 1 } END { exit !f }'"'"' "$R/etc/shadow"'
  is "no login key and no host key is on the card" '! find "$R/home" "$R/root" "$R/etc/ssh" \( -name authorized_keys -o -name "ssh_host_*" \) | grep -q .'
  is "remote login is off" '[ ! -e "$R/boot/firmware/ssh" ] && [ ! -e "$R/etc/systemd/system/multi-user.target.wants/ssh.service" ]'
  is "the first start keeps remote login and the second network program off" 'grep -qx "disable ssh.service" "$R/etc/systemd/system-preset/00-statecraft.preset" && grep -qx "disable systemd-networkd.service" "$R/etc/systemd/system-preset/00-statecraft.preset"'
  is "the memory control is on" 'grep -q cgroup_enable=memory "$R/boot/firmware/cmdline.txt"'
  is "the card grows to its full size" 'grep -qw resize "$R/boot/firmware/cmdline.txt"'
  is "a kernel and start files for the Pi 5 and the Pi 3" 'ls "$R"/boot/firmware/kernel_2712.img "$R"/boot/firmware/initramfs_2712 "$R"/boot/firmware/kernel8.img "$R"/boot/firmware/initramfs8 "$R"/boot/firmware/bcm2710-rpi-3-b-plus.dtb'
  is "the wake word program is on the card" '[ -x "$R/opt/statecraft-voice/venv/bin/python" ]'
  is "the screen program is the one of the code" 'cmp -s <(tr -d "\r" < "$A/kiosk/screen-wait.sh") "$R/usr/local/lib/statecraft-kiosk/screen-wait.sh"'
  is "the seal shows from the first second" 'grep -qw splash "$R/boot/firmware/cmdline.txt" && grep -qw fullscreen_logo=1 "$R/boot/firmware/cmdline.txt" && [ -f "$R/usr/share/plymouth/themes/statecraft/seal.png" ] && [ -x "$R/usr/sbin/plymouthd" ] && grep -q usr/lib/firmware/logo.tga "$R/boot/firmware/initramfs_2712" && grep -q usr/lib/firmware/logo.tga "$R/boot/firmware/initramfs8"'
  is "the start files are the ones of Raspberry Pi OS, with the seal" '( cd "$R/boot/firmware" && sha256sum -c --quiet /work/stock.sha256 )'
  is "every container image of the list" '! cut -f2 "$R/opt/statecraft-ready/images.list" | awk '"'"'{ n = $0; sub(/^.*\//, "", n); print (n ~ /:/ ? $0 : $0 ":latest") }'"'"' | grep -vxFf /work/images.loaded | grep -q .'
  [ "$bad" = 0 ] || exit 9
  echo "Every point holds." ;;
esac
