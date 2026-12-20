#!/bin/sh
# pick-disk.sh - prints the disk the USB installer writes to (W-0813).
#
# Runs inside the Debian installer (busybox sh). The disk is the first disk in the list of
# "list-devices disk" that does not hold the stick (the device mounted at /cdrom). With no such
# disk it prints nothing and ends with 1, and the installer then stops at the disk question.
stick=$(mount | awk '$3 == "/cdrom" { print $1; exit }')
for disk in $(list-devices disk); do
  case "$stick" in
    "$disk"*) continue ;;
  esac
  printf '%s\n' "$disk"
  exit 0
done
exit 1
