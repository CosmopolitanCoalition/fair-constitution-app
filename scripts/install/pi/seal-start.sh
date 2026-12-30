#!/bin/sh
# seal-start.sh FOLDER SEAL.PNG - adds the picture of the kernel (logo.tga) to each start file of Raspberry Pi OS in
# FOLDER. A start file is a row of archives, and the kernel reads them all, so the file of Raspberry Pi OS stays whole
# at its front. In that system lib is a pointer to usr/lib. A folder named lib here would take its place and hide every
# library, and the Pi would not start (seen on a real Pi 3, 2026-12-30). So the picture goes in usr/lib.
# Needs python3 and cpio.
set -eu
F="$1"; W="$(mktemp -d)"; mkdir -p "$W/usr/lib/firmware"
python3 - "$2" "$W/usr/lib/firmware/logo.tga" <<'P'
import struct, sys, zlib
d = open(sys.argv[1], "rb").read(); p = 8; idat = b""; pal = None
while p < len(d):
    n, k = struct.unpack(">I4s", d[p:p + 8]); b = d[p + 8:p + 8 + n]; p += n + 12
    if k == b"IHDR": w, h, depth, kind = struct.unpack(">IIBB", b[:10])
    elif k == b"IDAT": idat += b
assert depth == 8 and kind == 2, "the seal must be a PNG with 8 bits a colour and no palette"
raw = zlib.decompress(idat); s = w * 3; last = bytearray(s); rows = []
for y in range(h):
    f = raw[y * (s + 1)]; r = bytearray(raw[y * (s + 1) + 1:(y + 1) * (s + 1)])
    for i in range(s):
        a = r[i - 3] if i > 2 else 0; b = last[i]; c = last[i - 3] if i > 2 else 0
        if f == 1: r[i] = (r[i] + a) & 255
        elif f == 2: r[i] = (r[i] + b) & 255
        elif f == 3: r[i] = (r[i] + (a + b) // 2) & 255
        elif f == 4:
            e = a + b - c; x, y1, z = abs(e - a), abs(e - b), abs(e - c)
            r[i] = (r[i] + (a if x <= y1 and x <= z else b if y1 <= z else c)) & 255
    rows.append(bytes(r)); last = r
out = bytearray(struct.pack("<BBBHHBHHHHBB", 0, 0, 2, 0, 0, 0, 0, 0, w, h, 24, 32))
for r in rows:
    for i in range(0, s, 3): out += bytes((r[i + 2], r[i + 1], r[i]))
open(sys.argv[2], "wb").write(out)
P
( cd "$W" && printf 'usr\nusr/lib\nusr/lib/firmware\nusr/lib/firmware/logo.tga\n' | cpio -o -H newc --quiet ) > "$W/seal.cpio"
for f in "$F"/initramfs8 "$F"/initramfs_2712; do
  [ -f "$f" ] || continue
  n="$(stat -c %s "$f")"; pad=$(( (4 - n % 4) % 4 )); [ "$pad" = 0 ] || head -c "$pad" /dev/zero >> "$f"
  cat "$W/seal.cpio" >> "$f"
done
rm -rf "$W"
