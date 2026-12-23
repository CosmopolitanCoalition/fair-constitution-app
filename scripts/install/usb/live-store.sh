#!/bin/sh
# live-store.sh - runs inside a Debian container and makes the program store of live mode (W-0814).
#
# build-live.sh starts it. /payload is the statecraft folder of the stick (read only). The result is
# /out/store.squashfs, one compressed read-only file:
#   docker/   the data folder of Docker with the container images of the light install loaded
#   code/     the Statecraft code
# In live mode live-start.sh reads the images from this file on the stick. Only what a program
# writes goes to the memory of the PC, so a PC with 3 GB of memory can try Statecraft.
# /work is a volume of the box that builds: Docker cannot keep its layers on the file system of a
# container.
set -eu
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends docker.io docker-cli squashfs-tools zstd ca-certificates

mkdir -p /work/docker /work/code
dockerd --data-root /work/docker --exec-root /run/live-store --pidfile /run/live-store.pid \
  --host unix:///run/live-store.sock --storage-driver overlay2 --iptables=false --ip6tables=false --bridge=none \
  > /tmp/dockerd.log 2>&1 &
export DOCKER_HOST=unix:///run/live-store.sock
i=0
until docker info >/dev/null 2>&1; do
  i=$((i + 1))
  [ "$i" -lt 60 ] || { tail -n 20 /tmp/dockerd.log >&2; echo "live-store: Docker did not start in the container" >&2; exit 1; }
  sleep 1
done
tab="$(printf '\t')"
n=0
for f in $(awk -F "$tab" '$3 == "light" || $3 == "both" { print $1 }' /payload/images/images.list | sort -u); do
  n=$((n + 1))
  echo "live-store: loading $f"
  docker load -i "/payload/images/$f"
done
[ "$n" -gt 0 ] || { echo "live-store: the stick names no image of the light install" >&2; exit 1; }
kill "$(cat /run/live-store.pid)"
i=0
while [ -f /run/live-store.pid ] && [ "$i" -lt 60 ]; do i=$((i + 1)); sleep 1; done

echo "live-store: unpacking the code"
tar -xzf /payload/code/statecraft-code.tar.gz -C /work/code
# The light install has its libraries inside the app image.
rm -rf /work/code/vendor
# The first account of the live system has the number 1000 (live-root.sh makes it).
chown -R 1000:1000 /work/code
mksquashfs /work/docker /work/code /out/store.squashfs -comp zstd -noappend -no-progress
echo "live-store: done"
