#!/usr/bin/env bash
# build-local.sh - makes the files of one release of the light install on this box, for this box or
# for the USB stick (W-0793, W-0813). Nothing is pushed and nothing is published.
#
# Two callers:
#   get-started.sh   on a PC too small for the full install, when no prebuilt release is published.
#                    The PC builds its own light install, one time.
#   build-usb.sh     the light install the stick carries for a PC with little memory.
#
#   bash scripts/release/build-local.sh VERSION OUT [--image NAME]
#
# The result is <OUT>/download/v<VERSION>/ with cga-assets-<VERSION>.tar.gz, images-<VERSION>.txt,
# VERSION and SHA256SUMS: the layout light-install.sh reads with CGA_RELEASE_BASE=file://<OUT> and
# CGA_OFFLINE=1. The app image stays in Docker on this box; images-<VERSION>.txt holds its checksum.
#
# Settings: CGA_LOCAL_CODE (the code folder; default this one), CGA_LOCAL_PUBLIC (the folder that holds
# public/, default the code folder), CGA_NODE_IMAGE (default node:22-slim),
# CGA_LOCAL_WAIT (seconds before a part that failed runs again, default 20).
# Exit codes: 2 a wrong argument, 3 the interface was not built, 6 the app image was not built.
set -uo pipefail

VERSION="${1:-}"; OUT="${2:-}"; shift 2 2>/dev/null || { echo "Give the version and the folder." >&2; exit 2; }
IMAGE="statecraft-app:$VERSION"
while [ $# -gt 0 ]; do case "$1" in --image) IMAGE="${2:-}"; shift ;; esac; shift; done
[[ $VERSION =~ ^[a-z]+-[0-9A-Za-z.]{1,40}$ ]] || { echo "build-local: the version is not a plain name" >&2; exit 2; }
[[ $IMAGE =~ ^[A-Za-z0-9._/:-]{1,200}$ ]] || { echo "build-local: the image name is not plain" >&2; exit 2; }
CODE="${CGA_LOCAL_CODE:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
PUB="${CGA_LOCAL_PUBLIC:-$CODE}"
T0=$(date +%s)
say() { printf '      %s (%s min)\n' "$*" "$(( ($(date +%s) - T0) / 60 ))"; }
# The build asks the network for many files. One name lookup that fails must not end an install that no
# person watches, so a part that failed runs again, two times at most, after a short wait.
again() {
  local n=1
  until "$@"; do
    [ "$n" -lt 3 ] || return 1
    say "A part failed. It runs again (try $((n + 1)) of 3)"
    n=$((n + 1)); sleep "${CGA_LOCAL_WAIT:-20}"
  done
}

# A swap file for the time of the build. It needs the rights of the system (root, or sudo with no question).
SWAP_FILE=""; ZRAM_DEV=""
as_root() { if [ "$(id -u)" = 0 ]; then "$@"; else sudo -n "$@"; fi; }
swap_off() {
  if [ -n "$ZRAM_DEV" ]; then as_root swapoff "$ZRAM_DEV" 2>/dev/null; as_root zramctl -r "$ZRAM_DEV" 2>/dev/null; ZRAM_DEV=""; fi
  [ -n "$SWAP_FILE" ] || return 0
  as_root swapoff "$SWAP_FILE" 2>/dev/null; as_root rm -f "$SWAP_FILE"; SWAP_FILE=""
}
trap swap_off EXIT
# Compressed swap in memory. The build program reads its swapped memory in small pieces all the time. From a
# spinning disk or an SD card that is some hundred pieces a second and the build does not end (a virtual PC
# with 2.4 GB on a spinning disk, 2026-12-23). From memory it is fast. The swap file stays the second choice.
zram_on() { # zram_on MB
  as_root modprobe zram 2>/dev/null || return 1
  ZRAM_DEV="$(as_root zramctl -f -s "$1M" -a zstd 2>/dev/null | tr -d '[:space:]')"
  [[ $ZRAM_DEV =~ ^/dev/zram[0-9]+$ ]] || { ZRAM_DEV=""; return 1; }
  if as_root mkswap "$ZRAM_DEV" >/dev/null 2>&1 && as_root swapon -p 100 "$ZRAM_DEV" 2>/dev/null; then
    say "Compressed swap of $1 MB in memory makes the build faster on this computer. It is removed after it"
    return 0
  fi
  swap_off; return 1
}
swap_on() { # swap_on MB
  local free; mkdir -p "$OUT" || return 1
  free="$(df -Pm "$OUT" 2>/dev/null | awk 'NR == 2 { print $4 }')"
  [ "${free:-0}" -gt $(( $1 + 6144 )) ] || return 1
  as_root true 2>/dev/null || return 1
  SWAP_FILE="$(cd "$OUT" && pwd)/build.swap"
  if as_root dd if=/dev/zero of="$SWAP_FILE" bs=1M count="$1" status=none && as_root chmod 600 "$SWAP_FILE" \
    && as_root mkswap "$SWAP_FILE" >/dev/null && as_root swapon "$SWAP_FILE" 2>/dev/null; then
    say "This computer has little memory. A swap file of $1 MB helps the build and is removed after it"
    return 0
  fi
  as_root rm -f "$SWAP_FILE"; SWAP_FILE=""; return 1
}

# 1. The interface, when it is not built yet. The memory of the build is read from this box.
if [ ! -f "$PUB/public/build/manifest.json" ]; then
  # The build program needs more than 3 GB (a 3 GB virtual PC stopped at a heap of 1722 MB and again at
  # about 2900 MB, 2026-12-22). What
  # the memory does not hold goes to swap. A PC with too little of both gets a swap file for the time
  # of the build; it is removed at the end. CGA_SYSTEM_CHANGES=no makes none.
  mem() { awk -v k="$1:" '$1 == k { print int($2/1024) }' /proc/meminfo 2>/dev/null; }
  need="${CGA_LOCAL_BUILD_MB:-5500}"
  avail="$(mem MemAvailable)"; avail="${avail:-2048}"; swap="$(mem SwapFree)"; swap="${swap:-0}"
  part=85
  if [ "$need" -gt "$avail" ] && [ "${CGA_SYSTEM_CHANGES:-yes}" != no ] && zram_on "$avail"; then
    # The compressed pages need memory too, so the build itself gets a smaller part.
    part=60; swap="$(mem SwapFree)"; swap="${swap:-0}"
  fi
  lack=$(( need - avail - swap ))
  if [ "$lack" -gt 0 ] && [ "${CGA_SYSTEM_CHANGES:-yes}" != no ] && swap_on "$(( lack + 256 ))"; then swap="$(mem SwapFree)"; swap="${swap:-0}"; fi
  cap=$(( avail * part / 100 )); [ "$cap" -ge 512 ] || cap=512; [ "$cap" -le 6144 ] || cap=6144
  heap=$(( (cap + swap) * 80 / 100 )); [ "$heap" -le 4096 ] || heap=4096
  say "Building the interface (memory cap ${cap} MB, swap ${swap} MB)"
  again docker run --rm -m "${cap}m" --memory-swap -1 -v "$PUB:/work" -v /work/node_modules -w /work -e PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 \
    -e "NODE_OPTIONS=--max-old-space-size=$heap" "${CGA_NODE_IMAGE:-node:22-slim}" \
    sh -c 'npm ci --no-audit --no-fund && sh docker/vite/build-swap.sh; rc=$?; chown -R "$0" public/build public/i18n 2>/dev/null; exit $rc' "$(id -u):$(id -g)" \
    || { echo "build-local: the interface was not built. Run this again; the parts that are done are kept." >&2; exit 3; }
  swap_off
fi

# 2. The app image, with the code and its libraries inside.
if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
  say "Building the app image (some minutes, once for each version)"
  again docker buildx build --progress plain -f "$CODE/docker/php/Dockerfile.release" --build-arg "CGA_VERSION=$VERSION" -t "$IMAGE" --load "$CODE" \
    || { echo "build-local: the app image was not built. Run this again; the parts that are done are kept." >&2; exit 6; }
fi
id="$(docker image inspect -f '{{.Id}}' "$IMAGE" | tr -d '\r')"
[[ $id =~ ^sha256:[0-9a-f]{64}$ ]] || { echo "build-local: the image $IMAGE has no checksum" >&2; exit 6; }

# 3. The release folder.
R="$OUT/download/v$VERSION"
rm -rf "$R"; mkdir -p "$R"
dirs=(public/build); [ ! -d "$PUB/public/i18n" ] || dirs+=(public/i18n)
# The tracked public files and the built ones. Media, map tiles and the storage link stay out.
list="$(mktemp)"; trap 'rm -f "$list"; swap_off' EXIT
( cd "$PUB" && { git ls-files public 2>/dev/null; find "${dirs[@]}" -type f; [ -d .git ] || [ -f .git ] || find public -type f ! -path 'public/media/*' ! -path 'public/maps/*' ! -path 'public/storage/*' ! -path 'public/build-*' ! -name hot; } ) | sort -u > "$list"
( cd "$PUB" && tar -czf "$R/cga-assets-$VERSION.tar.gz" -T "$list" ) || { echo "build-local: the interface files could not be packed" >&2; exit 3; }
printf 'app=%s\napp_id=%s\n' "$IMAGE" "$id" > "$R/images-$VERSION.txt"
printf '%s\n' "$VERSION" > "$R/VERSION"
( cd "$R" && sha256sum "cga-assets-$VERSION.tar.gz" "images-$VERSION.txt" VERSION > SHA256SUMS )
say "The light install of version $VERSION is ready"
