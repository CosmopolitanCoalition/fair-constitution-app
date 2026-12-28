#!/usr/bin/env bash
# build-ready.sh - makes the image of the Statecraft stick that carries a FINISHED system.
#
# A person starts a PC from the stick, chooses the language and the disk, confirms, and sees one
# progress bar while the system is copied to the disk. The PC installs, unpacks, loads and checks
# nothing. After the restart the box makes its own keys and shows the Statecraft welcome screen.
#
#   bash scripts/install/usb/build-ready.sh
#
# What it needs: Docker on the box that builds, and the files of the stick that build-usb.sh makes
# (the "payload" folder: images/ with images.list, code/statecraft-code.tar.gz, release/, voice/,
# baseline/out/ with the map base, whole files).
#
# The steps (each one is kept; a second run goes on after the last finished step):
#   1 database   ready-db.sh    the schema and the map base, loaded, every index built
#   2 system     ready-root.sh  Debian, the programs, the code, the container images in Docker
#   3 image      ready-pack.sh  the two compressed files and the image of the stick
#
# Settings (environment):
#   CGA_READY_PAYLOAD      the payload folder (default dist/usb/stage/statecraft), or
#                          volume:<name>:<folder> when the files are in a Docker volume
#   CGA_READY_OUT          the folder the image goes to (default dist/usb)
#   CGA_READY_NAME         the file name of the image (default statecraft-<commit>.img)
#   CGA_READY_WORK_VOLUME  the Docker volume of the work (default statecraft_ready_work)
#   CGA_READY_DB_VOLUME    the Docker volume of the database (default statecraft_ready_db)
#   CGA_READY_DESK_KEY     a file with ONE public key. Remote login is then on for that key in
#                          this image. Leave it out for an image that other people get.
#   CGA_USB_ACCOUNT, CGA_USB_APP_DIR, CGA_USB_DEBIAN_IMAGE   as in build-usb.sh
# Exit codes: 2 a setting or a program is missing, 7 a step failed.
set -uo pipefail
export MSYS_NO_PATHCONV=1

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../../.." && pwd)"
PAYLOAD="${CGA_READY_PAYLOAD:-$REPO/dist/usb/stage/statecraft}"
OUT="${CGA_READY_OUT:-$REPO/dist/usb}"
WORK="${CGA_READY_WORK_VOLUME:-statecraft_ready_work}"
DBVOL="${CGA_READY_DB_VOLUME:-statecraft_ready_db}"
DEB="${CGA_USB_DEBIAN_IMAGE:-debian:13}"
ACCOUNT="${CGA_USB_ACCOUNT:-statecraft}"
APP_DIR="${CGA_USB_APP_DIR:-/srv/statecraft/fair-constitution-app}"
COMMIT="$(cd "$REPO" && git rev-parse HEAD 2>/dev/null || cat "$REPO/.usb-commit" 2>/dev/null || echo unknown)"
NAME="${CGA_READY_NAME:-statecraft-${COMMIT:0:12}.img}"
T0=$(date +%s)
say() { printf '%s\n' "$*"; }
step() { say "[$1/3] $2 ($(( ($(date +%s) - T0) / 60 )) min)"; }
die() { printf 'build-ready: %s\n' "$2" >&2; exit "$1"; }
# A folder of this box as Docker takes it (a Windows path under Git Bash).
host() { if command -v cygpath >/dev/null 2>&1; then cygpath -m "$1"; else printf '%s' "$1"; fi; }

command -v docker >/dev/null 2>&1 || die 2 "the program docker is missing"
[[ $ACCOUNT =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || die 2 "CGA_USB_ACCOUNT is not a plain account name"
[[ $APP_DIR =~ ^/[A-Za-z0-9._/-]{1,200}$ && $APP_DIR != *..* ]] || die 2 "CGA_USB_APP_DIR is not a plain folder"
[[ $NAME =~ ^[A-Za-z0-9._-]{1,120}$ ]] || die 2 "CGA_READY_NAME is not a plain file name"
case "$PAYLOAD" in
  volume:*:*) v="${PAYLOAD#volume:}"; pay=(--mount "type=volume,src=${v%%:*},dst=/payload,volume-subpath=${v#*:},readonly") ;;
  *) [ -f "$PAYLOAD/images/images.list" ] || die 2 "no payload in $PAYLOAD (run build-usb.sh first)"
     pay=(-v "$(host "$PAYLOAD"):/payload:ro") ;;
esac
KEY=""
if [ -n "${CGA_READY_DESK_KEY:-}" ]; then
  [ -f "$CGA_READY_DESK_KEY" ] || die 2 "the key file $CGA_READY_DESK_KEY is missing"
  KEY="$(head -n 1 "$CGA_READY_DESK_KEY" | tr -d '\r')"
  case "$KEY" in ssh-ed25519\ *|ssh-rsa\ *|ecdsa-sha2-*) ;; *) die 2 "the key file does not hold a public key" ;; esac
  say "Remote login is ON in this image, for the key of $CGA_READY_DESK_KEY. Do not give this image to other people."
fi
mkdir -p "$OUT"
docker volume inspect "$WORK" >/dev/null 2>&1 || docker volume create "$WORK" >/dev/null || die 7 "the work volume could not be made"
usb=(-v "$(host "$HERE"):/usb:ro")
list="$(docker run --rm "${pay[@]}" "$DEB" cat /payload/images/images.list | tr -d '\r')" || die 2 "the list of images could not be read"
light="$(printf '%s\n' "$list" | awk -F'\t' '$3 == "light" { print $2; exit }')"
pg="$(printf '%s\n' "$list" | awk -F'\t' '$2 ~ /postgis:/ { print $2; exit }')"
[ -n "$light" ] && [ -n "$pg" ] || die 2 "the list of images names no light app image or no database image"

step 1 "The database: the schema and the map base, loaded (the long step)"
for pair in "$light" "$pg"; do
  docker image inspect "$pair" >/dev/null 2>&1 && continue
  file="$(printf '%s\n' "$list" | awk -F'\t' -v i="$pair" '$2 == i { print $1; exit }')"
  docker run --rm "${pay[@]}" "$DEB" sh -c 'apt-get update -qq >/dev/null && apt-get install -y -qq zstd >/dev/null 2>&1 && zstd -dc "/payload/images/$0"' "$file" | docker load >/dev/null \
    || die 7 "the image $pair could not be loaded"
done
docker run --rm -v /var/run/docker.sock:/var/run/docker.sock -v "$WORK:/work" "${usb[@]}" "${pay[@]}" -v "$(host "$REPO"):/repo:ro" \
  -e READY_CODE=/repo -e READY_BASELINE=/payload/baseline -e "READY_WORK_VOLUME=$WORK" -e "READY_DB_VOLUME=$DBVOL" -e "READY_PG_IMAGE=$pg" -e "READY_APP_IMAGE=$light" \
  "$DEB" bash /usb/ready-db.sh || die 7 "the database could not be made"

step 2 "The system: Debian, the programs, the code and the container images"
docker run --rm --privileged -v "$WORK:/work" "${usb[@]}" "${pay[@]}" \
  -e "READY_ACCOUNT=$ACCOUNT" -e "READY_APP_DIR=$APP_DIR" -e "READY_LIGHT_VERSION=${light##*:}" -e "READY_DESK_KEY=$KEY" \
  "$DEB" sh /usb/ready-root.sh || die 7 "the system could not be made"

step 3 "The image of the stick"
docker run --rm -v "$WORK:/work" -v "$DBVOL:/pgdata:ro" -v "$(host "$OUT"):/img" "${usb[@]}" \
  -e "READY_NAME=$NAME" -e "READY_VERSION=${light##*:}" "$DEB" sh /usb/ready-pack.sh || die 7 "the image could not be made"
say "The image is at $OUT/$NAME ($(( ($(date +%s) - T0) / 60 )) min)"
say "Write it to a USB drive of 32 GB or more with Rufus or balenaEtcher. There is one way to write it."
