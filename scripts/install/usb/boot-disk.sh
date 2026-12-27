#!/bin/sh
# boot-disk.sh - puts the start program on the disk the person chose (W-0813).
#
# Runs inside the Debian installer (busybox sh), after the base system is on the disk. A PC started from
# a stick often lists the stick as its first disk. The installer would then ask for the disk of the
# start program, or write it to the stick. The right disk is the one that holds the new system
# (mounted at /target), so it is named here. With an unusual layout (LVM, RAID) nothing is named and
# the installer asks.
#
# A UEFI PC keeps its list of start entries in a small memory of its own. When that memory is full, the
# installer stopped with "grub-install dummy failed" (Voyager, 2026-12-27: "No space left on device").
# The entry is not needed: the signed start file is also at the place every PC looks at. So a failed try
# is repeated without the entry, and later updates of grub do not try it again.
#   BOOT_SYS   another folder than /sys, for the tests
#   BOOT_GRUB_INSTALLER, BOOT_RETRY   other files than the ones of the installer, for the tests
grubi="${BOOT_GRUB_INSTALLER:-/usr/bin/grub-installer}"
retry="${BOOT_RETRY:-/tmp/statecraft-no-nvram.sh}"
if [ -f "$grubi" ] && ! grep -q statecraft_no_nvram "$grubi"; then
  cat > "$retry" <<'RETRY'
statecraft_no_nvram() {
  case "$grub_package" in grub-efi*) ;; *) return 1 ;; esac
  info "The start entry could not be saved in this PC. The start program is written without it."
  echo "$grub_package grub2/update_nvram boolean false" | $chroot $ROOT debconf-set-selections || true
  log-output -t grub-installer $chroot $ROOT grub-install $grub_install_params --no-nvram "$bootdev"
}
RETRY
  sed -i "s#log-output -t grub-installer \$chroot \$ROOT grub-install \$grub_install_params \"\$bootdev\"#& || { . $retry; statecraft_no_nvram; }#" "$grubi" || true
fi
sys="${BOOT_SYS:-/sys}"
part=$(mount | awk '$3 == "/target/boot" { b = $1 } $3 == "/target" { t = $1 } END { print (b != "" ? b : t) }')
part="${part#/dev/}"
[ -n "$part" ] && [ -f "$sys/class/block/$part/partition" ] || exit 0
real=$(readlink -f "$sys/class/block/$part")
disk=$(basename "$(dirname "$real")")
[ -n "$disk" ] && [ "$disk" != / ] || exit 0
debconf-set grub-installer/bootdev "/dev/$disk"
