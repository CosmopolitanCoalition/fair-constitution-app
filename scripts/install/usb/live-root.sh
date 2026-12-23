#!/bin/sh
# live-root.sh - runs inside a Debian container and makes the live system of the stick (W-0814).
#
# build-live.sh starts it. /usb holds this file, live-start.sh, statecraft-live.service and
# packages.list. The result goes to /out: vmlinuz, initrd.img and filesystem.squashfs.
# The system holds one Linux account with a locked password and no key. live-boot starts it from
# the stick; every change goes to memory. Docker is not started by itself: live-start.sh first puts
# its data folder in memory, over the images on the stick.
set -eu
account="${LIVE_ACCOUNT:-statecraft}"
suite="${LIVE_SUITE:-trixie}"
export DEBIAN_FRONTEND=noninteractive
arch="$(dpkg --print-architecture)"
apt-get update
apt-get install -y --no-install-recommends mmdebstrap squashfs-tools-ng ca-certificates

pkgs="$(grep -Ev '^[[:space:]]*(#|$)' /usb/packages.list | tr -d '\r' | tr '\n' ',')"
mkdir -p /out/tmp
mmdebstrap --variant=minbase --components=main,non-free-firmware \
  --include="linux-image-${arch},live-boot,systemd-sysv,udev,dbus,kmod,iproute2,procps,${pkgs%,}" \
  --customize-hook='mkdir -p "$1/opt/statecraft-live"' \
  --customize-hook='cp /usb/live-start.sh "$1/opt/statecraft-live/live-start.sh"' \
  --customize-hook='cp /usb/statecraft-live.service "$1/etc/systemd/system/statecraft-live.service"' \
  --customize-hook='chroot "$1" systemctl enable statecraft-live.service' \
  --customize-hook='chroot "$1" systemctl disable docker.service docker.socket' \
  --customize-hook='echo statecraft > "$1/etc/hostname"; printf "127.0.0.1 localhost statecraft\n" > "$1/etc/hosts"' \
  --customize-hook="chroot \"\$1\" useradd -u 1000 -m -s /bin/bash -G docker $account" \
  --customize-hook="printf '%s ALL=(ALL) NOPASSWD:ALL\n' $account > \"\$1/etc/sudoers.d/statecraft-live\" && chmod 440 \"\$1/etc/sudoers.d/statecraft-live\"" \
  --customize-hook="printf 'ACCOUNT=%s\n' $account > \"\$1/opt/statecraft-live/live.conf\"" \
  --customize-hook='cp "$1"/boot/vmlinuz-* /out/vmlinuz' \
  --customize-hook='cp "$1"/boot/initrd.img-* /out/initrd.img' \
  "$suite" /out/tmp/filesystem.squashfs
mv -f /out/tmp/filesystem.squashfs /out/filesystem.squashfs
rmdir /out/tmp
