#!/bin/sh
# ready-preload.sh - reads the programs of the screen into memory while the start lines still show.
# statecraft-preload.service runs it before the screen opens, on the stick and on a box. The screen
# program then opens in a short time, so the person does not look at an empty screen while the disk
# or the USB drive is read. It changes nothing. A file that is not there is passed over.
[ "$(awk '/^MemAvailable:/ { print int($2 / 1024) }' /proc/meminfo)" -ge 900 ] || exit 0
echo "Statecraft: getting the screen ready"
{
  find /usr/lib/chromium -maxdepth 1 -type f -size +16k
  for p in /usr/lib/chromium/chromium "$(command -v cage)"; do
    ldd "$p" 2>/dev/null | sed -n 's/.*=> \(\/[^ ]*\).*/\1/p'
  done
  find /usr/lib -maxdepth 3 \( -name 'libgallium*' -o -name 'libEGL_mesa*' -o -name 'libLLVM*' \) -type f
  find /usr/share/fonts/truetype/noto /usr/share/fonts/truetype/dejavu -name '*Sans-Regular.ttf' -o -name 'DejaVuSans.ttf'
} 2>/dev/null | sort -u | while IFS= read -r f; do cat "$f" > /dev/null 2>&1; done
exit 0
