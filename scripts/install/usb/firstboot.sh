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
#   5 baseline  the map baseline files go to the baseline folder of the app. A small stick (the line
#               BASELINE=0 of usb.conf) carries none: steps 5 and 9 say so and the app downloads
#               them in the background when the box has a network (CGA_MAP_DATA=hold)
#   6 start     get-started.sh starts every part (no code update, no interface build, no question)
#               With a stick that carries the voice of the box, the speech service starts here too, so
#               the setup on the screen speaks with no network (docker-compose.speech.yml).
#   7 screen    the full-screen display. With no account on the box, its first page is the
#               Statecraft intro (the first start), then the home page
#   8 network   the network by DHCP and the package sources
#   9 map       the load of the base starts: the communities and the map data. It runs in the
#               background while the person sets up the box. The load program checks every row
#               count against the manifest. Then the files of the stick leave the disk
#
# Settings come from usb.conf beside this file (build-usb.sh writes it), then from box.conf (late.sh
# writes the account and the language the person chose in the installer): ACCOUNT, APP_DIR,
# SUDO_MODE (firstboot = the account may use sudo with no password only while this script runs;
# keep = it stays), BOARD (pi = a Raspberry Pi card, scripts/install/pi/build-pi.sh: the network and
# the package sources of Raspberry Pi OS stay as they are in step 8).
#   FIRSTBOOT_ROOT          every path under this folder (for the tests)
#   FIRSTBOOT_POLL_SECONDS  the wait between two looks at the load (default 30)
#   FIRSTBOOT_SCREEN_SECONDS  the head start of the screen before the load (default 60)
set -uo pipefail

ROOT="${FIRSTBOOT_ROOT:-}"
PAYLOAD="$ROOT/opt/statecraft-usb"
STATE="$ROOT/var/lib/statecraft-firstboot"
POLL="${FIRSTBOOT_POLL_SECONDS:-30}"
STEPS=9
mkdir -p "$STATE"
LOG="$STATE/firstboot.log"
T0=$(date +%s)

# The words of this script ride with it: setup_txt.sh and the setup_text files, in the language the
# maker of the stick chose (the line CGA_SETUP_LANG of usb.conf; none = English).
# On a PC the person chose their language in the installer: late.sh wrote it to box.conf.
SETUP_TXT_DIR="$PAYLOAD"; SETUP_TXT_ENV="$PAYLOAD/usb.conf"
if grep -q '^CGA_SETUP_LANG=' "$PAYLOAD/box.conf" 2>/dev/null; then SETUP_TXT_ENV="$PAYLOAD/box.conf"; fi
# shellcheck source=scripts/install/setup_txt.sh
if [ -f "$PAYLOAD/setup_txt.sh" ]; then . "$PAYLOAD/setup_txt.sh"; else _txt_lang=""; txt() { local t="$2"; shift 2; while [ $# -ge 2 ]; do t="${t//"$1"/"$2"}"; shift 2; done; printf '%s' "$t"; }; fi
[ -z "$_txt_lang" ] || export CGA_SETUP_LANG="$_txt_lang"

ACCOUNT=statecraft
APP_DIR=/srv/statecraft/app
SUDO_MODE=firstboot
LIGHT_VERSION=""
BOARD=""
BASELINE=1
for conf in usb.conf box.conf; do
  [ -f "$PAYLOAD/$conf" ] || continue
  while IFS='=' read -r key value; do
    value="$(printf '%s' "$value" | tr -d '\r')"
    case "$key" in
      ACCOUNT)   [[ $value =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] && ACCOUNT="$value" ;;
      APP_DIR)   [[ $value =~ ^/[A-Za-z0-9._/-]{1,200}$ && $value != *..* ]] && APP_DIR="$value" ;;
      SUDO_MODE) [[ $value == keep || $value == firstboot ]] && SUDO_MODE="$value" ;;
      LIGHT_VERSION) [[ $value =~ ^usb-[0-9a-f]{4,40}$ ]] && LIGHT_VERSION="$value" ;;
      BASELINE)  [[ $value == 0 ]] && BASELINE=0 ;;
      BOARD)     [[ $value == pi ]] && BOARD="$value" ;;
    esac
  done < "$PAYLOAD/$conf"
done
APP="$ROOT$APP_DIR"
SUDOERS="$ROOT/etc/sudoers.d/statecraft-firstboot"
APT_LIST="$ROOT/etc/apt/sources.list.d/statecraft-usb.list"

say() {
  local line
  line="$(date '+%F %T') $*"
  printf '%s\n' "$line" >> "$LOG"
  printf '%s\n' "$line"
}
elapsed() { txt S0_1_minutes "{N} min" '{N}' "$(( ($(date +%s) - T0) / 60 ))"; }
# A stop line stays on the first screen: the login line that follows prints this file.
ISSUE="$ROOT/etc/issue.d/statecraft.issue"
rm -f "$ISSUE" 2>/dev/null
stop_screen() { mkdir -p "$ROOT/etc/issue.d" && printf '\n%s\n%s\n\n' "$(txt S0_1_stopped_screen "Statecraft stopped: {REASON}" '{REASON}' "$1")" "$2" > "$ISSUE"; }
stop() {
  local next; next="$(txt S0_1_usb_next_start "The box runs this again at its next start and goes on after the last finished step. The log: {LOG}" '{LOG}' "$LOG")"
  say "$(txt S0_1_stopped "STOPPED: {REASON}" '{REASON}' "$2")"; say "$next"; stop_screen "$2" "$next"; exit "$1"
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

if [ -f "$STATE/done" ]; then say "$(txt S0_1_usb_first_start_box_finished "The first start of this box is finished. Nothing to do.")"; exit 0; fi
[ -d "$PAYLOAD" ] || stop 2 "$(txt S0_1_usb_files_stick_not_at "the files of the stick are not at {FOLDER}" '{FOLDER}' "$PAYLOAD")"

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
if [ "$KIND" = light ]; then say "$(txt S0_1_usb_pc_gets_light_install "This PC gets the light install: your own tools and your household. The full install needs more memory.")"; fi
# wanted FILE: does this install kind start an image of this file? The third column of images.list
# says full, light or both. A list with two columns (an older stick) is for the full install.
wanted() { awk -F'\t' -v f="$1" -v k="$KIND" '$1 == f { s = ($3 == "" ? "full" : $3); if (s == k || s == "both") y = 1 } END { exit !y }' "$PAYLOAD/images/images.list"; }

# -- 1 check ------------------------------------------------------------------------------------
if ! done_mark check; then
  [ -f "$PAYLOAD/PAYLOAD.sha256" ] || stop 5 "$(txt S0_1_usb_checksum_list_payload_sha256 "the checksum list PAYLOAD.sha256 is missing")"
  total=$(grep -c . "$PAYLOAD/PAYLOAD.sha256")
  say "[1/$STEPS] $(txt S0_1_usb_checking_files_stick "Checking the {TOTAL} files of the stick" '{TOTAL}' "$total")"
  n=0
  while read -r want name <&3; do
    [ -n "$want" ] || continue
    name="${name#\*}"
    n=$((n + 1))
    case "$name" in /*|*..*) stop 5 "$(txt S0_1_usb_file_name_checksum_list "a file name of the checksum list is not plain: file {N}" '{N}' "$n")" ;; esac
    [ -f "$PAYLOAD/$name" ] || stop 5 "$(txt S0_1_usb_file_stick_missing "a file of the stick is missing: {NAME}" '{NAME}' "$name")"
    got=$(sha256sum "$PAYLOAD/$name" | cut -d' ' -f1)
    [ "$got" = "$want" ] || stop 5 "$(txt S0_1_usb_file_stick_changed "a file of the stick changed: {NAME}" '{NAME}' "$name")"
    say "[1/$STEPS] $(txt S0_1_usb_checked "checked {N} of {TOTAL}: {NAME}" '{N}' "$n" '{TOTAL}' "$total" '{NAME}' "$name") ($(elapsed))"
  done 3< "$PAYLOAD/PAYLOAD.sha256"
  mark check
fi

# -- 2 packages ---------------------------------------------------------------------------------
if ! done_mark packages; then
  say "[2/$STEPS] $(txt S0_1_usb_installing_programs_stick_docker "Installing the programs of the stick (Docker and the screen programs). No network is used.") ($(elapsed))"
  mkdir -p "$(dirname "$APT_LIST")"
  printf 'deb [trusted=yes] file:%s ./\n' "/opt/statecraft-usb/debs" > "$APT_LIST"
  pkgs=$(grep -Ev '^[[:space:]]*(#|$)' "$PAYLOAD/packages.list" | tr -d '\r' | tr '\n' ' ')
  apt_local update 2>&1 | tee -a "$LOG" || stop 3 "$(txt S0_1_usb_package_list_stick_could "the package list of the stick could not be read")"
  # A PC that lost its power in the middle of this step has packages that are half set up, and the
  # package program refuses every install until they are finished (virtual PC, 2026-12-22).
  dpkg --force-confdef --force-confold --configure -a >> "$LOG" 2>&1 || true
  apt_local install -y --no-install-recommends --fix-broken >> "$LOG" 2>&1 || true
  # shellcheck disable=SC2086
  apt_local install -y --no-install-recommends $pkgs 2>&1 | tee -a "$LOG" || stop 3 "$(txt S0_1_usb_programs_stick_could_not "the programs of the stick could not be installed")"
  systemctl enable --now docker || stop 3 "$(txt S0_1_usb_docker_did_not_start "Docker did not start")"
  usermod -aG docker "$ACCOUNT" || stop 3 "$(txt S0_1_usb_account_could_not_join "the account {ACCOUNT} could not join the docker group" '{ACCOUNT}' "$ACCOUNT")"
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
    say "[3/$STEPS] $(txt S0_1_usb_loading_container_image "Loading container image {N} of {TOTAL}: {FILE}" '{N}' "$n" '{TOTAL}' "$total" '{FILE}' "$b") ($(elapsed))"
    docker load -i "$f" >> "$LOG" 2>&1 || stop 3 "$(txt S0_1_usb_container_image_could_not "the container image {FILE} could not be loaded" '{FILE}' "$b")"
    mark "image-$b"
    rm -f "$f"
  done
  mark images
fi

# -- 4 code -------------------------------------------------------------------------------------
if ! done_mark code; then
  say "[4/$STEPS] $(txt S0_1_usb_putting_statecraft_code_in "Putting the Statecraft code in {APP_DIR}" '{APP_DIR}' "$APP_DIR") ($(elapsed))"
  mkdir -p "$APP"
  tar -xzf "$PAYLOAD/code/statecraft-code.tar.gz" -C "$APP" || stop 3 "$(txt S0_1_usb_code_could_not_unpacked "the code could not be unpacked")"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP" || stop 3 "$(txt S0_1_usb_code_folder_could_not "the code folder could not be given to {ACCOUNT}" '{ACCOUNT}' "$ACCOUNT")"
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
        || stop 3 "$(txt S0_1_usb_libraries_could_not_put "the libraries could not be put in their volume")"
    fi
  fi
  mark libraries
fi

# -- 5 baseline ---------------------------------------------------------------------------------
if [ "$BASELINE" = 0 ] && ! done_mark baseline; then
  say "[5/$STEPS] $(txt S0_1_usb_map_data_later "This stick carries no map data. The box downloads it in the background when it has a network.") ($(elapsed))"
  mark baseline; mark map
fi
if ! done_mark baseline; then
  say "[5/$STEPS] $(txt S0_1_usb_putting_map_baseline_files "Putting the map baseline files in the baseline folder of the app") ($(elapsed))"
  mkdir -p "$APP/storage/app/baseline"
  # A large file is on the stick in pieces (build-usb.sh). They are joined here; the load program
  # checks the whole file against the manifest. A stop in the middle joins that file again.
  for first in "$PAYLOAD"/baseline/out/*.cut00; do
    [ -f "$first" ] || continue
    whole="${first%.cut00}"
    if [ ! -f "$whole" ]; then
      cat "$whole".cut[0-9][0-9] > "$whole.part" && mv -f "$whole.part" "$whole" || stop 3 "$(txt S0_1_usb_map_baseline_files_could "the map baseline files could not be moved")"
    fi
    rm -f "$whole".cut[0-9][0-9]
  done
  if [ -d "$PAYLOAD/baseline/out" ]; then
    [ ! -e "$APP/storage/app/baseline/out" ] || stop 3 "$(txt S0_1_usb_baseline_folder_app_already "the baseline folder of the app already holds files")"
    mv "$PAYLOAD/baseline/out" "$APP/storage/app/baseline/out" || stop 3 "$(txt S0_1_usb_map_baseline_files_could "the map baseline files could not be moved")"
  fi
  [ -f "$APP/storage/app/baseline/out/MANIFEST.tsv" ] || stop 3 "$(txt S0_1_usb_map_baseline_has_no "the map baseline has no manifest")"
  chown -R "$ACCOUNT:$ACCOUNT" "$APP/storage/app/baseline" || stop 3 "$(txt S0_1_usb_baseline_folder_could_not "the baseline folder could not be given to {ACCOUNT}" '{ACCOUNT}' "$ACCOUNT")"
  mark baseline
fi

# From here the account uses sudo with no password, for the host services of get-started.sh.
mkdir -p "$(dirname "$SUDOERS")"
printf '%s ALL=(ALL) NOPASSWD:ALL\n' "$ACCOUNT" > "$SUDOERS"
chmod 440 "$SUDOERS"

# -- 6 start ------------------------------------------------------------------------------------
if ! done_mark start; then
  say "[6/$STEPS] $(txt S0_1_usb_starting_every_part_statecraft "Starting every part of Statecraft (the first start of the containers takes some minutes)") ($(elapsed))"
  # The room voice needs programs of the network, so it waits for a run of get-started.sh with a
  # network. The screen opens in step 7.
  light=()
  [ "$KIND" != light ] || light=("CGA_OFFLINE=1" "CGA_VERSION=$LIGHT_VERSION" "CGA_RELEASE_BASE=file:///opt/statecraft-usb/release")
  as_account env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no ${light[@]+"${light[@]}"} bash get-started.sh --no-pull "--$KIND" >> "$LOG" 2>&1 \
    || stop 3 "$(txt S0_1_usb_statecraft_did_not_start "Statecraft did not start. The lines of get-started.sh are in the log")"
  mark start
fi

# The voice of the box, when the stick carries it: the setup on the screen speaks with no network. A fault
# here never stops the install: the setup shows its words, and the log says what failed.
env_put() { # KEY VALUE: one line of .env. Written in place, so its owner and its mode stay.
  local t; t="$(mktemp)" || return 1
  awk -v k="$1" -v v="$2" 'index($0, k "=") == 1 { if (!d) print k "=" v; d = 1; next } { print } END { if (!d) print k "=" v }' "$APP/.env" > "$t" \
    && cat "$t" > "$APP/.env"; local r=$?; rm -f "$t"; return $r
}
voice_on() {
  local file name project tool list
  file="$(find "$PAYLOAD/voice" -maxdepth 1 -name '*.onnx' 2>/dev/null | head -n 1)"; name="$(basename "$file" .onnx)"
  project="$(basename "$APP_DIR")"
  tool="$(awk -F'\t' '$2 ~ /^nginx:/ { print $2; exit }' "$PAYLOAD/images/images.list")"
  [ -n "$file" ] && [ -n "$tool" ] || return 1
  docker volume create --label "com.docker.compose.project=$project" --label com.docker.compose.volume=voice_piper "${project}_voice_piper" || return 1
  docker run --rm --network none --entrypoint sh -v "${project}_voice_piper:/to" -v "$PAYLOAD/voice:/from:ro" "$tool" -c 'cp /from/* /to/' || return 1
  list="$(sed -n 's/^COMPOSE_FILE=//p' "$APP/.env" | tail -n 1 | tr -d "\"' \r")"; [ -n "$list" ] || list=docker-compose.yml
  case ":$list:" in *:docker-compose.speech.yml:*|*:docker-compose.voice-assistant.yml:*) ;; *) env_put COMPOSE_FILE "$list:docker-compose.speech.yml" || return 1 ;; esac
  # A voice of high quality needs more memory than the default of the compose file (cga_voice_sizes).
  env_put VOICE_PIPER_VOICE "$name" && env_put VOICE_PIPER_MEM 1024m || return 1
  as_account docker compose up -d --no-deps piper
}
if [ "$KIND" = full ] && [ -d "$PAYLOAD/voice" ] && ! done_mark voice; then
  voice_on >> "$LOG" 2>&1 || printf 'The voice of the box is not on. The lines above say why.\n' >> "$LOG"
  mark voice
fi

# -- 7 screen -----------------------------------------------------------------------------------
if ! done_mark screen; then
  say "[7/$STEPS] $(txt S0_1_usb_setting_up_screen_box "Setting up the screen of the box") ($(elapsed))"
  KIOSK_YES=1 KIOSK_USER="$ACCOUNT" sh "$APP/scripts/install-kiosk-display.sh" >> "$LOG" 2>&1 || stop 3 "$(txt S0_1_usb_screen_could_not_set "the screen could not be set up")"
  mark screen
fi

# -- 8 network ----------------------------------------------------------------------------------
say "[8/$STEPS] $(txt S0_1_usb_finishing "Finishing") ($(elapsed))"
rm -f "$APT_LIST"
if [ "$BOARD" = pi ]; then
  # Raspberry Pi OS has its own network service (DHCP on a cable) and its own package sources.
  say "[8/$STEPS] $(txt S0_1_usb_network_and_package_sources "The network and the package sources of Raspberry Pi OS stay as they are.")"
else
  mkdir -p "$ROOT/etc/systemd/network" "$ROOT/etc/apt"
  printf '[Match]\nName=en* eth*\n\n[Network]\nDHCP=yes\n' > "$ROOT/etc/systemd/network/80-statecraft-dhcp.network"
  systemctl enable --now systemd-networkd >> "$LOG" 2>&1 || say "$(txt S0_1_usb_network_service_did_not "The network service did not start. Plug in a network cable and restart the box.")"
  printf 'deb http://deb.debian.org/debian trixie main non-free-firmware\ndeb http://deb.debian.org/debian trixie-updates main non-free-firmware\ndeb http://security.debian.org/debian-security trixie-security main non-free-firmware\n' > "$ROOT/etc/apt/sources.list"
fi
# -- 9 map --------------------------------------------------------------------------------------
# The load takes about an hour on a spinning disk, so the person does not wait for it (operator order
# 2026-12-26): the screen is open, and the host step cga-bundle-supervisor carries the load out in the
# background. It goes on after a power cut, checks every row count against the manifest, and the page
# Map data shows the state. This step hands the files over and sees that the load began.
load_state() { as_account docker compose exec -T app php artisan baseline:fetch --state 2>/dev/null | tr -d '\r' | sed -n 's/.*"state":"\([a-z]*\)".*/\1/p' | head -n 1; }
if ! done_mark map; then
  tables=$(grep -c . "$APP/storage/app/baseline/out/baseline_spec.tsv" 2>/dev/null || echo 0)
  # The screen reads its first pages from the same disk, so it gets a head start.
  sleep "${FIRSTBOOT_SCREEN_SECONDS:-60}"
  say "[9/$STEPS] $(txt S0_1_usb_loading_base_communities_and "Loading the base: the communities and the map data, {COUNT} tables" '{COUNT}' "$tables") ($(elapsed))"
  # After a power cut the database can start later than the app, so no answer and a refusal are not the
  # end: the question is asked again for a while (virtual PC, 2026-12-23).
  tries=0; asked=0
  while :; do
    state="$(load_state)"
    case "$state" in loading|loaded) break ;; esac
    if [ "$state" = failed ] && [ "$asked" = 1 ]; then
      stop 4 "$(txt S0_1_usb_load_base_failed_lines "the load of the base failed. The lines of the load are in {APP_DIR}/storage/app/baseline/load.log" '{APP_DIR}' "$APP_DIR")"
    elif [ -z "$state" ]; then
      [ "$tries" != 0 ] || say "[9/$STEPS] $(txt S0_1_usb_waiting_for_statecraft_start "Waiting for Statecraft to start") ($(elapsed))"
    elif [ "$asked" = 0 ]; then
      # Handed over once: the host step takes it at its next look.
      if as_account docker compose exec -T app php artisan baseline:fetch >> "$LOG" 2>&1; then asked=1; fi
    fi
    tries=$((tries + 1)); [ "$tries" -lt 40 ] || stop 4 "$(txt S0_1_usb_load_base_did_not "the load of the base did not start")"
    sleep "$POLL"
  done
  mark map
fi

: > "$STATE/done"
systemctl disable statecraft-firstboot.service >> "$LOG" 2>&1 || true
ready="$(txt S0_1_usb_box_ready_screen_shows "This box is ready. The screen shows Statecraft.") ($(elapsed))"
rm -rf "$PAYLOAD"
say "$ready"
exit 0
