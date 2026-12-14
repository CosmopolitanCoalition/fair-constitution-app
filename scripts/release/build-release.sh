#!/usr/bin/env bash
# Build and publish one release for the light install (light-install lane, W-0722).
#
# Makes, in dist/<version>/:
#   cga-assets-<version>.tar.gz  the interface files (public/build, public/i18n and the
#                                tracked public files), built ONCE; the same files serve
#                                arm64 and amd64
#   images-<version>.txt         app=<registry>/<name>@sha256:<digest>, the multi-arch app image
#   VERSION                      the version name, for the "latest" lookup
#   SHA256SUMS                   the checksum of every file above
#
# and, with --push, pushes the app image for linux/arm64 and linux/amd64 and
# attaches the files to the GitHub release v<version>.
#
# Usage, from the code folder, on a computer with Docker buildx and Node 22:
#   bash scripts/release/build-release.sh <version>            build into dist/, push nothing
#   bash scripts/release/build-release.sh <version> --push     build, push the image, publish the release
#   bash scripts/release/build-release.sh <version> --dry-run  print every step; build and change nothing
#
# Settings: CGA_IMAGE_REPO (default ghcr.io/cosmopolitancoalition/fair-constitution-app),
# CGA_PLATFORMS (default linux/arm64,linux/amd64). Pushing needs a registry login
# (docker login ghcr.io) and the gh command signed in; this script never asks for a key.
#
# .github/workflows/release.yml runs the same steps when a tag v* is pushed.

set -euo pipefail

VERSION="${1:-}"
shift || true
PUSH=0; DRY=0
for a in "$@"; do
  case "$a" in
    --push) PUSH=1 ;;
    --dry-run) DRY=1 ;;
  esac
done
case "$VERSION" in
  ''|*/*|*..*|-*) echo "Give the version name first, for example: bash scripts/release/build-release.sh 1.4.0" >&2; exit 2 ;;
esac

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
REPO_IMAGE="${CGA_IMAGE_REPO:-ghcr.io/cosmopolitancoalition/fair-constitution-app}"
PLATFORMS="${CGA_PLATFORMS:-linux/arm64,linux/amd64}"
OUT="dist/$VERSION"
ASSETS="cga-assets-$VERSION.tar.gz"
IMAGES="images-$VERSION.txt"

run() {
  if [ "$DRY" = "1" ]; then echo "[dry run] \$ $*"; return 0; fi
  echo "\$ $*"
  "$@"
}

echo "Release $VERSION: image $REPO_IMAGE:$VERSION for $PLATFORMS"
run mkdir -p "$OUT"

# 1. The interface files, built once.
run npm ci --no-audit --no-fund
run npm run build
[ "$DRY" = "1" ] || [ -f public/build/manifest.json ] || { echo "The build made no public/build/manifest.json." >&2; exit 1; }
# The whole public folder of the release: the built files plus the tracked ones
# (manifest.webmanifest, sw.js, icons, favicon). nginx on the light box serves this
# folder, so a file left out answers 404 there. Media, map tiles and the storage link
# are not tracked and stay out.
mapfile -t PUBLIC_TRACKED < <(git ls-files public)
run tar -czf "$OUT/$ASSETS" public/build public/i18n "${PUBLIC_TRACKED[@]}"

# 2. The app image for every platform, from docker/php/Dockerfile.release.
if [ "$PUSH" = "1" ]; then
  run docker buildx build --platform "$PLATFORMS" -f docker/php/Dockerfile.release \
    --build-arg CGA_VERSION="$VERSION" -t "$REPO_IMAGE:$VERSION" --push .
  if [ "$DRY" = "1" ]; then
    DIGEST="sha256:(the digest of the pushed image)"
  else
    DIGEST="$(docker buildx imagetools inspect "$REPO_IMAGE:$VERSION" --format '{{json .Manifest.Digest}}' | tr -d '"')"
  fi
else
  # Without --push the image is built for this computer only, as a check.
  run docker buildx build -f docker/php/Dockerfile.release --build-arg CGA_VERSION="$VERSION" -t "$REPO_IMAGE:$VERSION" --load .
  DIGEST="sha256:(not pushed)"
fi
if [ "$DRY" = "1" ]; then
  echo "[dry run] would write $OUT/$IMAGES with app=$REPO_IMAGE@$DIGEST"
else
  printf 'app=%s@%s\n' "$REPO_IMAGE" "$DIGEST" > "$OUT/$IMAGES"
  printf '%s\n' "$VERSION" > "$OUT/VERSION"
fi

# 3. The checksum list.
if [ "$DRY" = "1" ]; then
  echo "[dry run] would write $OUT/SHA256SUMS for $ASSETS, $IMAGES and VERSION"
else
  ( cd "$OUT" && sha256sum "$ASSETS" "$IMAGES" VERSION > SHA256SUMS )
  cat "$OUT/SHA256SUMS"
fi

# 4. Publish.
if [ "$PUSH" = "1" ]; then
  run gh release create "v$VERSION" --title "v$VERSION" --notes "Prebuilt app image and interface files for the light install." \
    "$OUT/$ASSETS" "$OUT/$IMAGES" "$OUT/VERSION" "$OUT/SHA256SUMS"
else
  echo "Built in $OUT. Nothing was pushed or published (add --push)."
fi
