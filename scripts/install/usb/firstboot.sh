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
#   3 images    the container images this PC starts, one unit for each file (docker load). A PC with
#               too little memory for the full install gets the light install (light_lib.sh says
#               which, the same rule as get-started.sh)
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
# keep = it stays), BOARD (pi = a Raspberry Pi card, scripts/install/pi/build-pi.sh: the network and
# the package sources of Raspberry Pi OS stay as they are in step 9).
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
LIGHT_VERSION=""
BOARD=""
if [ -f "$PAYLOAD/usb.conf" ]; then
  while IFS='=' read -r key value; do
    value="$(printf '%s' "$value" | tr -d '\r')"
    case "$key" in
      ACCOUNT)   [[ $value =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] && ACCOUNT="$value" ;;
      APP_DIR)   [[ $value =~ ^/[A-Za-z0-9._/-]{1,200}$ && $value != *..* ]] && APP_DIR="$value" ;;
      SUDO_MODE) [[ $value == keep || $value == firstboot ]] && SUDO_MODE="$value" ;;
      LIGHT_VERSION) [[ $value =~ ^usb-[0-9a-f]{4,40}$ ]] && LIGHT_VERSION="$value" ;;
      BOARD)     [[ $value == pi ]] && BOARD="$value" ;;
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
# A stop line stays on the first screen: the login line that follows prints this file.
ISSUE="$ROOT/etc/issue.d/statecraft.issue"
rm -f "$ISSUE" 2>/dev/null
stop_screen() { mkdir -p "$ROOT/etc/issue.d" && printf '\nStatecraft stopped: %s\n%s\n\n' "$1" "$2" > "$ISSUE"; }
stop() {
  local next="The box runs this again at its next start and goes on after the last finished step. The log: $LOG"
  say "STOPPED: $2"; say "$next"; stop_screen "$2" "$next"; exit "$1"
}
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

# The install kind: full, or light on a PC with too little memory for the full set. It is chosen one
# time and kept. A stick with no light install gives the full install, which says so when it does
# not fit.
KIND=full
if [ -f "$STATE/kind" ]; then
  KIND="$(cat "$STATE/kind")"
elif [ -n "$LIGHT_VERSION" ] && [ -f "$PAYLOAD/light_lib.sh" ]; then
  KIND="$(bash -c '. "$1"; cga_install_mode "$(cga_host_mb)" 80' _ "$PAYLOAD/light_lib.sh" 2>/dev/null)"
fi
[ "$KIND" = light ] || KIND=full
printf '%s\n' "$KIND" > "$STATE/kind"
if [ "$KIND" = light ]; then say "This PC gets the light install: your own tools and your household. The full install needs more memory."; fi
# wanted FILE: does this install kind start an image of this file? The third column of images.list
# says full, light or both. A list with two columns (an older stick) is for the full install.
wanted() { awk -F'\t' -v f="$1" -v k="$KIND" '$1 == f { s = ($3 == "" ? "full" : $3); if (s == k || s == "both") y = 1 } END { exit !y }' "$PAYLOAD/images/images.list"; }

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
  # A PC that lost its power in the middle of this step has packages that are half set up, and the
  # package program refuses every install until they are finished (virtual PC, 2026-12-22).
  dpkg --force-confdef --force-confold --configure -a >> "$LOG" 2>&1 || true
  apt_local install -y --no-install-recommends --fix-broken >> "$LOG" 2>&1 || true
  # shellcheck disable=SC2086
  apt_local install -y --no-install-recommends $pkgs || stop 3 "the programs of the stick could not be installed"
  systemctl enable --now docker || stop 3 "Docker did not start"
  usermod -aG docker "$ACCOUNT" || stop 3 "the account $ACCOUNT could not join the docker group"
  mark packages
fi

# -- 3 images -----------------------------------------------------------------------------------
if ! done_mark images; then
  total=0
  for f in "$PAYLOAD"/images/*.tar "$PAYLOAD"/images/*.tar.zst; do [ -f "$f" ] && wanted "$(basename "$f")" && total=$((total + 1)); done
  n=$(find "$STATE" -maxdepth 1 -name 'image-*.done' 2>/dev/null | wc -l | tr -d ' '); total=$((total + n))
  for f in "$PAYLOAD"/images/*.tar "$PAYLOAD"/images/*.tar.zst; do
    [ -f "$f" ] || continue
    b=$(basename "$f")
    # A file this PC does not start leaves the disk at once.
    wanted "$b" || { rm -f "$f"; continue; }
    n=$((n + 1))
    if done_mark "image-$b"; then continue; fi
    say "[3/$STEPS] Loading container image $n of $total: $b ($(elapsed))"
    docker load -i "$f" >> "$LOG" 2>&1 || stop 3 "the container image $b could not be loaded"
    mark "image-$b"
    rm -f "$f"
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

# The full install keeps the PHP libraries in a volume of Docker, not in the code folder. The volume is
# made here with the names Compose gives it and is filled from the stick, so the start program of
# the app finds them and asks no network. The light install has them inside its app image.
if ! done_mark libraries; then
  if [ "$KIND" = full ] && [ -f "$APP/vendor/autoload.php" ]; then
    project="$(basename "$APP_DIR")"
    tool="$(awk -F'\t' '$2 ~ /^nginx:/ { print $2; exit }' "$PAYLOAD/images/images.list")"
    if [ -n "$tool" ]; then
      docker volume create --label "com.docker.compose.project=$project" --label com.docker.compose.volume=vendor "${project}_vendor" >> "$LOG" 2>&1 \
        && docker run --rm --network none --entrypoint sh -v "${project}_vendor:/to" -v "$APP/vendor:/from:ro" "$tool" -c 'cp -a /from/. /to/' >> "$LOG" 2>&1 \
        || stop 3 "the libraries could not be put in their volume"
    fi
  fi
  mark libraries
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
  # The room voice needs programs of the network, so it waits for a run of get-started.sh with a
  # network. The screen opens in step 8, after the base is loaded.
  light=()
  [ "$KIND" != light ] || light=("CGA_OFFLINE=1" "CGA_VERSION=$LIGHT_VERSION" "CGA_RELEASE_BASE=file:///opt/statecraft-usb/release")
  as_account env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no ${light[@]+"${light[@]}"} bash get-started.sh --no-pull "--$KIND" >> "$LOG" 2>&1 \
    || stop 3 "Statecraft did not start. The lines of get-started.sh are in the log"
  mark start
fi

# -- 7 map --------------------------------------------------------------------------------------
load_state() { as_account docker compose exec -T app php artisan baseline:fetch --state 2>/dev/null | tr -d '\r' | sed -n 's/.*"state":"\([a-z]*\)".*/\1/p' | head -n 1; }
if ! done_mark map; then
  marks="$APP/storage/app/baseline/load"
  tables=$(grep -c . "$APP/storage/app/baseline/out/baseline_spec.tsv" 2>/dev/null || echo 0)
  state="$(load_state)"
  # After a power cut this step runs while the app still starts. It waits until the app gives an answer.
  waited=0
  while [ -z "$state" ] && [ "$waited" -lt 20 ]; do
    [ "$waited" != 0 ] || say "[7/$STEPS] Waiting for Statecraft to start ($(elapsed))"
    waited=$((waited + 1)); sleep "$POLL"; state="$(load_state)"
  done
  if [ "$state" != loaded ] && [ "$state" != loading ]; then
    say "[7/$STEPS] Loading the base: the communities and the map data, $tables tables ($(elapsed))"
    # After a power cut the database can start later than the app. The app then says that nothing runs, and
    # a moment later that the load of before the cut is there (virtual PC, 2026-12-23). So a refusal is
    # not the end: a load that goes on is followed, and the question is asked again for a while.
    tries=0
    until as_account docker compose exec -T app php artisan baseline:fetch >> "$LOG" 2>&1; do
      state="$(load_state)"
      if [ "$state" = loaded ] || [ "$state" = loading ]; then break; fi
      tries=$((tries + 1)); [ "$tries" -lt 10 ] || stop 4 "the load of the base did not start"
      sleep "$POLL"
    done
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
rm -f "$APT_LIST"
if [ "$BOARD" = pi ]; then
  # Raspberry Pi OS has its own network service (DHCP on a cable) and its own package sources.
  say "[9/$STEPS] The network and the package sources of Raspberry Pi OS stay as they are."
else
  mkdir -p "$ROOT/etc/systemd/network" "$ROOT/etc/apt"
  printf '[Match]\nName=en* eth*\n\n[Network]\nDHCP=yes\n' > "$ROOT/etc/systemd/network/80-statecraft-dhcp.network"
  systemctl enable --now systemd-networkd >> "$LOG" 2>&1 || say "The network service did not start. Plug in a network cable and restart the box."
  printf 'deb http://deb.debian.org/debian trixie main non-free-firmware\ndeb http://deb.debian.org/debian trixie-updates main non-free-firmware\ndeb http://security.debian.org/debian-security trixie-security main non-free-firmware\n' > "$ROOT/etc/apt/sources.list"
fi
: > "$STATE/done"
systemctl disable statecraft-firstboot.service >> "$LOG" 2>&1 || true
rm -rf "$PAYLOAD"
say "This box is ready. The screen shows Statecraft. ($(elapsed))"
exit 0
