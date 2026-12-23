#!/bin/bash
# first-boot.sh - the first start of a Statecraft box at a cloud provider (W-1040, W-1041, W-1042).
#
# One file for every provider. azure.sh, gcp.sh and aws.sh fill in the settings below and give the
# file to the new Debian 13 machine, which runs it as root at its first start. It asks nothing and
# holds no password and no key. Each step has a mark in /var/lib/statecraft-cloud: a run that was
# stopped goes on after its last finished step at the next start of the machine.
#   1 check     the settings and the size of the machine
#   2 disk      the data disk is prepared; the app and its database live on it. A disk that already
#               holds Statecraft data is used as it is. No other disk is ever formatted
#   3 packages  Docker, git and the small programs, from Debian
#   4 code      the Statecraft code
#   5 start     deploy.sh builds and starts every part with the public address
#   6 sizes     get-started.sh fits the memory of each part to the machine, now and at each start
#   7 answer    the first start screen answers on the machine, then at the public address
# The lines: journalctl -u statecraft-first-boot. The time of each step: steps.tsv beside the marks.
# --- settings: the provider script fills these in ---
HOST=
ADDRESS=
ACCOUNT=statecraft
DATA_GB=0
EMAIL=
REPO=https://github.com/CosmopolitanCoalition/fair-constitution-app.git
REF=main
MAP_BUILDER=no
TLS=public
# --- end of settings ---
set -uo pipefail

ROOT="${CLOUD_ROOT:-}" # every path under this folder (for the tests)
POLL="${CLOUD_POLL_SECONDS:-10}"
STATE="$ROOT/var/lib/statecraft-cloud"; HOME_DIR="$ROOT/srv/statecraft"; APP="$HOME_DIR/app"
SELF="$ROOT/opt/statecraft-cloud/first-boot.sh"; UNIT=statecraft-first-boot.service
SUDOERS="$ROOT/etc/sudoers.d/statecraft-first-boot"
LABEL=statecraft-data
mkdir -p "$STATE"
T0=$(date +%s); STEP_T=$T0
say() { printf '%s %s\n' "$(date '+%F %T')" "$*" | tee -a "$STATE/first-boot.log"; }
stop() {
  say "STOPPED: $1"
  say "Run it again with: sudo systemctl restart $UNIT (it goes on after the last finished step). It also runs at the next start of the machine."
  exit 1
}
done_mark() { [ -f "$STATE/$1.done" ]; }
begin() { STEP_T=$(date +%s); say "[$1/7] $2"; }
mark() { : > "$STATE/$1.done"; printf '%s\t%s\n' "$1" "$(( $(date +%s) - STEP_T ))" >> "$STATE/steps.tsv"; say "      done in $(( $(date +%s) - STEP_T )) seconds"; }

[ ! -f "$STATE/done" ] || { echo "The first start of this box is finished. Nothing to do."; exit 0; }

# The provider starts this file one time. It becomes a service, so a restart of the machine in the
# middle does not end the install.
if [ "${1:-}" != run ]; then
  mkdir -p "$(dirname "$SELF")" "$ROOT/etc/systemd/system"
  [ "$0" -ef "$SELF" ] || install -m 755 "$0" "$SELF" || stop "the first-boot file could not be kept on the machine"
  cat > "$ROOT/etc/systemd/system/$UNIT" <<UNIT_TEXT
[Unit]
Description=Statecraft first start of this cloud box
Wants=network-online.target
After=network-online.target cloud-config.service
ConditionPathExists=!/var/lib/statecraft-cloud/done
[Service]
Type=oneshot
ExecStart=/bin/bash /opt/statecraft-cloud/first-boot.sh run
StandardOutput=journal+console
TimeoutStartSec=infinity
[Install]
WantedBy=multi-user.target
UNIT_TEXT
  systemctl daemon-reload && systemctl enable "$UNIT" && systemctl start --no-block "$UNIT" || stop "the first-start service could not be started"
  exit 0
fi
trap 'rm -f "$SUDOERS"' EXIT

# -- 1 check
if ! done_mark check; then
  begin 1 "Checking the settings and the machine"
  [[ $HOST =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || stop "the address of the box is not a name such as earth.example.org"
  [[ $ADDRESS =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || stop "the public address number of the machine is missing"
  [[ $ACCOUNT =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || stop "the account name is not plain"
  [[ $DATA_GB =~ ^[0-9]{1,5}$ ]] || stop "the size of the data disk is not a number"
  [[ $EMAIL =~ ^([A-Za-z0-9._+-]+@[A-Za-z0-9.-]+)?$ ]] || stop "the certificate email is not an email address"
  [[ $REPO =~ ^https?://[A-Za-z0-9.:/_-]+$ && $REF =~ ^[A-Za-z0-9._/-]{1,100}$ ]] || stop "the source of the code is not plain"
  [[ $MAP_BUILDER =~ ^(yes|no)$ && $TLS =~ ^(public|internal)$ ]] || stop "a setting is not one of its choices"
  say "      $HOST at $ADDRESS, $(nproc) cores, $(awk '/^MemTotal:/{printf "%d", $2/1024}' /proc/meminfo) MB of memory, $(uname -m)"
  mark check
fi

# -- 2 disk
# The empty disk of exactly the size that was ordered. A disk with partitions, with a file system or
# in use is never a match, so a temporary disk of the provider or a disk with data is left alone.
empty_disk() {
  local name size
  lsblk -bdnro NAME,SIZE,TYPE | while read -r name size type; do
    [ "$type" = disk ] && [ "$size" = $(( DATA_GB * 1073741824 )) ] || continue
    [ "$(lsblk -nro NAME "/dev/$name" | wc -l)" = 1 ] || continue
    [ -z "$(lsblk -dnro FSTYPE,MOUNTPOINT "/dev/$name" | tr -d '[:space:]')" ] || continue
    blkid -p "/dev/$name" >/dev/null 2>&1 && continue
    echo "/dev/$name"
  done
}
if ! done_mark disk; then
  begin 2 "Preparing the data disk"
  if [ "$DATA_GB" -gt 0 ]; then
    found=""
    for _ in $(seq 1 30); do
      if blkid -L "$LABEL" >/dev/null 2>&1; then found=kept; break; fi
      found="$(empty_disk)"; [ -z "$found" ] || break
      sleep "$POLL"
    done
    [ -n "$found" ] || stop "no empty disk of $DATA_GB GB is attached to the machine"
    [ "$(printf '%s\n' "$found" | wc -l)" = 1 ] || stop "more than one empty disk of $DATA_GB GB is attached; it is not clear which one to use"
    if [ "$found" = kept ]; then say "      the disk already holds Statecraft data; it is used as it is"
    else mkfs.ext4 -q -L "$LABEL" "$found" || stop "the data disk could not be prepared"; fi
    udevadm settle 2>/dev/null || true
    grep -q "LABEL=$LABEL" "$ROOT/etc/fstab" 2>/dev/null || cat >> "$ROOT/etc/fstab" <<FSTAB
LABEL=$LABEL /srv/statecraft ext4 defaults,nofail,x-systemd.device-timeout=60 0 2
/srv/statecraft/docker /var/lib/docker none bind,nofail,x-systemd.requires-mounts-for=/srv/statecraft 0 0
/srv/statecraft/containerd /var/lib/containerd none bind,nofail,x-systemd.requires-mounts-for=/srv/statecraft 0 0
FSTAB
    mkdir -p "$HOME_DIR" "$ROOT/var/lib/docker" "$ROOT/var/lib/containerd"
    systemctl daemon-reload
    mountpoint -q "$HOME_DIR" || mount "$HOME_DIR" || stop "the data disk could not be opened"
    mkdir -p "$HOME_DIR/docker" "$HOME_DIR/containerd"
    for d in docker containerd; do mountpoint -q "$ROOT/var/lib/$d" || mount "$ROOT/var/lib/$d" || stop "the folder $d could not be put on the data disk"; done
    # Docker never starts without the data disk: it would start an empty Statecraft on the small disk.
    for s in docker containerd; do
      mkdir -p "$ROOT/etc/systemd/system/$s.service.d"
      printf '[Unit]\nRequiresMountsFor=/srv/statecraft /var/lib/%s\n' "$s" > "$ROOT/etc/systemd/system/$s.service.d/statecraft-disk.conf"
    done
    systemctl daemon-reload
  else
    mkdir -p "$HOME_DIR"; say "      no data disk was ordered; everything is on the system disk"
  fi
  mark disk
fi

# -- 3 packages
if ! done_mark packages; then
  begin 3 "Installing Docker and the small programs"
  extra=""
  # Below 8 GB the build of the pages needs compressed memory.
  [ "$(awk '/^MemTotal:/{printf "%d", $2/1024}' /proc/meminfo)" -ge 7500 ] || extra=zram-tools
  # Its settings come first: the package starts the swap at its install, and a swap in use keeps its size.
  [ -z "$extra" ] || printf 'ALGO=zstd\nPERCENT=100\n' > "$ROOT/etc/default/zramswap"
  ok=0
  for _ in 1 2 3 4 5; do
    # shellcheck disable=SC2086
    if apt-get -o DPkg::Lock::Timeout=600 update -qq && DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=600 -o Dpkg::Options::=--force-confold install -y -qq \
      docker.io docker-cli docker-compose docker-buildx iptables git curl ca-certificates openssl python3 sudo $extra >> "$STATE/first-boot.log" 2>&1; then ok=1; break; fi
    say "      the package source did not answer; trying again"; sleep "$POLL"
  done
  [ "$ok" = 1 ] || stop "the programs could not be installed"
  systemctl enable --now docker || stop "Docker did not start"
  id "$ACCOUNT" >/dev/null 2>&1 || useradd -m -s /bin/bash "$ACCOUNT" || stop "the account $ACCOUNT could not be made"
  usermod -aG docker "$ACCOUNT" || stop "the account $ACCOUNT could not use Docker"
  mark packages
fi

as_account() { ( cd "$1" && shift && runuser -u "$ACCOUNT" -- "$@" ); }

# -- 4 code
if ! done_mark code; then
  begin 4 "Getting the Statecraft code"
  if [ ! -f "$APP/docker-compose.yml" ]; then
    rm -rf "$HOME_DIR/app.part"; install -d -o "$ACCOUNT" "$HOME_DIR/app.part"
    # A source that cannot send only the newest state gets a full copy.
    as_account "$HOME_DIR/app.part" git clone -q --depth 1 -b "$REF" "$REPO" . \
      || { rm -rf "$HOME_DIR/app.part"; install -d -o "$ACCOUNT" "$HOME_DIR/app.part"; as_account "$HOME_DIR/app.part" git clone -q -b "$REF" "$REPO" .; } \
      || stop "the code could not be downloaded from $REPO"
    rm -rf "$APP"; mv "$HOME_DIR/app.part" "$APP" || stop "the code could not be put in its folder"
  else
    say "      the code is already on the data disk; it is kept"
  fi
  mark code
fi

# get-started.sh installs its start check with sudo. The right leaves when this script ends.
mkdir -p "$(dirname "$SUDOERS")"
printf '%s ALL=(ALL) NOPASSWD:ALL\n' "$ACCOUNT" > "$SUDOERS" && chmod 440 "$SUDOERS"

# -- 5 start
if ! done_mark start; then
  begin 5 "Building and starting every part. This is the long step"
  more=(); [ "$MAP_BUILDER" = no ] || more+=(--with-etl); [ "$TLS" = public ] || more+=(--tls-internal)
  as_account "$APP" env ${EMAIL:+"ACME_EMAIL=$EMAIL"} bash deploy.sh --public-url "https://$HOST" --media-ip "$ADDRESS" ${more[@]+"${more[@]}"} >> "$STATE/first-boot.log" 2>&1 \
    || stop "deploy.sh did not finish. Its lines are in $STATE/first-boot.log"
  mark start
fi

# -- 6 sizes
if ! done_mark sizes; then
  begin 6 "Fitting the memory of each part to this machine"
  as_account "$APP" env CGA_SYSTEM_CHANGES=yes bash get-started.sh --rederive --no-pull --no-host-units >> "$STATE/first-boot.log" 2>&1 || say "      the sizes were not all applied; the next start of the machine tries again"
  as_account "$APP" bash get-started.sh --install-boot-unit >> "$STATE/first-boot.log" 2>&1 || say "      the check at each start was not installed"
  mark sizes
fi

# -- 7 answer
begin 7 "Waiting for the first start screen"
code=""
for _ in $(seq 1 60); do
  code="$(curl -s -o /dev/null --max-time 20 -w '%{http_code}' -H "Host: $HOST" -H 'X-Forwarded-Proto: https' -H 'Accept: text/html' http://127.0.0.1:8080/first-start)"
  [ "$code" != 200 ] || break
  sleep "$POLL"
done
[ "$code" = 200 ] || stop "the first start screen does not answer on the machine (last answer: ${code:-none})"
say "      the first start screen answers on the machine"
insecure=(); [ "$TLS" = public ] || insecure=(-k)
code=""
for _ in $(seq 1 30); do
  code="$(curl -s ${insecure[@]+"${insecure[@]}"} -o /dev/null --max-time 20 -w '%{http_code}' --resolve "$HOST:443:127.0.0.1" "https://$HOST/first-start")"
  [ "$code" != 200 ] || break
  sleep "$POLL"
done
if [ "$code" = 200 ]; then say "READY: https://$HOST/first-start"
else say "READY on the machine. The public address has no certificate yet: point $HOST, auth.$HOST and rtc.$HOST at $ADDRESS. The certificate then comes by itself."; fi
mark answer
printf 'total\t%s\n' "$(( $(date +%s) - T0 ))" >> "$STATE/steps.tsv"
: > "$STATE/done"
systemctl disable "$UNIT" >/dev/null 2>&1 || true
exit 0
