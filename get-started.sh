#!/usr/bin/env bash
# Cosmopolitan Governance App - get started (macOS / Linux / Raspberry Pi)
#
# Installs nothing by hand: checks Docker, downloads the app, measures the host,
# starts every part, and opens the setup page. It does not ask for a map-data
# folder: the map data page in the app gets the map data.
#
# Run from anywhere (downloads the app for you). Download this file, read it, then run it
# (lane sec-box, W-0661: nothing from the network is piped into a shell). A new Debian has wget and no curl:
#   curl -fsSL -o get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh || wget -O get-started.sh https://raw.githubusercontent.com/CosmopolitanCoalition/fair-constitution-app/main/get-started.sh
#   less get-started.sh
#   bash get-started.sh
#
# Or, if you already downloaded the code, run it from inside that folder:
#   ./get-started.sh                (first run, or normal start)
#   ./get-started.sh --reconfigure  (accepted for older guides; the map-data question is gone)
#   ./get-started.sh --rederive     (re-measure the host and rewrite the derived sizes; never updates code)
#   ./get-started.sh --show-memory  (print the memory plan of this computer as one table; change nothing)
#   ./get-started.sh --no-pull      (start without checking for a code update)
#   ./get-started.sh --boot         (the boot check: when the host's RAM or cores changed, re-derive
#                                    the sizes and recreate the running services; never updates code)
#   ./get-started.sh --install-boot-unit   (Linux + systemd: run the boot check at every boot)
#   ./get-started.sh --print-boot-unit     (print that unit and exit)
#   ./get-started.sh --no-boot-unit        (do NOT arm the boot check this run)
#   ./get-started.sh --light        (the light install for a small board: prebuilt image and interface, nothing built)
#   ./get-started.sh --full         (the full install, even on a small host)
#   ./get-started.sh --dry-run      (print the install choice and every step and download of the light install; change nothing)
#   ./get-started.sh --yes          (ask nothing, also at a terminal: every question gets its default answer)
#   ./get-started.sh --no-map-data  (a light install only: leave out the map data and the communities of Earth;
#                                    get them later in the app. --map-data takes them again. Every full install holds them)
#   ./get-started.sh --lang=es      (the language of these lines; the first run also asks for it)
#   ./get-started.sh --no-host-units    (do NOT install the two optional host services this run)
#   ./get-started.sh --print-host-units (print the two optional host services and exit; change nothing)
#
# The two optional host services (setup flow W-0771, Linux + systemd only, one Y/n question):
#   cga-bundle-supervisor.service  the program runner: it starts and stops the optional programs a
#                                  person chooses in the app (scripts/ops/bundle_supervisor.py)
#   cga-box-firewall.service       the firewall helper (its own question): it watches the ports of
#                                  this box and closes it when the owner says so in the app
#                                  (scripts/ops/box_firewall.py)
#   statecraft-device.service      the device control of this screen (volume, microphone, camera,
#                                  drives); a user service, enabled only when a desktop session runs
# Opt out with --no-host-units or CGA_NO_HOST_UNITS=1.
#
# A FIRST install on a host below the full set's memory need chooses the light install
# by itself and says so (scripts/install/light_lib.sh). An installed box keeps its kind.
#
# A normal setup on Linux + systemd arms the boot check by itself (like earlyoom),
# so a box that resizes itself re-derives on reboot with no hand step. Opt out with
# --no-boot-unit or CGA_NO_BOOT_UNIT=1.
#
# A box that takes code only on the desk's word (GOOD TO PULL) sets CGA_NO_PULL=1
# in .env once, or in the shell; every run then skips the update check.
#
# To preseed without any prompts (automation): set CGA_ARCHIVE_PATH before running.

set -euo pipefail

REPO="CosmopolitanCoalition/fair-constitution-app"
BRANCH="main"
RECONFIGURE=0
REDERIVE_ONLY=0
BOOT=0
BOOT_UNIT=""
NO_BOOT_UNIT="${CGA_NO_BOOT_UNIT:-0}"
NO_PULL="${CGA_NO_PULL:-0}"
NO_HOST_UNITS="${CGA_NO_HOST_UNITS:-0}"
HOST_UNITS=""
INSTALL_KIND=""; DRY_RUN=0
SHOW_MEM=0
SETUP_LANG=""
ASSUME_YES="${CGA_YES:-0}"
MAP_DATA="${CGA_MAP_DATA:-}"
for a in "$@"; do
  case "$a" in
    --reconfigure) RECONFIGURE=1 ;;
    --rederive)    REDERIVE_ONLY=1 ;;
    --no-pull)     NO_PULL=1 ;;
    --boot)        BOOT=1 ;;
    --install-boot-unit) BOOT_UNIT=install ;;
    --print-boot-unit)   BOOT_UNIT=print ;;
    --no-boot-unit) NO_BOOT_UNIT=1 ;;
    --light)       INSTALL_KIND=light ;;   # light-install lane
    --full)        INSTALL_KIND=full ;;    # light-install lane
    --dry-run)     DRY_RUN=1 ;;            # light-install lane
    --no-host-units)    NO_HOST_UNITS=1 ;;  # setup flow W-0771
    --print-host-units) HOST_UNITS=print ;; # setup flow W-0771
    --yes|-y)      ASSUME_YES=1 ;;          # W-0793: no question at a terminal
    --map-data)    MAP_DATA=hold ;;         # W-0793
    --no-map-data) MAP_DATA=leave_out ;;    # W-0793
    --lang=*)      SETUP_LANG="${a#--lang=}" ;; # the language of these lines, such as --lang=es
    --show-memory) SHOW_MEM=1 ;;            # setup flow wave V2: print the memory plan, change nothing
  esac
done

say()  { printf '\033[36m%s\033[0m\n' "$*"; }
fail() { printf '\n\033[31m%s\033[0m\n' "$*" >&2; exit 1; }

# The terminal text of the setup flow (W-0770). txt KEY "fallback" prints the line KEY of
# scripts/install/setup_text.env when that file is present, and the fallback otherwise: the Docker
# check runs before the code is downloaded, so each fallback stays here, equal to the file text
# (tests/Feature/SetupInstallerTextTest.php checks that). {URL}, {LAN_URL} and {APP_DIR} are
# filled in from the variables of the same names.
# The file is read once into TXT_CACHE (txt_load, again after the code folder is found), so a line
# costs no extra program start.
# The language of the lines: --lang=<code>, CGA_SETUP_LANG (the shell or .env), or the answer of the
# first run (choose_language). The lines of setup_text.<code>.env go in front of the English lines, so
# a line with no translation is printed in English.
TXT_CACHE=""
SETUP_LANG="${SETUP_LANG:-${CGA_SETUP_LANG:-}}"
txt_load() {
  local dir="${APP_DIR:-.}/scripts/install" own=""
  [ -f "$dir/setup_text.env" ] || return 0
  if [ -z "$SETUP_LANG" ] && [ -f "${APP_DIR:-.}/.env" ]; then
    SETUP_LANG="$(sed -n 's/^CGA_SETUP_LANG=\([A-Za-z-]*\).*/\1/p' "${APP_DIR:-.}/.env" | tail -n 1)"
  fi
  case "$SETUP_LANG" in
    ""|en|*[!A-Za-z-]*) ;;
    *) if lang_shown "$dir/setup_text.$SETUP_LANG.env"; then own="$(tr -d '\r' < "$dir/setup_text.$SETUP_LANG.env")"; fi
       export CGA_SETUP_LANG="$SETUP_LANG" ;;
  esac
  TXT_CACHE=$'\n'"$own"$'\n'"$(tr -d '\r' < "$dir/setup_text.env")"$'\n'
  return 0
}
# lang_shown FILE: the text file is there and this terminal can draw it. The plain console of Linux
# (no desktop) draws only a part of the letters: a file that says "# console=no" is not used there.
lang_shown() {
  [ -f "$1" ] || return 1
  if [ "${TERM:-}" = linux ] && grep -q '^# console=no' "$1"; then return 1; fi
  return 0
}
txt() {
  local key="$1" text="$2" rest
  shift 2
  [ -n "$TXT_CACHE" ] || txt_load
  case "$TXT_CACHE" in
    # What stands before the key is cut from the end (%%). To cut it from the front (#*) takes bash
    # 15 seconds for a line at the end of the file.
    *$'\n'"$key="*) rest="${TXT_CACHE%%$'\n'"$key="*}"; rest="${TXT_CACHE:$(( ${#rest} + ${#key} + 2 ))}"; text="${rest%%$'\n'*}" ;;
  esac
  fill_in_v "$text" '{URL}' "${URL:-}"; text="$REPLY"
  fill_in_v "$text" '{LAN_URL}' "${LAN_URL:-}"; text="$REPLY"
  fill_in_v "$text" '{APP_DIR}' "${APP_DIR:-}"; text="$REPLY"
  # More words in braces: txt KEY "fallback" '{NAME}' value ...
  while [ "$#" -ge 2 ]; do fill_in_v "$text" "$1" "$2"; text="$REPLY"; shift 2; done
  printf '%s' "$text"
}
# fill_in TEXT NAME VALUE prints TEXT with every NAME replaced by VALUE (fill_in_v puts it in
# REPLY). It does not use the ${text//NAME/VALUE} form: bash 3.2 (macOS) prints the quote marks
# of a quoted VALUE, and bash 5.2 reads an & in an unquoted VALUE as the matched text.
fill_in_v() {
  local rest="$1" name="$2" value="$3" out="" head
  while :; do
    case "$rest" in *"$name"*) ;; *) break ;; esac
    head=${rest%%"$name"*}
    rest=${rest#*"$name"}
    out=$out$head$value
  done
  REPLY="$out$rest"
}
fill_in() {
  fill_in_v "$@"
  printf '%s' "$REPLY"
}
txt_load
# choose_language: the first question of a first install, asked when the code folder holds the lines in
# more than one language. The language of this computer is offered first; Enter takes it. With no
# terminal nothing is asked: the language of the computer is used when it has a file, else English.
choose_language() {
  local dir="${APP_DIR:-.}/scripts/install" f code offer="en" list="en English" locale ans
  if [ -n "$SETUP_LANG" ] || [ -f "${APP_DIR:-.}/.env" ]; then return 0; fi
  if [ "$BOOT" = "1" ] || [ -n "$BOOT_UNIT" ] || [ -n "$HOST_UNITS" ]; then return 0; fi
  locale="${LC_ALL:-${LC_MESSAGES:-${LANG:-}}}"; locale="${locale%%.*}"
  for f in "$dir"/setup_text.*.env; do
    lang_shown "$f" || continue
    code="${f##*/setup_text.}"; code="${code%.env}"
    list="$list, $code $(sed -n 's/^# name=//p' "$f" | tr -d '\r' | head -n 1)"
    case "$locale" in "$code"|"$code"_*) offer="$code" ;; zh_CN|zh_SG) [ "$code" != zh-Hans ] || offer="$code" ;; esac
  done
  [ "$list" != "en English" ] || return 0
  SETUP_LANG="$offer"; txt_load
  if has_tty; then
    say "$(txt S0_1_language_list "Languages: {LIST}" '{LIST}' "$list")"
    ans="$(ask "$(txt S0_1_language_ask "Type the code of your language, or press Enter for {CODE}:" '{CODE}' "$offer") " "$offer")"
    if [ "$ans" = en ] || { case "$ans" in *[!A-Za-z-]*) false ;; esac && lang_shown "$dir/setup_text.$ans.env"; }; then SETUP_LANG="$ans"; txt_load
    else say "$(txt S0_1_language_unknown "There are no lines in {CODE}. The language stays {OFFER}." '{CODE}' "$ans" '{OFFER}' "$offer")"; fi
  fi
}

# Read a line from the TERMINAL (not stdin, which can be a pipe). Echoes $2
# default when there's no tty (automation). Usage:
#   ans="$(ask 'Prompt' 'default')"
# has_tty: the terminal can be opened for reading and for writing. /dev/tty exists on a box
# with no terminal too (nohup, a service, stdin from /dev/null), and opening it fails there
# with "No such device or address". The test opens it in a subshell, so the failure prints nothing.
# With --yes (or CGA_YES=1) the terminal is not asked, as in automation.
has_tty() { [ "${ASSUME_YES:-0}" != "1" ] && ( : < /dev/tty ) 2>/dev/null && ( : > /dev/tty ) 2>/dev/null; }
ask() {
  local prompt="$1" default="${2:-}" ans=""
  if has_tty; then
    printf '%s' "$prompt" > /dev/tty
    IFS= read -r ans < /dev/tty || ans=""
  fi
  [ -n "$ans" ] && printf '%s' "$ans" || printf '%s' "$default"
}

# Lane sec-box (W-0661): a change to the system settings of this computer (a system package,
# a system service) is asked first. A person at the terminal answers it. With no terminal
# (automation) the answer is CGA_SYSTEM_CHANGES: yes (the default) or no. The boot check
# never changes system settings.
system_change_ok() {
  local ans
  [ "$BOOT" = "1" ] && return 1
  ans="$(ask "$1 [Y/n] " "${CGA_SYSTEM_CHANGES:-yes}")"
  case "$ans" in [Nn]*) return 1 ;; *) return 0 ;; esac
}

get_env() { [ -f .env ] && grep -E "^[[:space:]]*$1=" .env | tail -1 | cut -d= -f2- | tr -d '"' || true; }

# THE SETTINGS FILE HAS TWO WRITERS: this script, and the app (App\Support\EnvFile, the setup and
# connect pages). Each one reads the file, changes its own keys and writes the file again. Three
# rules keep a write of this script from losing a key of the other writer:
#   1. Each set_env reads the file at the moment it writes, never from a copy read earlier.
#   2. The read and the write happen under one lock, the file .env.lock (flock). Two runs of this
#      script (a run by hand and the boot check) wait for each other. The lock file holds
#      nothing and every account can open it, so the app can take the same lock.
#   3. The file keeps its owner, its group and its mode. The app container sets the group to
#      www-data and the mode to 660 so the pages can write it; a new file put in its place
#      would take that away (read on Vinculum 2026-12-17: statecraft:www-data, 660). The new
#      text is written INTO the file that is there, never put in its place by a rename. The
#      light install mounts .env into its containers as one file (docker-compose.light.yml),
#      and such a mount keeps the old file after a rename: the containers would then read and
#      write a file that is no longer .env. The write happens under the lock.
# On a system with no flock (macOS, Git Bash) there is no lock. The first and third rules hold.
ENV_LOCKED=0
env_lock() {
  ENV_LOCKED=0
  command -v flock >/dev/null 2>&1 || return 0
  if [ ! -e .env.lock ]; then ( umask 000; : > .env.lock ) 2>/dev/null || return 0; fi
  [ -r .env.lock ] || return 0
  exec 8< .env.lock || return 0
  if flock 8 2>/dev/null; then ENV_LOCKED=1; else exec 8<&-; fi
  return 0
}
env_unlock() {
  [ "$ENV_LOCKED" = "1" ] || return 0
  flock -u 8 2>/dev/null || true
  exec 8<&-
  ENV_LOCKED=0
}
# env_put FILE: the text of FILE becomes the text of .env, and FILE is removed. .env stays the
# same file (same owner, group, mode and inode). A rename is used only when no .env is there, or
# when the file cannot be written in place.
env_put() {
  if [ ! -e .env ]; then mv -f "$1" .env; return; fi
  if cat "$1" > .env 2>/dev/null; then
    rm -f "$1"
  else
    mv -f "$1" .env
  fi
}
set_env() {
  local key="$1" val="$2"
  env_lock
  if grep -qE "^[[:space:]]*$key=" .env 2>/dev/null; then
    # Portable in-place replace (BSD + GNU sed differ on -i); rewrite the file.
    awk -v k="$key" -v v="$val" 'BEGIN{done=0} $0 ~ "^[[:space:]]*"k"=" && !done {print k"="v; done=1; next} {print} END{if(!done) print k"="v}' .env > .env.tmp && env_put .env.tmp
  else
    printf '%s=%s\n' "$key" "$val" >> .env
  fi
  env_unlock
}

# -- Light install (light-install lane, W-0722) -------------------------------
# choose_install_kind prints light or full. --light / --full decide; a box that
# was installed light stays light; any other installed box stays full; a FIRST
# install compares the host with the full set's memory need
# (scripts/install/light_lib.sh, cga_install_mode).
choose_install_kind() {
  if [ -n "$INSTALL_KIND" ]; then printf '%s' "$INSTALL_KIND"; return 0; fi
  if [ "$(get_env CGA_INSTALL_PROFILE)" = "light" ]; then printf 'light'; return 0; fi
  if [ -f .env ] && [ "${FIRST_RUN:-0}" != "1" ]; then printf 'full'; return 0; fi
  [ -f scripts/install/light_lib.sh ] || { printf 'full'; return 0; }
  # shellcheck source=scripts/install/light_lib.sh
  . scripts/install/light_lib.sh
  local mb; mb="$(cga_host_mb)"
  if [ "${mb:-0}" -le 0 ]; then printf 'full'; return 0; fi
  cga_install_mode "$mb" 80
}
# The dry run: the code folder must be here. It prints the choice and, for the
# light install, every step and download. It changes nothing.
if [ "$DRY_RUN" = "1" ]; then
  [ -f docker-compose.yml ] && [ -f scripts/install/light-install.sh ] || fail "$(txt S0_1_run_run_dry_run_from "Run the dry run from inside the code folder.")"
  kind="$(choose_install_kind)"
  if [ "$kind" = "light" ]; then
    say "$(txt S0_1_run_computer_gets_light_install "This computer gets the light install. The dry run of it follows. Nothing is changed.")"
    CGA_MAP_DATA="$MAP_DATA" CGA_INSTALL_MODE=light bash scripts/install/light-install.sh --dry-run || exit $?
    if [ "$NO_HOST_UNITS" != "1" ] && [ "$(uname -s)" = "Linux" ] && command -v systemctl >/dev/null 2>&1; then
      say "  $(txt S0_1_run_dry_run_would_ask "[dry run] would ask to install the two optional services. See them with:  ./get-started.sh --print-host-units")"
    fi
    exit 0
  fi
  say "$(txt S0_1_run_computer_gets_full_install "This computer gets the full install. The dry run covers the light install only; run with --light --dry-run to see it.")"
  exit 0
fi

# W-0453 (light-install lane): the identity of the map-data folder. On Linux the
# installer measures the folder on the host: the device of the disk that holds
# it and its path inside that disk (findmnt). The setup page compares that with
# what the container sees behind /archive, so an archive on its own disk is
# known to be applied before any data lands, and a half-applied change still
# shows as pending. Written as ARCHIVE_MOUNT_ID="major:minor|root|path".
record_archive_identity() {
  local p real line dev rest target fsroot rel root
  p="$(get_env ARCHIVE_PATH)"
  case "$p" in /*) ;; *) return 0 ;; esac
  [ -d "$p" ] && command -v findmnt >/dev/null 2>&1 || return 0
  real="$(cd "$p" && pwd -P)" || return 0
  line="$(findmnt -n -r -o MAJ:MIN,TARGET,FSROOT --target "$real" 2>/dev/null | tail -1)"
  [ -n "$line" ] || return 0
  dev="${line%% *}"; rest="${line#* }"; target="${rest%% *}"; fsroot="${rest#* }"
  # findmnt -r writes a space in a path as \x20.
  target="${target//\\x20/ }"; fsroot="${fsroot//\\x20/ }"
  if [ "$target" = "/" ]; then rel="$real"; else rel="${real#"$target"}"; fi
  if [ "$fsroot" = "/" ]; then root="${rel:-/}"; else root="${fsroot%/}${rel}"; fi
  set_env ARCHIVE_MOUNT_ID "\"$dev|$root|$p\""
}

# Map data (W-0610, map-sources lane). The installer never asks for a map-data
# folder. The map data section in the app (Settings, What runs where, Map data) shows where the map
# data comes from, in order: this box, a linked node, the official public sources.
# Two quiet cases still set the folder, with no question:
#   - CGA_ARCHIVE_PATH is set (automation).
#   - The folder is still the default and a known map-data folder exists.
configure_map_data() {
  local current candidate
  current="$(get_env ARCHIVE_PATH)"

  if [ -n "${CGA_ARCHIVE_PATH:-}" ]; then
    set_env ARCHIVE_PATH "$CGA_ARCHIVE_PATH"
    set_env PROTOMAPS_DIR "$CGA_ARCHIVE_PATH/protomaps_pmtiles"
    say "      $(txt S0_1_map_env "Map-data folder set from CGA_ARCHIVE_PATH: {PATH}" '{PATH}' "$CGA_ARCHIVE_PATH")"
    return
  fi

  # A folder that is already set stays as it is.
  if [ -n "$current" ] && [ "$current" != "./data/archive" ]; then return; fi

  for candidate in "$HOME/fair-constitution-map-files" "$HOME/Downloads/fair-constitution-map-files" "/mnt/fair-constitution-map-files"; do
    if [ -d "$candidate/geoBoundaries_repo" ] || [ -d "$candidate/worldpop_100m_latest" ]; then
      set_env ARCHIVE_PATH "$candidate"
      set_env PROTOMAPS_DIR "$candidate/protomaps_pmtiles"
      say "      $(txt S0_1_map_found "Found map-data files in {PATH}. The app reads them from there." '{PATH}' "$candidate")"
      return
    fi
  done
  say "      $(txt S0_1_map_app "Map data: open Settings, What runs where, Map data in the app. It copies the map from a linked node or the official public sources.")"
}

# THE MAP DATA AND THE COMMUNITIES OF EARTH (W-0793, operator ruling 2026-12-24): every install holds
# them. The app reads CGA_MAP_DATA: hold = the box gets missing files in the background, from the
# boxes it is linked with or from any public box, and no page waits for them; leave_out = nothing
# starts until the owner asks on the page Tools to add. Only a light install may leave them out.
# choose_map_data KIND (light or full): writes the choice. A first install writes hold before
# anything else can stop the run. It asks no question: a light install leaves the data out with
# --no-map-data (or CGA_MAP_DATA=leave_out), and the owner can also choose later in the app.
# A box that was installed before this setting keeps its state until a flag names a choice.
MAP_DATA_CHANGED=0
choose_map_data() {
  local kind="$1" have want
  have="$(get_env CGA_MAP_DATA | sed 's/#.*//' | tr -d '[:space:]')"
  case "$MAP_DATA" in hold|leave_out) want="$MAP_DATA" ;; *) want="$have" ;; esac
  if [ "$kind" != "light" ] && [ "$want" = "leave_out" ]; then
    want=hold
    say "      $(txt S0_1_map_data_full "A full install always holds the map data and the communities of Earth.")"
  fi
  [ -n "$want" ] || return 0
  if [ "$want" != "$have" ]; then set_env CGA_MAP_DATA "$want"; MAP_DATA_CHANGED=1; fi
  if [ "$want" = "leave_out" ]; then
    say "      $(txt S0_1_map_data_out "The map data and the communities of Earth are left out. To get them later, open Tools to add in the app.")"
  else
    say "      $(txt S0_1_map_data_hold "This box holds the map data and the communities of Earth. Missing files download in the background.")"
  fi
}

# THE BOOT UNIT (operator order 2026-09-19: the cloud boxes resize themselves;
# the containers must return at boot and the sizes must follow the new host).
# Docker's restart policy (unless-stopped on every service) brings the
# containers back; a container keeps the caps it was CREATED with, so after a
# resize the unit below runs the boot check, which re-derives and recreates.
boot_unit_text() {
  cat <<UNIT
[Unit]
Description=Cosmopolitan Governance App boot check: re-derive host sizing after a resize
After=docker.service
Requires=docker.service

[Service]
Type=oneshot
User=$(id -un)
WorkingDirectory=$APP_DIR
ExecStart=/usr/bin/env bash $APP_DIR/get-started.sh --boot
TimeoutStartSec=1800

[Install]
WantedBy=multi-user.target
UNIT
}
# THE TWO OPTIONAL HOST SERVICES (setup flow W-0771). Both are optional: the app works without
# them. Linux + systemd only, one Y/n question, never fatal, safe to run again (each run writes
# the same text and enables an enabled unit again).
#   cga-bundle-supervisor.service  a system service that runs the program runner as the
#       installing user, in the app folder. It carries out the start and stop requests a person
#       makes in the app (scripts/ops/bundle_supervisor.py) and reports every hour.
#   statecraft-device.service  a user service of the installing user: the device control of the
#       screen of this box (volume, microphone, camera, drives). It needs the sound server of a
#       desktop session (pipewire), so it is enabled only when one runs. The text comes from
#       device-control/statecraft-device.service with the real app folder in its path.
host_runner_unit_text() {
  cat <<UNIT
[Unit]
Description=Cosmopolitan Governance App program runner: starts and stops the optional programs chosen in the app
After=docker.service
Wants=docker.service

[Service]
Type=simple
User=$(id -un)
WorkingDirectory=$APP_DIR
ExecStart=/usr/bin/env python3 $APP_DIR/scripts/ops/bundle_supervisor.py --report-every 60
Restart=always
RestartSec=10

[Install]
WantedBy=multi-user.target
UNIT
}
device_unit_text() {
  local src="$APP_DIR/device-control/statecraft-device.service" text
  [ -f "$src" ] || return 1
  text="$(cat "$src")"
  printf '%s\n' "$(fill_in "$text" '%h/statecraft-voice/app' "$APP_DIR")"
}
# The firewall helper (W-1112): a third optional host service. It runs as root, because only root may
# change the firewall. It starts by watching and blocks nothing. The owner closes the box on the page
# "What is open" (/node/exposed), and the helper opens it again after two minutes when the owner does
# not keep it. The way out at the box: sudo python3 scripts/ops/box_firewall.py open
firewall_unit_text() {
  cat <<UNIT
[Unit]
Description=Cosmopolitan Governance App firewall helper: holds the list of open ports the owner chose in the app
After=network.target nftables.service

[Service]
Type=simple
WorkingDirectory=$APP_DIR
ExecStart=/usr/bin/env python3 $APP_DIR/scripts/ops/box_firewall.py
ExecStopPost=/usr/bin/env python3 $APP_DIR/scripts/ops/box_firewall.py settle
Restart=always
RestartSec=2

[Install]
WantedBy=multi-user.target
UNIT
}
# The two print modes change nothing: no .env, no Docker check, no download, no address. They
# run here, before step 1, from the code folder (this folder or ~/fair-constitution-app).
if [ "$BOOT_UNIT" = "print" ] || [ "$HOST_UNITS" = "print" ]; then
  if [ -f docker-compose.yml ]; then APP_DIR="$(pwd)"
  elif [ -f "$HOME/fair-constitution-app/docker-compose.yml" ]; then APP_DIR="$HOME/fair-constitution-app"
  else fail "$(txt S0_1_run_run_from_inside_code "Run this from inside the code folder. Nothing was changed.")"
  fi
  if [ "$BOOT_UNIT" = "print" ]; then
    boot_unit_text
    exit 0
  fi
  say "# /etc/systemd/system/cga-bundle-supervisor.service"
  host_runner_unit_text
  say "# /etc/systemd/system/cga-box-firewall.service"
  firewall_unit_text
  say "# ${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user/statecraft-device.service"
  device_unit_text || say "# $(txt S0_1_run_device_unit_missing "device-control/statecraft-device.service is missing in {APP_DIR}" '{APP_DIR}' "$APP_DIR")"
  exit 0
fi

# Host-derived memory posture (operator ruling 2026-08-02: never hard-code
# what the hardware can answer — this stack must scale from a Raspberry Pi
# to big iron). Measure host RAM once and write the container caps + PG
# tuning into .env; docker-compose.yml consumes them with safe fallbacks.
# WRITE-IF-ABSENT: an operator's hand-set value is never clobbered.
# mem_facts prints what the database holds and what the box must do, one KEY=VALUE line each,
# or nothing when the database cannot be asked. One psql call, each query small and bounded
# (an EXISTS, a count over the small run tables, the size the server keeps for each database),
# under a statement timeout. A table or column that a box does not have yet gives no line:
# psql goes on to the next query.
mem_facts() {
  local u d
  u="$(get_env DB_USERNAME | sed 's/#.*//' | tr -d '[:space:]')"; [ -n "$u" ] || u=fc_user
  d="$(get_env DB_DATABASE | sed 's/#.*//' | tr -d '[:space:]')"; [ -n "$d" ] || d=fair_constitution
  docker compose exec -T postgres psql -X -q -t -A -U "$u" -d "$d" \
    -c "SET statement_timeout = '15s'" \
    -c "SELECT 'db=ok'" \
    -c "SELECT 'db_mb=' || (pg_database_size(current_database()) / 1048576)" \
    -c "SELECT 'map_rows=' || (EXISTS (SELECT 1 FROM jurisdictions))::int" \
    -c "SELECT 'map_accepted=' || (count(*) > 0)::int FROM instance_settings WHERE map_accepted_at IS NOT NULL" \
    -c "SELECT 'geodata_work=' || count(*) FROM geodata_runs WHERE status = 'running'" \
    -c "SELECT 'mapping_work=' || count(*) FROM autoscale_runs WHERE status IN ('queued', 'sizing', 'mapping')" \
    -c "SELECT 'node_kind=' || coalesce(max(node_kind), '') FROM instance_settings" \
    -c "SELECT 'joined=' || (count(*) > 0)::int FROM instance_settings WHERE mirror_of_server_id IS NOT NULL" \
    2>/dev/null || true
}
# raw_map_files: the map-data folder holds the public source files the map builder reads.
raw_map_files() {
  local p
  p="$(get_env ARCHIVE_PATH | sed 's/#.*//' | tr -d '"')"
  [ -n "$p" ] || return 1
  [ -d "$p/geoBoundaries_repo" ] || [ -d "$p/worldpop_100m_latest" ]
}
# mem_svc_label SERVICE: the plain name of a part of the app, from setup_text.env.
mem_svc_label() {
  case "$1" in
    postgres)    txt S0_1_mem_svc_postgres "database" ;;
    horizon)     txt S0_1_mem_svc_horizon "background jobs" ;;
    app)         txt S0_1_mem_svc_app "web app" ;;
    vite)        txt S0_1_mem_svc_vite "interface dev server" ;;
    etl)         txt S0_1_mem_svc_etl "map builder" ;;
    redis_cache) txt S0_1_mem_svc_redis_cache "cache" ;;
    redis_queue) txt S0_1_mem_svc_redis_queue "job queue" ;;
    matrix)      txt S0_1_mem_svc_matrix "chat" ;;
    scheduler)   txt S0_1_mem_svc_scheduler "clock" ;;
    mas)         txt S0_1_mem_svc_mas "sign-in service" ;;
    nginx)       txt S0_1_mem_svc_nginx "web server" ;;
    livekit)     txt S0_1_mem_svc_livekit "calls" ;;
    edge)        txt S0_1_mem_svc_edge "public address" ;;
    whisper)      txt S0_1_mem_svc_whisper "speech to text" ;;
    whisper_live) txt S0_1_mem_svc_whisper_live "live speech to text" ;;
    piper)        txt S0_1_mem_svc_piper "text to speech" ;;
    *)           printf '%s' "$1" ;;
  esac
}
# mem_env_key VARIABLE: the .env key that holds the cap of an allocator variable.
mem_env_key() {
  case "$1" in
    pg_mb) REPLY=POSTGRES_MEM_LIMIT ;;  mem_etl) REPLY=ETL_MEM_LIMIT ;;
    rc_mb) REPLY=MEM_REDIS_CACHE ;;     rq_mb) REPLY=MEM_REDIS_QUEUE ;;
    mem_horizon) REPLY=MEM_HORIZON ;;   mem_app) REPLY=MEM_APP ;;     mem_vite) REPLY=MEM_VITE ;;
    mem_matrix) REPLY=MEM_MATRIX ;;     mem_scheduler) REPLY=MEM_SCHEDULER ;;
    mem_mas) REPLY=MEM_MAS ;;           mem_nginx) REPLY=MEM_NGINX ;;
    mem_livekit) REPLY=MEM_LIVEKIT ;;   mem_edge) REPLY=MEM_EDGE ;;
    mem_whisper) REPLY=VOICE_WHISPER_MEM ;; mem_whisper_live) REPLY=VOICE_LIVE_MEM ;; mem_piper) REPLY=VOICE_PIPER_MEM ;;
    *) REPLY="$1" ;;
  esac
}
# print_memory_table: one table of the memory plan, with the reason for the profile. The words
# come from setup_text.env. Run it on a box without changing anything:  ./get-started.sh --show-memory
print_memory_table() {
  local i s label now note why envtext rest was
  envtext=$'\n'"$(cat .env 2>/dev/null | tr -d '\r')"$'\n'
  say "      $(txt S0_1_mem_title "Memory plan in MB. Budget {BUDGET} of {HOST}. Profile: {PROFILE}." '{BUDGET}' "$budget_mb" '{HOST}' "$total_mb" '{PROFILE}' "$profile")"
  case "$profile_why" in
    public)       why="$(txt S0_1_mem_why_public "This box has a public address, so it serves people. The database comes first, also while map work runs.")" ;;
    pin)          why="$(txt S0_1_mem_why_pin "The profile is set by hand (CGA_MEM_PROFILE). It is kept.")" ;;
    geodata_work) why="$(txt S0_1_mem_why_geodata_work "Map data is being built from the public sources, so the map builder comes first.")" ;;
    mapping_work) why="$(txt S0_1_mem_why_mapping_work "District maps are being drawn, so the background jobs come first.")" ;;
    satellite)    why="$(txt S0_1_mem_why_satellite "This box is a satellite of another node. It serves people, so the database comes first.")" ;;
    joined)       why="$(txt S0_1_mem_why_joined "This box keeps a copy of another node. It serves people, so the database comes first.")" ;;
    map_loaded)   why="$(txt S0_1_mem_why_map_loaded "The map data is loaded and no map work is waiting, so the database comes first.")" ;;
    raw_files)    why="$(txt S0_1_mem_why_raw_files "The map source files are on this box and the map is not loaded yet, so the map builder comes first.")" ;;
    empty)        why="$(txt S0_1_mem_why_empty "The map is not loaded yet and no map work is waiting. The box serves people first.")" ;;
    kept)         why="$(txt S0_1_mem_why_kept "The database did not answer. The profile of the last check is kept.")" ;;
    *)            why="" ;;
  esac
  [ -n "$why" ] && say "      $why"
  [ "$provisional" = "1" ] && say "      $(txt S0_1_mem_provisional "The database did not answer, so this profile is provisional. The next run of ./get-started.sh checks again.")"
  if [ "$profile" = "open" ]; then
    say "      $(txt S0_1_mem_open "The open profile has no caps: the database gets 60 percent of the host and the other parts are not limited.")"
    return 0
  fi
  say "$(printf '      %-22s %7s %7s %7s  %s' "$(txt S0_1_mem_col_part "part")" "$(txt S0_1_mem_col_floor "floor")" "$(txt S0_1_mem_col_need "need")" "$(txt S0_1_mem_col_cap "cap")" "$(txt S0_1_mem_col_env "in .env")")"
  i=0
  while [ "$i" -lt "${#A_SVC[@]}" ]; do
    label="$(mem_svc_label "${A_SVC[i]}")"
    mem_env_key "${A_VAR[i]}"; now=""
    case "$envtext" in *$'\n'"$REPLY="*) rest="${envtext##*$'\n'"$REPLY"=}"; now="${rest%%$'\n'*}" ;; esac
    note=""
    [ "${A_CAP[i]}" -lt "${A_NEED[i]}" ] && note="  $(txt S0_1_mem_below "below its need")"
    [ "${A_CAP[i]}" -lt "${A_FLOOR[i]}" ] && note="  $(txt S0_1_mem_below_floor "below its start need")"
    case " ${mem_off:-} " in *" ${A_SVC[i]} "*) note="  $(txt S0_1_mem_off "not started")" ;; esac
    case " ${voice_kept:-} " in *" ${A_SVC[i]} "*) note="  $(txt S0_1_mem_kept_hand "set by hand, kept")" ;; esac
    case " ${mem_changed:-} " in *" $REPLY="*) was="${mem_changed##*" $REPLY="}"; was="${was%% *}"; note="$note  $(txt S0_1_mem_row_changed "changed, was {FROM}" '{FROM}' "$was")" ;; esac
    say "$(printf '      %-22s %7s %7s %7s  %s%s' "$label" "${A_FLOOR[i]}" "${A_NEED[i]}" "${A_CAP[i]}" "${now:--}" "$note")"
    i=$(( i + 1 ))
  done
  case "${mem_regime:-}" in
    fits)  say "      $(txt S0_1_mem_fits "Every part gets its full share.")" ;;
    needs) say "      $(txt S0_1_mem_needs "Every part gets its need. The rest is shared by the profile.")" ;;
    kept)
      s=""; for i in $mem_off; do s="${s:+$s, }$(mem_svc_label "$i")"; done
      say "      $(txt S0_1_mem_kept_order "This computer is small for the full install it runs. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. This box was sized and started before, so it keeps running. The parts get what they need to start in the order of the work of this box. These parts do not fit and are not started: {OFF}. A part with a limit below its start need stops and starts again without end, so it stays off. A computer with at least {MIN} MB holds every part." '{FLOORS}' "$sum_floor" '{BUDGET}' "$budget_mb" '{OFF}' "${s:--}" '{MIN}' "$(( sum_floor * 100 / budget_pct + 1 ))")" ;;
    kept_all)  say "      $(txt S0_1_mem_floor_kept "This computer is small for the full install it runs. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. This box was sized and started before, so it keeps running. Each part gets a share of the budget in proportion to its start need. A part can stop under load and start again. A computer with at least {MIN} MB holds every part." '{FLOORS}' "$sum_floor" '{BUDGET}' "$budget_mb" '{MIN}' "$(( sum_floor * 100 / budget_pct + 1 ))")" ;;
    order)
      s=""; for i in $mem_served; do s="${s:+$s, }$(mem_svc_label "$i")"; done
      if [ -n "$s" ]; then
        say "      $(txt S0_1_mem_order "The needs ({NEED} MB) are larger than the budget. Each part gets what it needs to start. Then these parts get their full need, in this order: {ORDER}. A computer with {MIN} MB holds every need." '{NEED}' "$sum_need" '{ORDER}' "$s" '{MIN}' "$(( sum_need * 100 / budget_pct + 1 ))")"
      else
        say "      $(txt S0_1_mem_order_none "The needs ({NEED} MB) are larger than the budget. Each part gets what it needs to start. A computer with {MIN} MB holds every need." '{NEED}' "$sum_need" '{MIN}' "$(( sum_need * 100 / budget_pct + 1 ))")"
      fi
      if [ -n "${mem_rest:-}" ]; then
        say "      $(txt S0_1_mem_order_rest "The part {PART} is next in the order. It gets all that is left: {CAP} MB of its need of {PNEED} MB. The parts after it get what they need to start." '{PART}' "$(mem_svc_label "$mem_rest")" '{CAP}' "${A_CAP[mem_rest_i]}" '{PNEED}' "${A_NEED[mem_rest_i]}")"
      else
        say "      $(txt S0_1_mem_order_floors "The other parts get what they need to start.")"
      fi ;;
  esac
  print_voice_memory
}

# mem_to_mb VALUE: a Docker memory value (2g, 512m, 1024) in MB. Empty or unreadable gives 0.
mem_to_mb() {
  local v n
  v="$(printf '%s' "${1:-}" | tr 'A-Z' 'a-z' | tr -d '[:space:]')"; v="${v%b}"
  n="${v%[kmg]}"
  case "$n" in ''|*[!0-9]*) printf '0'; return 0 ;; esac
  case "$v" in
    *g) printf '%s' $(( n * 1024 )) ;;
    *m) printf '%s' "$n" ;;
    *k) printf '%s' $(( n / 1024 )) ;;
    *)  printf '%s' $(( n / 1048576 )) ;;
  esac
}
# print_voice_memory: the speech services (docker-compose.voice-assistant.yml: VOICE_WHISPER_MEM,
# VOICE_LIVE_MEM, VOICE_PIPER_MEM). They are parts of the memory plan like every other part
# (THE SPEECH SERVICES IN THE PLAN, in the allocator). This prints only when they are NOT in the
# plan: their start needs do not fit in the budget of this computer. Then their limits stay as
# they are, and the line says what they can take and when the total passes the computer.
print_voice_memory() {
  local w l p v caps i
  case "$(get_env COMPOSE_FILE)" in *docker-compose.voice-assistant.yml*|*docker-compose.speech.yml*) ;; *) return 0 ;; esac
  [ "${run_voice:-0}" = "1" ] && return 0
  w="$(mem_to_mb "$(get_env VOICE_WHISPER_MEM)")"; [ "$w" -gt 0 ] || w=2048
  l="$(mem_to_mb "$(get_env VOICE_LIVE_MEM)")";    [ "$l" -gt 0 ] || l=512
  p="$(mem_to_mb "$(get_env VOICE_PIPER_MEM)")";   [ "$p" -gt 0 ] || p=512
  [ "${speech_only:-0}" = "1" ] && { w=0; l=0; }   # text to speech alone
  v=$(( w + l + p ))
  caps=0; i=0
  while [ "$i" -lt "${#A_CAP[@]}" ]; do
    case " ${mem_off:-} " in *" ${A_SVC[i]} "*) ;; *) caps=$(( caps + A_CAP[i] )) ;; esac
    i=$(( i + 1 ))
  done
  say "      $(txt S0_1_mem_voice "The speech services are not in this plan: what they need to start does not fit in the budget. Their limits stay as they are, {VOICE} MB together (VOICE_WHISPER_MEM, VOICE_LIVE_MEM, VOICE_PIPER_MEM in .env). The plan and the speech limits total {TOTAL} MB. This computer has {HOST} MB." '{VOICE}' "$v" '{TOTAL}' "$(( caps + v ))" '{HOST}' "$total_mb")"
  if [ $(( caps + v )) -gt "$total_mb" ] && [ "${speech_only:-0}" != "1" ]; then
    say "      $(txt S0_1_mem_voice_over "The total is larger than this computer. When speech to text works at its limit, the computer can run short of memory. To prevent this, set a lower VOICE_WHISPER_MEM, or a lower HOST_BUDGET_PCT, in .env.")"
  fi
  return 0
}

# THE MEMORY CONTROL OF THE KERNEL (Vinculum 2026-12-17, a Raspberry Pi 5 with Raspberry Pi OS:
# the kernel starts with cgroup_disable=memory, Docker prints "No memory limit support", and no
# memory limit of .env is in force). memory_control_check MODE says so in plain words. With
# MODE ask it offers the fix through the system-change question: the two words
# cgroup_enable=memory cgroup_memory=1 at the end of the one line of the start settings file of
# the Raspberry Pi (/boot/firmware/cmdline.txt, or /boot/cmdline.txt on an older system). The
# first copy of the file stays beside it as <file>.cga-backup. A file that holds both words is
# not changed. The change works after a restart of the computer. This script never restarts
# the computer. With MODE say (the boot check, --show-memory, --rederive) it changes nothing.
# The pure parts are in scripts/install/light_lib.sh (cga_memory_control, cga_cmdline_*).
memory_control_check() {
  local mode="${1:-say}" state file line new bak SUDO=""
  [ "$(uname -s)" = "Linux" ] || [ -n "${CGA_MEMORY_CONTROL:-}" ] || return 0
  command -v cga_memory_control >/dev/null 2>&1 || { [ -f scripts/install/light_lib.sh ] && . scripts/install/light_lib.sh; } || return 0
  command -v cga_memory_control >/dev/null 2>&1 || return 0
  state="$(cga_memory_control)"
  [ "$state" = "off" ] || return 0
  say "      $(txt S0_1_memctl_off "The memory limits of the parts are not in force on this computer. The memory control of the kernel is off, so Docker cannot hold a part to its limit. A part that grows can take all the memory of the computer.")"
  file="$(cga_cmdline_file)"
  if [ -z "$file" ] || [ ! -f "$file" ]; then
    say "      $(txt S0_1_memctl_no_file "This script knows the fix for a Raspberry Pi only, and this computer has no /boot/firmware/cmdline.txt. Switch on the memory control (cgroup v2 memory) in the start settings of the kernel, then start the computer again.")"
    return 0
  fi
  line="$(cat "$file" 2>/dev/null || true)"
  if cga_cmdline_has_memory "$(printf '%s' "$line" | tr '\r\n' '  ')"; then
    say "      $(txt S0_1_memctl_restart "The start settings ({FILE}) already hold the change. It works after a restart of this computer. Restart it when you are ready:  sudo reboot" '{FILE}' "$file")"
    return 0
  fi
  if [ "$mode" != "ask" ]; then
    say "      $(txt S0_1_memctl_how "To fix it, run ./get-started.sh and answer Y to the question about the memory control. Or add  cgroup_enable=memory cgroup_memory=1  to the end of the one line of {FILE} and start the computer again." '{FILE}' "$file")"
    return 0
  fi
  if ! system_change_ok "$(txt S0_1_ask_memctl "Switch on the memory control? This adds cgroup_enable=memory cgroup_memory=1 to the start settings of this computer and keeps a copy of the old file.")"; then
    say "      $(txt S0_1_memctl_not_asked "The start settings were not changed. The memory limits stay without force. To fix it later, run ./get-started.sh again and answer Y.")"
    return 0
  fi
  if [ "$(id -u)" != "0" ] && { [ ! -w "$file" ] || [ ! -w "$(dirname "$file")" ]; }; then SUDO="sudo"; fi
  new="$(cga_cmdline_with_memory "$line")"
  bak="$file.cga-backup"
  if { [ -e "$bak" ] || $SUDO cp "$file" "$bak" 2>/dev/null; } \
     && printf '%s\n' "$new" | $SUDO tee "$file.cga-new" >/dev/null 2>&1 \
     && $SUDO mv -f "$file.cga-new" "$file" 2>/dev/null; then
    say "      $(txt S0_1_memctl_done "The start settings are changed ({FILE}). The old file is kept as {BACKUP}. The memory limits work after a restart of this computer. This script does not restart it. Restart it when you are ready:  sudo reboot" '{FILE}' "$file" '{BACKUP}' "$bak")"
  else
    $SUDO rm -f "$file.cga-new" 2>/dev/null || true
    say "      $(txt S0_1_memctl_failed "The start settings could not be changed (no permission). Add  cgroup_enable=memory cgroup_memory=1  to the end of the one line of {FILE} by hand, then start the computer again." '{FILE}' "$file")"
  fi
  return 0
}

# recreate_unlimited_parts: THE PARTS MADE WHILE THE MEMORY CONTROL WAS OFF (Vinculum 2026-12-17).
# A container made while the memory control of the kernel was off has no memory limit
# (HostConfig.Memory 0). After the restart that switches the control on, "docker compose up -d"
# does not make it again, because its settings did not change, so every part kept no limit.
# This compares the facts: the memory control is on, a running part of this stack has no limit,
# and the plan ("docker compose config", the compose files with .env) gives it one. Only then
# are those parts made again (--force-recreate), and one line says so. It reads no host name.
recreate_unlimited_parts() {
  local ids running plan parts
  command -v cga_unlimited_parts >/dev/null 2>&1 || { [ -f scripts/install/light_lib.sh ] && . scripts/install/light_lib.sh; } || return 0
  command -v cga_unlimited_parts >/dev/null 2>&1 || return 0
  [ "$(cga_memory_control)" = "on" ] || return 0
  ids="$(docker compose ps -q --status running --status restarting 2>/dev/null | tr -d '\r' | tr '\n' ' ')" || true
  [ -n "${ids// /}" ] || return 0
  # shellcheck disable=SC2086
  running="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.service"}} {{.HostConfig.Memory}}' $ids 2>/dev/null | tr -d '\r')" || true
  [ -n "$running" ] || return 0
  plan="$(docker compose config 2>/dev/null | cga_compose_mem_plan)" || true
  [ -n "$plan" ] || return 0
  parts="$(cga_unlimited_parts "$plan" "$running")"
  [ -n "$parts" ] || return 0
  say "  $(txt S0_1_memctl_recreate "The memory control is on. These parts were made while it was off and have no memory limit. They are made again with their limits now: {PARTS}" '{PARTS}' "$parts")"
  # shellcheck disable=SC2086
  docker compose up -d --no-deps --force-recreate $parts \
    || say "  $(txt S0_1_memctl_recreate_failed "The parts were not made again. Run:  docker compose up -d --force-recreate")"
  return 0
}

configure_host_memory() {
  # Docker's OWN memory ceiling is the truthful host: on native Linux (a
  # Pi, a server) it equals machine RAM; on Docker Desktop it is the VM's
  # allocation — sizing against raw machine RAM there would over-commit
  # the VM and resurrect the mutual postgres/etl OOM.
  total_mb=$(( $(docker info --format '{{.MemTotal}}' 2>/dev/null || echo 0) / 1048576 ))
  if [ "${total_mb:-0}" -le 0 ] && [ -r /proc/meminfo ]; then
    total_mb=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo)
  fi
  if [ "${total_mb:-0}" -le 0 ] && command -v sysctl >/dev/null 2>&1; then
    total_mb=$(( $(sysctl -n hw.memsize 2>/dev/null || echo 0) / 1048576 ))
  fi
  [ "${total_mb:-0}" -gt 0 ] || return 0   # can't measure — compose fallbacks apply

  clamp() { v=$1; lo=$2; hi=$3; [ "$v" -lt "$lo" ] && v=$lo; [ "$v" -gt "$hi" ] && v=$hi; echo "$v"; }
  # The shared sizing functions (cga_sched_peak, cga_sched_need_mb). The code folder holds them;
  # the counts fall back to a plain count when the file is missing.
  # shellcheck source=scripts/install/light_lib.sh
  [ -f scripts/install/light_lib.sh ] && . scripts/install/light_lib.sh
  # tun KEY DEFAULT: a sizing value of this function. The shell wins, then .env, then the
  # default. A value that .env does not hold is written there, so the operator sees it and
  # can change it.
  tun() {
    local v="${!1:-}"
    [ -n "$v" ] || v="$(get_env "$1" | sed 's/#.*//' | tr -d '[:space:]')"
    [ -n "$v" ] || v="$2"
    [ "${MEM_DRY:-0}" = "1" ] || [ -n "$(get_env "$1")" ] || set_env "$1" "$v"
    printf '%s' "$v"
  }
  # THE CLOSED BUDGET (operator ruling 2026-09-01, the WoS reclaim-livelock
  # freeze): every service cap is a SHARE of one derived budget —
  # HOST_BUDGET_PCT of host RAM — so the application total can never pass
  # the host. The reserved ~20% is the kernel's working room (page cache,
  # dirty writeback, reclaim slack); its absence froze WoS for 18 hours.
  # Enforcement is the cgroup OOM killer: app fails, host lives.
  budget_pct="$(get_env HOST_BUDGET_PCT)"; [ -n "$budget_pct" ] || budget_pct=80
  budget_mb=$(( total_mb * budget_pct / 100 ))

  # ── THE PROFILE, DETECTED BY FACTS (setup flow wave V2, W-0793) ────────────
  # The profile says which work leads this box: 'geodata' (the map builder
  # ingests the public sources), 'mapping' (Horizon draws districts) or
  # 'serving' (the database and the web app serve people). 'open' is an
  # operator pin only. The facts, read from the database in one bounded call
  # (mem_facts): is the map data present (jurisdictions hold rows, or
  # instance_settings.map_accepted_at is set), is geodata or mapping work
  # queued or running, is this box a satellite or a joined copy, and the size
  # of the database on disk. The order:
  #   public address (COMPOSE_FILE holds docker-compose.public.yml) -> serving
  #   geodata work running      -> geodata
  #   mapping work queued/running -> mapping
  #   satellite or joined box   -> serving
  #   map data present          -> serving
  #   raw map files on this box -> geodata
  #   anything else             -> serving
  # The database cannot be asked (a first install starts it later): a profile
  # of an earlier check is kept; with none, the profile comes from the facts
  # this script can read without the database (the stored map fact, the map
  # files) and is marked PROVISIONAL. An automatic profile is detected again
  # on every run, so a provisional one is replaced as soon as the database
  # answers. A change of the profile or of the map fact re-derives every
  # ledger value. An operator pin is never overwritten: CGA_MEM_PROFILE in the
  # shell, CGA_MEM_PROFILE_PIN=1, or a CGA_MEM_PROFILE that differs from the
  # value this script last wrote (CGA_MEM_PROFILE_AUTO). Before that key
  # existed, only geodata and mapping were automatic values.
  profile="$(get_env CGA_MEM_PROFILE)"
  prof_auto="$(get_env CGA_MEM_PROFILE_AUTO)"
  prof_prov="$(get_env CGA_MEM_PROFILE_PROVISIONAL)"
  map_was="$(get_env CGA_MAP_LOADED)"
  # THE FACTS OF THE FIRST START (the USB box). The first start of a box from a finished system runs
  # its database one time before this script, and reads there the size of the database and whether the
  # map is in it (scripts/install/usb/ready-start.sh). It gives them as CGA_FIRST_DB_MB and
  # CGA_FIRST_MAP_LOADED. They count only while .env holds no fact of its own. They are written to
  # .env below when the database does not answer; a running database always wins.
  stored_db_mb="$(get_env DERIVED_DB_MB)"; first_facts=0
  if [ -z "$stored_db_mb" ] && [ -z "$map_was" ] && [ "${MEM_DRY:-0}" != "1" ]; then
    case "${CGA_FIRST_DB_MB:-}" in ''|*[!0-9]*) ;; *) stored_db_mb="$CGA_FIRST_DB_MB"; first_facts=1 ;; esac
    case "${CGA_FIRST_MAP_LOADED:-}" in 0|1) map_was="$CGA_FIRST_MAP_LOADED"; first_facts=1 ;; esac
  fi
  db_mb=""; map_loaded="${map_was:-0}"; profile_why=""; provisional=0; pinned=0
  # A box with a public address (deploy.sh adds docker-compose.public.yml to COMPOSE_FILE) is a
  # serving box: people reach it from the internet. That fact outranks map work on the box.
  public_box=0
  case "$(get_env COMPOSE_FILE)" in *docker-compose.public.yml*) public_box=1 ;; esac
  if [ "${MEM_DRY:-0}" = "1" ]; then
    # The floor check before a change to the full install: the floors do not depend on the
    # profile, so no fact is read and nothing is written.
    profile=serving; pinned=1
  elif [ -n "${CGA_MEM_PROFILE:-}" ]; then
    profile="$CGA_MEM_PROFILE"; pinned=1
  elif [ -n "$profile" ] && [ "$(get_env CGA_MEM_PROFILE_PIN)" = "1" ]; then
    pinned=1
  elif [ -n "$profile" ] && [ -n "$prof_auto" ] && [ "$profile" != "$prof_auto" ]; then
    pinned=1
  elif [ -n "$profile" ] && [ -z "$prof_auto" ]; then
    case "$profile" in geodata|mapping|light) ;; *) pinned=1 ;; esac
  fi
  if [ "${MEM_DRY:-0}" = "1" ]; then
    :
  elif [ "$pinned" = "1" ]; then
    profile_why=pin
    db_mb="$stored_db_mb"
  else
    facts="$(mem_facts)"
    if [ "$first_facts" = "1" ] && ! printf '%s\n' "$facts" | grep -qx 'db=ok'; then
      [ -z "$stored_db_mb" ] || set_env DERIVED_DB_MB "$stored_db_mb"
      set_env CGA_MAP_LOADED "$map_loaded"
    fi
    if printf '%s\n' "$facts" | grep -qx 'db=ok'; then
      # fact KEY: the value of one fact line (no program start).
      fact() { local r; case $'\n'"$facts"$'\n' in *$'\n'"$1="*) r=$'\n'"$facts"$'\n'; r="${r#*$'\n'"$1"=}"; r="${r%%$'\n'*}"; printf '%s' "${r//[[:space:]]/}" ;; esac; }
      db_mb="$(fact db_mb)"
      map_loaded=0
      { [ "$(fact map_rows)" = "1" ] || [ "$(fact map_accepted)" = "1" ]; } && map_loaded=1
      if [ "$public_box" = "1" ]; then new=serving; profile_why=public
      elif [ "$(fact geodata_work)" -gt 0 ] 2>/dev/null; then new=geodata; profile_why=geodata_work
      elif [ "$(fact mapping_work)" -gt 0 ] 2>/dev/null; then new=mapping; profile_why=mapping_work
      elif [ "$(fact node_kind)" = "satellite" ]; then new=serving; profile_why=satellite
      elif [ "$(fact joined)" = "1" ]; then new=serving; profile_why=joined
      elif [ "$map_loaded" = "1" ]; then new=serving; profile_why=map_loaded
      elif raw_map_files; then new=geodata; profile_why=raw_files
      else new=serving; profile_why=empty
      fi
      set_env DERIVED_DB_MB "${db_mb:-0}"
      set_env CGA_MAP_LOADED "$map_loaded"
    elif [ "$public_box" = "1" ]; then
      new=serving; profile_why=public
      db_mb="$stored_db_mb"
    elif [ -n "$profile" ] && [ "$prof_prov" != "1" ]; then
      new="$profile"; profile_why=kept
      db_mb="$stored_db_mb"
    else
      provisional=1
      db_mb="$stored_db_mb"
      if [ "$map_loaded" = "1" ]; then new=serving; profile_why=map_loaded
      elif raw_map_files; then new=geodata; profile_why=raw_files
      else new=serving; profile_why=empty
      fi
    fi
    if [ -n "$profile" ] && [ "$new" != "$profile" ] && [ "${REDERIVE:-0}" != "1" ]; then
      REDERIVE=1
      say "  $(txt S0_1_mem_changed "The work of this box changed ({FROM} -> {TO}). Every memory value is measured again." '{FROM}' "$profile" '{TO}' "$new")"
    elif [ "$provisional" = "0" ] && [ "$profile_why" != "kept" ] && [ "${REDERIVE:-0}" != "1" ] \
         && { [ "$prof_prov" = "1" ] || [ "${map_was:-0}" != "$map_loaded" ]; }; then
      REDERIVE=1
      say "  $(txt S0_1_mem_facts_new "The database answered with new facts about this box. Every memory value is measured again.")"
    fi
    profile="$new"
  fi

  # 'open' (operator pin only, never auto-detected): the legacy overcommit
  # posture — postgres 60% of host, everything else uncapped. Closed shares
  # come from REAL peaks (the E-box speed gate, 2026-09-01).
  if [ "$profile" = "open" ]; then
    sh_pg=0; sh_etl=0; sh_horizon=0; sh_app=0; sh_vite=0
    sh_rcache=0; sh_rqueue=0; sh_aux=0
    pg_mb=$(clamp $(( total_mb * 60 / 100 )) 1024 262144)
  elif [ "$profile" = "mapping" ]; then
    sh_pg=260; sh_etl=15;  sh_horizon=430; sh_app=25; sh_vite=70
    sh_rcache=75; sh_rqueue=60; sh_aux=65
    order_default="horizon postgres app nginx redis_queue redis_cache scheduler etl mas matrix livekit edge whisper whisper_live piper vite"
  elif [ "$profile" = "serving" ]; then
    # A box after setup: reads, rooms, login. Postgres and the app side carry the load; Horizon
    # runs background jobs only; no ingest. Closed, sums to 1000.
    sh_pg=380; sh_etl=10;  sh_horizon=200; sh_app=140; sh_vite=20
    sh_rcache=80; sh_rqueue=40; sh_aux=130
    order_default="postgres app nginx redis_queue redis_cache mas matrix whisper whisper_live piper scheduler horizon livekit edge vite etl"
  else
    sh_pg=340; sh_etl=340; sh_horizon=100; sh_app=30; sh_vite=50
    sh_rcache=60; sh_rqueue=40; sh_aux=40
    order_default="etl postgres app nginx redis_queue redis_cache horizon scheduler mas matrix livekit edge whisper whisper_live piper vite"
  fi

  # >>> THE ALLOCATOR (operator order 2026-09-19, revised in setup flow wave V2) ─────────
  # Each service the box runs has three sizes:
  #   FLOOR    what it holds to start at all. Below the floor it cannot run.
  #   NEED     what it holds to do its work at its busiest (measured, or derived from a
  #            count or from the data).
  #   WANT     the profile share of the budget, never below the NEED.
  # A service the box does not run (the dev server, the voice SFU, the public edge) has no
  # claim. Four cases, one rule each:
  #   wants fit the budget            -> every service gets its WANT.
  #   needs fit, wants do not         -> cap = NEED + (WANT - NEED) x f, one f for all, so the
  #                                      profile's ratios hold above the needs.
  #   floors fit, needs do not        -> every service gets its FLOOR; then the needs are met
  #                                      in the order of the box's work (CGA_MEM_ORDER; on a
  #                                      serving box the database first) while they fit. The
  #                                      first service whose need does not fit gets all that
  #                                      is left; the services after it keep their floors.
  #                                      The table says so.
  #   the floors do not fit           -> no cap is written and nothing starts; the script
  #                                      says so in plain words and names the smallest host.
  #                                      A light box that asks for the full install is checked
  #                                      first (MEM_DRY=1, no write), so it keeps its light install.
  # The sum of caps never exceeds the budget and no cap is under its floor.
  # tests/deploy/test_sizing_family.sh sweeps the whole family on every change.
  # Cores (Docker's own count is the truthful host, same as memory). The web app need and the
  # parallel posture of the database read it.
  cores=$(docker info --format '{{.NCPU}}' 2>/dev/null | tr -d '\r' || echo 0)
  case "$cores" in ''|*[!0-9]*) cores=0 ;; esac
  [ "${cores:-0}" -gt 0 ] || cores=$(nproc 2>/dev/null || echo 4)
  # The ledger of the values this function wrote (THE RE-DERIVE MECHANISM, below). The speech
  # claims read it: a speech limit that .env holds and the ledger does not name was set by hand.
  ledger="$(get_env DERIVED_KEYS)"
  in_ledger()  { case ",$ledger," in *",$1,"*) return 0;; *) return 1;; esac; }
  run_voice=0; voice_kept=""; voice_rows=""
  if [ "$profile" != "open" ]; then
    cprof=",$(get_env COMPOSE_PROFILES),"
    cfile="$(get_env COMPOSE_FILE)"
    # The change from a light install removes COMPOSE_PROFILES and COMPOSE_FILE (see the light
    # change below), so the floor check before it reads neither.
    [ "${MEM_DRY:-0}" = "1" ] && { cprof=",,"; cfile=""; }
    run_vite=0; run_livekit=0; run_edge=0
    case "$cprof" in *",dev,"*)   run_vite=1;; esac
    case "$cprof" in *",voice,"*) run_livekit=1;; esac
    case "$cfile" in *docker-compose.public.yml*) run_edge=1; run_livekit=1;; esac

    # THE HORIZON NEED mirrors HostCapacity (one model, two readers): the
    # master at its memory limit, every supervisor and every pool's floor
    # lanes idle at 64 MB a process, and the two lanes of one active pool grown
    # to the recycle floor (256 MB). Supervisors are counted from
    # config/horizon.php. Its FLOOR is the whole tree at rest (see THE TRUE FLOOR below).
    hz_sups=$(grep -cE "^        'supervisor-[a-z0-9-]+' => \[" config/horizon.php 2>/dev/null || echo 6)
    [ "$hz_sups" -ge 1 ] 2>/dev/null || hz_sups=6
    hz_master=$(clamp $(( total_mb * 16 / 1024 )) 64 256)
    # THE TRUE FLOOR (Voyager 2026-12-16, 18 restarts at a 1089 MB cap). Horizon at rest is not
    # the master and twelve processes. It is the master, each supervisor, and each pool at its
    # idle width: two lanes a pool, one for the last pool (HostCapacity::fleetFor(2)). With six
    # supervisors that is 18 PHP processes, and none of them shares memory with another.
    # Measured on Voyager (PHP 8.4, 978 files loaded): one idle process holds 56 MB with the
    # command-line code cache off, and 66 MB with it on (28 MB private and 38 MB of its own
    # shared-memory cache). CGA_MEM_HORIZON_MB_PER_PROCESS is 64: the 56 MB plus room for a
    # job to start. CGA_MEM_HORIZON_BASE_MB is the program pages all the processes share
    # (26 MB measured) and the kernel memory of the group (10 MB measured), with room.
    hz_per=$(tun CGA_MEM_HORIZON_MB_PER_PROCESS 64)
    hz_base=$(tun CGA_MEM_HORIZON_BASE_MB 64)
    [ "$hz_per" -ge 1 ] 2>/dev/null || hz_per=64
    [ "$hz_base" -ge 0 ] 2>/dev/null || hz_base=64
    hz_procs=$(( 1 + hz_sups + 2 * hz_sups - 1 ))
    floor_horizon=$(( hz_base + hz_procs * hz_per ))
    need_horizon=$(( hz_master + (hz_sups + 2 * hz_sups - 1) * hz_per + 2 * (256 - hz_per) ))
    [ "$need_horizon" -lt "$floor_horizon" ] && need_horizon=$floor_horizon
    # THE CLOCK NEED, from its real process count (scripts/install/light_lib.sh, cga_sched_need_mb
    # holds the count and the measurement). The clock keeps one live tick, and no entry gets a
    # second copy while its first copy lives, so the count is bounded: the clock itself, the
    # tick, four branches of the tick (CGA_CLOCK_BRANCHES), and one process for each entry that keeps a process of its
    # own (->ownProcess() in routes/console.php, the engine pumps) in the busiest minute. One
    # process is CGA_MEM_CLOCK_MB_PER_PROCESS (64: 56 MB measured, with room).
    # THE CLOCK FLOOR (Voyager 2026-12-17) holds the tick, every entry with a process of its own
    # that is switched on, and two branches (the count the tick always allows):
    # base + (own processes switched on + 2) x one process, never below base + 4 x one process.
    # The tick derives its process count from its limit (ClockTickCommand, THE ROOM) and keeps
    # room for every pump that is switched on. Measured on Voyager (7873 MB, six pumps on): at
    # a 444 MB limit each tick took 2.0 seconds with 0 errors. At the old floor of 320 MB (room
    # for 4 processes while 6 pumps start) the ticks took 25 to 54 seconds, entries were "not
    # started", memory.events "max" rose to 8577 and the container held 129 MB in swap. With six
    # pumps the floor is 64 + 8 x 64 = 576 MB. With the pumps off (CGA_ENGINE_PUMPS=false) it is
    # 320 MB. The change from a light install (MEM_DRY=1) removes CGA_ENGINE_PUMPS, so that check
    # counts the pumps as on.
    sched_base=$(tun CGA_MEM_CLOCK_BASE_MB 64)
    sched_per=$(tun CGA_MEM_CLOCK_MB_PER_PROCESS 64)
    [ "$sched_per" -ge 1 ] 2>/dev/null || sched_per=64
    [ "$sched_base" -ge 0 ] 2>/dev/null || sched_base=64
    if command -v cga_sched_peak >/dev/null 2>&1; then
      sched_bg=$(cga_sched_peak routes/console.php 2>/dev/null || echo 0)
    else
      sched_bg=$(grep -c -- '->ownProcess()' routes/console.php 2>/dev/null || echo 6)
    fi
    [ "$sched_bg" -ge 1 ] 2>/dev/null || sched_bg=6
    sched_branches="${CGA_CLOCK_BRANCHES:-$(get_env CGA_CLOCK_BRANCHES | sed 's/#.*//' | tr -d '[:space:]')}"
    [ "${sched_branches:-0}" -ge 1 ] 2>/dev/null || sched_branches=4
    need_scheduler=$(( sched_base + (sched_bg + 2 + sched_branches) * sched_per ))
    sched_on=$sched_bg
    sched_pumps="$(get_env CGA_ENGINE_PUMPS | sed 's/#.*//' | tr -d "[:space:]'" | tr '[:upper:]' '[:lower:]')"
    [ "${MEM_DRY:-0}" = "1" ] && sched_pumps=""
    case "$sched_pumps" in false|'(false)'|0) sched_on=0 ;; esac
    floor_scheduler=$(( sched_base + (sched_on + 2) * sched_per ))
    [ "$floor_scheduler" -lt $(( sched_base + 4 * sched_per )) ] && floor_scheduler=$(( sched_base + 4 * sched_per ))
    # THE DATABASE NEED grows with what the database holds: its floor (the headroom law) plus
    # CGA_MEM_PG_NEED_MB_PER_GB for each GB on disk, read from the database. When the size cannot
    # be read and the map data is known to be loaded, the need is the database's profile share.
    # It never passes CGA_MEM_PG_NEED_MAX_PCT of the budget, so the other floors keep room.
    floor_pg=1024
    pg_per_gb=$(tun CGA_MEM_PG_NEED_MB_PER_GB 64)
    pg_max_pct=$(tun CGA_MEM_PG_NEED_MAX_PCT 50)
    if [ "${db_mb:-0}" -gt 0 ] 2>/dev/null; then
      need_pg=$(( floor_pg + db_mb * pg_per_gb / 1024 ))
    elif [ "$map_loaded" = "1" ]; then
      need_pg=$(( budget_mb * sh_pg / 1000 ))
    else
      need_pg=$floor_pg
    fi
    pg_top=$(( budget_mb * pg_max_pct / 100 ))
    [ "$need_pg" -gt "$pg_top" ] && need_pg=$pg_top
    [ "$need_pg" -lt "$floor_pg" ] && need_pg=$floor_pg
    # THE WEB APP NEED, from the real php-fpm pool (scripts/install/light_lib.sh, THE WEB APP
    # NEED, holds the rule and the measurement). docker/php/entrypoint.sh sizes the pool from the
    # limit of the container. The NEED is the limit at which the entrypoint runs the full pool
    # (pm.max_children of docker/php/zz-pool.conf, at most 4 workers a core), with the worker size
    # the entrypoint reads (CGA_FPM_WORKER_MB). The FLOOR is the limit that holds the
    # workers the pool starts with (pm.start_servers, 4): 465 MB, inside the 512 MB the desk
    # set by hand on Voyager when 128 MB did not hold under load. The CGA_FPM_* values the entrypoint reads are read
    # here too (the shell, then .env), so one change moves both.
    fpm_set() { local v="${!1:-}"; [ -n "$v" ] || v="$(get_env "$1" | sed 's/#.*//' | tr -d '[:space:]')"; printf '%s' "$v"; }
    if command -v cga_app_need_mb >/dev/null 2>&1; then
      fpm_worker="$(fpm_set CGA_FPM_WORKER_MB)"; fpm_pct="$(fpm_set CGA_FPM_MEM_PCT)"
      fpm_cache="$(fpm_set CGA_FPM_OPCACHE_MB)"; fpm_kids="$(fpm_set CGA_FPM_MAX_CHILDREN)"
      floor_app=$(CGA_FPM_WORKER_MB="$fpm_worker" CGA_FPM_MEM_PCT="$fpm_pct" CGA_FPM_OPCACHE_MB="$fpm_cache" \
        CGA_FPM_MAX_CHILDREN="$fpm_kids" CGA_MEM_APP_FLOOR_MB="$(fpm_set CGA_MEM_APP_FLOOR_MB)" cga_app_floor_mb "$cores" docker/php/zz-pool.conf)
      need_app=$(CGA_FPM_WORKER_MB="$fpm_worker" CGA_FPM_MEM_PCT="$fpm_pct" CGA_FPM_OPCACHE_MB="$fpm_cache" \
        CGA_FPM_MAX_CHILDREN="$fpm_kids" CGA_MEM_APP_FLOOR_MB="$(fpm_set CGA_MEM_APP_FLOOR_MB)" CGA_MEM_APP_NEED_MB="$(fpm_set CGA_MEM_APP_NEED_MB)" cga_app_need_mb "$cores" docker/php/zz-pool.conf)
    else
      floor_app=465; need_app=465   # the sizing file is missing: 4 workers of 64 MB, a code cache of 116 MB, 80% of the limit
    fi
    [ "$need_app" -lt "$floor_app" ] && need_app=$floor_app

    aux_pot=$(clamp $(( budget_mb * sh_aux / 1000 )) 640 4096)
    A_SVC=(); A_VAR=(); A_FLOOR=(); A_NEED=(); A_WANT=()
    claim() { # service variable floor need share-want ceiling runs
      local want=$5
      if [ "$7" != "1" ]; then printf -v "$2" '%s' "$4"; return 0; fi   # not run: its need as a cap, no claim
      if [ "$want" -gt "$6" ]; then want=$6; fi
      if [ "$want" -lt "$4" ]; then want=$4; fi
      A_SVC+=("$1"); A_VAR+=("$2"); A_FLOOR+=("$3"); A_NEED+=("$4"); A_WANT+=("$want")
      return 0
    }
    #     service      variable       floor              need              share of the budget                   ceiling  runs
    claim postgres     pg_mb          "$floor_pg"        "$need_pg"        $(( budget_mb * sh_pg / 1000 ))      262144  1
    claim horizon      mem_horizon    "$floor_horizon"   "$need_horizon"   $(( budget_mb * sh_horizon / 1000 ))  65536  1
    claim app          mem_app        "$floor_app"       "$need_app"       $(( budget_mb * sh_app / 1000 ))       8192  1
    claim vite         mem_vite       256                256               $(( budget_mb * sh_vite / 1000 ))      4096  "$run_vite"
    claim etl          mem_etl        96                 96                $(( budget_mb * sh_etl / 1000 ))     262144  1
    claim redis_cache  rc_mb          128                256               $(( budget_mb * sh_rcache / 1000 ))   16384  1
    # Persistent Redis needs copy-on-write room: data <= 40% of the cap,
    # another 40% for dirty fork pages, 20% for overhead/buffers. A 192 MB
    # queue therefore needs 480 MB; its floor holds a 96 MB queue.
    claim redis_queue  rq_mb          240                480               $(( budget_mb * sh_rqueue / 1000 ))    2048  1
    # The aux pot's members. Needs are the measured warm residents: matrix
    # ~110 MB (its start needs more than 128: on a Raspberry Pi 5 with 128 it was stopped once, 2026-12-30), the login service 102 MiB after a day (WoS beta 2026-09-19),
    # nginx small, the SFU ~82 MiB idle with room to work, the TLS edge 80 to 94 MiB.
    claim matrix       mem_matrix     160                160               $(( aux_pot * 30 / 100 ))              4096  1
    claim scheduler    mem_scheduler  "$floor_scheduler" "$need_scheduler" $(( aux_pot * 40 / 100 ))              2048  1
    claim mas          mem_mas        128                128               $(( aux_pot * 10 / 100 ))              1024  1
    claim nginx        mem_nginx      32                 32                $(( aux_pot * 5 / 100 ))                512  1
    claim livekit      mem_livekit    256                256               $(( aux_pot * 10 / 100 ))              2048  "$run_livekit"
    claim edge         mem_edge       128                128               $(( aux_pot * 5 / 100 ))               1024  "$run_edge"
    # THE SPEECH SERVICES IN THE PLAN (Voyager 2026-12-16: the plan and the speech limits were
    # 9369 MB on a 7873 MB box, and the script only said so). When the speech services are
    # installed (COMPOSE_FILE holds docker-compose.voice-assistant.yml) each one is a part of
    # the plan with a start need and a full need (cga_voice_sizes holds the measurements). They
    # take no share of the profile: the want of each is its full need.
    # A limit a person set by hand is KEPT: .env holds the key and the ledger does not name it.
    # Its claim is that value, fixed, and the table says "set by hand, kept".
    # The speech services are an optional part. When the start needs with speech do not fit in
    # the budget, speech leaves the plan: its limits stay as they are and the table says what
    # they can take (print_voice_memory). The box is sized as before.
    # A box with its own voice only (COMPOSE_FILE holds docker-compose.speech.yml, the box from the
    # USB stick) runs text to speech alone, so only that part has a claim.
    n_base=${#A_SVC[@]}
    # Lane voice-quality: a NEW install (the settings file was made in this run) picks the box's own voice
    # from host memory (cga_piper_voice): a clearer high-quality voice when the host has the memory, else the
    # medium voice. A voice .env already holds is never changed, so a box that exists keeps its voice.
    if [ "${FIRST_RUN:-0}" = "1" ] && [ "${MEM_DRY:-0}" != "1" ] && command -v cga_piper_voice >/dev/null 2>&1 \
      && [ -z "$(get_env VOICE_PIPER_VOICE | sed 's/#.*//' | tr -d '[:space:]')" ]; then
      set_env VOICE_PIPER_VOICE "$(cga_piper_voice "$total_mb")"
    elif [ "${MEM_DRY:-0}" != "1" ] && command -v cga_voice_withdrawn >/dev/null 2>&1 \
      && cga_voice_withdrawn "$(get_env VOICE_PIPER_VOICE | sed 's/#.*//' | tr -d '[:space:]')"; then
      # The one exception: a voice that may not be given away (cga_voice_withdrawn).
      set_env VOICE_PIPER_VOICE "$(cga_piper_voice "$total_mb")"
    fi
    speech_only=0
    case "$cfile" in
      *docker-compose.voice-assistant.yml*) command -v cga_voice_sizes >/dev/null 2>&1 && run_voice=1 ;;
      *docker-compose.speech.yml*) command -v cga_voice_sizes >/dev/null 2>&1 && { run_voice=1; speech_only=1; } ;;
    esac
    if [ "$run_voice" = "1" ]; then
      voice_model="$(get_env VOICE_WHISPER_MODEL | sed 's/#.*//' | tr -d '[:space:]')"
      # Lane voice-quality: the box's own voice sizes the text to speech part (a "-high" voice needs more).
      piper_voice="$(get_env VOICE_PIPER_VOICE | sed 's/#.*//' | tr -d '[:space:]')"
      voice_rows="$(CGA_MEM_WHISPER_FLOOR_MB="$(fpm_set CGA_MEM_WHISPER_FLOOR_MB)" CGA_MEM_WHISPER_NEED_MB="$(fpm_set CGA_MEM_WHISPER_NEED_MB)" \
        CGA_MEM_WHISPER_LIVE_FLOOR_MB="$(fpm_set CGA_MEM_WHISPER_LIVE_FLOOR_MB)" CGA_MEM_WHISPER_LIVE_NEED_MB="$(fpm_set CGA_MEM_WHISPER_LIVE_NEED_MB)" \
        CGA_MEM_PIPER_FLOOR_MB="$(fpm_set CGA_MEM_PIPER_FLOOR_MB)" CGA_MEM_PIPER_NEED_MB="$(fpm_set CGA_MEM_PIPER_NEED_MB)" \
        cga_voice_sizes "${voice_model:-small-int8}" "${piper_voice:-}")"
      [ "$speech_only" = "1" ] && voice_rows="$(printf '%s\n' "$voice_rows" | grep '^piper ')"
      while read -r v_svc v_key v_floor v_need; do
        [ -n "$v_svc" ] || continue
        v_cur="$(mem_to_mb "$(get_env "$v_key" | sed 's/#.*//')")"
        if [ "$v_cur" -gt 0 ] && ! in_ledger "$v_key"; then
          voice_kept="$voice_kept $v_svc"
          claim "$v_svc" "mem_$v_svc" "$v_cur" "$v_cur" "$v_cur" "$v_cur" 1
        else
          claim "$v_svc" "mem_$v_svc" "$v_floor" "$v_need" "$v_need" "$v_need" 1
        fi
      done <<VOICE_EOF
$voice_rows
VOICE_EOF
    fi

    mem_sums() {
      sum_floor=0; sum_need=0; sum_want=0; i=0
      while [ "$i" -lt "${#A_VAR[@]}" ]; do
        sum_floor=$(( sum_floor + A_FLOOR[i] )); sum_need=$(( sum_need + A_NEED[i] )); sum_want=$(( sum_want + A_WANT[i] )); i=$(( i + 1 ))
      done
    }
    mem_sums
    if [ "$run_voice" = "1" ] && [ "$sum_floor" -gt "$budget_mb" ]; then
      run_voice=0; voice_kept=""
      A_SVC=("${A_SVC[@]:0:$n_base}"); A_VAR=("${A_VAR[@]:0:$n_base}"); A_FLOOR=("${A_FLOOR[@]:0:$n_base}")
      A_NEED=("${A_NEED[@]:0:$n_base}"); A_WANT=("${A_WANT[@]:0:$n_base}")
      mem_sums
    fi
    A_CAP=()
    mem_off=""; mem_short=""
    # The order of the box's work (CGA_MEM_ORDER, or the order of the profile). A service the
    # order does not name comes last, in claim order.
    mem_order="$(get_env CGA_MEM_ORDER | tr ',' ' ')"
    [ -n "${CGA_MEM_ORDER:-}" ] && mem_order="$(printf '%s' "$CGA_MEM_ORDER" | tr ',' ' ')"
    [ -n "$mem_order" ] || mem_order="$order_default"
    for s in "${A_SVC[@]}"; do case " $mem_order " in *" $s "*) ;; *) mem_order="$mem_order $s" ;; esac; done
    if [ "$sum_want" -le "$budget_mb" ]; then
      mem_regime=fits
      i=0; while [ "$i" -lt "${#A_VAR[@]}" ]; do A_CAP[i]=${A_WANT[i]}; i=$(( i + 1 )); done
    elif [ "$sum_need" -le "$budget_mb" ]; then
      mem_regime=needs
      i=0; while [ "$i" -lt "${#A_VAR[@]}" ]; do
        A_CAP[i]=$(( A_NEED[i] + (A_WANT[i] - A_NEED[i]) * (budget_mb - sum_need) / (sum_want - sum_need) ))
        i=$(( i + 1 ))
      done
    elif [ "$sum_floor" -le "$budget_mb" ]; then
      mem_regime=order
      left=$(( budget_mb - sum_floor ))
      i=0; while [ "$i" -lt "${#A_VAR[@]}" ]; do A_CAP[i]=${A_FLOOR[i]}; i=$(( i + 1 )); done
      # Strictly in the order of the box's work (Voyager 2026-12-17): a part whose gap fits gets
      # its full need. The FIRST part whose gap does not fit gets all that is left (its floor plus
      # the rest), and the parts after it keep their floors. A shared rest would take memory
      # from the first part in the order to give it to the parts after it.
      mem_served=""; mem_rest=""; mem_rest_i=""; done_order=0
      for s in $mem_order; do
        [ "$done_order" = "1" ] && break
        i=0; while [ "$i" -lt "${#A_VAR[@]}" ] && [ "${A_SVC[i]}" != "$s" ]; do i=$(( i + 1 )); done
        [ "$i" -lt "${#A_VAR[@]}" ] || continue
        gap=$(( A_NEED[i] - A_FLOOR[i] ))
        if [ "$gap" -le "$left" ]; then
          A_CAP[i]=${A_NEED[i]}; left=$(( left - gap )); mem_served="$mem_served $s"
        else
          if [ "$left" -gt 0 ]; then
            A_CAP[i]=$(( A_FLOOR[i] + left )); left=0; mem_rest="$s"; mem_rest_i="$i"
          fi
          done_order=1
        fi
      done
    elif [ "${MEM_DRY:-0}" != "1" ] && [ -n "$(get_env DERIVED_HOST_MB)" ]; then
      # An installed full box that an earlier run sized and started (the ledger names its host).
      # It keeps running, so its later runs reach the database update. The budget cannot hold
      # every floor, so the script chooses, in the order of the box's work: each part gets its
      # floor while the floors fit. A part that does not fit and that no other part waits for
      # (background jobs, clock) is NOT STARTED: a cap below the floor makes a part
      # stop and start again without end (Voyager 2026-12-16). Its cap in .env is its floor, and
      # CGA_SCALE_<PART>=0 keeps it off. The caps of the parts that run stay inside the budget.
      # Then the parts that run get their needs in the same order while the budget lasts.
      mem_regime=kept
      left=$budget_mb; core_short=0
      i=0; while [ "$i" -lt "${#A_VAR[@]}" ]; do A_CAP[i]=0; i=$(( i + 1 )); done
      # Two passes, so the result does not depend on where a part stands in the order. First
      # the parts the box cannot run without get their floors. Then the two parts that can stay
      # off (background jobs, clock) get their floors from what is left, in the order.
      for pass in core optional; do
        for s in $mem_order; do
          case "$pass:$s" in
            core:horizon|core:scheduler) continue ;;
            optional:horizon|optional:scheduler) ;;
            optional:*) continue ;;
          esac
          i=0; while [ "$i" -lt "${#A_VAR[@]}" ] && [ "${A_SVC[i]}" != "$s" ]; do i=$(( i + 1 )); done
          [ "$i" -lt "${#A_VAR[@]}" ] || continue
          if [ "${A_FLOOR[i]}" -le "$left" ]; then
            A_CAP[i]=${A_FLOOR[i]}; left=$(( left - A_FLOOR[i] ))
          elif [ "$pass" = "core" ]; then
            core_short=1
          else
            mem_off="$mem_off $s"
          fi
        done
        [ "$core_short" = "1" ] && break
      done
      if [ "$core_short" = "1" ]; then
        # A part the box cannot run without (database, web app, cache, queue, sign-in, map
        # builder) does not fit.
        # No choice keeps the box whole, so every part gets a share in proportion to its floor.
        mem_regime=kept_all; mem_off=""
        i=0; while [ "$i" -lt "${#A_VAR[@]}" ]; do A_CAP[i]=$(( A_FLOOR[i] * budget_mb / sum_floor )); mem_short="$mem_short ${A_SVC[i]}"; i=$(( i + 1 )); done
      else
        for s in $mem_order; do
          i=0; while [ "$i" -lt "${#A_VAR[@]}" ] && [ "${A_SVC[i]}" != "$s" ]; do i=$(( i + 1 )); done
          [ "$i" -lt "${#A_VAR[@]}" ] || continue
          if [ "${A_CAP[i]}" = "0" ]; then A_CAP[i]=${A_FLOOR[i]}; continue; fi   # not started: the floor, for a start by hand
          [ "$left" -gt 0 ] || continue
          gap=$(( A_NEED[i] - A_FLOOR[i] ))
          [ "$gap" -gt "$left" ] && gap=$left
          A_CAP[i]=$(( A_FLOOR[i] + gap )); left=$(( left - gap ))
        done
      fi
    else
      mem_regime=floor
      i=0; while [ "$i" -lt "${#A_VAR[@]}" ]; do A_CAP[i]=${A_FLOOR[i]}; i=$(( i + 1 )); done
    fi
    i=0
    while [ "$i" -lt "${#A_VAR[@]}" ]; do printf -v "${A_VAR[i]}" '%s' "${A_CAP[i]}"; i=$(( i + 1 )); done
    if [ "$mem_regime" = "floor" ]; then
      print_memory_table
      [ "${SHOW_MEM:-0}" = "1" ] && say "      $(txt S0_1_mem_floor_show "The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. The full install does not start on this computer." '{FLOORS}' "$sum_floor" '{BUDGET}' "$budget_mb")" && return 0
      [ "${MEM_DRY:-0}" = "1" ] && fail "$(txt S0_1_mem_floor_light "This computer is too small for the full install. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. The light install was not changed. The full install needs a computer with at least {MIN} MB." '{FLOORS}' "$sum_floor" '{BUDGET}' "$budget_mb" '{MIN}' "$(( sum_floor * 100 / budget_pct + 1 ))")"
      fail "$(txt S0_1_mem_floor "This computer is too small for the full install. The parts need {FLOORS} MB to start and the budget is {BUDGET} MB. No part of the app was started and no memory limit was written. The settings file (.env) keeps the other values this run wrote. Use the light install (./get-started.sh --light) when a prebuilt release is published, or a computer with at least {MIN} MB." '{FLOORS}' "$sum_floor" '{BUDGET}' "$budget_mb" '{MIN}' "$(( sum_floor * 100 / budget_pct + 1 ))")"
    fi
  fi
  # <<< THE ALLOCATOR
  # The floor check before a change to the full install ends here: the floors fit.
  [ "${MEM_DRY:-0}" = "1" ] && return 0

  # --show-memory prints the table and changes nothing.
  if [ "${SHOW_MEM:-0}" = "1" ]; then
    print_memory_table
    return 0
  fi

  # THE HEADROOM LAW (2026-08-02): a giant boundary INSERT is one backend
  # whose transient is set by the DATA (largest single feature on Earth),
  # not by this host — shared_buffers stays SMALL so (cap - shared_buffers)
  # funds that backend. The old 12.5%-of-host derivation shaved the legacy
  # Phase-L headroom and kernel-kill-looped giants. Mirrors get-started.ps1.

  # Cores for the parallel posture (lane 2G's audit, operator order
  # 2026-08-30). Docker's own count is the truthful host, same as memory.
  # (the cores are read above, before THE ALLOCATOR.)

  # THE RE-DERIVE MECHANISM (operator order 2026-08-30, the cloud-box
  # enabler): every value this function writes is listed in the
  # DERIVED_KEYS ledger inside .env. `./get-started.sh --rederive` (after
  # a resize) re-measures the host and overwrites every value STILL in the
  # ledger; a hand-pinned value is one the operator edited AND removed
  # from DERIVED_KEYS — it is never clobbered. A missing ledger
  # bootstraps itself: any current value that exactly equals its fresh
  # derivation is self-evidently derived and joins the ledger.
  ledger_boot=0; [ -z "$ledger" ] && ledger_boot=1
  ledger_add() { in_ledger "$1" || ledger="${ledger:+$ledger,}$1"; }
  wrote=0
  # THE LEDGER BOOT DERIVES EVERYTHING (WoS 2026-09-02): before the ledger
  # existed no value could have been a pin, so the first run of this
  # function owns every key it writes. A value left over from the old
  # 60%-of-host derivation (POSTGRES_MEM_LIMIT 2347m on a 3.9 GB box) was
  # being kept as if hand-pinned, and the caps summed past the host.
  # THE HOST-SIZE RE-DERIVE: when the measured host differs from the host
  # the ledger was derived on (a cloud resize), every ledger key re-derives
  # without the operator remembering --rederive.
  prev_host="$(get_env DERIVED_HOST_MB)"
  if [ -n "$prev_host" ] && [ "$prev_host" != "$total_mb" ] && [ "${REDERIVE:-0}" != "1" ]; then
    REDERIVE=1
    say "  $(txt S0_1_host_ram_changed "The memory of this computer changed ({FROM} MB to {TO} MB). Every memory value is measured again." '{FROM}' "$prev_host" '{TO}' "$total_mb")"
  fi
  # THE CORES TRIGGER (operator order 2026-09-19): a resize that changes the
  # cores and keeps the RAM re-derives too. The lane pools and the postgres
  # parallel posture are sized from the cores.
  prev_cores="$(get_env DERIVED_HOST_CORES)"
  if [ -n "$prev_cores" ] && [ "$prev_cores" != "$cores" ] && [ "${REDERIVE:-0}" != "1" ]; then
    REDERIVE=1
    say "  $(txt S0_1_host_cores_changed "The number of processor cores changed ({FROM} to {TO}). Every memory value is measured again." '{FROM}' "$prev_cores" '{TO}' "$cores")"
  fi
  # A LIMIT BELOW THE START NEED IS MEASURED AGAIN (Voyager 2026-12-16). A stored limit of the
  # background jobs or of the clock that is below the true floor makes that part stop and start
  # again without end, so every value is measured again in this run and the reason is named. A
  # value set by hand (not in the ledger) is kept, and the script says so.
  if [ "$profile" != "open" ]; then
    for fk in "MEM_HORIZON:${floor_horizon:-0}:horizon" "MEM_SCHEDULER:${floor_scheduler:-0}:scheduler" "MEM_APP:${floor_app:-0}:app"; do
      fkey="${fk%%:*}"; frest="${fk#*:}"; ffloor="${frest%%:*}"; fsvc="${frest#*:}"
      case " ${mem_off:-} " in *" $fsvc "*) continue ;; esac
      [ "${mem_regime:-}" = "kept_all" ] && continue
      fcur="$(mem_to_mb "$(get_env "$fkey")")"
      [ "$fcur" -gt 0 ] && [ "$fcur" -lt "$ffloor" ] || continue
      if in_ledger "$fkey" || [ "$ledger_boot" -eq 1 ]; then
        if [ "${REDERIVE:-0}" != "1" ]; then
          REDERIVE=1
          say "  $(txt S0_1_mem_cap_below_floor "The memory limit of the part {PART} ({CUR} MB) is below what it needs to start ({FLOOR} MB). Every memory value is measured again." '{PART}' "$(mem_svc_label "$fsvc")" '{CUR}' "$fcur" '{FLOOR}' "$ffloor")"
        fi
      else
        say "  $(txt S0_1_mem_pin_below_floor "The memory limit of the part {PART} is set by hand to {CUR} MB. That is below what it needs to start ({FLOOR} MB). The part can stop and start again without end. Set {KEY} to {FLOOR}m or more in .env." '{PART}' "$(mem_svc_label "$fsvc")" '{CUR}' "$fcur" '{FLOOR}' "$ffloor" '{KEY}' "$fkey")"
      fi
    done
    # The speech services joined the plan in this run (a speech key the plan sizes is not in
    # .env yet): the other limits must make room, so every ledger value is measured again.
    # A speech limit set by hand below the start need of its service is named.
    if [ "$run_voice" = "1" ]; then
      while read -r v_svc v_key v_floor v_need; do
        [ -n "$v_svc" ] || continue
        case " $voice_kept " in
          *" $v_svc "*)
            v_cur="$(mem_to_mb "$(get_env "$v_key" | sed 's/#.*//')")"
            [ "$v_cur" -lt "$v_floor" ] && say "  $(txt S0_1_mem_pin_below_floor "The memory limit of the part {PART} is set by hand to {CUR} MB. That is below what it needs to start ({FLOOR} MB). The part can stop and start again without end. Set {KEY} to {FLOOR}m or more in .env." '{PART}' "$(mem_svc_label "$v_svc")" '{CUR}' "$v_cur" '{FLOOR}' "$v_floor" '{KEY}' "$v_key")"
            ;;
          *)
            if [ -z "$(get_env "$v_key")" ] && [ "${REDERIVE:-0}" != "1" ] && [ "$ledger_boot" -ne 1 ]; then
              REDERIVE=1
              say "  $(txt S0_1_mem_voice_joined "The speech services are now parts of the memory plan. Every memory value is measured again.")"
            fi
            ;;
        esac
      done <<VOICE_EOF
$voice_rows
VOICE_EOF
    fi
  fi
  # THE PLAN OF THE CODE IS APPLIED ON EVERY RUN (Voyager 2026-12-17: the start need of text to
  # speech went from 256 to 512 MB in the code, and the box kept 256 until --rederive ran by
  # hand). A value in the ledger was derived by this script, so it follows what the current
  # code derives for this host on every run, not only after --rederive. A value set by hand
  # (not in the ledger) stays. The light install measures again on every plain run the same way.
  # A rewrite in a run that no trigger above named is a change of the plan in the code: one
  # line says so, each value is named, and the table marks its row (mem_changed).
  mem_changed=""; MEM_PLAN_CHANGED=0
  write_derived() { # key fresh-value
    cur="$(get_env "$1")"
    if [ -z "$cur" ]; then
      set_env "$1" "$2"; wrote=1; ledger_add "$1"
    elif [ "$ledger_boot" -eq 1 ]; then
      [ "$cur" != "$2" ] && { set_env "$1" "$2"; wrote=1; say "      $(txt S0_1_derived_boot "Set {KEY} from {FROM} to {TO}. This is the first full measurement of this computer." '{KEY}' "$1" '{FROM}' "$cur" '{TO}' "$2")"; }
      ledger_add "$1"
    elif in_ledger "$1" && [ "$cur" != "$2" ]; then
      if [ "${REDERIVE:-0}" != "1" ] && [ "$MEM_PLAN_CHANGED" != "1" ]; then
        MEM_PLAN_CHANGED=1
        say "  $(txt S0_1_mem_plan_changed "The memory plan in the code changed. Each value this script set before is set again. A value set by hand stays as it is.")"
      fi
      set_env "$1" "$2"; wrote=1
      mem_changed="$mem_changed $1=$cur"
      say "      $(txt S0_1_rederived "Changed {KEY} from {FROM} to {TO}." '{KEY}' "$1" '{FROM}' "$cur" '{TO}' "$2")"
    fi
  }
  # Ceilings lifted where they only bound big iron (audit rows 2026-08-30).
  # DELIBERATELY KEPT: shared_buffers ≤ 512MB (the headroom law — cap minus
  # buffers must fund the largest single-feature insert transient) and
  # global work_mem ≤ 64MB (per-connection safety; districting lanes raise
  # their own sessions via HostCapacity::laneWorkMemMb).
  write_derived DERIVED_HOST_MB "$total_mb"
  write_derived DERIVED_HOST_CORES "$cores"
  write_derived POSTGRES_MEM_LIMIT "${pg_mb}m"
  write_derived PG_SHARED_BUFFERS  "$(clamp $(( pg_mb / 9 )) 128  512)MB"
  write_derived PG_EFFECTIVE_CACHE "$(clamp $(( pg_mb * 80 / 100 )) 256 210000)MB"
  write_derived PG_WORK_MEM        "$(clamp $(( pg_mb / 72 ))   8   64)MB"
  write_derived PG_MAINTENANCE_MEM "$(clamp $(( pg_mb / 9 )) 128 4096)MB"
  write_derived PG_MAX_WAL         "$(clamp $(( pg_mb * 160 / 100 )) 512 65536)MB"
  write_derived PG_MIN_WAL         "$(clamp $(( pg_mb * 20 / 100 )) 512 8192)MB"
  write_derived PG_WAL_BUFFERS     "$(clamp $(( pg_mb / 72 )) 16 128)MB"
  write_derived PG_SHM_SIZE        "$(clamp $(( pg_mb / 4 )) 1024 8192)m"
  write_derived PG_MAX_CONNECTIONS "$(clamp $(( pg_mb / 23 )) 100 800)"
  # The budget ledger's own keys. maxmemory = 85% of each redis container
  # cap, so eviction (or the queue's volatile-ttl shed) always fires
  # before the cgroup killer reaps the whole redis.
  write_derived HOST_BUDGET_PCT "$budget_pct"
  set_env CGA_MEM_PROFILE "$profile"
  # The facts of the profile (THE PROFILE, DETECTED BY FACTS, above). An operator pin keeps its
  # own keys as they are.
  if [ "$pinned" != "1" ]; then
    set_env CGA_MEM_PROFILE_AUTO "$profile"
    set_env CGA_MEM_PROFILE_PROVISIONAL "$provisional"
  fi
  if [ "$profile" = "open" ]; then
    # Legacy posture: caps at host size (= uncapped), etl live-wall (0 =
    # no limit in compose), redis maxmemory by the host formulas.
    write_derived MEM_HORIZON "${total_mb}m"
    write_derived MEM_APP     "${total_mb}m"
    write_derived MEM_VITE    "${total_mb}m"
    write_derived ETL_MEM_LIMIT "0"
    write_derived MEM_REDIS_CACHE "${total_mb}m"
    write_derived MEM_REDIS_QUEUE "${total_mb}m"
    write_derived REDIS_CACHE_MAXMEMORY "$(clamp $(( total_mb / 10 )) 768 8192)mb"
    rq_data_mb=$(clamp $(( total_mb / 20 )) 192 512)
    write_derived MEM_MATRIX    "${total_mb}m"
    write_derived MEM_SCHEDULER "${total_mb}m"
    write_derived MEM_MAS       "${total_mb}m"
    write_derived MEM_NGINX     "${total_mb}m"
    write_derived MEM_LIVEKIT   "${total_mb}m"
    write_derived MEM_EDGE      "${total_mb}m"
  else
    # The caps were allocated above (THE ALLOCATOR); this branch writes them.
    write_derived MEM_HORIZON "${mem_horizon}m"
    write_derived MEM_APP     "${mem_app}m"
    write_derived MEM_VITE    "${mem_vite}m"
    write_derived ETL_MEM_LIMIT "${mem_etl}m"
    write_derived MEM_REDIS_CACHE "${rc_mb}m"
    write_derived MEM_REDIS_QUEUE "${rq_mb}m"
    write_derived REDIS_CACHE_MAXMEMORY "$(( rc_mb * 85 / 100 ))mb"
    write_derived MEM_MATRIX    "${mem_matrix}m"
    write_derived MEM_SCHEDULER "${mem_scheduler}m"
    write_derived MEM_MAS       "${mem_mas}m"
    write_derived MEM_NGINX     "${mem_nginx}m"
    write_derived MEM_LIVEKIT   "${mem_livekit}m"
    write_derived MEM_EDGE      "${mem_edge}m"
    # A film the browser cannot decode is changed in the web app while it plays (LivePlay): 180 MB for 1080p, 360 MB
    # for 4K, and only then. So a box with 6 GB or more gives the web app a larger limit. It is no part of the plan
    # above, because the memory is taken only while such a film plays. A larger MEM_APP stays as it is.
    app_film="$(mem_to_mb "$(get_env MEM_APP)")"
    [ "$total_mb" -ge 6000 ] && [ "$app_film" -lt 800 ] && app_film=800
    [ "$app_film" -gt 0 ] && write_derived MEM_APP_FILM "${app_film}m"
    # The speech limits of the plan. A limit set by hand is not written.
    if [ "$run_voice" = "1" ]; then
      while read -r v_svc v_key v_floor v_need; do
        [ -n "$v_svc" ] || continue
        case " $voice_kept " in *" $v_svc "*) continue ;; esac
        v_var="mem_$v_svc"
        write_derived "$v_key" "${!v_var}m"
      done <<VOICE_EOF
$voice_rows
VOICE_EOF
    elif [ "$speech_only" = "1" ] && [ -z "$(get_env VOICE_PIPER_MEM)" ]; then
      # The voice of the box runs outside the plan (its start need does not fit in the budget). Its
      # limit is its need, not the smaller value the compose file falls back to.
      read -r v_svc v_key v_floor v_need <<VOICE_EOF
$voice_rows
VOICE_EOF
      write_derived "$v_key" "${v_need}m"
    fi
  fi
  # Parallel posture: workers=cores, parallel=cores/2, per_gather small
  # (many concurrent lanes beat wide gathers), maintenance=cores/4.
  write_derived PG_MAX_WORKER_PROCESSES  "$(clamp "$cores" 8 64)"
  write_derived PG_MAX_PARALLEL_WORKERS  "$(clamp $(( cores / 2 )) 2 32)"
  write_derived PG_PARALLEL_PER_GATHER   "$(clamp $(( cores / 6 )) 1 4)"
  write_derived PG_PARALLEL_MAINTENANCE  "$(clamp $(( cores / 4 )) 1 8)"
  # The queue redis (volatile-ttl: TTL'd horizon metadata self-trims, the
  # untouched-TTL queue payloads never evict) sizes from its budget share;
  # the split itself is host-independent wiring, written once, never
  # rederived.
  [ "$profile" = "open" ] || rq_data_mb=$(( rq_mb * 40 / 100 ))
  write_derived REDIS_QUEUE_MAXMEMORY "${rq_data_mb}mb"
  write_derived PG_AUTOVACUUM_COST_LIMIT "$(clamp $(( 200 * cores / 2 )) 200 2000)"
  [ -n "$(get_env REDIS_QUEUE_HOST)" ] || set_env REDIS_QUEUE_HOST redis_queue
  # A part that the budget cannot hold is not started (the 'kept' case of THE ALLOCATOR):
  # docker-compose.yml reads CGA_SCALE_<PART> as the number of containers of that part.
  # The key is written only when a part is off, or when an earlier run wrote it.
  for sp in horizon:CGA_SCALE_HORIZON scheduler:CGA_SCALE_SCHEDULER; do
    sv=1; case " ${mem_off:-} " in *" ${sp%%:*} "*) sv=0 ;; esac
    scur="$(get_env "${sp#*:}")"
    if [ "$sv" = "0" ] || [ -n "$scur" ]; then
      [ "$scur" = "$sv" ] || set_env "${sp#*:}" "$sv"
    fi
  done
  set_env DERIVED_KEYS "$ledger"
  [ "$wrote" -eq 1 ] && say "      $(txt S0_1_run_memory_sized_from_host "Memory sized from this host ({HOST} MB RAM, {CORES} cores): budget {BUDGET}m ({PCT}%), profile {PROFILE}, postgres {PG}m." '{HOST}' "${total_mb}" '{CORES}' "${cores}" '{BUDGET}' "${budget_mb}" '{PCT}' "${budget_pct}" '{PROFILE}' "${profile}" '{PG}' "${pg_mb}")"
  print_memory_table

  # earlyoom (operator ruling 2026-09-01, the second belt): on Linux hosts
  # a userspace OOM daemon kills the single biggest process before reclaim
  # livelock can freeze the box — it catches any derivation bug that leaks
  # past the closed budget. Debian/Ubuntu only; absence is never fatal.
  if [ "$(uname -s)" = "Linux" ] && command -v systemctl >/dev/null 2>&1 \
     && ! systemctl is-active --quiet earlyoom 2>/dev/null \
     && command -v apt-get >/dev/null 2>&1 \
     && system_change_ok "$(txt S0_1_ask_earlyoom "Install the system package earlyoom (it stops the largest program before the computer runs out of memory)?")"; then
    sudo apt-get -o "DPkg::Lock::Timeout=${CGA_APT_LOCK_SECONDS:-300}" install -y earlyoom >/dev/null 2>&1 \
      && sudo systemctl enable --now earlyoom >/dev/null 2>&1 \
      && say "      $(txt S0_1_earlyoom_on "earlyoom runs. It stops the largest program before this computer runs out of memory.")" \
      || say "      $(txt S0_1_earlyoom_off "earlyoom was not installed. The app works without it.")"
  fi
  return 0
}

# -- 1. Is Docker installed and running? -------------------------------------
say "$(txt S0_1_step1 "[1/5] Checking Docker...")"
# A blank Debian, Ubuntu or Raspberry Pi OS machine (setup flow item 5, W-0770; four-box
# plan W-0793): Docker comes from the system's own signed package source, after the
# system-change question. No outside package source is added.
install_docker_apt() {
  [ "$(uname -s)" = "Linux" ] || return 1
  command -v apt-get >/dev/null 2>&1 || return 1
  system_change_ok "$(txt S0_0_question "Docker is not installed. Install it now from this system's own package source (docker.io, docker-compose, docker-buildx, git, curl, openssl, python3)?")" || return 1
  local SUDO=""
  if [ "$(id -u)" != "0" ]; then
    command -v sudo >/dev/null 2>&1 || { say "      $(txt S0_1_run_sudo_missing_run_once "sudo is missing. Run this once as root, or install sudo.")"; return 1; }
    SUDO="sudo"
  fi
  say "      $(txt S0_0_installing "Installing Docker from the system package source (a few minutes)...")"
  $SUDO env DEBIAN_FRONTEND=noninteractive apt-get update -qq || return 1
  # On Debian 13 the command "docker" and the network rules are packages that docker.io only recommends. A
  # system that installs no recommended packages ended here with "Docker is not installed" (a blank
  # Debian 13, 2026-12-22), so they are named. An older system has no package docker-cli.
  local extra="iptables"
  if apt-cache show docker-cli >/dev/null 2>&1; then extra="$extra docker-cli"; fi
  # shellcheck disable=SC2086
  $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq docker.io docker-compose docker-buildx git curl ca-certificates openssl python3 $extra || return 1
  $SUDO systemctl enable --now docker >/dev/null 2>&1 || true
  if [ "$(id -u)" != "0" ]; then $SUDO usermod -aG docker "$(id -un)" || true; fi
  return 0
}
# This shell got its groups at sign-in. When the account is in the docker group on disk but
# not in this shell, start this script again inside that group (once).
reexec_in_docker_group() {
  [ "${CGA_REEXEC:-0}" = "1" ] && return 0
  [ "$(id -u)" = "0" ] && return 0
  command -v sg >/dev/null 2>&1 || return 0
  id -Gn | tr ' ' '\n' | grep -qx docker && return 0
  getent group docker | cut -d: -f4 | tr ',' '\n' | grep -qx "$(id -un)" || return 0
  local q="" a
  for a in "$@"; do q="$q $(printf '%q' "$a")"; done
  say "      $(txt S0_1_run_starting_again_inside_docker "Starting again inside the docker group...")"
  CGA_REEXEC=1 exec sg docker -c "CGA_REEXEC=1 bash $(printf '%q' "$0")$q"
}
if ! command -v docker >/dev/null 2>&1 && [ "$SHOW_MEM" != "1" ]; then
  install_docker_apt || true
fi
command -v docker >/dev/null 2>&1 && ! docker info >/dev/null 2>&1 && reexec_in_docker_group "$@"
# Docker is still missing: the person answered No, or this is macOS, Windows or a Linux without
# apt. The guide names the way for each system, and for a box with no internet (W-0770).
command -v docker >/dev/null 2>&1 || fail "$(txt S0_0_missing "Docker is not installed.")
$(txt S0_0_guide "How to install Docker: https://github.com/CosmopolitanCoalition/fair-constitution-app/blob/main/docs/guides/install/docker.md")
$(txt S0_0_guide_again "Run this script again when Docker is installed.")"

docker info >/dev/null 2>&1 || fail "$(txt S0_0_not_running "Docker is installed but not running (or your user lacks permission).")
- $(txt S0_0_start_desktop "Docker Desktop: open it and wait until it says \"Engine running\".")
- $(txt S0_0_start_linux "Linux:  sudo systemctl start docker   (and if you just ran usermod, log out and back in first).")
$(txt S0_0_again "Then run this again.")"

docker compose version >/dev/null 2>&1 || fail "$(txt S0_0_no_compose "Docker Compose v2 is missing.")
$(txt S0_0_compose_apt "On Debian / Ubuntu / Raspberry Pi OS:  sudo apt install -y docker-compose-plugin")
$(txt S0_0_guide "How to install Docker: https://github.com/CosmopolitanCoalition/fair-constitution-app/blob/main/docs/guides/install/docker.md")
$(txt S0_0_again "Then run this again.")"

# -- 2. Find or download the app code ----------------------------------------
JUST_DOWNLOADED=0
if [ -f docker-compose.yml ]; then
  APP_DIR="$(pwd)"
  say "$(txt S0_1_step2_here "[2/5] Using the app code in this folder: {APP_DIR}")"
else
  APP_DIR="$HOME/fair-constitution-app"
  if [ -f "$APP_DIR/docker-compose.yml" ]; then
    say "$(txt S0_1_step2_found "[2/5] Found the app at {APP_DIR}")"
  elif command -v git >/dev/null 2>&1; then
    JUST_DOWNLOADED=1
    say "$(txt S0_1_step2 "[2/5] Downloading the app to {APP_DIR} ...")"
    git clone --depth 1 -b "$BRANCH" "https://github.com/$REPO.git" "$APP_DIR"
  else
    JUST_DOWNLOADED=1
    say "$(txt S0_1_step2_zip "[2/5] Downloading the app to {APP_DIR} (no git found - using a ZIP) ...")"
    command -v unzip >/dev/null 2>&1 || fail "$(txt S0_1_run_need_either_git_or "Need either git or unzip installed. Easiest:  sudo apt install -y git   then run this again.")"
    tmp="$(mktemp -d)"
    curl -fsSL "https://github.com/$REPO/archive/refs/heads/$BRANCH.zip" -o "$tmp/app.zip"
    unzip -q "$tmp/app.zip" -d "$tmp"
    mv "$tmp/fair-constitution-app-$BRANCH" "$APP_DIR"
    rm -rf "$tmp"
  fi
fi
cd "$APP_DIR"
txt_load
if [ "$SHOW_MEM" != "1" ]; then choose_language; fi

# --show-memory (setup flow wave V2): measure this computer, read the facts of the database, and
# print the memory plan as one table. Nothing is written, nothing is pulled, nothing starts.
if [ "$SHOW_MEM" = "1" ]; then
  set_env() { :; }
  if [ "$(get_env CGA_INSTALL_PROFILE)" = "light" ]; then
    say "$(txt S0_1_mem_show_light "This box is a light install. Its memory plan:")"
    # shellcheck source=scripts/install/light_lib.sh
    . scripts/install/light_lib.sh
    cga_light_caps "$(cga_host_mb)" "$(get_env HOST_BUDGET_PCT | tr -d '[:space:]' | sed 's/^$/80/')" | sed 's/^/      /'
    exit 0
  fi
  say "$(txt S0_1_mem_show "The memory plan of this computer. Nothing is changed.")"
  configure_host_memory
  memory_control_check say
  exit 0
fi

# -- 2b. Keep an existing install up to date ----------------------------------
# Re-running the start command IS the update path: pull the latest code and,
# when it changed, apply it after step 5 (migrations + interface build +
# worker restart). ZIP-era installs get connected to the update channel once;
# settings (.env) and data are untracked and untouched by any of this.
#
# THE UPDATE CHECK IS SKIPPED (operator order 2026-09-18; WoS demo box
# 2026-09-17) under --rederive, which re-measures the host and must never
# change the code as a side effect, and under --no-pull / CGA_NO_PULL=1 (the
# shell or .env), for a box that takes code only on the desk's GOOD TO PULL.
UPDATED=0
if [ "$NO_PULL" != "1" ] && [ -f .env ] && grep -qE '^CGA_NO_PULL=[[:space:]]*(1|true|on|yes)[[:space:]]*$' .env; then
  NO_PULL=1
fi
if [ "$REDERIVE_ONLY" = "1" ]; then
  say "      $(txt S0_1_run_update_check_skipped_rederive "Update check skipped (--rederive never changes the code).")"
elif [ "$BOOT" = "1" ] || [ -n "$BOOT_UNIT" ] || [ -n "$HOST_UNITS" ]; then
  say "      $(txt S0_1_run_update_check_skipped_boot "Update check skipped (the boot check never changes the code).")"
elif [ "$NO_PULL" = "1" ]; then
  say "      $(txt S0_1_run_update_check_skipped_no "Update check skipped (--no-pull / CGA_NO_PULL=1). This box gets new code only when you update it by hand.")"
elif [ "$JUST_DOWNLOADED" != "1" ] && command -v git >/dev/null 2>&1; then
  if [ ! -d .git ]; then
    say "      $(txt S0_1_update_connect "Connecting this install to the update channel (one-time)...")"
    git init -q \
      && git remote add origin "https://github.com/$REPO.git" \
      && git fetch --depth 1 -q origin "$BRANCH" \
      && git checkout -f -q -B "$BRANCH" "origin/$BRANCH" \
      && UPDATED=1 \
      || say "      $(txt S0_1_run_could_not_connect_update "Could not connect to the update channel (offline?) - continuing with the current code.")"
  else
    before="$(git rev-parse HEAD 2>/dev/null || true)"
    say "      $(txt S0_1_update_check "Checking for updates...")"
    if git pull --ff-only -q origin "$BRANCH" 2>/dev/null; then
      after="$(git rev-parse HEAD 2>/dev/null || true)"
      if [ -n "$after" ] && [ "$before" != "$after" ]; then
        UPDATED=1
        say "      $(txt S0_1_update_downloaded "Update downloaded - it will be applied after the app starts.")"
      fi
    else
      say "      $(txt S0_1_run_could_not_check_for "Could not check for updates (offline?) - continuing with the current code.")"
    fi
  fi
fi

# -- 3. First-run settings file ----------------------------------------------
FIRST_RUN=0
if [ ! -f .env ]; then
  FIRST_RUN=1
  cp .env.example .env
  set_env CGA_MAP_DATA hold   # every install holds the map data (a light one may leave it out: choose_map_data)
  say "$(txt S0_1_step3 "[3/5] Created your settings file (.env) from the defaults.")"
  # ARM computers (Raspberry Pi, Apple Silicon): the default database image is
  # Intel-only - switch to the multi-arch build of the same Postgres 17 + PostGIS 3.5.
  arch="$(uname -m)"
  if [ "$arch" = "aarch64" ] || [ "$arch" = "arm64" ]; then
    echo "POSTGIS_IMAGE=imresamu/postgis:17-3.5" >> .env
    say "      $(txt S0_1_run_arm_computer_detected_selected "ARM computer detected - selected the ARM-compatible database image.")"
  fi
else
  say "$(txt S0_1_step3_keep "[3/5] Keeping your existing settings file (.env).")"
fi
# The language of these lines is kept for the next runs, the boot check and the screen of this box.
case "$SETUP_LANG" in
  ""|*[!A-Za-z-]*) ;;
  *) [ "$(get_env CGA_SETUP_LANG)" = "$SETUP_LANG" ] || set_env CGA_SETUP_LANG "$SETUP_LANG" ;;
esac
# A blank setting gets a value chosen on this box (setup flow item 5, W-0770). A value that
# is already set is never changed: the database password is fixed when the database is
# first made, and the app key encrypts stored secrets.
env_blank() { [ -z "$(get_env "$1" | sed 's/#.*//' | tr -d '[:space:]')" ]; }
# A box made from the finished system (the USB installer) holds its database already. The first
# start of that box gives the database a new password and hands it over in CGA_FIRST_DB_PASSWORD
# (scripts/install/usb/ready-start.sh). Only a value of plain hex digits is taken.
first_db_password() {
  case "${CGA_FIRST_DB_PASSWORD:-}" in
    ""|*[!0-9a-f]*) od -An -N24 -tx1 /dev/urandom | tr -d ' \n' ;;
    *) if [ "${#CGA_FIRST_DB_PASSWORD}" -ge 32 ]; then printf '%s' "$CGA_FIRST_DB_PASSWORD"; else od -An -N24 -tx1 /dev/urandom | tr -d ' \n'; fi ;;
  esac
}
if env_blank DB_PASSWORD; then
  set_env DB_PASSWORD "$(first_db_password)"
  say "      $(txt S0_1_db_password "Chose a random database password (DB_PASSWORD in .env).")"
fi
if env_blank APP_KEY; then
  set_env APP_KEY "base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
  say "      $(txt S0_1_app_key "Made this node's own app key (APP_KEY in .env).")"
fi

# The addresses of the setup page (setup flow item 5, W-0770): this machine, and the one another
# device on the home network uses. CGA_LAN_URL (no path) is written on every run, so a new
# address from the router reaches the app (config('cga.lan_url')). An address that cannot be read
# leaves the old value as it is. CGA_LAN_URL_CACHED holds the address the app's config cache was
# last built with. While the two differ, the cache is built again at the next chance: the boot
# check, or a plain run. A run that stops early (--rederive) leaves the difference for later.
PORT="$(get_env NGINX_HOST_PORT | sed 's/#.*//' | tr -d '[:space:]')"
PORT="${PORT##*:}"
[ -n "${PORT:-}" ] || PORT=8080
URL="http://localhost:$PORT/setup"
LAN_IP="$( (ip -4 -o route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p') || true)"
# With no network only the bridges of Docker have an address. That is no address for another device (W-0813).
[ -n "$LAN_IP" ] || LAN_IP="$( (ip -4 -o addr show scope global 2>/dev/null | awk '$2 !~ /^(docker|br-|veth)/ { sub("/.*", "", $4); print $4; exit }') || true)"
if [ -z "$LAN_IP" ] && ! command -v ip >/dev/null 2>&1; then LAN_IP="$( (hostname -I 2>/dev/null | awk '{print $1}') || true)"; fi
[ -n "$LAN_IP" ] || LAN_IP="$( (ipconfig getifaddr en0 2>/dev/null) || true)"
case "$LAN_IP" in *[!0-9.]*) LAN_IP="" ;; esac
LAN_URL=""
lan_env() { get_env "$1" | sed 's/#.*//' | tr -d '[:space:]'; }
if [ -n "$LAN_IP" ]; then
  LAN_URL="http://$LAN_IP:$PORT/setup"
  if [ "$(lan_env CGA_LAN_URL)" != "http://$LAN_IP:$PORT" ]; then
    set_env CGA_LAN_URL "http://$LAN_IP:$PORT"
  fi
fi
LAN_CHANGED=0
[ "$(lan_env CGA_LAN_URL)" = "$(lan_env CGA_LAN_URL_CACHED)" ] || LAN_CHANGED=1
# bake_config builds the app's config cache and records the address it holds.
bake_config() {
  docker compose exec -T app php artisan config:cache >/dev/null 2>&1 || return 1
  # On the disk now (W-0794): a power cut some seconds later left the cache file empty, and the app never started again.
  docker compose exec -T app sync bootstrap/cache/config.php bootstrap/cache >/dev/null 2>&1 || true
  set_env CGA_LAN_URL_CACHED "$(lan_env CGA_LAN_URL)"
  LAN_CHANGED=0
}

# -- 4. Configure the build-dependent settings (before the containers build) --

# --rederive (operator order 2026-08-30): after a host resize — the cloud
# burst box throttling up or down — re-measure and overwrite every value
# still in the DERIVED_KEYS ledger, report what changed, and stop. The
# operator recreates the named services when ready; nothing boots here.
# Light install (light-install lane): the full allocator never sizes a light box.
# A plain run of this script re-measures a light box and applies its own caps.
if { [ "$REDERIVE_ONLY" = "1" ] || [ "$BOOT" = "1" ]; } && [ "$(get_env CGA_INSTALL_PROFILE)" = "light" ]; then
  [ "$BOOT" = "1" ] && recreate_unlimited_parts
  say "$(txt S0_1_run_box_light_install_run "This box is a light install. Run ./get-started.sh to measure it again and apply the light sizes.")"
  memory_control_check say
  exit 0
fi

if [ "$REDERIVE_ONLY" = "1" ]; then
  REDERIVE=1
  say "$(txt S0_1_rederive_start "Measuring this computer again. A value you set by hand stays as it is (a value you removed from the list DERIVED_KEYS in .env).")"
  configure_host_memory
  memory_control_check say
  say "$(txt S0_1_rederive_done "Done. The new values take effect when the parts of the app start again:")"
  say "  $(txt S0_1_rederive_caps "every part with a memory limit gets its new limit")"
  say "  $(txt S0_1_rederive_pg "the database gets its new memory limit and its new settings")"
  say "  $(txt S0_1_rederive_redis "the cache and the job queue get their new limits")"
  say "  $(txt S0_1_rederive_up "docker compose up -d   (run it when the box is not busy. It starts the changed parts again.)")"
  say "  docker compose exec -T app php artisan config:cache"
  say "  docker compose restart horizon scheduler"
  say "  $(txt S0_1_run_rebuilding_config_cache_required "Rebuilding the config cache is required: old cached worker counts survive container recreation.")"
  exit 0
fi

# Install (or refresh) the systemd boot unit. $1 = "loud" prints the result and
# treats a failure as fatal (the explicit --install-boot-unit); "quiet" is the
# automatic install during a normal setup — Linux + systemd only, never fatal,
# exactly like the earlyoom arm in configure_host_memory.
install_boot_unit() {
  local mode="$1" SUDO="" unit_tmp unit_dir="${CGA_SYSTEMD_DIR:-/etc/systemd/system}"
  if ! command -v systemctl >/dev/null 2>&1; then
    [ "$mode" = "loud" ] && fail "$(txt S0_1_boot_no_systemd "The boot check needs systemd (Linux). On this computer, start Docker at login and run ./get-started.sh --boot after a resize.")"
    return 0
  fi
  if [ "$mode" != "loud" ] && ! system_change_ok "$(txt S0_1_ask_boot "Install the system service cga-boot.service (it re-measures this computer at each start)?")"; then
    say "      $(txt S0_1_boot_not_asked "The boot check is not installed. Install it later with:  sudo ./get-started.sh --install-boot-unit")"
    return 0
  fi
  [ "$(id -u)" = "0" ] || SUDO="sudo"
  unit_tmp="$(mktemp)"
  boot_unit_text > "$unit_tmp"
  # The unit embeds this box's path and user, so re-write it whenever they could
  # have changed (a move, a fresh clone); enable is idempotent.
  if $SUDO install -m 0644 "$unit_tmp" "$unit_dir/cga-boot.service" 2>/dev/null \
     && $SUDO systemctl daemon-reload 2>/dev/null \
     && $SUDO systemctl enable cga-boot.service >/dev/null 2>&1; then
    $SUDO systemctl enable docker.service >/dev/null 2>&1 || true
    rm -f "$unit_tmp"
    if [ "$mode" = "loud" ]; then
      say "$(txt S0_1_boot_on_loud "Installed cga-boot.service. At every start of this computer Docker starts the app, then the boot check measures the computer again and restarts the parts when it changed.")"
      say "  $(txt S0_1_boot_log "See the last run:  journalctl -u cga-boot.service -b")"
    else
      say "      $(txt S0_1_boot_on "The boot check runs at every start (cga-boot.service). After a resize and a restart it measures this computer again by itself.")"
    fi
    return 0
  fi
  rm -f "$unit_tmp"
  # A quiet install that could not get sudo is not fatal — the box still works,
  # it just needs `./get-started.sh --boot` by hand after a resize.
  [ "$mode" = "loud" ] && fail "$(txt S0_1_boot_failed "The boot check could not be installed (it needs sudo). Run this again as root, or run ./get-started.sh --boot by hand after a resize.")"
  say "      $(txt S0_1_boot_off "The boot check is not installed (no permission for the system service). Run sudo ./get-started.sh --install-boot-unit once, or ./get-started.sh --boot by hand after a resize.")"
  return 0
}

# A desktop session of the installing user runs its sound server (pipewire).
desktop_session_ok() {
  command -v systemctl >/dev/null 2>&1 || return 1
  systemctl --user is-active --quiet pipewire.service 2>/dev/null \
    || systemctl --user is-active --quiet pipewire.socket 2>/dev/null
}
# host_runner_code: the version of the code the program runner runs. The commit when the folder
# is a git copy, else the checksum of the runner script.
host_runner_code() {
  local c
  c="$(git rev-parse HEAD 2>/dev/null || true)"
  [ -n "$c" ] || c="$(cksum scripts/ops/bundle_supervisor.py 2>/dev/null | awk '{print $1 "-" $2}')"
  printf '%s' "$c"
}
# THE DEVICE CONTROL SETTINGS (Voyager 2026-12-16: the service ran, the app had no address and
# no token for it, and the Home page said "Room controls are not available.").
# device-control/device_control.py runs on the host as the person at the screen. It reads
# ~/.config/statecraft-device/settings.json (the address it listens on) and
# ~/.config/statecraft-device/token (the shared secret). The app in the container reads
# DEVICE_CONTROL_URL, DEVICE_CONTROL_TOKEN and DEVICE_CONTROL_USER (config/services.php, 'device').
# device_settings writes all of them, on every run, and changes only what differs:
#   the address   The gateway of the Docker network of the web app container: the address of
#                 this host as that container sees it (its default route). The service listens
#                 on that address only, never on the home network. Read on Vinculum 2026-12-17:
#                 the network fc_network has the gateway 172.18.0.1, and a request from inside
#                 fc_app to http://172.18.0.1:8080/up gave 200. The service counts a caller as
#                 "this machine" when it is in the network of its listen address, so the
#                 gateway of the app's own network is the right address, and
#                 host.docker.internal (the gateway of the default bridge, another network) is
#                 not. CGA_DEVICE_BIND sets another address. The port is the one in
#                 settings.json, or CGA_DEVICE_PORT, or 8765.
#   the token     48 random bytes as hex, made on this box, in a file of mode 600. It is never
#                 printed. A token that is there is kept.
#   the person    DEVICE_CONTROL_USER is the person whose screen this is. A value that is set is
#                 kept. With none, the database is asked for the owners of the live screen keys
#                 (the scope kiosk:login). One owner: that person. None or several: the key is
#                 not written and the script says so.
# The other keys of settings.json (display_key and the limits) stay as they are.
# Sets DEVICE_FILES_CHANGED=1 when the service must read its files again, and
# DEVICE_ENV_CHANGED=1 when the app must build its config cache again.
device_settings() {
  local conf="$HOME/.config/statecraft-device" gw port id tok owners u d out url
  DEVICE_FILES_CHANGED=0; DEVICE_ENV_CHANGED=0
  command -v python3 >/dev/null 2>&1 || return 1
  gw="${CGA_DEVICE_BIND:-$(get_env CGA_DEVICE_BIND | sed 's/#.*//' | tr -d '[:space:]')}"
  if [ -z "$gw" ]; then
    id="$(docker compose ps -q app 2>/dev/null | head -n 1 | tr -d '\r')" || true
    [ -n "$id" ] && gw="$(docker inspect --format '{{range .NetworkSettings.Networks}}{{.Gateway}} {{end}}' "$id" 2>/dev/null | tr -d '\r' | awk '{print $1}')" || true
  fi
  case "$gw" in ''|*[!0-9a-fA-F.:]*)
    say "      $(txt S0_1_units_device_no_address "The address of this box as the app sees it could not be read (the web app is not running). The room controls stay off. Run ./get-started.sh again when the app runs.")"
    return 1 ;;
  esac
  ( umask 077; mkdir -p "$conf" ) 2>/dev/null || return 1
  chmod 700 "$conf" 2>/dev/null || true
  if [ ! -s "$conf/token" ]; then
    ( umask 077; od -An -N48 -tx1 /dev/urandom | tr -d ' \n' > "$conf/token" ) || return 1
    DEVICE_FILES_CHANGED=1
  fi
  chmod 600 "$conf/token" 2>/dev/null || true
  out="$(python3 - "$conf/settings.json" "$gw" "${CGA_DEVICE_PORT:-8765}" <<'DEVICE_PY'
import json, os, sys
path, bind, port = sys.argv[1], sys.argv[2], sys.argv[3]
try:
    with open(path) as f:
        s = json.load(f)
    if not isinstance(s, dict):
        s = {}
except Exception:
    s = {}
old = dict(s)
s["bind"] = bind
try:
    s["port"] = int(s.get("port", port))
except (TypeError, ValueError):
    s["port"] = int(port)
if os.environ.get("CGA_DEVICE_PORT"):
    s["port"] = int(port)
if s != old or not os.path.exists(path):
    tmp = path + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(s, f, indent=2)
        f.write("\n")
    os.replace(tmp, path)
    print("changed %d" % s["port"])
else:
    print("same %d" % s["port"])
DEVICE_PY
)" || return 1
  case "$out" in changed*) DEVICE_FILES_CHANGED=1 ;; esac
  port="${out##* }"
  case "$port" in ''|*[!0-9]*) port=8765 ;; esac
  chmod 600 "$conf/settings.json" 2>/dev/null || true
  case "$gw" in *:*) url="http://[$gw]:$port" ;; *) url="http://$gw:$port" ;; esac
  if [ "$(get_env DEVICE_CONTROL_URL | tr -d '[:space:]')" != "$url" ]; then set_env DEVICE_CONTROL_URL "$url"; DEVICE_ENV_CHANGED=1; fi
  tok="$(tr -d '[:space:]' < "$conf/token" 2>/dev/null || true)"
  if [ -n "$tok" ] && [ "$(get_env DEVICE_CONTROL_TOKEN | tr -d '[:space:]')" != "$tok" ]; then set_env DEVICE_CONTROL_TOKEN "$tok"; DEVICE_ENV_CHANGED=1; fi
  tok=""
  if [ -z "$(get_env DEVICE_CONTROL_USER | sed 's/#.*//' | tr -d '[:space:]')" ]; then
    u="$(get_env DB_USERNAME | sed 's/#.*//' | tr -d '[:space:]')"; [ -n "$u" ] || u=fc_user
    d="$(get_env DB_DATABASE | sed 's/#.*//' | tr -d '[:space:]')"; [ -n "$d" ] || d=fair_constitution
    # One small bounded read: the table of the keys of the people of this box, two rows at most.
    owners="$(docker compose exec -T postgres psql -X -q -t -A -U "$u" -d "$d" \
      -c "SET statement_timeout = '15s'" \
      -c "SELECT DISTINCT user_id FROM api_keys WHERE revoked_at IS NULL AND (expires_at IS NULL OR expires_at > now()) AND scopes::text LIKE '%kiosk:login%' LIMIT 2" \
      2>/dev/null | tr -d '\r' | grep -E '^[0-9a-fA-F-]{36}$' || true)"
    if [ "$(printf '%s\n' "$owners" | grep -c .)" = "1" ]; then
      set_env DEVICE_CONTROL_USER "$owners"; DEVICE_ENV_CHANGED=1
    else
      say "      $(txt S0_1_units_device_no_person "The room controls need the person of this screen, and the database does not name one person yet. Pair the screen of this box in the app, then run ./get-started.sh again. To name the person by hand, set DEVICE_CONTROL_USER in .env to the id of that person.")"
    fi
  fi
  say "      $(txt S0_1_units_device_settings "The device control listens on {ADDRESS}, the address of this box as the app sees it. Its token is in a file only this account can read." '{ADDRESS}' "$url")"
  return 0
}

# install_firewall_unit: the firewall helper (firewall_unit_text). $1 = 1 when the code changed since the
# last run, so a running helper starts again with it. Never fatal: the box works without the helper.
install_firewall_unit() {
  local SUDO="" unit_tmp unit_dir="${CGA_SYSTEMD_DIR:-/etc/systemd/system}" unit had=0 changed="${1:-0}"
  unit="$unit_dir/cga-box-firewall.service"
  [ -f "$unit" ] && had=1
  # A box that has the helper gave its answer at the install.
  if [ "$had" = "0" ] && ! system_change_ok "$(txt S0_1_ask_firewall "Install the firewall helper (it uses the system package nftables)? It only watches and blocks nothing, until you close the box on the page What is open.")"; then
    say "      $(txt S0_1_firewall_not_asked "The firewall helper is not installed. To install it later, run ./get-started.sh again and answer Y.")"
    return 0
  fi
  if ! command -v python3 >/dev/null 2>&1; then
    say "      $(txt S0_1_firewall_no_python "The firewall helper was not installed: it needs python3. Install python3, then run ./get-started.sh again.")"
    return 0
  fi
  [ "$(id -u)" = "0" ] || SUDO="sudo"
  # A unit folder of its own (CGA_SYSTEMD_DIR) means the files are made for another system: no package is installed here.
  if [ -z "${CGA_SYSTEMD_DIR:-}" ] && ! command -v nft >/dev/null 2>&1 && [ ! -x /usr/sbin/nft ] && command -v apt-get >/dev/null 2>&1; then
    $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y -qq nftables >/dev/null 2>&1 || true
  fi
  unit_tmp="$(mktemp)"
  firewall_unit_text > "$unit_tmp"
  [ "$had" = "0" ] || [ "$(cat "$unit" 2>/dev/null)" = "$(cat "$unit_tmp")" ] || changed=1
  if $SUDO install -m 0644 "$unit_tmp" "$unit" 2>/dev/null \
     && $SUDO systemctl daemon-reload 2>/dev/null \
     && $SUDO systemctl enable --now cga-box-firewall.service >/dev/null 2>&1; then
    if [ "$had" = "1" ] && [ "$changed" = "1" ]; then $SUDO systemctl restart cga-box-firewall.service >/dev/null 2>&1 || true; fi
    say "      $(txt S0_1_firewall_on "The firewall helper runs (cga-box-firewall.service). See what is open, and close the box, on the page /node/exposed.")"
  else
    say "      $(txt S0_1_firewall_off "The firewall helper was not installed (no permission for the system service). Run ./get-started.sh again as a person who may use sudo.")"
  fi
  rm -f "$unit_tmp"
  return 0
}

# install_host_units: the two optional host services (THE TWO OPTIONAL HOST SERVICES, above).
# A full install and a light install both offer them, after the app starts.
# A later run restarts the program runner when its unit text changed, when this run downloaded
# an update, or when the code is not the code the runner was last started with
# (CGA_HOST_RUNNER_CODE in .env). enable --now alone starts a stopped unit only, so a running
# runner kept the old code after an update (setup flow wave V1 leftover).
install_host_units() {
  local SUDO="" unit_tmp user_dir unit_dir="${CGA_SYSTEMD_DIR:-/etc/systemd/system}" runner had=0 changed=0 code_now code_was
  command -v systemctl >/dev/null 2>&1 || return 0
  if ! system_change_ok "$(txt S0_1_ask_host_units "Install two optional services: the program runner (it starts the optional programs you choose in the app) and the device control of this screen?")"; then
    say "      $(txt S0_1_units_not_asked "The optional services are not installed. To install them later, run ./get-started.sh again and answer Y.")"
    return 0
  fi
  [ "$(id -u)" = "0" ] || SUDO="sudo"
  runner="$unit_dir/cga-bundle-supervisor.service"
  unit_tmp="$(mktemp)"
  host_runner_unit_text > "$unit_tmp"
  if [ -f "$runner" ]; then
    had=1
    [ "$(cat "$runner" 2>/dev/null)" = "$(cat "$unit_tmp")" ] || changed=1
  fi
  code_now="$(host_runner_code)"
  code_was="$(get_env CGA_HOST_RUNNER_CODE)"
  if [ "${UPDATED:-0}" = "1" ] || { [ -n "$code_now" ] && [ "$code_now" != "$code_was" ]; }; then changed=1; fi
  if ! command -v python3 >/dev/null 2>&1; then
    say "      $(txt S0_1_units_no_python "The program runner was not installed: it needs python3. Install python3, then run ./get-started.sh again.")"
  elif $SUDO install -m 0644 "$unit_tmp" "$runner" 2>/dev/null \
     && $SUDO systemctl daemon-reload 2>/dev/null \
     && $SUDO systemctl enable --now cga-bundle-supervisor.service >/dev/null 2>&1; then
    if [ "$had" = "1" ] && [ "$changed" = "1" ]; then
      if $SUDO systemctl restart cga-bundle-supervisor.service >/dev/null 2>&1; then
        say "      $(txt S0_1_units_runner_restarted "The program runner was restarted with the new code (cga-bundle-supervisor.service).")"
      else
        say "      $(txt S0_1_units_runner_restart_failed "The program runner could not be restarted. Run:  sudo systemctl restart cga-bundle-supervisor.service")"
      fi
    else
      say "      $(txt S0_1_units_runner_on "The program runner runs (cga-bundle-supervisor.service). See it:  journalctl -u cga-bundle-supervisor.service")"
    fi
    [ -n "$code_now" ] && set_env CGA_HOST_RUNNER_CODE "$code_now"
  else
    say "      $(txt S0_1_units_runner_off "The program runner was not installed (no permission for the system service). Run it by hand:  python3 scripts/ops/bundle_supervisor.py --report-every 60")"
  fi
  rm -f "$unit_tmp"
  install_firewall_unit "$changed"

  if [ "$(id -u)" = "0" ]; then
    say "      $(txt S0_1_units_device_root "The device control is a service of the person at the screen. Run ./get-started.sh as that person to install it.")"
    return 0
  fi
  user_dir="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
  local unit_new device_was="" device_on=0 unit_changed=0 room_done=0 room_go=0 screen_go=0 room_default
  unit_new="$(device_unit_text 2>/dev/null || true)"
  [ -f "$user_dir/statecraft-device.service" ] && device_was="$(cat "$user_dir/statecraft-device.service" 2>/dev/null || true)"
  if [ -z "$unit_new" ] || ! mkdir -p "$user_dir" 2>/dev/null || ! printf '%s\n' "$unit_new" > "$user_dir/statecraft-device.service" 2>/dev/null; then
    say "      $(txt S0_1_units_device_not_written "The device control was not installed (its unit could not be written to {DIR})." '{DIR}' "$user_dir")"
    return 0
  fi
  [ "$device_was" = "$unit_new" ] || unit_changed=1
  # The settings of the device control and the keys the app reads (THE DEVICE CONTROL SETTINGS).
  DEVICE_FILES_CHANGED=0; DEVICE_ENV_CHANGED=0
  device_settings || true
  if [ "$DEVICE_ENV_CHANGED" = "1" ]; then
    # The app reads the three keys from its config cache.
    bake_config || say "      $(txt S0_1_units_device_cache "The app did not read the new device settings yet. Run:  docker compose exec -T app php artisan config:cache")"
  fi
  # THE ORDER OF THE THREE STEPS (the contract with the room lane, wave V9):
  #   1. The device control is turned on when a sound session runs.
  #   2. The room voice of a box with no desktop is set up when no sound session runs
  #      (scripts/install/room-headless.sh).
  #   3. The screen of the box (scripts/install-kiosk-display.sh, KIOSK_YES=1) is set up on
  #      EVERY run after the room voice block. That script is safe to run again, and it starts
  #      or restarts its service by itself when its files changed.
  # Before, step 1 ended the function on a box whose screen session already ran, so an update
  # never reached the screen program, and it stayed on the old code.
  # The screen step runs on a box that has the screen service (a later run brings it up to
  # date, with no question: the answer was given at the install), and on a box with no desktop
  # (there the question is asked). A computer with a desktop of its own and no screen service
  # is not asked: this script does not turn a desktop into a room screen.
  if desktop_session_ok; then
    systemctl --user daemon-reload >/dev/null 2>&1 || true
    if systemctl --user enable --now statecraft-device.service >/dev/null 2>&1; then
      device_on=1
      # A running service read its files at its start. It starts again when they changed.
      if [ "$unit_changed" = "1" ] || [ "$DEVICE_FILES_CHANGED" = "1" ]; then
        [ -n "$device_was" ] && systemctl --user restart statecraft-device.service >/dev/null 2>&1 || true
      fi
      say "      $(txt S0_1_units_device_on "The device control runs (statecraft-device.service, a service of {USER})." '{USER}' "$(id -un)")"
    fi
  fi
  # W-0797 (lane room): a box with no desktop can still have the room voice and sound.
  # With no terminal the answer is CGA_ROOM_VOICE (yes or no). When that is not set it is
  # CGA_SYSTEM_CHANGES, and when that is not set it is yes. The script says which answer it used.
  # A box that has the room voice (its service file is there) gets the room setup on EVERY run,
  # with no question: the answer was given at the install. Voyager 2026-12-17: an update left
  # the voice loop on the code of the day before and the sound on the wrong output, because
  # the device control ran and this block was not reached. CGA_ROOM_VOICE=no skips it.
  local room_have=0
  [ -f "$user_dir/statecraft-voice.service" ] && room_have=1
  if [ -f "$APP_DIR/scripts/install/room-headless.sh" ] && { [ "$device_on" = "0" ] || [ "$room_have" = "1" ]; }; then
    if [ "$room_have" = "1" ]; then
      case "${CGA_ROOM_VOICE:-yes}" in [Nn]*) ;; *) room_go=1 ;; esac
    elif has_tty; then
      system_change_ok "$(txt S0_1_units_room_ask "Set up the room voice and sound of this box with no desktop?")" && room_go=1
    else
      room_default="${CGA_ROOM_VOICE:-${CGA_SYSTEM_CHANGES:-yes}}"
      case "$room_default" in
        [Nn]*) say "      $(txt S0_1_units_room_auto_no "No terminal to ask. The room voice is not set up (CGA_ROOM_VOICE=no). To set it up, run:  ROOM_YES=1 sh scripts/install/room-headless.sh")" ;;
        *)     room_go=1; say "      $(txt S0_1_units_room_auto_yes "No terminal to ask. The room voice is set up, because that is the default answer. To skip it, run with CGA_ROOM_VOICE=no.")" ;;
      esac
    fi
    if [ "$room_go" = "1" ]; then
      ROOM_YES=1 sh "$APP_DIR/scripts/install/room-headless.sh" && room_done=1
      [ "$room_done" = "1" ] || say "      $(txt S0_1_units_room_partial "The room voice is not fully set up. The lines above say what is left.")"
      # The room script turns the device control on. A service that ran before read its old files.
      if [ "$room_done" = "1" ] && [ -n "$device_was" ] && { [ "$unit_changed" = "1" ] || [ "$DEVICE_FILES_CHANGED" = "1" ]; }; then
        systemctl --user try-restart statecraft-device.service >/dev/null 2>&1 || true
      fi
    fi
  fi
  # The screen of the box (Voyager 2026-12-16: the TV stayed on the text login; and after an
  # update the screen program stayed on the old code). With no terminal the answer is
  # CGA_ROOM_SCREEN (yes or no), then CGA_SYSTEM_CHANGES, then yes.
  if [ -f "$APP_DIR/scripts/install-kiosk-display.sh" ]; then
    if [ -f "$unit_dir/statecraft-kiosk.service" ]; then
      case "${CGA_ROOM_SCREEN:-yes}" in [Nn]*) ;; *) screen_go=1 ;; esac
    elif [ "$device_on" = "0" ] && [ -f "$APP_DIR/scripts/install/room-headless.sh" ]; then
      if has_tty; then
        system_change_ok "$(txt S0_1_units_screen_ask "Show the node on the screen of this box?")" && screen_go=1
      else
        case "${CGA_ROOM_SCREEN:-${CGA_SYSTEM_CHANGES:-yes}}" in [Nn]*) ;; *) screen_go=1 ;; esac
      fi
    fi
    if [ "$screen_go" = "1" ]; then
      SUDO=""; [ "$(id -u)" = "0" ] || SUDO="sudo"
      # A new interface needs a new page load: the open page asks for files of the build before
      # (Voyager 2026-12-17: the TV stayed on a blank page after an update).
      $SUDO env KIOSK_YES=1 KIOSK_RELOAD="${INTERFACE_NEW:-0}" sh "$APP_DIR/scripts/install-kiosk-display.sh" \
        || say "      $(txt S0_1_units_screen_partial "The screen is not fully set up. The lines above say what is left.")"
    fi
  fi
  if [ "$device_on" = "1" ] || [ "$room_done" = "1" ]; then return 0; fi
  say "      $(txt S0_1_units_device_waits "The device control is installed but not on: it needs a desktop session with sound.")"
  say "      $(txt S0_1_units_device_later "When you sign in at the screen of this box, turn it on with:  systemctl --user enable --now statecraft-device.service")"
  return 0
}

if [ "$BOOT_UNIT" = "install" ]; then
  install_boot_unit loud
  exit 0
fi

# ── NO PART IN A RESTART LOOP (Voyager 2026-12-16: the background jobs started again 18 times
# and the run still ended with "Ready") ──────────────────────────────────────────────────────
# loop_snapshot prints one line for each container of this box: name, restart count, the
# "stopped for memory" flag, the "starting again" flag, the last exit code, the memory limit
# and the container ID.
loop_snapshot() {
  local ids
  ids="$(docker compose ps -a -q 2>/dev/null | tr '\n' ' ')" || true
  [ -n "${ids// /}" ] || return 0
  # shellcheck disable=SC2086
  docker inspect --format '{{.Name}} {{.RestartCount}} {{.State.OOMKilled}} {{.State.Restarting}} {{.State.ExitCode}} {{.HostConfig.Memory}} {{.Id}}' $ids 2>/dev/null | tr -d '\r' | sed 's#^/##' || true
}
# check_restart_loops BEFORE-SNAPSHOT START-SECONDS: reads the containers again after the watch
# time and names each part that started again in that time, with the reason. The watch time is
# CGA_LOOP_WATCH_SECONDS (default 90). Docker waits at most 60 seconds between two starts of a
# part that keeps stopping, so 90 seconds hold one new start of a part that stops soon after
# each start. A part that runs longer than the watch time before each stop is not caught. The
# time the script already waited for the page counts. Returns 1 when a part is in a loop.
# A container that was made again between the two readings has a new ID and a count that
# started at zero. A container that was not made again keeps its old count, so its count is
# compared with the count before (Voyager 2026-12-16: fc_mas held 9 old restarts).
check_restart_loops() {
  local before="$1" t0="$2" watch="${CGA_LOOP_WATCH_SECONDS:-90}" now after bad=0
  local name count oom restarting code mem id was was_id lim
  case "$watch" in ''|*[!0-9]*) watch=90 ;; esac
  [ -n "$before" ] || return 0
  now=$(date +%s)
  if [ $(( now - t0 )) -lt "$watch" ]; then
    say "$(txt S0_1_loop_watch "Checking that every part stays up ({SECONDS} seconds)..." '{SECONDS}' "$(( watch - (now - t0) ))")"
    sleep $(( watch - (now - t0) ))
  fi
  after="$(loop_snapshot)"
  [ -n "$after" ] || return 0
  while read -r name count oom restarting code mem id; do
    [ -n "$name" ] || continue
    case "$count" in ''|*[!0-9]*) continue ;; esac
    was="$(printf '%s\n' "$before" | awk -v n="$name" '$1 == n { print $2; exit }')"
    case "$was" in ''|*[!0-9]*) was=$count ;; esac
    was_id="$(printf '%s\n' "$before" | awk -v n="$name" '$1 == n { print $7; exit }')"
    if [ -n "$id" ] && [ -n "$was_id" ] && [ "$id" != "$was_id" ]; then was=0; fi
    lim=0; case "$mem" in ''|*[!0-9]*) ;; *) lim=$(( mem / 1048576 )) ;; esac
    if [ "$count" -gt "$was" ] || [ "$restarting" = "true" ]; then
      bad=1
      if [ "$oom" = "true" ] || [ "$code" = "137" ]; then
        say "  $(txt S0_1_loop_memory "The part {NAME} stops and starts again without end ({COUNT} starts, {NEW} in this check). It was stopped for memory: its limit is {LIMIT} MB and it needs more. See the plan:  ./get-started.sh --show-memory   Measure again:  ./get-started.sh --rederive" '{NAME}' "$name" '{COUNT}' "$count" '{NEW}' "$(( count - was ))" '{LIMIT}' "$lim")"
      else
        say "  $(txt S0_1_loop_other "The part {NAME} stops and starts again without end ({COUNT} starts, {NEW} in this check). Its last exit code is {CODE}. It was not stopped for memory. Read why:  docker logs --tail 50 {NAME}" '{NAME}' "$name" '{COUNT}' "$count" '{NEW}' "$(( count - was ))" '{CODE}' "$code")"
      fi
    elif [ "$oom" = "true" ]; then
      say "  $(txt S0_1_loop_oom_inside "A program inside the part {NAME} was stopped for memory (limit {LIMIT} MB). The part itself kept running. See the plan:  ./get-started.sh --show-memory" '{NAME}' "$name" '{LIMIT}' "$lim")"
    fi
  done <<LOOP_EOF
$after
LOOP_EOF
  [ "$bad" = "0" ] && say "$(txt S0_1_loop_none "No part is in a restart loop.")"
  return "$bad"
}

# check_clock: one read-only line about the clock (the scheduler container). The restart check
# above does not see a clock whose runs stack, because that container never starts again
# (Voyager 2026-12-16: 332 processes, the box stopped answering). This reads the process list
# of the container and compares it with its normal count: the small init, the clock, the tick,
# and at most one process for each schedule entry (cga_clock_normal_max). More than one run of
# the schedule alive at one time is the same fault, at any count. Returns 1 when the clock
# is not healthy. It changes nothing.
check_clock() {
  local id list n runs max
  id="$(docker compose ps -q scheduler 2>/dev/null | head -n 1 | tr -d '\r')" || true
  [ -n "$id" ] || return 0
  list="$(docker top "$id" 2>/dev/null | tr -d '\r' | tail -n +2)" || true
  n="$(printf '%s\n' "$list" | grep -c . || true)"
  case "$n" in ''|*[!0-9]*|0) return 0 ;; esac
  runs="$(printf '%s\n' "$list" | grep -v 'sh -c' | grep -cE 'artisan (schedule:run|clock:tick)' || true)"
  max=""
  command -v cga_clock_normal_max >/dev/null 2>&1 || { [ -f scripts/install/light_lib.sh ] && . scripts/install/light_lib.sh; } || true
  command -v cga_clock_normal_max >/dev/null 2>&1 && max="$(cga_clock_normal_max routes/console.php 2>/dev/null || true)"
  case "$max" in ''|*[!0-9]*) max=83 ;; esac
  if [ "$n" -gt "$max" ] || [ "${runs:-0}" -gt 1 ]; then
    say "$(txt S0_1_clock_stacked "The clock runs {N} programs. Its normal count is at most {MAX}. {RUNS} runs of the schedule are alive at one time: earlier runs did not end. Start the clock again:  docker compose up -d --force-recreate scheduler" '{N}' "$n" '{MAX}' "$max" '{RUNS}' "${runs:-0}")"
    return 1
  fi
  say "$(txt S0_1_clock_ok "The clock runs {N} programs. Its normal count is at most {MAX}." '{N}' "$n" '{MAX}' "$max")"
  return 0
}
# check_limits: read-only lines about the memory limits. Docker says when the kernel of this
# box does not hold a part to its memory limit or does not bound its swap; then the limits in
# .env are not in force, and a part that grows takes the memory and the swap of the whole box.
# A part whose swap bound is not its memory limit is named too. It changes nothing.
check_limits() {
  local caps mem swap ids name m s loose=""
  caps="$(docker info --format '{{.MemoryLimit}} {{.SwapLimit}}' 2>/dev/null | tr -d '\r')" || true
  mem="${caps%% *}"; swap="${caps##* }"
  if [ "$mem" = "false" ]; then
    say "$(txt S0_1_limits_no_memory "This box does not hold the parts to their memory limits: the memory control of the kernel is off. A part that grows can take all the memory of the box. To switch it on, run ./get-started.sh on the box and read the lines about the memory control. It works after a restart of the box.")"
    return 1
  fi
  if [ "$swap" = "false" ]; then
    say "$(txt S0_1_limits_no_swap "This box does not bound the swap of the parts: the kernel does not count swap for each part. A part at its memory limit can fill the swap of the box. Check:  docker info | grep -i swap")"
    return 1
  fi
  [ -z "$(get_env CGA_MEMSWAP)" ] || return 0
  ids="$(docker compose ps -q 2>/dev/null | tr '\n' ' ')" || true
  [ -n "${ids// /}" ] || return 0
  while read -r name m s; do
    case "$m" in ''|*[!0-9]*|0) continue ;; esac
    [ "$s" = "$m" ] || loose="$loose ${name#/}"
  done <<LIMITS_EOF
$(docker inspect --format '{{.Name}} {{.HostConfig.Memory}} {{.HostConfig.MemorySwap}}' $ids 2>/dev/null | tr -d '\r')
LIMITS_EOF
  if [ -n "$loose" ]; then
    say "$(txt S0_1_limits_loose "These parts have a memory limit and no swap bound:{NAMES}. Make them again so the bound applies:  docker compose up -d --force-recreate" '{NAMES}' "$loose")"
    return 1
  fi
  return 0
}

# --boot: the boot check. Bounded and quiet: no update, no prompt, no build,
# no browser. When the host is the one the ledger was derived on, it does
# nothing (Docker's restart policy already returned the services). When the
# RAM or the cores changed, configure_host_memory re-derives every ledger
# value; the services that are RUNNING are recreated with the new caps (a
# service the operator stopped stays stopped), the config cache is re-baked
# and Horizon restarts so the lane pools take the new widths.
if [ "$BOOT" = "1" ]; then
  [ "$FIRST_RUN" != "1" ] || fail "$(txt S0_1_run_boot_for_installed_box "--boot is for an installed box. Run ./get-started.sh once first.")"
  say "$(txt S0_1_run_boot_check_measuring_host "Boot check: measuring the host...")"
  configure_host_memory
  memory_control_check say
  # The restart that switched the memory control on is this boot: the parts made while it was
  # off get their limits now.
  recreate_unlimited_parts
  if [ "${REDERIVE:-0}" != "1" ] && [ "${MEM_PLAN_CHANGED:-0}" != "1" ] && [ "$LAN_CHANGED" != "1" ]; then
    say "$(txt S0_1_run_host_unchanged_nothing_re "Host unchanged: nothing to re-derive.")"
    exit 0
  fi
  # Docker starts the restart-policy containers while it comes up: wait for
  # the set to settle before it is read.
  i=0
  while [ "$i" -lt 30 ]; do
    pending="$(docker compose ps --services --status restarting --status created 2>/dev/null | tr '\n' ' ')"
    [ -z "${pending// /}" ] && break
    i=$((i+1)); sleep 2
  done
  # A part that keeps stopping (its memory limit was below its start need) is in the state
  # "restarting", not "running". It is read too, so it gets its new limit.
  svcs="$(docker compose ps --services --status running --status restarting 2>/dev/null | tr '\n' ' ')"
  # Only the home network address changed: build the config cache again. The services keep running.
  if [ "${REDERIVE:-0}" != "1" ] && [ "${MEM_PLAN_CHANGED:-0}" != "1" ]; then
    say "$(txt S0_1_run_host_unchanged_home_network "Host unchanged. The home network address is new: {NEW_URL}" '{NEW_URL}' "$(lan_env CGA_LAN_URL)")"
    case " $svcs " in
      *" app "*)
        i=0
        while [ "$i" -lt 60 ]; do
          if docker compose exec -T app php -v >/dev/null 2>&1; then break; fi
          i=$((i+1)); sleep 5
        done
        bake_config || say "  $(txt S0_1_run_config_cache_did_not "config:cache did not run. The next run of ./get-started.sh does it.")"
        ;;
      *) say "  $(txt S0_1_run_app_not_running_next "The app is not running. The next run of ./get-started.sh builds the config cache.")" ;;
    esac
    say "$(txt S0_1_run_boot_check_done "Boot check done.")"
    exit 0
  fi
  if [ -z "${svcs// /}" ]; then
    say "$(txt S0_1_run_host_changed_and_env "Host changed and .env is re-derived. No service is running, so nothing was recreated.")"
    exit 0
  fi
  if [ "${REDERIVE:-0}" = "1" ]; then
    say "$(txt S0_1_run_host_changed_recreating_running "Host changed: recreating the running services with the re-derived sizes: {PARTS}" '{PARTS}' "$svcs")"
  else
    say "$(txt S0_1_run_memory_plan_changed_recreating "The memory plan changed: recreating the running services with the new sizes: {PARTS}" '{PARTS}' "$svcs")"
  fi
  LOOP_T0=$(date +%s)
  LOOP_BEFORE="$(loop_snapshot)"
  # shellcheck disable=SC2086
  docker compose up -d $svcs || fail "$(txt S0_1_run_recreate_failed_env_already "The recreate failed. .env already holds the re-derived sizes; run:  docker compose up -d")"
  case " $svcs " in
    *" app "*)
      i=0
      while [ "$i" -lt 60 ]; do
        if docker compose exec -T app php -v >/dev/null 2>&1; then break; fi
        i=$((i+1)); sleep 5
      done
      bake_config || say "  $(txt S0_1_run_config_cache_did_not_run "config:cache did not run; run it once the app is up.")"
      docker compose restart horizon scheduler >/dev/null 2>&1 || true
      ;;
  esac
  # Compose makes again only the parts whose settings changed. The check reads the container
  # ID: a part that was made again counts from zero, and a part that was not keeps its count.
  if ! check_restart_loops "$LOOP_BEFORE" "$LOOP_T0"; then
    say "$(txt S0_1_loop_summary "One or more parts do not stay up. The lines above name each part and the reason.")"
    say "$(txt S0_1_run_boot_check_done "Boot check done.")"
    exit 3
  fi
  check_clock || true
  check_limits || true
  say "$(txt S0_1_run_boot_check_done "Boot check done.")"
  exit 0
fi

# Light install (light-install lane, W-0722): a small board takes the prebuilt
# image and interface files and builds nothing. The light installer does the
# rest of the steps itself.
# The light install takes a published release. When none is published (HTTP 404), a first install that
# chose light by itself does one of two things (W-0793):
#   - the full install, built on this computer, when its parts fit (the memory floors);
#   - else the light install, built on this computer one time (scripts/release/build-local.sh).
# Before, the second case ended with "too small for the full install" and nothing was installed.
# A box that runs a version built here (local-...) or taken from the USB stick (usb-...) goes to the
# published release as soon as there is one. Until then a run with the same code uses the files that
# are here, and a run with new code builds them again.
light_code_id() { local c; c="$(git rev-parse HEAD 2>/dev/null || cat .usb-commit 2>/dev/null || true)"; printf '%s' "${c:0:12}"; }
light_source() {
  local have rel_code id base="${CGA_RELEASE_BASE:-https://github.com/$REPO/releases}"
  [ -z "${CGA_VERSION:-}" ] || return 0
  # A box made from the finished system holds the code, the interface and the app image: nothing is downloaded or built.
  case "${CGA_LOCAL_APP:-$(get_env CGA_LOCAL_APP | tr -d '[:space:]')}" in 1) export CGA_LOCAL_APP=1; return 0 ;; esac
  have="$(get_env CGA_VERSION | tr -d '[:space:]')"
  case "$have" in ''|local-*|usb-*) ;; *) return 0 ;; esac
  command -v curl >/dev/null 2>&1 || return 0
  rel_code="$(curl -sL -o /dev/null -w '%{http_code}' --max-time 30 "$base/latest/download/VERSION" 2>/dev/null || true)"
  [ "$rel_code" != "200" ] || return 0
  id="$(light_code_id)"
  if [ -n "$have" ] && [ -d "release/$have" ] && { [ "$rel_code" != "404" ] || [ "${have#*-}" = "$id" ]; }; then
    export CGA_VERSION="$have" CGA_OFFLINE=1
    return 0
  fi
  [ "$rel_code" = "404" ] || return 0
  if [ -z "$have" ] && [ -z "$INSTALL_KIND" ] && ( set_env() { :; }; MEM_DRY=1; configure_host_memory ) >/dev/null 2>&1; then
    say "      $(txt S0_1_no_release "This computer is below the full set's planned memory, and no prebuilt release is published yet.")"
    say "      $(txt S0_1_full_here "It gets the full install, built here. The first start takes longer.")"
    INSTALL_KIND=full
    return 0
  fi
  set_env CGA_INSTALL_PROFILE light   # a second run goes on with the light install, not the full one
  say "      $(txt S0_1_light_local "No prebuilt release is published yet. This computer builds its light install now, one time (20 to 60 minutes).")"
  bash scripts/release/build-local.sh "local-${id:-code}" "$APP_DIR/dist/local-release" \
    || fail "$(txt S0_1_light_local_failed "The light install could not be built. Nothing was started. Check the network, then run this again: it goes on from the parts that are done.")"
  export CGA_VERSION="local-${id:-code}" CGA_OFFLINE=1 CGA_RELEASE_BASE="file://$APP_DIR/dist/local-release"
}
if [ "$(choose_install_kind)" = "light" ]; then light_source; fi
if [ "$(choose_install_kind)" = "light" ]; then
  # The choice is written now, so a run that stops half way goes on with the light install.
  set_env CGA_INSTALL_PROFILE light
  say "$(txt S0_1_step4_light "[4/5] This computer gets the light install: your own tools and your household. Hosting a community stays dormant here.")"
  configure_map_data "$FIRST_RUN"
  choose_map_data light
  record_archive_identity
  memory_control_check ask
  bash scripts/install/light-install.sh || exit $?
  recreate_unlimited_parts
  # The two optional host services (W-0771) are offered on a light box too: a small board is
  # the box the device control of a screen is for.
  if [ "$NO_HOST_UNITS" != "1" ] && [ "$(uname -s)" = "Linux" ]; then
    install_host_units
  fi
  exit 0
fi

# Light install (light-install lane, W-0722): a light box changes to the full
# install only on --full. The light settings would otherwise keep the full stack
# on the light compose file with the engines and clocks off. They are removed,
# the light worker container is stopped (the full stack has no such service),
# and every host-sized value is derived again for the full set.
if [ "$(get_env CGA_INSTALL_PROFILE)" = "light" ]; then
  # The floors of the full install are checked BEFORE the light install is taken apart. A box
  # too small for the full install keeps its light install as it is. The check runs in a
  # subshell that writes nothing to .env.
  ( set_env() { :; }; MEM_DRY=1; configure_host_memory ) || exit 1
  say "      $(txt S0_1_run_box_was_light_install "This box was a light install. It changes to the full install now.")"
  docker compose rm -sf worker >/dev/null 2>&1 || true
  for k in COMPOSE_FILE COMPOSE_PROFILES CGA_MEM_PROFILE CGA_ENGINE_PUMPS CGA_CLOCKS_FROZEN REDIS_QUEUE_HOST CGA_RELEASE_DIR CGA_APP_IMAGE; do
    if grep -qE "^[[:space:]]*$k=" .env 2>/dev/null; then
      env_lock; grep -vE "^[[:space:]]*$k=" .env > .env.tmp && env_put .env.tmp; env_unlock
    fi
  done
  set_env CGA_INSTALL_PROFILE full
  REDERIVE=1
fi

# THE VOICE OF THE BOX STARTS WITH THE OTHER PARTS (the USB box). The first start of a box from a
# finished system names its voice in CGA_BOX_SPEECH. The speech file goes into COMPOSE_FILE before the
# memory plan, so the plan counts text to speech and the one "docker compose up -d" starts it. The
# voice is optional and must not stop the install: the file goes in only when the image and the files
# of the voice are on this computer (the image itself reads its volume, with no network and no
# download). When a check fails nothing changes, and ready-start.sh tries the voice at its end.
speech_in_list() { case ":$(get_env COMPOSE_FILE | tr -d "'[:space:]"):" in *:docker-compose.speech.yml:*|*:docker-compose.voice-assistant.yml:*) return 0 ;; esac; return 1; }
adopt_box_speech() {
  local voice="${CGA_BOX_SPEECH:-}" image volume list
  case "$voice" in ''|*[!A-Za-z0-9_.-]*) return 0 ;; esac
  [ -f docker-compose.speech.yml ] || return 0
  if ! speech_in_list; then
    image="$(docker compose -f docker-compose.yml -f docker-compose.speech.yml config --images piper 2>/dev/null | tr -d '\r' | grep piper | head -n 1)" || true
    volume="$(basename "$PWD")_voice_piper"
    [ -n "$image" ] && docker image inspect "$image" >/dev/null 2>&1 || return 0
    docker volume inspect "$volume" >/dev/null 2>&1 || return 0
    docker run --rm --pull never --network none --entrypoint test -v "$volume:/data:ro" "$image" -s "/data/$voice.onnx" >/dev/null 2>&1 || return 0
    list="$(get_env COMPOSE_FILE | tr -d "'[:space:]")"
    set_env COMPOSE_FILE "${list:-docker-compose.yml}:docker-compose.speech.yml"
  fi
  set_env VOICE_PIPER_VOICE "$voice"
}
# drop_box_speech: takes the speech file out of COMPOSE_FILE again. True only when this start put the
# voice of the box in and something was taken out.
drop_box_speech() {
  local list
  [ -n "${CGA_BOX_SPEECH:-}" ] || return 1
  list="$(get_env COMPOSE_FILE | tr -d "'[:space:]")"
  case "$list" in *:docker-compose.speech.yml) set_env COMPOSE_FILE "${list%:docker-compose.speech.yml}" ;; *) return 1 ;; esac
}

say "$(txt S0_1_step4 "[4/5] Configuring...")"
configure_map_data "$FIRST_RUN"
choose_map_data full
record_archive_identity
memory_control_check ask
adopt_box_speech
configure_host_memory

# THE INTERFACE IS A BUILT BUNDLE BY DEFAULT (WoS 2026-09-02): a remote
# browser cannot load assets from a dev server bound to localhost:5173, so
# the default path builds the interface and nginx serves it from /build.
# COMPOSE_PROFILES=dev in .env keeps the hot-reload dev server for
# developers and skips the build. The build runs under its own derived cap
# (it needs ~1 GB; the service cap on a small host killed it silently) and
# a failed build stops the script loudly.
build_interface() {
  case ",$(get_env COMPOSE_PROFILES)," in
    *",dev,"*) say "  $(txt S0_1_dev_profile "Developer profile: the Vite dev server serves the interface (no build).")"; return 0;;
  esac
  # The USB installer (W-0813): the stick carries the built interface and the box has no network
  # at its first run, so no build runs. CGA_INTERFACE_PREBUILT=1 with no built interface builds.
  # The texts (public/i18n) are part of the built interface: with no texts every page shows the names
  # of its texts in place of the words (Voyager 2026-12-22), so that box builds too.
  if [ "${CGA_INTERFACE_PREBUILT:-0}" = "1" ] && [ -f public/build/manifest.json ] && [ -f public/i18n/en.json ]; then
    say "  $(txt S0_1_build_prebuilt "The interface on this box is already built. No build runs.")"
    return 0
  fi
  # The cap alone is not enough (WoS D2, 2026-09-02): V8 sizes its own heap
  # from what it believes is available and died at a 505 MB heap under a
  # 1024 MB cap. The build gets an explicit heap limit at 70% of the cap,
  # and the cap floor is 1536 MB: a production build of this interface
  # needs about 1 GB of heap.
  # Measured 2026-12-16 on a blank 8 GB machine: the build peaked at 2.3 GB and died under a
  # 1968 MB cap. The cap is now 75% of the memory that is free at this moment, read from the
  # host, between 1536 MB and 6144 MB. When the build fails on Linux, the workers stop for
  # the build, the cap is measured again, the build runs once more, and the workers start.
  local host_mb="${total_mb:-4096}" avail_mb build_mb heap_mb
  interface_caps() {
    avail_mb="$(awk '/^MemAvailable:/{print int($2/1024)}' /proc/meminfo 2>/dev/null || true)"
    [ -n "${avail_mb:-}" ] || avail_mb=$(( host_mb / 2 ))
    build_mb=$(clamp $(( avail_mb * 75 / 100 )) 1536 6144)
    heap_mb=$(( build_mb * 75 / 100 ))
  }
  # THE OLD INTERFACE STAYS UNTIL THE NEW ONE IS COMPLETE (Voyager 2026-12-16: the build emptied
  # public/build while it ran, and for 40 seconds to 4 minutes every page failed with "Vite
  # manifest not found"). docker/vite/build-swap.sh runs inside the build container: it builds
  # into public/build-next, and only a build that ended with success takes the place of
  # public/build. The files of the build before stay reachable, for the pages that are still
  # open. A failed build changes nothing in public/build.
  run_interface_build() {
    say "  $(txt S0_1_build "Building the interface (memory cap {CAP}m, node heap {HEAP}m)..." '{CAP}' "${build_mb}" '{HEAP}' "${heap_mb}")"
    MEM_VITE="${build_mb}m" docker compose run --rm --no-deps -e NODE_OPTIONS="--max-old-space-size=${heap_mb}" vite sh docker/vite/build-swap.sh
  }
  interface_caps
  if run_interface_build; then
    rm -f public/hot   # a stale dev-server marker would send browsers to :5173
    INTERFACE_NEW=1
    say "  $(txt S0_1_build_swapped "The new interface is in place. The pages kept the old interface until the build was complete.")"
    return 0
  fi
  say "  $(txt S0_1_build_retry "The interface build did not finish. The workers stop for one more try with more memory.")"
  [ -f public/build/manifest.json ] && say "  $(txt S0_1_build_kept "The interface that was in use stays in place. The pages keep working with it.")"
  docker compose stop horizon scheduler etl >/dev/null 2>&1 || true
  interface_caps
  if run_interface_build; then
    rm -f public/hot
    INTERFACE_NEW=1
    docker compose start horizon scheduler etl >/dev/null 2>&1 || true
    say "  $(txt S0_1_build_swapped "The new interface is in place. The pages kept the old interface until the build was complete.")"
    return 0
  fi
  docker compose start horizon scheduler etl >/dev/null 2>&1 || true
  [ -f public/build/manifest.json ] && say "  $(txt S0_1_build_kept "The interface that was in use stays in place. The pages keep working with it.")"
  fail "$(txt S0_1_run_interface_build_failed_under "The interface build failed under a {CAP}m cap. Nothing else changed. Fix, then run:  MEM_VITE={CAP}m docker compose run --rm --no-deps -e NODE_OPTIONS=--max-old-space-size={HEAP} vite sh docker/vite/build-swap.sh" '{CAP}' "${build_mb}" '{HEAP}' "${heap_mb}")"
}

# The chat, sign-in and call services read five config files that hold secrets, so the code
# does not carry them. scripts/ops/seed_node_config.py renders each missing one from its
# template with values chosen on this box. Found 2026-12-16 on the first blank machine:
# with the files absent Docker made empty folders in their place and the two services
# restarted without end. An empty folder at a file path is removed first.
seed_node_config() {
  local f
  for f in docker/livekit/livekit.yaml docker/matrix/appservice/registration.yaml docker/matrix/conf.d/10-cga.yaml docker/matrix/conf.d/20-mas.yaml docker/matrix/mas/config.yaml; do
    if [ -d "$f" ]; then rmdir "$f" 2>/dev/null || sudo -n rmdir "$f" 2>/dev/null || say "      $(txt S0_1_run_folder_and_could_not "{FILE} is a folder and could not be removed. Remove it, then run this again." '{FILE}' "$f")"; fi
  done
  [ -f scripts/ops/seed_node_config.py ] || return 0
  if command -v python3 >/dev/null 2>&1 && command -v openssl >/dev/null 2>&1; then
    python3 scripts/ops/seed_node_config.py --root . | tee .seed_node_config.out | sed 's/^/      /' || say "      $(txt S0_1_run_chat_config_files_were "The chat config files were not made. Chat and calls stay off until:  python3 scripts/ops/seed_node_config.py")"
  else
    say "      $(txt S0_1_run_python3_or_openssl_missing "python3 or openssl is missing. Chat and calls stay off until both are installed and this runs again.")"
  fi
}
seed_node_config
# A service that was created while a file was absent holds the wrong mount. It is made again.
SEEDED_CONFIG=0
if grep -q '^wrote ' .seed_node_config.out 2>/dev/null; then SEEDED_CONFIG=1; fi
rm -f .seed_node_config.out

# -- 5. Start the app --------------------------------------------------------
say "$(txt S0_1_step5 "[5/5] Starting the app. The FIRST run downloads and builds everything (10-30 minutes); later starts take seconds...")"
if ! docker compose up -d; then
  # A first boot occasionally trips over itself (a container loses a race and
  # restarts) - re-issuing the same command resumes and finishes the job.
  say "$(txt S0_1_start_retry "The first start reported a problem - giving it one more push (this is usually enough)...")"
  sleep 20
  # The last push leaves out the voice of the box, so an error of that part cannot stop the install.
  docker compose up -d || { drop_box_speech && docker compose up -d; } || fail "$(txt S0_1_run_app_containers_had_trouble "The app containers had trouble starting. This script is safe to run again and resumes where it left off - try that first. If it keeps failing, run:  docker compose logs app --tail 50   in this folder and report what it says.")"
fi
if [ "$SEEDED_CONFIG" = "1" ] && docker compose ps -a --services 2>/dev/null | grep -qx matrix; then
  docker compose up -d --force-recreate matrix mas >/dev/null 2>&1 || say "  $(txt S0_1_run_chat_services_did_not "The chat services did not start. The rest of the app is not affected.")"
fi
recreate_unlimited_parts
build_interface

# FRESH INSTALL: load the database schema (fresh-install walk, 2026-08-02 —
# a brand-new clone booted with an EMPTY database and /setup 500'd; the
# update branch below migrates, but a first install never did). The app
# container composer-installs on first boot (minutes); wait for its DONE
# stamp (vendor/.installed-hash) before migrating.
# A first run that stopped before this point (found 2026-12-16: the interface build failed)
# left a box with no schema, and the next run skipped the load. The schema is now loaded
# whenever the database has no migrations table.
NEED_SCHEMA=0
if [ "$JUST_DOWNLOADED" = "1" ] || [ "$FIRST_RUN" = "1" ]; then NEED_SCHEMA=1
elif [ "$(docker compose exec -T postgres psql -U "$(get_env DB_USERNAME)" -d "$(get_env DB_DATABASE)" -tAc "select to_regclass('public.migrations') is null" 2>/dev/null | tr -d '[:space:]')" = "t" ]; then NEED_SCHEMA=1
fi
if [ "$NEED_SCHEMA" = "1" ]; then
  FIRST_RUN=1
  say "$(txt S0_1_schema "Loading the database schema (waits for the first-boot dependency install)...")"
  i=0
  while [ "$i" -lt 240 ]; do
    if docker compose exec -T app test -f vendor/.installed-hash >/dev/null 2>&1; then break; fi
    i=$((i+1)); sleep 5
  done
  if ! docker compose exec -T app php artisan migrate --force; then
    sleep 15
    docker compose exec -T app php artisan migrate --force || say "  $(txt S0_1_run_schema_load_failed_run "Schema load failed - run:  docker compose exec app php artisan migrate --force   once the app is up.")"
  fi
  # A new node needs its clock registry (the scheduler reads it) and its own identity for
  # links to other nodes. Both commands change nothing on a node that already has them.
  say "$(txt S0_1_run_setting_up_clocks_and "Setting up the clocks and this node's identity...")"
  bake_config || true
  docker compose exec -T app php artisan db:seed --class=ClockRegistrySeeder --force >/dev/null 2>&1 || say "  $(txt S0_1_run_clock_registry_was_not "The clock registry was not seeded - run:  docker compose exec app php artisan db:seed --class=ClockRegistrySeeder --force")"
  docker compose exec -T app php artisan federation:init >/dev/null 2>&1 || say "  $(txt S0_1_run_node_identity_was_not "The node identity was not made - run:  docker compose exec app php artisan federation:init")"
  docker compose up -d matrix mas >/dev/null 2>&1 || true
fi

# wait_app_ready: wait until the web app container answers a command and its PHP libraries are
# installed. `docker compose up -d` returns while the container is still being made again, and
# a command sent in that time fails. Bounded by CGA_APP_WAIT_SECONDS (default 1200: the same
# 20 minutes the schema load above waits for a first install of the libraries on a slow box).
wait_app_ready() {
  local limit="${CGA_APP_WAIT_SECONDS:-1200}" step="${CGA_APP_WAIT_STEP_SECONDS:-5}" waited=0 told=0
  case "$limit" in ''|*[!0-9]*) limit=1200 ;; esac
  case "$step" in ''|*[!0-9]*) step=5 ;; esac
  while :; do
    if docker compose exec -T app test -f vendor/autoload.php >/dev/null 2>&1; then return 0; fi
    [ "$waited" -ge "$limit" ] && return 1
    if [ "$told" = "0" ]; then
      told=1
      say "  $(txt S0_1_db_wait_app "Waiting for the web app to start (at most {SECONDS} seconds)..." '{SECONDS}' "$limit")"
    fi
    sleep "$step"; waited=$(( waited + (step > 0 ? step : 1) ))
  done
}
# pending_db_changes: prints the number of database changes that are not applied. It prints
# nothing and returns 1 when the status cannot be read: a failed call is UNKNOWN, never "none"
# (Voyager 2026-12-16: 11 changes were skipped, because the call failed while the container
# was being made again and the failure read as "nothing pending").
pending_db_changes() {
  local out
  out="$(docker compose exec -T app php artisan migrate:status 2>/dev/null)" || return 1
  # A real status holds a line for each change (Ran or Pending). An empty answer is not a status.
  printf '%s\n' "$out" | grep -qE 'Ran|Pending' || return 1
  printf '%s\n' "$out" | grep -c 'Pending' || true
}
# read_pending: pending_db_changes with retries (CGA_DB_STATUS_TRIES, default 6, one step apart).
# Sets PENDING to the number, or to "unknown".
read_pending() {
  local tries="${CGA_DB_STATUS_TRIES:-6}" step="${CGA_APP_WAIT_STEP_SECONDS:-5}" n=0
  case "$tries" in ''|*[!0-9]*) tries=6 ;; esac
  case "$step" in ''|*[!0-9]*) step=5 ;; esac
  PENDING=unknown
  while [ "$n" -lt "$tries" ]; do
    if PENDING="$(pending_db_changes)" && [ -n "$PENDING" ]; then return 0; fi
    PENDING=unknown
    n=$(( n + 1 )); [ "$n" -lt "$tries" ] && sleep "$step"
  done
  return 1
}
# verify_db_changes: after an apply, zero changes must be pending. Says the result in plain words.
verify_db_changes() {
  read_pending || true
  if [ "$PENDING" = "0" ]; then
    say "  $(txt S0_1_db_all_applied "Every database change is applied.")"
    return 0
  elif [ "$PENDING" = "unknown" ]; then
    say "  $(txt S0_1_db_status_unknown "The list of database changes could not be read. Check it by hand:  docker compose exec app php artisan migrate:status")"
  else
    say "  $(txt S0_1_db_still_pending "{COUNT} database changes are still not applied. Run:  docker compose exec app php artisan migrate --force   and read what it says." '{COUNT}' "$PENDING")"
  fi
  return 1
}

# A copy of the code that was updated outside this script (git pull, fleet control) can hold
# database changes too. Applying them is safe to repeat: with none pending it does nothing.
# The app container must answer first. A status that cannot be read is unknown, and then the
# apply runs too (it changes nothing when no change is pending).
if [ "${NEED_SCHEMA:-0}" != "1" ] && [ "$UPDATED" != "1" ]; then
  wait_app_ready || say "  $(txt S0_1_db_app_not_ready "The web app did not start in time. The database changes are tried now. Look at:  docker compose logs app --tail 50")"
  read_pending || true
  if [ "$PENDING" != "0" ]; then
    if [ "$PENDING" = "unknown" ]; then
      say "$(txt S0_1_db_apply_unknown "The list of database changes could not be read. Applying database changes now (this changes nothing when none is waiting)...")"
    else
      say "$(txt S0_1_db_apply "Applying {COUNT} new database changes..." '{COUNT}' "$PENDING")"
    fi
    docker compose exec -T app php artisan migrate --force || say "  $(txt S0_1_run_migration_failed_run_docker "Migration failed - run:  docker compose exec app php artisan migrate --force   once the app is up.")"
    verify_db_changes || true
    docker compose restart horizon scheduler >/dev/null 2>&1 || true
  fi
fi

# Apply a downloaded update inside the running app: database migrations, a
# fresh interface build, and a worker restart so queued jobs load the new code.
if [ "$UPDATED" = "1" ]; then
  say "$(txt S0_1_update_apply "Applying the update (database changes + interface build)...")"
  if ! docker compose exec -T app php artisan migrate --force; then
    # The database container can still be waking up right after `up -d`.
    sleep 15
    docker compose exec -T app php artisan migrate --force || say "  $(txt S0_1_run_migration_failed_run_docker "Migration failed - run:  docker compose exec app php artisan migrate --force   once the app is up.")"
  fi
  verify_db_changes || true
  build_interface
  docker compose restart app horizon scheduler || true
  say "$(txt S0_1_update_applied "Update applied.")"
fi

# RE-BAKE THE CONFIG CACHE + RESTART THE WORKERS whenever the derived sizing may
# have changed (rederive / a plan that changed in the code / update / fresh install). Horizon freezes its
# supervisor widths (maxProcesses = HostCapacity::autoscaleWorkers) INTO the
# config cache, so a rederive that raised MEM_HORIZON or flipped the profile
# left the OLD worker count frozen until config:cache + a Horizon restart were
# run BY HAND (operator 2026-09-08: a D64 profile flip stayed at 19/73 lanes,
# 76-day ETA, until the cache was rebuilt). Rebuild it here so the pool picks up
# the new .env on its own; the run self-heals from the worker restart (chunked,
# resumable). Skipped on a plain re-run so a live pool is never interrupted.
# A new home network address (CGA_LAN_URL) needs the config cache too; the workers keep running.
# The address the cache holds is CGA_LAN_URL_CACHED, so an address that a boot check or a
# --rederive run wrote and did not build into the cache is built in here.
if [ "${REDERIVE:-0}" = "1" ] || [ "${MEM_PLAN_CHANGED:-0}" = "1" ] || [ "$UPDATED" = "1" ] || [ "$FIRST_RUN" = "1" ] || [ "$JUST_DOWNLOADED" = "1" ]; then
  bake_config || true
  docker compose restart horizon scheduler >/dev/null 2>&1 || true
elif [ "$LAN_CHANGED" = "1" ] || [ "$MAP_DATA_CHANGED" = "1" ]; then
  bake_config || true
fi

# THE BOOT UNIT ARMS ITSELF ON A NORMAL SETUP (operator order 2026-09-19: the
# boxes resize themselves and must re-derive on reboot WITHOUT a hand step).
# Same posture as the earlyoom arm above: Linux + systemd only, idempotent,
# never fatal. After this a resize + reboot re-derives with zero human action.
# --no-boot-unit opts out; a box that manages its own init skips it.
if [ "$NO_BOOT_UNIT" != "1" ] && [ "$(uname -s)" = "Linux" ]; then
  install_boot_unit quiet
fi

# The two optional host services (W-0771): after the boot check, Linux + systemd, one question.
if [ "$NO_HOST_UNITS" != "1" ] && [ "$(uname -s)" = "Linux" ]; then
  install_host_units
fi

LOOP_T0=$(date +%s)
LOOP_BEFORE="$(loop_snapshot)"

if ! command -v curl >/dev/null 2>&1; then
  check_restart_loops "$LOOP_BEFORE" "$LOOP_T0" || true
  say "$(txt S0_1_run_started_open_in_your "Started. Open {URL} in your browser once the first build finishes (10-30 minutes)." '{URL}' "$URL")"
  [ -n "$LAN_URL" ] && say "$(txt S0_1_lan "From another device on this network: {LAN_URL}")"
  exit 0
fi

# The address of this box without a path: the home network address when there is one.
BOX_URL="${LAN_URL:-$URL}"; BOX_URL="${BOX_URL%/setup}"
say "$(txt S0_1_waiting "Waiting for {URL} to come up (this is the long part on a first run)...")"
up=0
for _ in $(seq 1 240); do
  if curl -fsS -o /dev/null --max-time 90 "$URL" 2>/dev/null; then up=1; break; fi
  sleep 10
  printf '.'
done
printf '\n'

LOOP_BAD=0
check_restart_loops "$LOOP_BEFORE" "$LOOP_T0" || LOOP_BAD=1
check_clock || true
check_limits || true

if [ "$up" = "1" ]; then
  say "$(txt S0_1_ready "Ready! Open {URL}")"
  [ -n "$LAN_URL" ] && say "$(txt S0_1_lan "From another device on this network: {LAN_URL}")"
  if command -v xdg-open >/dev/null 2>&1; then xdg-open "$URL" >/dev/null 2>&1 || true
  elif command -v open >/dev/null 2>&1; then open "$URL" || true
  fi
  say "$(txt S0_1_wizard "The setup wizard in your browser takes it from here.")"
  say "$(txt S0_1_docker_guide_app "How Docker runs this box, in the app: {BOX_URL}/learn?guide=docker" '{BOX_URL}' "$BOX_URL")"
else
  say "$(txt S0_1_slow "It's still building - that can be normal on a slower connection. Leave it running")"
  say "$(txt S0_1_slow_open "and open {URL} in your browser in a little while.")"
  [ -n "$LAN_URL" ] && say "$(txt S0_1_lan "From another device on this network: {LAN_URL}")"
  say "$(txt S0_1_logs "(To watch progress: docker compose logs -f --tail 20)")"
fi
if [ "$LOOP_BAD" = "1" ]; then
  say "$(txt S0_1_loop_summary "One or more parts do not stay up. The lines above name each part and the reason.")"
  exit 3
fi
