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
# public/, default the code folder), CGA_NODE_IMAGE (default node:22-slim).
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

# 1. The interface, when it is not built yet. The memory of the build is read from this box.
if [ ! -f "$PUB/public/build/manifest.json" ]; then
  avail="$(awk '/^MemAvailable:/{print int($2/1024)}' /proc/meminfo 2>/dev/null)"; avail="${avail:-2048}"
  cap=$(( avail * 85 / 100 )); [ "$cap" -ge 1024 ] || cap=1024; [ "$cap" -le 6144 ] || cap=6144
  say "Building the interface (memory cap ${cap} MB)"
  docker run --rm -m "${cap}m" -v "$PUB:/work" -v /work/node_modules -w /work -e PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD=1 \
    -e "NODE_OPTIONS=--max-old-space-size=$(( cap * 75 / 100 ))" "${CGA_NODE_IMAGE:-node:22-slim}" \
    sh -c 'npm ci --no-audit --no-fund && sh docker/vite/build-swap.sh; rc=$?; chown -R "$0" public/build public/i18n 2>/dev/null; exit $rc' "$(id -u):$(id -g)" \
    || { echo "build-local: the interface was not built. Run this again; the parts that are done are kept." >&2; exit 3; }
fi

# 2. The app image, with the code and its libraries inside.
if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
  say "Building the app image (some minutes, once for each version)"
  docker buildx build --progress plain -f "$CODE/docker/php/Dockerfile.release" --build-arg "CGA_VERSION=$VERSION" -t "$IMAGE" --load "$CODE" \
    || { echo "build-local: the app image was not built. Run this again; the parts that are done are kept." >&2; exit 6; }
fi
id="$(docker image inspect -f '{{.Id}}' "$IMAGE" | tr -d '\r')"
[[ $id =~ ^sha256:[0-9a-f]{64}$ ]] || { echo "build-local: the image $IMAGE has no checksum" >&2; exit 6; }

# 3. The release folder.
R="$OUT/download/v$VERSION"
rm -rf "$R"; mkdir -p "$R"
dirs=(public/build); [ ! -d "$PUB/public/i18n" ] || dirs+=(public/i18n)
# The tracked public files and the built ones. Media, map tiles and the storage link stay out.
list="$(mktemp)"; trap 'rm -f "$list"' EXIT
( cd "$PUB" && { git ls-files public 2>/dev/null; find "${dirs[@]}" -type f; [ -d .git ] || [ -f .git ] || find public -type f ! -path 'public/media/*' ! -path 'public/maps/*' ! -path 'public/storage/*' ! -path 'public/build-*' ! -name hot; } ) | sort -u > "$list"
( cd "$PUB" && tar -czf "$R/cga-assets-$VERSION.tar.gz" -T "$list" ) || { echo "build-local: the interface files could not be packed" >&2; exit 3; }
printf 'app=%s\napp_id=%s\n' "$IMAGE" "$id" > "$R/images-$VERSION.txt"
printf '%s\n' "$VERSION" > "$R/VERSION"
( cd "$R" && sha256sum "cga-assets-$VERSION.tar.gz" "images-$VERSION.txt" VERSION > SHA256SUMS )
say "The light install of version $VERSION is ready"
