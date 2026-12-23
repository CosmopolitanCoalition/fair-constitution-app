#!/usr/bin/env bash
# Build and publish one release for the light install (light-install lane, W-0722).
#
# Makes, in dist/<version>/:
#   cga-assets-<version>.tar.gz  the interface files (public/build, public/i18n and the
#                                tracked public files), built ONCE; the same files serve
#                                arm64 and amd64
#   images-<version>.txt         app=<registry>/<name>@sha256:<digest>, the multi-arch app image
#                                (with no --push: app=<name>:<version> and app_id=sha256:<id>, the image on
#                                this computer, for a light install with CGA_OFFLINE=1)
#   VERSION                      the version name, for the "latest" lookup
#   interface-build-<version>.tar.gz   the interface file the update page of a node downloads,
#                                when RELEASE.json names one: the file make_release.py wrote
#                                (storage/app/releases), taken only with the sha256 of RELEASE.json
#   SHA256SUMS                   the checksum of every file above
#   INSTALLERS.sha256            with CGA_RELEASE_INSTALLERS: the installer images (the USB stick,
#                                the Raspberry Pi cards) and their checksums; an image of 2 GiB or
#                                more goes in parts
#
# and, with --push, pushes the app image for linux/arm64 and linux/amd64 and
# attaches the files to the GitHub release v<version>. The set is checked first
# (scripts/release/release_set.py check): a release that would stop the light install or the
# update page at a download is not published.
#
# Usage, from the code folder, on a computer with Docker buildx and Node 22:
#   bash scripts/release/build-release.sh <version>            build into dist/, push nothing
#   bash scripts/release/build-release.sh <version> --push     build, push the image, publish the release
#   bash scripts/release/build-release.sh <version> --dry-run  print every step; build and change nothing
#
# Settings: CGA_IMAGE_REPO (default ghcr.io/cosmopolitancoalition/fair-constitution-app),
# CGA_PLATFORMS (default linux/arm64,linux/amd64), CGA_RELEASE_INSTALLERS (installer image
# files, separated by spaces), CGA_RELEASE_PART_MB (the largest part of an installer image,
# default 1900), CGA_RELEASE_LIGHT_ONLY=1 (publish with no RELEASE.json for this version: the
# light install reads the release, the update page does not). Pushing needs a registry login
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
  # The image has no registry digest. The list names it by its tag and its own checksum (app_id), the
  # form the light install reads with CGA_OFFLINE=1 (the same form as scripts/release/build-local.sh).
  if [ "$DRY" = "1" ]; then IMAGE_ID="sha256:(the checksum of the image on this computer)"
  else IMAGE_ID="$(docker image inspect -f '{{.Id}}' "$REPO_IMAGE:$VERSION" | tr -d '\r')"; fi
fi
if [ "$PUSH" = "1" ]; then IMAGE_LINES="app=$REPO_IMAGE@$DIGEST"; else IMAGE_LINES="app=$REPO_IMAGE:$VERSION"$'\n'"app_id=$IMAGE_ID"; fi
if [ "$DRY" = "1" ]; then
  echo "[dry run] would write $OUT/$IMAGES with $(printf '%s' "$IMAGE_LINES" | tr '\n' ' ')"
else
  printf '%s\n' "$IMAGE_LINES" > "$OUT/$IMAGES"
  printf '%s\n' "$VERSION" > "$OUT/VERSION"
fi

# 3. The interface file of the update page, the checksum lists, and the check of the whole set.
PY="$(command -v python3 || command -v python || true)"
[ -n "$PY" ] || { echo "python3 is missing: the release set cannot be checked." >&2; exit 2; }
SET="scripts/release/release_set.py"
HAS_MANIFEST=0
if [ -f RELEASE.json ] && grep -q "\"version\": \"$VERSION\"" RELEASE.json; then HAS_MANIFEST=1; fi
if [ "$HAS_MANIFEST" = "0" ]; then
  echo "RELEASE.json is not for version $VERSION: the update page of a node cannot read this release."
  echo "Run first: python3 scripts/release/make_release.py $VERSION --notes <file> --assets public/build"
  if [ "$PUSH" = "1" ] && [ "${CGA_RELEASE_LIGHT_ONLY:-0}" != "1" ]; then
    echo "Nothing was published. (CGA_RELEASE_LIGHT_ONLY=1 publishes for the light install only.)" >&2; exit 1
  fi
fi
if [ "$DRY" = "1" ]; then
  echo "[dry run] would put the interface file RELEASE.json names into $OUT, write $OUT/SHA256SUMS, and check the set"
else
  if [ "$HAS_MANIFEST" = "1" ]; then
    "$PY" "$SET" interface "$VERSION" --out "$OUT" --have "storage/app/releases/interface-build-$VERSION.tar.gz" --build public/build
  fi
  # A release.json of another version is not read: the set is then the light files only.
  MANIFEST_ARG=(); [ "$HAS_MANIFEST" = "1" ] || MANIFEST_ARG=(--release-json "$OUT/.no-release-json")
  "$PY" "$SET" sums "$VERSION" "$OUT" ${MANIFEST_ARG[@]+"${MANIFEST_ARG[@]}"}
  if [ -n "${CGA_RELEASE_INSTALLERS:-}" ]; then
    # shellcheck disable=SC2086
    "$PY" "$SET" installers "$OUT" $CGA_RELEASE_INSTALLERS --part-mb "${CGA_RELEASE_PART_MB:-1900}"
  fi
  if [ "$HAS_MANIFEST" = "1" ]; then
    "$PY" "$SET" check "$VERSION" "$OUT"
  fi
fi

# 4. Publish.
if [ "$PUSH" = "1" ]; then
  # Every file of the set: the light files, the interface file of the update page, the installers.
  FILES=()
  if [ "$DRY" != "1" ]; then for f in "$OUT"/*; do [ -f "$f" ] && FILES+=("$f"); done; fi
  NOTES="Prebuilt app image and interface files for the light install."
  if [ "$HAS_MANIFEST" = "1" ]; then
    NOTES="$("$PY" -c 'import json,sys; print(json.load(open("RELEASE.json", encoding="utf-8")).get("notes") or sys.argv[1])' "$NOTES")"
  fi
  run gh release create "v$VERSION" --title "v$VERSION" --notes "$NOTES" ${FILES[@]+"${FILES[@]}"}
else
  echo "Built in $OUT. Nothing was pushed or published (add --push)."
fi
