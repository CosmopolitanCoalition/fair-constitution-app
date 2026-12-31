#!/bin/sh
# memory-swap.sh - compressed swap in memory on a computer with little memory (statecraft-memory-swap.service).
#
# A Raspberry Pi 3 has 1 GB. The parts of Statecraft and the screen need a little more. Memory that is not in use
# now is kept compressed (about a third of its size) in memory. Nothing is written to the SD card.
# Measured on 2026-12-30: with 1 GB and no swap the browser of the screen stopped ("Aw, Snap!").
#
# On a computer with more memory it does nothing. Its size is the size of the memory, and twice that under 1.5 GB:
# the compressed memory needs about a quarter of its size, and a film on a Raspberry Pi 3 filled the single size.
# Raspberry Pi OS makes such a swap itself. Then this program adds only what is missing, and still sets how the system
# uses it. Without that the system gave up the programs it runs and read them from the SD card again (Discovery,
# 2026-12-30: half of the time went to the card).
#   MEMORY_SWAP_BELOW_MB   the most memory of a computer that gets it (5100, the same line as the light install)
set -u
mb=$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo)
[ "$mb" -lt "${MEMORY_SWAP_BELOW_MB:-5100}" ] || exit 0
# Compressed memory is fast, so the system uses it early and reads single pages.
echo 150 > "${MEMORY_SWAP_VM:-/proc/sys/vm}/swappiness"
echo 0 > "${MEMORY_SWAP_VM:-/proc/sys/vm}/page-cluster"
# The screen comes first: a film stood still while a background part started its programs. The system then keeps the
# memory of the screen and takes it from the other parts.
[ "$mb" -ge 1500 ] || systemctl set-property --runtime user.slice CPUWeight=800 IOWeight=800 "MemoryLow=$((mb * 47 / 100))M" 2>/dev/null || true
# A program that is needed again is read from the SD card. The card gave 128 KB for each piece of 4 KB, and that pushed
# other programs out: 20 MB each second for the whole film. With 24 KB it is 3 MB, and the film starts in 5 seconds.
if [ "$mb" -lt 1500 ]; then
  for f in "${MEMORY_SWAP_BLOCK:-/sys/block}"/mmcblk*/queue/read_ahead_kb; do [ ! -w "$f" ] || echo 24 > "$f"; done
fi
want=$mb; [ "$mb" -ge 1500 ] || want=$((mb * 2))
have=$(awk '/^\/dev\/zram/ { n += $3 } END { print int(n / 1024) }' "${MEMORY_SWAP_LIST:-/proc/swaps}")
more=$((want - have))
[ "$more" -ge 100 ] || exit 0
modprobe zram || exit 1
i=0
until dev=$(zramctl -f -s "${more}M" -a zstd 2>/dev/null) && [ -n "$dev" ]; do i=$((i + 1)); [ "$i" -lt 20 ] || exit 1; sleep 0.2; done
mkswap "$dev" >/dev/null && swapon -p 100 "$dev" || exit 1
