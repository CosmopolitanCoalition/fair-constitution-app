#!/bin/sh
# The interface build with a swap at the end.
#
# Why. "npm run build" (vite) empties public/build when it starts and writes the new files for
# 40 seconds to 4 minutes. In that time the folder has no manifest, and every page fails with
# "Vite manifest not found" (Voyager 2026-12-16: 2 to 229 errors in the app log for one build).
#
# What this does.
#   1. The build writes into a second folder, public/build-next (vite: --outDir, --emptyOutDir).
#      laravel-vite-plugin keeps an outDir it is given, and the address of the files stays
#      /build/ (checked with vite 7.3.1: resolveConfig gives outDir public/build-next, base /build/).
#   2. A build that ended with an error, or that left no manifest, is removed. public/build is
#      not touched, so the pages keep the interface they had. Exit code 1.
#   3. After a build that ended with success, the files of the build before are copied into the
#      new assets folder. A page that is still open asks for them by their old names (each name
#      holds a hash of its content). Files older than the build before are not copied: they
#      leave with the old folder. The mark of a build is the file .cga-build-start in its
#      folder, made when that build started. A folder with no mark (a build made before this
#      script) counts as the build before, with all its files.
#   4. public/build becomes public/build-old and public/build-next becomes public/build: two
#      renames, one after the other. Then the old folder is removed. Between the two renames
#      the folder is absent for the time of one system call. When the second rename fails, the
#      old folder goes back.
#
# It runs inside the build container (the vite service), because the build writes the files as
# the account of the container and only that account can remove them (read on Vinculum
# 2026-12-17: public/build belongs to root).
#   docker compose run --rm --no-deps vite sh docker/vite/build-swap.sh
#
# For the tests: CGA_BUILD_ROOT is the code folder (default: the current folder) and
# CGA_BUILD_CMD is a build command that takes the place of npm run build. It reads the folder of
# the new build from CGA_BUILD_OUT.
set -u

cd "${CGA_BUILD_ROOT:-.}" || { echo "[build-swap] the code folder is missing" >&2; exit 1; }
[ -d public ] || { echo "[build-swap] no public folder here: $(pwd)" >&2; exit 1; }

LIVE=public/build
NEXT=public/build-next
OLD=public/build-old
MARK=.cga-build-start

# What an earlier run left behind when it was stopped.
rm -rf "$NEXT" "$OLD"
rm -f public/.cga-build-start.tmp
: > public/.cga-build-start.tmp || { echo "[build-swap] public is not writable" >&2; exit 1; }

export CGA_BUILD_OUT="$NEXT"
if [ -n "${CGA_BUILD_CMD:-}" ]; then
  sh -c "$CGA_BUILD_CMD"
else
  npm run build -- --outDir "$NEXT" --emptyOutDir
fi
rc=$?
if [ "$rc" != "0" ] || [ ! -s "$NEXT/manifest.json" ]; then
  rm -rf "$NEXT"
  rm -f public/.cga-build-start.tmp
  if [ "$rc" = "0" ]; then echo "[build-swap] the build left no manifest. public/build is not changed." >&2; rc=1
  else echo "[build-swap] the build ended with exit code $rc. public/build is not changed." >&2; fi
  exit "$rc"
fi

# The files of the build before, for the pages that are still open.
kept=0
if [ -d "$LIVE/assets" ]; then
  mkdir -p "$NEXT/assets"
  if [ -f "$LIVE/$MARK" ]; then
    list=$(cd "$LIVE/assets" && find . -type f -newer "../$MARK" 2>/dev/null)
  else
    list=$(cd "$LIVE/assets" && find . -type f 2>/dev/null)
  fi
  old_ifs=$IFS
  IFS='
'
  for f in $list; do
    f=${f#./}
    [ -e "$NEXT/assets/$f" ] && continue
    case "$f" in */*) mkdir -p "$NEXT/assets/${f%/*}" ;; esac
    # cp -p keeps the time of the file, so the next build knows it is older than this one.
    if cp -p "$LIVE/assets/$f" "$NEXT/assets/$f" 2>/dev/null; then kept=$((kept + 1)); fi
  done
  IFS=$old_ifs
fi
mv -f public/.cga-build-start.tmp "$NEXT/$MARK"

# The swap.
if [ -e "$LIVE" ]; then
  if ! mv "$LIVE" "$OLD"; then
    echo "[build-swap] public/build could not be moved. It is not changed. The new build is in $NEXT." >&2
    exit 1
  fi
fi
if ! mv "$NEXT" "$LIVE"; then
  [ -e "$OLD" ] && mv "$OLD" "$LIVE"
  echo "[build-swap] the new build could not be put in place. public/build is the old one." >&2
  exit 1
fi
rm -rf "$OLD"
echo "[build-swap] the new interface is in place ($kept files of the build before stay reachable)."
exit 0
