#!/bin/sh
# boot-disk.sh - puts the start program on the disk the person chose (W-0813).
#
# Runs inside the Debian installer (busybox sh), after the base system is on the disk. A PC started from
# a stick often lists the stick as its first disk. The installer would then ask for the disk of the
# start program, or write it to the stick. The right disk is the one that holds the new system
# (mounted at /target), so it is named here. With an unusual layout (LVM, RAID) nothing is named and
# the installer asks.
#   BOOT_SYS   another folder than /sys, for the tests
sys="${BOOT_SYS:-/sys}"
part=$(mount | awk '$3 == "/target/boot" { b = $1 } $3 == "/target" { t = $1 } END { print (b != "" ? b : t) }')
part="${part#/dev/}"
[ -n "$part" ] && [ -f "$sys/class/block/$part/partition" ] || exit 0
real=$(readlink -f "$sys/class/block/$part")
disk=$(basename "$(dirname "$real")")
[ -n "$disk" ] && [ "$disk" != / ] || exit 0
debconf-set grub-installer/bootdev "/dev/$disk"
