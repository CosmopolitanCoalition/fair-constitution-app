#!/bin/sh
# memory-swap.sh - compressed swap in memory on a computer with little memory (statecraft-memory-swap.service).
#
# A Raspberry Pi 3 has 1 GB. The parts of Statecraft and the screen need a little more. Memory that is not in use
# now is kept compressed (about a third of its size) in memory. Nothing is written to the SD card.
# Measured on 2026-12-30: with 1 GB and no swap the browser of the screen stopped ("Aw, Snap!").
#
# On a computer with more memory it does nothing. Its size is the size of the memory.
#   MEMORY_SWAP_BELOW_MB   the most memory of a computer that gets it (5100, the same line as the light install)
set -u
mb=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
[ "$mb" -lt "${MEMORY_SWAP_BELOW_MB:-5100}" ] || exit 0
grep -q '^/dev/zram' /proc/swaps && exit 0
modprobe zram || exit 1
i=0
until dev=$(zramctl -f -s "${mb}M" -a zstd 2>/dev/null) && [ -n "$dev" ]; do i=$((i + 1)); [ "$i" -lt 20 ] || exit 1; sleep 0.2; done
mkswap "$dev" >/dev/null && swapon -p 100 "$dev" || exit 1
# Compressed memory is fast, so the system uses it early and reads single pages.
echo 150 > /proc/sys/vm/swappiness
echo 0 > /proc/sys/vm/page-cluster
