#!/usr/bin/env bash
# Light install for a small board (light-install lane, W-0722).
#
# For a computer with little memory, such as a Raspberry Pi with 1 GB. It
# downloads a prebuilt app image and the prebuilt interface files of one
# release, checks each download against the release's checksum list, and
# starts only the parts a person and a household need: the web server, the
# app, the database, the cache, one small worker and the scheduler. The
# community part is in the app but dormant. The map-data pipeline, the large
# queue and the model servers are not started. Nothing is built on the box.
#
# get-started.sh runs this by itself when the host is small. To run it by hand,
# from the code folder:
#   bash scripts/install/light-install.sh             install or update the light node
#   bash scripts/install/light-install.sh --dry-run   print every step and download; change nothing
#
# Settings (environment):
#   CGA_VERSION        the release to install (default: the latest release)
#   CGA_RELEASE_BASE   where the release files are (default: the project's releases page)
#   CGA_HOST_MB        the host memory in MB (default: measured)
#   CGA_DOCKER_ROOT    the folder Docker keeps its data in (default: measured)
#   CGA_DISK_SOURCE    the disk that holds that folder, such as /dev/mmcblk0p2 (default: measured)
#   CGA_MAP_DATA       hold (default on a first install): the map data and the communities of Earth
#                      download in the background after the start. leave_out: nothing downloads until
#                      the owner asks in the app. get-started.sh asks and writes the choice (W-0793)
#   CGA_NO_ZRAM=1      do not install compressed memory swap on an SD card
#   CGA_OFFLINE=1      this box has no network (the USB stick, W-0813): the release files are read
#                      from CGA_RELEASE_BASE (a file:// address), the images are already loaded,
#                      and no image is downloaded. The app image is checked by its own checksum
#                      (app_id in images-<version>.txt).
#   CGA_LOCAL_APP=1    this box holds the finished code folder and the app image of the full install, as a box
#                      made from an image does. It then runs those (docker-compose.light-code.yml), so a small
#                      box and a large box have the same code, the same app and the same updates. The setting
#                      stays in .env. No release is read.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="${CGA_APP_DIR:-$(cd "$HERE/../.." && pwd)}"
# shellcheck source=light_lib.sh
. "$HERE/light_lib.sh"

REPO="CosmopolitanCoalition/fair-constitution-app"
DRY=0
for a in "$@"; do
  case "$a" in
    --dry-run) DRY=1 ;;
  esac
done

say()  { printf '%s\n' "$*"; }
fail() { printf '\n%s\n' "$*" >&2; exit 1; }

# The terminal text of the setup flow (W-0770): the same function as in get-started.sh.
# txt KEY "fallback" prints the line KEY of setup_text.env, or the fallback when the file is
# missing. {URL}, {LAN_URL} and {APP_DIR} are filled in from the variables of the same names.
# The language is CGA_SETUP_LANG (get-started.sh asks for it and keeps it in .env); its lines are in
# setup_text.<language>.env. A plain text console does not use a file that says "# console=no".
SETUP_LANG="${CGA_SETUP_LANG:-$(sed -n 's/^CGA_SETUP_LANG=\([A-Za-z-]*\).*/\1/p' "$HERE/../../.env" 2>/dev/null | tail -n 1 || true)}"
TEXT_OWN=""
case "$SETUP_LANG" in
  ""|en|*[!A-Za-z-]*) ;;
  *) [ ! -f "$HERE/setup_text.$SETUP_LANG.env" ] || TEXT_OWN="$HERE/setup_text.$SETUP_LANG.env" ;;
esac
if [ -n "$TEXT_OWN" ] && [ "${TERM:-}" = linux ] && grep -q '^# console=no' "$TEXT_OWN"; then TEXT_OWN=""; fi
txt() {
  local key="$1" text="$2" file line
  shift 2
  for file in "$TEXT_OWN" "$HERE/setup_text.env"; do
    [ -n "$file" ] && [ -f "$file" ] || continue
    line="$(grep -m1 -E "^$key=" "$file" 2>/dev/null | tr -d '\r' || true)"
    [ -n "$line" ] && { text="${line#*=}"; break; }
  done
  text="$(fill_in "$text" '{URL}' "${URL:-}")"
  text="$(fill_in "$text" '{LAN_URL}' "${LAN_URL:-}")"
  text="$(fill_in "$text" '{APP_DIR}' "${APP_DIR:-}")"
  # More words in braces: txt KEY "fallback" '{NAME}' value ...
  while [ "$#" -ge 2 ]; do text="$(fill_in "$text" "$1" "$2")"; shift 2; done
  printf '%s' "$text"
}
# fill_in TEXT NAME VALUE prints TEXT with every NAME replaced by VALUE. It does not use the
# ${text//NAME/VALUE} form: bash 3.2 (macOS) prints the quote marks of a quoted VALUE, and
# bash 5.2 reads an & in an unquoted VALUE as the matched text.
fill_in() {
  local rest="$1" name="$2" value="$3" out="" head
  while :; do
    case "$rest" in *"$name"*) ;; *) break ;; esac
    head=${rest%%"$name"*}
    rest=${rest#*"$name"}
    out=$out$head$value
  done
  printf '%s' "$out$rest"
}
STEP=0
step() { STEP=$((STEP + 1)); say ""; say "$(txt S0_1_light_step "Step {N}." '{N}' "$STEP") $*"; }

# act <plain words> <command...>: runs the command, or in a dry run prints it and runs nothing.
act() {
  local words="$1"; shift
  if [ "$DRY" = "1" ]; then
    say "  $(txt S0_1_light_dry_run_step "[dry run] This step is not run: {WORDS}." '{WORDS}' "$words")"
    say "    \$ $*"
    return 0
  fi
  say "  $words"
  "$@"
}

ENV_FILE="$APP_DIR/.env"
get_env() { [ -f "$ENV_FILE" ] && grep -E "^[[:space:]]*$1=" "$ENV_FILE" | tail -1 | cut -d= -f2- | tr -d '"' || true; }
# set_env KEY VALUE: one line per key in .env. In a dry run it prints the line.
set_env() {
  if [ "$DRY" = "1" ]; then say "  $(txt S0_1_light_dry_run_would_set "[dry run] would set {NAME}={NAME_2} in .env" '{NAME}' "$1" '{NAME_2}' "$2")"; return 0; fi
  if grep -qE "^[[:space:]]*$1=" "$ENV_FILE" 2>/dev/null; then
    awk -v k="$1" -v v="$2" 'BEGIN{d=0} $0 ~ "^[[:space:]]*"k"=" && !d {print k"="v; d=1; next} {print}' "$ENV_FILE" > "$ENV_FILE.tmp" && mv "$ENV_FILE.tmp" "$ENV_FILE"
  else
    printf '%s=%s\n' "$1" "$2" >> "$ENV_FILE"
  fi
}

# download <url> <target>: one file, no build. In a dry run it prints the address only.
download() {
  if [ "$DRY" = "1" ]; then
    say "  $(txt S0_1_light_dry_run_would_download "[dry run] would download {NAME}" '{NAME}' "$1")"
    say "    to $2"
    return 0
  fi
  # With no network, a file that an earlier run put here is used. verify checks it again.
  if [ "${CGA_OFFLINE:-0}" = "1" ] && [ -f "$2" ] && ! curl -fsSL -o /dev/null "$1" 2>/dev/null; then say "  $(txt S0_1_light_using_file_here "Using the file that is here: {NAME}" '{NAME}' "$2")"; return 0; fi
  say "  $(txt S0_1_light_downloading "Downloading {NAME}" '{NAME}' "$1")"
  curl -fsSL --retry 3 -o "$2.part" "$1" || { rm -f "$2.part"; fail "$(txt S0_1_light_download_failed_check_network "The download failed: {NAME}. Check the network and run this again." '{NAME}' "$1")"; }
  mv "$2.part" "$2"
}

# verify <file> <sums file> <name>: refuses a file whose checksum is not the listed one.
verify() {
  # The files of a box with no network were put on it when its image was made. They are not checked again.
  [ "${CGA_OFFLINE:-0}" != "1" ] || return 0
  if [ "$DRY" = "1" ]; then say "  $(txt S0_1_light_dry_run_would_check "[dry run] would check {NAME} against the checksum list" '{NAME}' "$3")"; return 0; fi
  if cga_verify_file "$1" "$2" "$3"; then
    say "  $(txt S0_1_light_checked_matches_checksum_list "Checked: {NAME} matches the checksum list." '{NAME}' "$3")"
    return 0
  fi
  rm -f "$1"
  fail "$(txt S0_1_light_refused_does_not_match "REFUSED: {NAME} does not match the checksum list of release {VERSION}. The file was deleted and nothing was installed. Run this again; if it fails again, the download is damaged or changed." '{NAME}' "$3" '{VERSION}' "$VERSION")"
}

cd "$APP_DIR"

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_measure "Measure this computer.")"
HOST_MB="$(cga_host_mb)"
[ "${HOST_MB:-0}" -gt 0 ] || fail "$(txt S0_1_light_could_not_read_memory "Could not read the memory of this computer. Set CGA_HOST_MB and run this again.")"
ARCH="$(cga_arch)"
case "$ARCH" in arm64|amd64) ;; *) fail "$(txt S0_1_light_computer_prebuilt_images_for "This computer is {ARCH}. The prebuilt images are for arm64 and amd64 only." '{ARCH}' "$ARCH")" ;; esac
BUDGET_PCT="$(get_env HOST_BUDGET_PCT)"; [ -n "$BUDGET_PCT" ] || BUDGET_PCT=80
BOUND_MB="$(cga_light_bound_mb "$HOST_MB" "$BUDGET_PCT" "$(cga_count_supervisors)" "$(cga_count_background)")"
say "  $(txt S0_1_light_memory_mb_processor_type "Memory: {HOST_MB} MB. Processor type: {ARCH}." '{HOST_MB}' "$HOST_MB" '{ARCH}' "$ARCH")"
say "  $(txt S0_1_light_full_install_needs_about "The full install needs about {BOUND_MB} MB. This computer gets the light install:" '{BOUND_MB}' "$BOUND_MB")"
say "  $(txt S0_1_light_your_own_tools_and "your own tools and your household work here. Hosting a community is dormant on this computer.")"

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_disk "Check the disk.")"
DOCKER_ROOT="${CGA_DOCKER_ROOT:-$(docker info --format '{{.DockerRootDir}}' 2>/dev/null || echo /var/lib/docker)}"
DISK_SOURCE="${CGA_DISK_SOURCE:-$(cga_disk_source "$DOCKER_ROOT")}"
ON_SD=0
if cga_disk_is_sd "$DISK_SOURCE"; then
  ON_SD=1
  say "  $(txt S0_1_light_data_on_sd_card "The data is on an SD card ({DISK_SOURCE}). An SD card wears out from many writes." '{DISK_SOURCE}' "$DISK_SOURCE")"
  say "  $(txt S0_1_light_database_and_logs_set "The database and the logs are set to write less. A power cut can lose the last second of changes.")"
  say "  $(txt S0_1_light_usb_disk_or_ssd "A USB disk or an SSD lasts longer. You can move the data there later.")"
else
  say "  $(txt S0_1_light_data_on_normal_write "The data is on {DISK_SOURCE}. The normal write settings stay." '{DISK_SOURCE}' "${DISK_SOURCE:-a disk that is not an SD card}")"
fi

LOCAL_APP="${CGA_LOCAL_APP:-$(get_env CGA_LOCAL_APP)}"
LOCAL_IMAGE="${CGA_LOCAL_IMAGE:-fair-constitution-app-app:latest}"
if [ "$LOCAL_APP" = "1" ]; then
  CGA_OFFLINE=1
  for f in public/build/manifest.json vendor/autoload.php; do
    [ "$DRY" = "1" ] || [ -f "$APP_DIR/$f" ] || fail "$(txt S0_1_light_code_not_complete "The code folder is not complete: {FILE} is missing. Nothing was changed." '{FILE}' "$f")"
  done
fi

# ---------------------------------------------------------------------------
# The release is checked before any setting is written, so a missing release leaves .env
# as it was (found on the first blank Debian machine, 2026-12-16).
if [ "$DRY" != "1" ] && [ "$LOCAL_APP" != "1" ] && [ -z "${CGA_VERSION:-}" ] && [ -z "$(get_env CGA_VERSION 2>/dev/null | tr -d '[:space:]')" ]; then
  _rel="${CGA_RELEASE_BASE:-https://github.com/$REPO/releases}"
  curl -fsSL --retry 3 -o /dev/null "$_rel/latest/download/VERSION" \
    || fail "$(txt S0_1_light_no_release_could_read "No release could be read from {ADDRESS}. Nothing was changed. Set CGA_VERSION, or run:  ./get-started.sh --full" '{ADDRESS}' "$_rel")"
fi
step "$(txt S0_1_light_step_settings "Write the light settings to .env.")"
NEW_ENV=0
if [ ! -f "$ENV_FILE" ]; then
  act "$(txt S0_1_light_act_create_env_from_the "Create .env from the defaults")" cp "$APP_DIR/.env.example" "$ENV_FILE"
  NEW_ENV=1
fi
# The map data and the communities of Earth (W-0793): a named choice is written; a first install with
# no choice holds them; an installed box keeps its setting.
MAP_DATA="${CGA_MAP_DATA:-}"
case "$MAP_DATA" in hold|leave_out) ;; *) MAP_DATA=""; [ "$NEW_ENV" != "1" ] || MAP_DATA=hold ;; esac
[ -z "$MAP_DATA" ] || set_env CGA_MAP_DATA "$MAP_DATA"
if [ "$LOCAL_APP" = "1" ]; then
  set_env COMPOSE_FILE docker-compose.light.yml:docker-compose.light-code.yml
  set_env CGA_LOCAL_APP 1
else
  set_env COMPOSE_FILE docker-compose.light.yml
fi
set_env COMPOSE_PROFILES light
set_env CGA_INSTALL_PROFILE light
set_env CGA_MEM_PROFILE light
set_env CGA_LIGHT_BOUND_MB "$BOUND_MB"
# The community engines and the world's clocks have nothing to do on this box.
set_env CGA_ENGINE_PUMPS false
set_env CGA_CLOCKS_FROZEN true
set_env REDIS_QUEUE_HOST redis
set_env HOST_BUDGET_PCT "$BUDGET_PCT"
# The database password. .env.example leaves it empty, and the compose file refuses to
# start the database without one. A first install chooses a random one; an existing
# password is never changed (the database volume was made with it).
if [ -z "$(get_env DB_PASSWORD | sed 's/#.*//' | tr -d '[:space:]')" ]; then
  if [ "$DRY" = "1" ]; then
    say "  $(txt S0_1_light_dry_run_would_choose "[dry run] would choose a random database password and set DB_PASSWORD in .env")"
  else
    # A box made from the finished system hands over the password its database got (see get-started.sh).
    case "${CGA_FIRST_DB_PASSWORD:-}" in
      ""|*[!0-9a-f]*) first_pw="" ;;
      *) first_pw="$CGA_FIRST_DB_PASSWORD"; [ "${#first_pw}" -ge 32 ] || first_pw="" ;;
    esac
    [ -n "$first_pw" ] || first_pw="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"
    set_env DB_PASSWORD "$first_pw"; first_pw=""
    say "  $(txt S0_1_db_password "Chose a random database password (DB_PASSWORD in .env).")"
  fi
fi
SWAP_FACTOR=1
while IFS='=' read -r k v; do
  [ -n "$k" ] || continue
  case "$k" in
    LIGHT_BUDGET_MB) say "  $(txt S0_1_light_memory_budget_for_app "Memory budget for the app: {MB} MB." '{MB}' "$v")" ;;
    LIGHT_NEEDS_MB) : ;;
    LIGHT_BELOW_MINIMUM) say "  $(txt S0_1_light_computer_below_smallest_size "This computer is below the smallest size the light install is planned for ({MB} MB). It runs, slowly." '{MB}' "$v")" ;;
    *) set_env "$k" "$v" ;;
  esac
done < <(cga_light_caps "$HOST_MB" "$BUDGET_PCT")
while IFS='=' read -r k v; do
  [ -n "$k" ] && set_env "$k" "$v"
done < <(cga_sd_write_options "$ON_SD")
# The addresses of the setup page (W-0770). CGA_LAN_URL (no path) is the address another device
# on the home network uses; it is written on every run, so a new address from the router reaches
# the app (config('cga.lan_url')). An address that cannot be read leaves the old value as it is.
PORT="$(get_env NGINX_HOST_PORT | sed 's/#.*//' | tr -d '[:space:]')"
PORT="${PORT##*:}"
[ -n "$PORT" ] || PORT=8080
URL="http://localhost:$PORT/setup"
LAN_IP="$(cga_lan_ip)"
LAN_URL=""
if [ -n "$LAN_IP" ]; then
  LAN_URL="http://$LAN_IP:$PORT/setup"
  set_env CGA_LAN_URL "http://$LAN_IP:$PORT"
fi

# ---------------------------------------------------------------------------
if [ "$LOCAL_APP" = "1" ]; then
  # The code folder is the release, and the app image is the one of the full install.
  set_env CGA_RELEASE_DIR .
  set_env CGA_APP_IMAGE "$LOCAL_IMAGE"
  mkdir -p "$APP_DIR/public/media/Subjects"
  if [ -z "$(get_env POSTGIS_IMAGE)" ] && [ "$DRY" != "1" ] \
    && ! docker image inspect imresamu/postgis:17-3.5 >/dev/null 2>&1 && docker image inspect postgis/postgis:17-3.5 >/dev/null 2>&1; then
    set_env POSTGIS_IMAGE postgis/postgis:17-3.5
  fi
else
step "$(txt S0_1_light_step_release "Find the release.")"
BASE="${CGA_RELEASE_BASE:-https://github.com/$REPO/releases}"
VERSION="${CGA_VERSION:-}"
if [ -z "$VERSION" ]; then
  if [ "$DRY" = "1" ]; then
    say "  $(txt S0_1_light_dry_run_would_read "[dry run] would read the latest version from {PATH}/latest/download/VERSION" '{PATH}' "$BASE")"
    VERSION="(latest)"
  else
    VERSION="$(curl -fsSL --retry 3 "$BASE/latest/download/VERSION" | tr -d '[:space:]')" || fail "$(txt S0_1_light_could_not_read_latest "Could not read the latest version from {PATH}. Set CGA_VERSION and run this again." '{PATH}' "$BASE")"
  fi
fi
case "$VERSION" in (*/*|*..*) fail "$(txt S0_1_light_version_not_version_name "The version '{VERSION}' is not a version name." '{VERSION}' "$VERSION")" ;; esac
say "  $(txt S0_1_light_release "Release: {VERSION}" '{VERSION}' "$VERSION")"
if [ "$VERSION" = "(latest)" ]; then REL_URL="$BASE/latest/download"; else REL_URL="$BASE/download/v$VERSION"; fi
REL_DIR="$APP_DIR/release/$VERSION"
act "$(txt S0_1_light_act_make_release_folder "Make the release folder {FOLDER}" '{FOLDER}' "$REL_DIR")" mkdir -p "$REL_DIR"

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_download "Download the release files and check each one.")"
download "$REL_URL/SHA256SUMS" "$REL_DIR/SHA256SUMS"
for f in "images-$VERSION.txt" "cga-assets-$VERSION.tar.gz"; do
  download "$REL_URL/$f" "$REL_DIR/$f"
  verify "$REL_DIR/$f" "$REL_DIR/SHA256SUMS" "$f"
done

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_unpack "Unpack the interface files (they were built once for every computer).")"
act "$(txt S0_1_light_act_unpack_interface "Unpack the interface files into {FOLDER}" '{FOLDER}' "$REL_DIR/public")" tar -xzf "$REL_DIR/cga-assets-$VERSION.tar.gz" -C "$REL_DIR"
if [ "$DRY" != "1" ] && [ ! -f "$REL_DIR/public/build/manifest.json" ]; then
  fail "$(txt S0_1_light_interface_files_have_no "The interface files of {VERSION} have no manifest. Nothing was started." '{VERSION}' "$VERSION")"
fi
# The web server puts the media folder of this box at public/media/Subjects. It cannot make that
# folder itself, because it opens the interface files read-only.
[ "$DRY" = "1" ] || mkdir -p "$REL_DIR/public/media/Subjects"
set_env CGA_VERSION "$VERSION"
set_env CGA_RELEASE_DIR "./release/$VERSION"

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_image "Choose the app image by its checksum.")"
if [ "$DRY" = "1" ]; then
  say "  $(txt S0_1_light_dry_run_would_read_app "[dry run] would read the app image name and checksum from images-{VERSION}.txt" '{VERSION}' "$VERSION")"
else
  APP_IMAGE="$(awk -F= '$1=="app"{print $2; exit}' "$REL_DIR/images-$VERSION.txt")"
  APP_ID=""
  # With a network, the image is named by its checksum and Docker checks the download. With no network
  # the image is on the box already, from the stick, and it starts as it is.
  if [ "${CGA_OFFLINE:-0}" != "1" ]; then
    case "$APP_IMAGE" in *sha256:*) ;; *) fail "$(txt S0_1_light_images_txt_does_not_name "images-{VERSION}.txt does not name the app image by its checksum. Nothing was started." '{VERSION}' "$VERSION")" ;; esac
  fi
  set_env CGA_APP_IMAGE "$APP_IMAGE"
  # The stick for amd64 carries the database image of the full install, which has another name than the
  # light one. With no network the image that is on this box is the one that starts (W-0813).
  if [ "${CGA_OFFLINE:-0}" = "1" ] && [ -z "$(get_env POSTGIS_IMAGE)" ] \
    && ! docker image inspect imresamu/postgis:17-3.5 >/dev/null 2>&1 && docker image inspect postgis/postgis:17-3.5 >/dev/null 2>&1; then
    set_env POSTGIS_IMAGE postgis/postgis:17-3.5
  fi
  say "  $(txt S0_1_light_app_image "App image: {APP_IMAGE}" '{APP_IMAGE}' "$APP_IMAGE")"
  if [ "${CGA_OFFLINE:-0}" = "1" ]; then :
  else say "  $(txt S0_1_light_docker_checks_image_against "Docker checks the image against this checksum when it downloads it.")"; fi
fi

fi

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_swap "Swap memory.")"
if grep -q "^/dev/zram" /proc/swaps 2>/dev/null; then
  say "  $(txt S0_1_light_compressed_memory_swap_already "Compressed memory swap is already on. It does not write to the SD card.")"
  SWAP_FACTOR=2
elif [ "$ON_SD" = "1" ] && [ "${CGA_NO_ZRAM:-0}" != "1" ] && [ "${CGA_OFFLINE:-0}" != "1" ] && command -v apt-get >/dev/null 2>&1; then
  if command -v zramctl >/dev/null 2>&1 && zramctl 2>/dev/null | grep -q zram; then
    say "  $(txt S0_1_light_compressed_memory_swap_already "Compressed memory swap is already on. It does not write to the SD card.")"
    SWAP_FACTOR=2
  else
    say "  $(txt S0_1_light_swap_on_sd_card "Swap on an SD card wears it out. Compressed memory swap (zram) keeps it in memory instead.")"
    # A failed install (no network, no sudo) does not stop the node: it runs without swap.
    if act "$(txt S0_1_light_act_install_compressed_memory_swap "Install compressed memory swap")" sudo apt-get install -y zram-tools; then
      SWAP_FACTOR=2
    else
      say "  $(txt S0_1_light_compressed_memory_swap_could "Compressed memory swap could not be installed. The install goes on without swap.")"
    fi
  fi
else
  say "  $(txt S0_1_light_no_change_swap "No change to swap.")"
fi
# With compressed swap each service may use as much again in swap; without it, none.
for k in POSTGRES_MEM_LIMIT MEM_APP MEM_WORKER MEM_SCHEDULER MEM_REDIS_CACHE MEM_NGINX; do
  v="$(cga_light_caps "$HOST_MB" "$BUDGET_PCT" | awk -F= -v k="$k" '$1==k{print $2}')"
  set_env "${k}_SWAP" "$(( ${v%m} * SWAP_FACTOR ))m"
done

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_start "Start the light node.")"
[ "${CGA_OFFLINE:-0}" = "1" ] || act "$(txt S0_1_light_act_download_the_images_no "Download the images (no build)")" docker compose --env-file "$ENV_FILE" pull
# The app key is made here, as get-started.sh makes it: the web app cannot write the settings file.
if [ "$DRY" != "1" ] && [ -z "$(get_env APP_KEY | sed 's/#.*//' | tr -d '[:space:]')" ]; then
  set_env APP_KEY "base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
fi
# --remove-orphans stops the services of a full install (etl, horizon, matrix and
# the others) when a box changes to the light install.
act "$(txt S0_1_light_act_start_the_six_light "Start the six light services (no build)")" docker compose --env-file "$ENV_FILE" up -d --no-build --remove-orphans
act "$(txt S0_1_light_act_load_or_update_the "Load or update the database")" docker compose exec -T app php artisan migrate --force
act "$(txt S0_1_light_act_store_the_settings_for "Store the settings for fast start")" docker compose exec -T app php artisan config:cache
# The list of all addresses, made one time and not at each request: a page of a Raspberry Pi 3 answers in a quarter
# of the time (2026-12-30). Each install and each update makes it again.
[ "$DRY" = "1" ] || docker compose exec -T app php artisan route:cache >/dev/null || true
# On the disk now (W-0794): a power cut some seconds later left this file empty.
[ "$DRY" = "1" ] || docker compose exec -T app sync bootstrap/cache/config.php bootstrap/cache >/dev/null 2>&1 || true
act "$(txt S0_1_light_act_restart_the_worker_and "Restart the worker and the scheduler with the new settings")" docker compose restart worker scheduler
# Docker can lose the state of a container that it restarts on a busy box, and then stops each new start for ever
# (Discovery, 2026-12-31). A new container of the same part runs.
if [ "$DRY" != "1" ]; then
  sleep 10
  for part in worker scheduler; do
    [ -z "$(docker compose ps -q --status restarting "$part" 2>/dev/null)" ] || docker compose up -d --no-deps --no-build --force-recreate "$part" || true
  done
fi

# ---------------------------------------------------------------------------
step "$(txt S0_1_light_step_done "Done.")"
if [ "$DRY" = "1" ]; then
  say "  $(txt S0_1_light_dry_run_nothing_was "[dry run] nothing was changed. The node would answer at {URL}" '{URL}' "$URL")"
  if [ -n "$LAN_URL" ]; then say "  $(txt S0_1_light_dry_run_and_from "[dry run] and from another device on this network at {LAN_URL}" '{LAN_URL}' "$LAN_URL")"; fi
else
  say "  $(txt S0_1_light_ready "The node answers. Open {URL}")"
  if [ -n "$LAN_URL" ]; then say "  $(txt S0_1_lan "From another device on this network: {LAN_URL}")"; fi
  say "  $(txt S0_1_light_host_community_install_on "To host a community, install on a computer with at least {BOUND_MB} MB of memory." '{BOUND_MB}' "$BOUND_MB")"
fi
