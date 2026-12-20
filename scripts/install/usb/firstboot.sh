#!/usr/bin/env bash
# firstboot.sh - the first start of a box that was installed from the Statecraft stick (W-0813).
#
# statecraft-firstboot.service runs this once, as root, on the first start of the new system. The
# files of the stick are in /opt/statecraft-usb (late.sh copied them). No network is needed and no
# question is asked. Each step is one unit of work with a mark in /var/lib/statecraft-firstboot:
# a run that was stopped goes on after its last finished step. Each line says the step, the count
# and the time since the start. The lines go to the log and to the first screen (the service prints
# them on tty1).
#
#   1 check     every file of the stick against PAYLOAD.sha256; a changed file stops the run (exit 5)
#   2 packages  the Debian packages of the stick (Docker, the screen programs), from the stick only
#   3 images    the container images of the stick, one unit for each file (docker load)
#   4 code      the Statecraft code, with its libraries and its built interface
#   5 baseline  the map baseline files go to the baseline folder of the app
#   6 start     get-started.sh starts every part (no code update, no interface build, no question)
#   7 map       the base loads: the communities and the map data. The load program checks every
#               row count against the manifest; a count that differs stops the run (exit 4)
#   8 screen    the full-screen display. With no account on the box, its first page is the
#               Statecraft intro (the first start), then the home page
#   9 finish    the network by DHCP, the package sources, the files of the stick leave the disk
#
# Settings come from usb.conf beside this file (build-usb.sh writes it): ACCOUNT, APP_DIR,
# SUDO_MODE (firstboot = the account may use sudo with no password only while this script runs;
# keep = it stays).
#   FIRSTBOOT_ROOT          every path under this folder (for the tests)
#   FIRSTBOOT_POLL_SECONDS  the wait between two looks at the load (default 30)
set -uo pipefail

ROOT="${FIRSTBOOT_ROOT:-}"
PAYLOAD="$ROOT/opt/statecraft-usb"
STATE="$ROOT/var/lib/statecraft-firstboot"
POLL="${FIRSTBOOT_POLL_SECONDS:-30}"
STEPS=9
mkdir -p "$STATE"
LOG="$STATE/firstboot.log"
T0=$(date +%s)

ACCOUNT=statecraft
APP_DIR=/srv/statecraft/app
SUDO_MODE=firstboot
if [ -f "$PAYLOAD/usb.conf" ]; then
  while IFS='=' read -r key value; do
    value="$(printf '%s' "$value" | tr -d '\r')"
    case "$key" in
      ACCOUNT)   [[ $value =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] && ACCOUNT="$value" ;;
      APP_DIR)   [[ $value =~ ^/[A-Za-z0-9._/-]{1,200}$ && $value != *..* ]] && APP_DIR="$value" ;;
      SUDO_MODE) [[ $value == keep || $value == firstboot ]] && SUDO_MODE="$value" ;;
    esac
  done < "$PAYLOAD/usb.conf"
fi
APP="$ROOT$APP_DIR"
SUDOERS="$ROOT/etc/sudoers.d/statecraft-firstboot"
APT_LIST="$ROOT/etc/apt/sources.list.d/statecraft-usb.list"

say() {
  local line
  line="$(date '+%F %T') $*"
  printf '%s\n' "$line" >> "$LOG"
  printf '%s\n' "$line"
}
elapsed() { echo "$(( ($(date +%s) - T0) / 60 )) min"; }
stop() { say "STOPPED: $2"; say "The box runs this again at its next start and goes on after the last finished step. The log: $LOG"; exit "$1"; }
done_mark() { [ -f "$STATE/$1.done" ]; }
mark() { : > "$STATE/$1.done"; }
# as_account CMD...: the command as the Linux account of the box, in the code folder.
as_account() { ( cd "$APP" && runuser -u "$ACCOUNT" -- "$@" ); }
# The package programs read the stick only: no other source is asked, so no network is used.
apt_local() {
  DEBIAN_FRONTEND=noninteractive apt-get -o "Dir::Etc::sourcelist=$APT_LIST" -o "Dir::Etc::sourceparts=-" \
    -o "APT::Get::List-Cleanup=0" -o "Acquire::Retries=0" "$@"
}

sudo_off() { [ "$SUDO_MODE" = keep ] || rm -f "$SUDOERS"; }
trap sudo_off EXIT

if [ -f "$STATE/done" ]; then say "The first start of this box is finished. Nothing to do."; exit 0; fi
[ -d "$PAYLOAD" ] || stop 2 "the files of the stick are not at $PAYLOAD"

# -- 1 check ------------------------------------------------------------------------------------
if ! done_mark check; then
  [ -f "$PAYLOAD/PAYLOAD.sha256" ] || stop 5 "the checksum list PAYLOAD.sha256 is missing"
  total=$(grep -c . "$PAYLOAD/PAYLOAD.sha256")
  say "[1/$STEPS] Checking the $total files of the stick"
  n=0
  while read -r want name <&3; do
    [ -n "$want" ] || continue
    name="${name#\*}"
    n=$((n + 1))
    case "$name" in /*|*..*) stop 5 "a file name of the checksum list is not plain: file $n" ;; esac
    [ -f "$PAYLOAD/$name" ] || stop 5 "a file of the stick is missing: $name"
    got=$(sha256sum "$PAYLOAD/$name" | cut -d' ' -f1)
    [ "$got" = "$want" ] || stop 5 "a file of the stick changed: $name"
    say "[1/$STEPS] checked $n of $total: $name ($(elapsed))"
  done 3< "$PAYLOAD/PAYLOAD.sha256"
  mark check
fi

# -- 2 packages ---------------------------------------------------------------------------------
if ! done_mark packages; then
  say "[2/$STEPS] Installing the programs of the stick (Docker and the screen programs). No network is used. ($(elapsed))"
  mkdir -p "$(dirname "$APT_LIST")"
  printf 'deb [trusted=yes] file:%s ./\n' "/opt/statecraft-usb/debs" > "$APT_LIST"
  pkgs=$(grep -Ev '^[[:space:]]*(#|$)' "$PAYLOAD/packages.list" | tr -d '\r' | tr '\n' ' ')
  apt_local update || stop 3 "the package list of the stick could not be read"
  # shellcheck disable=SC2086
  apt_local install -y --no-install-recommends $pkgs || stop 3 "the programs of the stick could not be installed"
  systemctl enable --now docker || stop 3 "Docker did not start"
  usermod -aG docker "$ACCOUNT" || stop 3 "the account $ACCOUNT could not join the docker group"
  mark packages
fi

# -- 3 images -----------------------------------------------------------------------------------
if ! done_mark images; then
  total=$(find "$PAYLOAD/images" -maxdepth 1 -name '*.tar' 2>/dev/null | wc -l | tr -d ' ')
  n=0
  for f in "$PAYLOAD"/images/*.tar; do
    [ -f "$f" ] || continue
    n=$((n + 1))
    b=$(basename "$f")
    if done_mark "image-$b"; then continue; fi
    say "[3/$STEPS] Loading container image $n of $total: $b ($(elapsed))"
    docker load -i "$f" >> "$LOG" 2>&1 || stop 3 "the container image $b could not be loaded"
    mark "image-$b"
  done
  mark images
fi

# -- 4 code -------------------------------------------------------------------------------------
if ! done_mark code; then
  say "[4/$STEPS] Putting the Statecraft code in $APP_DIR ($(elapsed))"
  mkdir -p "$APP"
  tar -xzf "$PAYLOAD/code/statecraft-code.tar.gz" -C "$APP" || stop 3 "the code could not be unpacked"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP" || stop 3 "the code folder could not be given to $ACCOUNT"
  mark code
fi

# -- 5 baseline ---------------------------------------------------------------------------------
if ! done_mark baseline; then
  say "[5/$STEPS] Putting the map baseline files in the baseline folder of the app ($(elapsed))"
  mkdir -p "$APP/storage/app/baseline"
  if [ -d "$PAYLOAD/baseline/out" ]; then
    [ ! -e "$APP/storage/app/baseline/out" ] || stop 3 "the baseline folder of the app already holds files"
    mv "$PAYLOAD/baseline/out" "$APP/storage/app/baseline/out" || stop 3 "the map baseline files could not be moved"
  fi
  [ -f "$APP/storage/app/baseline/out/MANIFEST.tsv" ] || stop 3 "the map baseline has no manifest"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP/storage/app/baseline" || stop 3 "the baseline folder could not be given to $ACCOUNT"
  mark baseline
fi

# From here the account uses sudo with no password, for the host services of get-started.sh.
mkdir -p "$(dirname "$SUDOERS")"
printf '%s ALL=(ALL) NOPASSWD:ALL\n' "$ACCOUNT" > "$SUDOERS"
chmod 440 "$SUDOERS"

# -- 6 start ------------------------------------------------------------------------------------
if ! done_mark start; then
  say "[6/$STEPS] Starting every part of Statecraft (the first start of the containers takes some minutes) ($(elapsed))"
  as_account env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 bash get-started.sh --no-pull >> "$LOG" 2>&1 \
    || stop 3 "Statecraft did not start. The lines of get-started.sh are in the log"
  mark start
fi

# -- 7 map --------------------------------------------------------------------------------------
load_state() { as_account docker compose exec -T app php artisan baseline:fetch --state 2>/dev/null | tr -d '\r' | sed -n 's/.*"state":"\([a-z]*\)".*/\1/p' | head -n 1; }
if ! done_mark map; then
  marks="$APP/storage/app/baseline/load"
  tables=$(grep -c . "$APP/storage/app/baseline/out/baseline_spec.tsv" 2>/dev/null || echo 0)
  state="$(load_state)"
  if [ "$state" != loaded ] && [ "$state" != loading ]; then
    say "[7/$STEPS] Loading the base: the communities and the map data, $tables tables ($(elapsed))"
    as_account docker compose exec -T app php artisan baseline:fetch >> "$LOG" 2>&1 || stop 4 "the load of the base did not start"
  fi
  last=-1
  while :; do
    state="$(load_state)"
    loaded=$(find "$marks" -maxdepth 1 -name '*.loaded' 2>/dev/null | wc -l | tr -d ' ')
    if [ "$loaded" != "$last" ] || [ "$state" = loaded ] || [ "$state" = failed ]; then
      say "[7/$STEPS] base: $loaded of $tables tables loaded, state ${state:-unknown} ($(elapsed))"
      last="$loaded"
    fi
    case "$state" in
      loaded) break ;;
      failed) stop 4 "the load of the base failed. The lines of the load are in $APP_DIR/storage/app/baseline/load.log" ;;
    esac
    sleep "$POLL"
  done
  # The load program wrote each table with the count of the manifest and the count it loaded.
  [ -f "$marks/counts.tsv" ] || stop 4 "the load left no list of row counts"
  differ=$(awk -F'\t' '$2 != $3 { n++ } END { print n + 0 }' "$marks/counts.tsv")
  checked=$(grep -c . "$marks/counts.tsv")
  [ "$differ" = 0 ] || stop 4 "$differ tables hold a row count that differs from the manifest"
  say "[7/$STEPS] base loaded: $checked tables, every row count equals the manifest ($(elapsed))"
  mark map
fi

# -- 8 screen -----------------------------------------------------------------------------------
if ! done_mark screen; then
  say "[8/$STEPS] Setting up the screen of the box ($(elapsed))"
  KIOSK_YES=1 KIOSK_USER="$ACCOUNT" sh "$APP/scripts/install-kiosk-display.sh" >> "$LOG" 2>&1 || stop 3 "the screen could not be set up"
  mark screen
fi

# -- 9 finish -----------------------------------------------------------------------------------
say "[9/$STEPS] Finishing ($(elapsed))"
mkdir -p "$ROOT/etc/systemd/network" "$ROOT/etc/apt"
printf '[Match]\nName=en* eth*\n\n[Network]\nDHCP=yes\n' > "$ROOT/etc/systemd/network/80-statecraft-dhcp.network"
systemctl enable --now systemd-networkd >> "$LOG" 2>&1 || say "The network service did not start. Plug in a network cable and restart the box."
rm -f "$APT_LIST"
printf 'deb http://deb.debian.org/debian trixie main non-free-firmware\ndeb http://deb.debian.org/debian trixie-updates main non-free-firmware\ndeb http://security.debian.org/debian-security trixie-security main non-free-firmware\n' > "$ROOT/etc/apt/sources.list"
: > "$STATE/done"
systemctl disable statecraft-firstboot.service >> "$LOG" 2>&1 || true
rm -rf "$PAYLOAD"
say "This box is ready. The screen shows Statecraft. ($(elapsed))"
exit 0
