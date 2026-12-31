#!/bin/sh
# Full-screen install for a Linux box (W-0549): the box starts straight into Statecraft.
#
#   sudo sh scripts/install-kiosk-display.sh my-kiosk.conf     install, or install again after a change
#   sudo sh scripts/install-kiosk-display.sh                   install again with /etc/statecraft-kiosk/kiosk.conf
#   sudo sh scripts/install-kiosk-display.sh --remove          take the display session off the box
#   sh scripts/install-kiosk-display.sh --stage DIR my.conf    write the files under DIR and change nothing else
#   sudo KIOSK_YES=1 sh scripts/install-kiosk-display.sh      no question and no settings file to copy (also: --yes)
#
# With KIOSK_YES=1 (or --yes) and no settings file, the script writes the settings file from what the
# box already knows: NODE_URL is http://localhost:<port>, the port of NGINX_HOST_PORT in the .env of
# the code folder (8080 when it is not set); KIOSK_USER is the account that owns the code folder (the
# room account of scripts/install/room-headless.sh). KIOSK_NODE_URL and KIOSK_USER in the environment
# take the place of these values. A settings file that is there before is used as it is.
#
# What it sets up:
#   - the settings file /etc/statecraft-kiosk/kiosk.conf (see scripts/kiosk-display.conf.example)
#   - a Linux account for the display (KIOSK_USER, default statecraft-kiosk)
#   - a start program that opens <NODE_URL>/pair in a full-screen browser
#   - a system service that runs the start program on the first screen at every start of the box
#   - USB drives, Bluetooth and the headset buttons (scripts/install/box-devices.sh): their programs
#     and the rules that let this account, and no other, use them
#
# The first start shows a short code. A person types the code on the node under Settings, Apps and
# devices. From then on the same address signs the box in by itself, because the node keeps the
# device key in a cookie of the browser profile of the display account. No key is in any file this
# script writes. Removing the device on the node ends the sign-in, and the box shows a new code.
#
# Sound (W-0797): a box that also runs the room voice sets KIOSK_USER to the room account, the account
# that runs scripts/install/room-headless.sh. PipeWire is a session of one account, so the screen and the
# voice share one sound session only when both run as that account. With two accounts each has its own
# PipeWire, and the screen and the voice fight over the sound card. An account that is there before is
# used as it is: its shell and its password are not changed.
#
# No address is built in. Every value comes from the settings file. The script is safe to run
# again, and every install runs it: a file is written only when its text changes, the account is made
# only when it is absent, and a screen that runs with no changed file is not started again. When the
# screen does not run, it is started, except when this install runs on tty1 or a person is signed in
# there: then it starts at the next start of the box. When a file changed, the screen is started again. A screen that
# was started is checked again after the start window of systemd (KIOSK_SETTLE_SECONDS sets the wait),
# and a screen that does not stay up is named with the last lines of its journal.
#   KIOSK_FS_ROOT   every path under this folder, with the system commands still run (for the tests)
set -eu

ETC_DIR=/etc/statecraft-kiosk
CONF_NAME=kiosk.conf
LAUNCHER=/usr/local/bin/statecraft-kiosk-browser
# The start gate and the watch of the screen (kiosk/screen-wait.sh), read by the start program.
LIB=/usr/local/lib/statecraft-kiosk/screen-wait.sh
WORDS=/usr/local/lib/statecraft-kiosk/setup_text.env
# The writer of the browser rules (kiosk/browser-policy.sh). This script runs it, and the display
# service runs it as root before each start of the screen.
POLICY_LIB=/usr/local/lib/statecraft-kiosk/browser-policy.sh
# Puts the mouse pointer into the corner at each start of the screen (kiosk/pointer-corner.py).
POINTER_LIB=/usr/local/lib/statecraft-kiosk/pointer-corner.py
APP_DIR=$(cd "$(dirname "$0")/.." && pwd)
UNIT=/etc/systemd/system/statecraft-kiosk.service
PAM=/etc/pam.d/statecraft-kiosk
# Lane sec-box (W-0659): the browser rules of the display. Chromium and Google Chrome read these folders.
POLICY_NAME=statecraft-kiosk.json
POLICY_DIRS="/etc/chromium/policies/managed /etc/chromium-browser/policies/managed /etc/opt/chrome/policies/managed"

say() { printf '%s\n' "$*"; }
fail() { printf 'install-kiosk-display: %s\n' "$*" >&2; exit 1; }
# The words (txt KEY "fallback"), in the language of this box: scripts/install/setup_txt.sh.
SETUP_TXT_DIR="$(cd "$(dirname "$0")" && pwd)/install"; SETUP_TXT_ENV="$SETUP_TXT_DIR/../../.env"
# shellcheck source=scripts/install/setup_txt.sh
. "$SETUP_TXT_DIR/setup_txt.sh"
# put_file DEST MODE < text: writes DEST only when its text differs, and lists it in CHANGED.
CHANGED=""
put_file() {
  _pf_new="$1.statecraft-new"
  cat > "$_pf_new"
  if [ -f "$1" ] && cmp -s "$_pf_new" "$1"; then
    rm -f "$_pf_new"
  else
    mv -f "$_pf_new" "$1"
    CHANGED="$CHANGED $1"
  fi
  chmod "$2" "$1"
}
NOT_DONE=""
not_done() { NOT_DONE="$NOT_DONE
  - $*"; }

# box_devices ACCOUNT [--remove]: the USB drives, Bluetooth and headset buttons of the box (W-0741, W-0730).
# The screen works without them, so a failure there is reported and does not stop this install.
box_devices() {
  _bd="$SETUP_TXT_DIR/box-devices.sh"; _bd_user="$1"; shift
  [ -r "$_bd" ] || return 0
  if [ -n "$stage" ]; then sh "$_bd" --user "$_bd_user" --stage "$stage" "$@"
  else BOXDEV_FS_ROOT="$root" sh "$_bd" --user "$_bd_user" "$@"; fi
}

yes_mode="${KIOSK_YES:-0}"

mode=install
stage=""
source_conf=""
while [ $# -gt 0 ]; do
  case "$1" in
    --remove) mode=remove ;;
    --stage) [ $# -ge 2 ] || fail "$(txt S0_1_kiosk_stage_needs_folder "--stage needs a folder")"; stage="$2"; shift ;;
    --yes) yes_mode=1 ;;
    -h|--help) sed -n '2,40p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    -*) fail "$(txt S0_1_kiosk_unknown_option "unknown option {NAME}" '{NAME}' "$1")" ;;
    *) source_conf="$1" ;;
  esac
  shift
done

# With --stage every path sits under the given folder and no system command runs.
root="${stage%/}"
[ -n "$stage" ] || root="${KIOSK_FS_ROOT:-}"
root="${root%/}"
[ -n "$stage" ] || [ "$(id -u)" = 0 ] || fail "$(txt S0_1_kiosk_run_script_as_root "run this script as root (sudo), or use --stage DIR to only write the files")"

if [ "$mode" = remove ]; then
  if [ -z "$stage" ] && command -v systemctl >/dev/null 2>&1; then
    systemctl disable --now statecraft-kiosk.service >/dev/null 2>&1 || true
  fi
  rm -f "$root$UNIT" "$root$PAM" "$root$LAUNCHER" "$root$LIB" "$root$WORDS" "$root$POLICY_LIB" "$root$POINTER_LIB"
  for d in $POLICY_DIRS; do rm -f "$root$d/$POLICY_NAME"; done
  # The rules for USB drives, Bluetooth and headset buttons of the account in the settings file.
  rm_user=$(sed -n 's/^[[:space:]]*KIOSK_USER[[:space:]]*=[[:space:]]*//p' "$root$ETC_DIR/$CONF_NAME" 2>/dev/null | tail -n 1 | tr -d "\r\"' ")
  box_devices "${rm_user:-statecraft-kiosk}" --remove || true
  if [ -z "$stage" ] && command -v systemctl >/dev/null 2>&1; then systemctl daemon-reload || true; fi
  say "$(txt S0_1_kiosk_display_session_removed_settings "The display session is removed. The settings file and the display account are kept.")"
  say "$(txt S0_1_kiosk_remove_device_on_node "Remove the device on the node too: Settings, Apps and devices.")"
  exit 0
fi

conf="$root$ETC_DIR/$CONF_NAME"
[ -n "$source_conf" ] || source_conf="$conf"

# With KIOSK_YES=1 and no settings file: write one from what the box already knows.
derive_node_url() {
  if [ -n "${KIOSK_NODE_URL:-}" ]; then printf '%s' "$KIOSK_NODE_URL"; return; fi
  port=""
  if [ -r "$APP_DIR/.env" ]; then
    port=$(grep -E '^[[:space:]]*NGINX_HOST_PORT=' "$APP_DIR/.env" | tail -n 1 | cut -d= -f2- | sed 's/#.*//' | tr -d "[:space:]\"'")
    port="${port##*:}"
  fi
  case "$port" in ''|*[!0-9]*) port=8080 ;; esac
  printf 'http://localhost:%s' "$port"
}
derive_user() {
  if [ -n "${KIOSK_USER:-}" ]; then printf '%s' "$KIOSK_USER"; return; fi
  owner=$(stat -c %U "$APP_DIR" 2>/dev/null || true)
  if [ -n "$owner" ] && [ "$owner" != root ] && [ "$owner" != UNKNOWN ]; then printf '%s' "$owner"; return; fi
  if [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != root ]; then printf '%s' "$SUDO_USER"; return; fi
  printf 'statecraft-kiosk'
}
if [ ! -r "$source_conf" ] && [ "$yes_mode" = 1 ] && [ "$source_conf" = "$conf" ]; then
  example="$APP_DIR/scripts/kiosk-display.conf.example"
  [ -r "$example" ] || fail "$(txt S0_1_kiosk_example_settings_file_absent "the example settings file {EXAMPLE} is absent. Run this script from the code folder." '{EXAMPLE}' "$example")"
  d_url=$(derive_node_url); d_user=$(derive_user)
  mkdir -p "$root$ETC_DIR"
  awk -v u="$d_url" -v k="$d_user" '/^KIOSK_USER=/ {print "KIOSK_USER=" k; next} {print} /^# NODE_URL=/ {print "NODE_URL=" u}' "$example" > "$conf.statecraft-gen"
  put_file "$conf" 644 < "$conf.statecraft-gen"
  rm -f "$conf.statecraft-gen"
  say "$(txt S0_1_kiosk_settings_written_from_box "Settings written from this box: NODE_URL={D_URL}, KIOSK_USER={D_USER}" '{D_URL}' "$d_url" '{D_USER}' "$d_user")"
fi
[ -r "$source_conf" ] || fail "$(txt S0_1_kiosk_no_settings_file_at "no settings file at {SOURCE_CONF}. Copy scripts/kiosk-display.conf.example, set NODE_URL, and give the copy to this script. Or run it with KIOSK_YES=1 to write the settings from this box." '{SOURCE_CONF}' "$source_conf")"

# One value of the settings file. The file is read as text and never run as a program.
setting() {
  sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$2" | tail -n 1 | tr -d '\r' | sed -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}

node_url=$(setting NODE_URL "$source_conf")
node_url="${node_url%/}"
layout=$(setting LAYOUT "$source_conf")
kiosk_user=$(setting KIOSK_USER "$source_conf")
browser=$(setting BROWSER "$source_conf")
install_packages=$(setting INSTALL_PACKAGES "$source_conf")
replace_dm=$(setting REPLACE_DISPLAY_MANAGER "$source_conf")
lock_browser=$(setting LOCK_BROWSER "$source_conf")
[ -n "$lock_browser" ] || lock_browser=yes
[ -n "$layout" ] || layout=standard
[ -n "$kiosk_user" ] || kiosk_user=statecraft-kiosk
[ -n "$install_packages" ] || install_packages=yes
[ -n "$replace_dm" ] || replace_dm=no

[ -n "$node_url" ] || fail "$(txt S0_1_kiosk_node_url_not_set "NODE_URL is not set in {SOURCE_CONF}" '{SOURCE_CONF}' "$source_conf")"
printf '%s' "$node_url" | grep -Eq '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$' || fail "$(txt S0_1_kiosk_node_url_must_look "NODE_URL must look like https://node.example or http://192.0.2.10:8080, with no path. It is: {NODE_URL}" '{NODE_URL}' "$node_url")"
case "$layout" in standard|car) ;; *) fail "$(txt S0_1_kiosk_layout_must_standard_or "LAYOUT must be standard or car. It is: {LAYOUT}" '{LAYOUT}' "$layout")" ;; esac
case "$lock_browser" in yes|no) ;; *) fail "$(txt S0_1_kiosk_lock_browser_must_yes "LOCK_BROWSER must be yes or no. It is: {LOCK_BROWSER}" '{LOCK_BROWSER}' "$lock_browser")" ;; esac
printf '%s' "$kiosk_user" | grep -Eq '^[a-z_][a-z0-9_-]{0,30}$' || fail "$(txt S0_1_kiosk_kiosk_user_not_valid "KIOSK_USER is not a valid account name: {KIOSK_USER}" '{KIOSK_USER}' "$kiosk_user")"

# 1. The settings file in its fixed place.
mkdir -p "$root$ETC_DIR"
if [ "$source_conf" != "$conf" ]; then
  put_file "$conf" 644 < "$source_conf"
fi
chmod 644 "$conf"
say "$(txt S0_1_kiosk_settings "Settings: {CONF}" '{CONF}' "$conf")"

# 2. Programs. A package manager is used only when something is absent.
find_browser() {
  if [ -n "$browser" ]; then command -v "$browser" 2>/dev/null || true; return; fi
  for b in chromium chromium-browser google-chrome google-chrome-stable; do
    if command -v "$b" >/dev/null 2>&1; then command -v "$b"; return; fi
  done
}
if [ -z "$stage" ]; then
  missing=""
  command -v cage >/dev/null 2>&1 || missing="$missing cage"
  [ -n "$(find_browser)" ] || missing="$missing chromium"
  command -v curl >/dev/null 2>&1 || missing="$missing curl"
  if [ -n "$missing" ]; then
    [ "$install_packages" = yes ] || fail "$(txt S0_1_kiosk_these_programs_absent_install "these programs are absent:{PACKAGES}. Install them, or set INSTALL_PACKAGES=yes." '{PACKAGES}' "$missing")"
    say "$(txt S0_1_kiosk_installing "Installing:{PACKAGES}" '{PACKAGES}' "$missing")"
    # shellcheck disable=SC2086
    if command -v apt-get >/dev/null 2>&1; then
      # A box that never read the package lists gets them once, then the install runs again.
      DEBIAN_FRONTEND=noninteractive apt-get install -y $missing \
        || { apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y $missing; } \
        || fail "$(txt S0_1_kiosk_programs_could_not_installed "the programs{PACKAGES} could not be installed. Check the network of the box, then run: sudo apt-get install{PACKAGES}" '{PACKAGES}' "$missing")"
    elif command -v dnf >/dev/null 2>&1; then
      dnf install -y $missing
    elif command -v pacman >/dev/null 2>&1; then
      pacman -S --needed --noconfirm $missing
    elif command -v zypper >/dev/null 2>&1; then
      zypper --non-interactive install $missing
    else
      fail "$(txt S0_1_kiosk_no_known_package_program "no known package program on this box. Install by hand:{PACKAGES}" '{PACKAGES}' "$missing")"
    fi
  fi
  # The screen share of a call (W-0545): the desktop portal gives the browser the picture of the
  # screen. The screen works without it, so a failed install here is a note, not a stop.
  if [ ! -e /usr/share/xdg-desktop-portal/portals/wlr.portal ]; then
    share_pkgs="xdg-desktop-portal xdg-desktop-portal-wlr pipewire wireplumber"
    if [ "$install_packages" = yes ] && command -v apt-get >/dev/null 2>&1; then
      say "$(txt S0_1_kiosk_installing_2 "Installing: {PACKAGES}" '{PACKAGES}' "$share_pkgs")"
      # shellcheck disable=SC2086
      DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends $share_pkgs \
        || say "$(txt S0_1_kiosk_note_screen_share_programs "Note: the screen share programs could not be installed. A call on this screen cannot share the screen. Run: sudo apt-get install {PACKAGES}" '{PACKAGES}' "$share_pkgs")"
    else
      say "$(txt S0_1_kiosk_note_call_on_screen "Note: a call on this screen cannot share the screen until these programs are installed: {PACKAGES}" '{PACKAGES}' "$share_pkgs")"
    fi
  fi
  command -v cage >/dev/null 2>&1 || fail "$(txt S0_1_kiosk_cage_still_absent_after "cage is still absent after the install")"
  [ -n "$(find_browser)" ] || fail "$(txt S0_1_kiosk_no_browser_found_install "no browser found. Install Chromium, or set BROWSER in the settings file.")"
  command -v systemctl >/dev/null 2>&1 || fail "$(txt S0_1_kiosk_script_needs_systemd_systemctl "this script needs systemd (systemctl)")"
fi

# 3. The display account. It is made only when it is absent.
# Lane sec-box (W-0659): the account has no login shell and a home folder only it can read.
# The display service starts the browser directly, so it needs no shell.
no_shell=/usr/sbin/nologin
for s in /usr/sbin/nologin /sbin/nologin /bin/false; do
  if [ -x "$s" ]; then no_shell="$s"; break; fi
done
if [ -z "$stage" ]; then
  if ! id -u "$kiosk_user" >/dev/null 2>&1; then
    useradd --create-home --shell "$no_shell" --comment "Statecraft display" "$kiosk_user"
    passwd -l "$kiosk_user" >/dev/null 2>&1 || true
    say "$(txt S0_1_kiosk_account_made_no_password "Account made: {KIOSK_USER} (no password, no shell, cannot sign in by hand)" '{KIOSK_USER}' "$kiosk_user")"
  else
    # An account that was there before is not changed. Its shell is reported, so the owner can decide.
    shell_now=$(getent passwd "$kiosk_user" | cut -d: -f7)
    case "$shell_now" in
      */nologin|*/false) ;;
      *) say "$(txt S0_1_kiosk_note_account_has_shell "Note: the account {KIOSK_USER} has the shell {SHELL_NOW}. That is right when it is also the room voice account (scripts/install/room-headless.sh)." '{KIOSK_USER}' "$kiosk_user" '{SHELL_NOW}' "$shell_now")"
         say "      $(txt S0_1_kiosk_screen_only_account_needs "A screen-only account needs none: sudo usermod -s {NO_SHELL} {KIOSK_USER}" '{NO_SHELL}' "$no_shell" '{KIOSK_USER}' "$kiosk_user")" ;;
    esac
  fi
  home_dir=$(getent passwd "$kiosk_user" | cut -d: -f6)
  if [ -n "$home_dir" ] && [ -d "$home_dir" ] && [ "$home_dir" != / ]; then chmod 700 "$home_dir"; fi
  # A group is added only when the account is not in it. A new group counts as a change, because
  # the screen gets it only when it starts again.
  groups_now=" $(id -nG "$kiosk_user" 2>/dev/null || true) "
  for g in video input render audio; do
    case "$groups_now" in *" $g "*) continue ;; esac
    if getent group "$g" >/dev/null 2>&1; then usermod -aG "$g" "$kiosk_user"; CHANGED="$CHANGED group:$g"; fi
  done
fi

# 4. The start program. It reads the settings file at every start.
[ -r "$APP_DIR/kiosk/screen-wait.sh" ] || fail "$(txt S0_1_kiosk_kiosk_screen_wait_sh "kiosk/screen-wait.sh is absent in {APP_DIR}. Run this script from the code folder." '{APP_DIR}' "$APP_DIR")"
mkdir -p "$root$(dirname "$LIB")"
put_file "$root$LIB" 644 < "$APP_DIR/kiosk/screen-wait.sh"
for f in screen-keys.py screen-size.py; do
  [ ! -r "$APP_DIR/kiosk/$f" ] || put_file "$root${LIB%/*}/$f" 755 < "$APP_DIR/kiosk/$f"
done
[ ! -r "$APP_DIR/kiosk/seal-small.png" ] || put_file "$root${LIB%/*}/seal-small.png" 644 < "$APP_DIR/kiosk/seal-small.png"
# The words of the start page, in the language of this box. In English the page needs no file.
words="$SETUP_TXT_DIR/setup_text.${_txt_lang:-en}.env"
if [ -f "$words" ]; then put_file "$root$WORDS" 644 < "$words"; else rm -f "$root$WORDS"; fi
mkdir -p "$root$(dirname "$LAUNCHER")"
put_file "$root$LAUNCHER" 755 <<'LAUNCH'
#!/bin/sh
# Opens the node in a full-screen browser. Written by scripts/install-kiosk-display.sh.
# The address is <NODE_URL>/pair every time. A box that is not paired gets a code there.
# A paired box is signed in there by the cookie in its browser profile and goes on to its pages.
# The page opens only when the node answers it with an HTTP code below 500. Until then, and
# whenever the node stops answering, the screen shows "This box is starting" (screen-wait.sh).
conf="${STATECRAFT_KIOSK_CONF:-/etc/statecraft-kiosk/kiosk.conf}"
lib="${STATECRAFT_KIOSK_LIB:-/usr/local/lib/statecraft-kiosk/screen-wait.sh}"
setting() {
  sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$conf" | tail -n 1 | tr -d '\r' | sed -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}
url=$(setting NODE_URL); url="${url%/}"
layout=$(setting LAYOUT); [ "$layout" = car ] || layout=standard
name=$(setting DEVICE_NAME); [ -n "$name" ] || name=$(hostname 2>/dev/null || echo "Linux box")
browser=$(setting BROWSER)
if [ -z "$browser" ]; then
  for b in chromium chromium-browser google-chrome google-chrome-stable; do
    if command -v "$b" >/dev/null 2>&1; then browser="$b"; break; fi
  done
fi
[ -n "$url" ] || { echo "NODE_URL is not set in $conf" >&2; sleep 30; exit 1; }
[ -n "$browser" ] || { echo "no browser is installed" >&2; sleep 30; exit 1; }
command -v curl >/dev/null 2>&1 || { echo "curl is not installed, so the screen cannot see when the node answers" >&2; sleep 30; exit 1; }
[ -r "$lib" ] || { echo "$lib is absent. Run scripts/install-kiosk-display.sh again." >&2; sleep 30; exit 1; }
# The wait and watch settings of screen-wait.sh can also be set in the settings file. Only whole numbers are used.
for k in KIOSK_POLL_MAX_SECONDS KIOSK_WATCH_SECONDS KIOSK_CHECK_TIMEOUT KIOSK_READY_CHECKS KIOSK_FAILED_CHECKS; do
  v=$(setting "$k")
  case "$v" in ''|*[!0-9]*) ;; *) eval "$k=\$v"; export "$k" ;; esac
done
# The name goes into the address: letters, digits, dot, dash and underscore stay, a space becomes %20, the rest is dropped.
name=$(printf '%s' "$name" | tr -cd 'A-Za-z0-9 ._-' | cut -c1-60 | sed 's/ /%20/g')
profile="${XDG_DATA_HOME:-$HOME/.local/share}/statecraft-kiosk/profile"
mkdir -p "$profile"
# CAMERA=no in the settings file: the page does not get the camera and microphone of the box.
[ "$(setting CAMERA)" != no ] || KIOSK_CAMERA=off
. "$lib"
SCREEN_WORDS="$(dirname "$lib")/setup_text.env"
# The desk driver port (KIOSK_DRIVE_PORT, off by default): 127.0.0.1 only, a port number only.
drive_flags=$(screen_drive_flags "$(setting KIOSK_DRIVE_PORT)")
# W-0741: the box code of the device service of this account (device-control/display_key.py), when there is one.
# The node hands it back to the device service with the display that opens here, so the USB drives and Bluetooth
# of this box answer this display. With no device service the address is as before.
box_code() {
  f="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-device/box_code"
  if [ -r "$f" ]; then tr -cd 'a-f0-9' < "$f" | cut -c1-32; fi
}
# The page cannot see what kind of screen this is: a remote with an air mouse looks like a computer mouse. The box
# can: a panel that is built in (eDP, LVDS, DSI) is a laptop or a tablet (own), any other screen is a TV or a monitor (tv).
screen_kind() {
  for s in "${KIOSK_DRM_DIR:-/sys/class/drm}"/*-eDP-*/status "${KIOSK_DRM_DIR:-/sys/class/drm}"/*-LVDS-*/status "${KIOSK_DRM_DIR:-/sys/class/drm}"/*-DSI-*/status; do
    [ -r "$s" ] && [ "$(cat "$s")" = connected ] && { echo own; return; }
  done
  echo tv
}
screen_target() {
  box=$(box_code)
  SCREEN_URL="$url/pair?name=$name&layout=$layout&kind=tv&screen=$(screen_kind)"
  [ "${#box}" != 32 ] || SCREEN_URL="$SCREEN_URL&box=$box"
}
screen_browser() {
  # $drive_flags is empty, or the two fixed flags of the desk driver port. It is not quoted on purpose.
  # A small box (under 2 GB of memory) shows the same pages with no moving parts, as they are for a person who asked
  # for less motion. The moving welcome page took more than one core of a Raspberry Pi 3 (2026-12-30).
  # A box under 1.5 GB also draws at 1280 x 720 (screen-size.py), and the browser starts no spare parts.
  # The TV makes the picture large again.
  still=""; mem=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 9999999)
  [ "$mem" -ge 2000000 ] || still=--force-prefers-reduced-motion
  if [ "$mem" -lt 1500000 ]; then
    still="$still --disable-background-networking --disable-component-update --renderer-process-limit=1"
    python3 "${lib%/*}/screen-size.py" 1280 720 2>/dev/null
  fi
  exec "$browser" --ozone-platform=wayland --user-data-dir="$profile" $drive_flags $still \
    --kiosk --noerrdialogs --disable-infobars --no-first-run --password-store=basic \
    --disable-session-crashed-bubble --overscroll-history-navigation=0 $(screen_media_flags "$url") "$1"
}
# The screen share of a call needs no chooser on this display (screen-wait.sh).
screen_share_setup
screen_supervise "$url/pair"
LAUNCH
say "$(txt S0_1_kiosk_start_program_with "Start program: {ROOT}{LAUNCHER} (with {ROOT}{LIB})" '{ROOT}' "$root" '{LAUNCHER}' "$LAUNCHER" '{LIB}' "$LIB")"

# 4b. Lane sec-box (W-0659): the browser rules. They turn off the developer tools, the print
# dialog, downloads, the file chooser, private and guest windows, and the file, view-source and
# browser-internal addresses. They apply to every Chromium and Chrome on this box, so a box that
# is also a desktop computer sets LOCK_BROWSER=no.
# Operator ruling 2026-12-23 (desk-tool-on-locked-screen): the rule "no developer tools" is off only
# while the desk tool port (KIOSK_DRIVE_PORT) is set to a valid number. One program writes the rules
# from the settings file (kiosk/browser-policy.sh). It runs here, and the display service runs it as
# root before each start of the screen, so the rule follows the setting with no install run.
[ -r "$APP_DIR/kiosk/browser-policy.sh" ] || fail "$(txt S0_1_kiosk_kiosk_browser_policy_sh "kiosk/browser-policy.sh is absent in {APP_DIR}. Run this script from the code folder." '{APP_DIR}' "$APP_DIR")"
put_file "$root$POLICY_LIB" 755 < "$APP_DIR/kiosk/browser-policy.sh"
put_file "$root$POINTER_LIB" 755 < "$APP_DIR/kiosk/pointer-corner.py"
policy_out=$(KIOSK_POLICY_DIRS="$POLICY_DIRS" sh "$APP_DIR/kiosk/browser-policy.sh" --root "$root" --conf "$conf") || fail "$(txt S0_1_kiosk_browser_rules_could_not "the browser rules could not be written")"
for f in $(printf '%s\n' "$policy_out" | sed -n 's/^changed //p'); do CHANGED="$CHANGED $f"; done
case "$(KIOSK_POLICY_DIRS="$POLICY_DIRS" sh "$APP_DIR/kiosk/browser-policy.sh" --root "$root" --conf "$conf" --state)" in
  rules=off) say "$(txt S0_1_kiosk_browser_rules_off_lock "Browser rules: off (LOCK_BROWSER=no)")" ;;
  tools=on*) say "$(txt S0_1_kiosk_browser_rules_in_each "Browser rules: {POLICY_NAME} in each browser policy folder" '{POLICY_NAME}' "$POLICY_NAME")"
             say "$(txt S0_1_kiosk_note_desk_tool_port "Note: the desk tool port is set (KIOSK_DRIVE_PORT), so the developer tools of the browser are allowed. Empty the setting and restart the screen when the desk run ends.")" ;;
  *) say "$(txt S0_1_kiosk_browser_rules_in_each "Browser rules: {POLICY_NAME} in each browser policy folder" '{POLICY_NAME}' "$POLICY_NAME")" ;;
esac

# 5. The sign-in rules of the display session, and the service that owns the first screen.
mkdir -p "$root$(dirname "$PAM")" "$root$(dirname "$UNIT")"
put_file "$root$PAM" 644 <<'PAMFILE'
# Session of the Statecraft full-screen display. Written by scripts/install-kiosk-display.sh.
auth     required pam_permit.so
account  required pam_unix.so
session  required pam_unix.so
session  required pam_systemd.so
PAMFILE

# 5b. USB drives, Bluetooth and the headset buttons, for the account of the screen.
box_devices "$kiosk_user" || not_done "$(txt S0_1_kiosk_box_devices "USB drives, Bluetooth or the headset buttons are not ready. The lines above say why.")"

cage_bin=/usr/bin/cage
if [ -z "$stage" ]; then cage_bin=$(command -v cage); fi
# The stop of the screen. The session rules (pam_systemd) put the start program and the browser in
# the session of the account, outside the service, so systemd signals only cage. cage then waits
# for the start program, which got no signal and starts the browser again: every stop of the
# screen ran into the stop time-out of systemd (Discovery, Raspberry Pi 3B+, 2026-12-22: 90
# seconds of dark screen at each restart; 10 seconds with this line). ExecStop tells the start
# program to stop: it stops its browser and ends (screen_supervise), and cage ends with it.
pkill_bin=/usr/bin/pkill
if [ -z "$stage" ]; then pkill_bin=$(command -v pkill 2>/dev/null || true); fi
stop_line=""
[ -z "$pkill_bin" ] || stop_line="ExecStop=-$pkill_bin -TERM -P \$MAINPID"
put_file "$root$UNIT" 644 <<UNITFILE
# Statecraft full-screen display. Written by scripts/install-kiosk-display.sh.
[Unit]
Description=Statecraft full-screen display
After=systemd-user-sessions.service plymouth-quit-wait.service network-online.target getty@tty1.service
Wants=network-online.target dbus.socket systemd-logind.service
Conflicts=getty@tty1.service

[Service]
Type=simple
User=$kiosk_user
PAMName=statecraft-kiosk
ExecStartPre=-+/bin/sh $POLICY_LIB
ExecStart=$cage_bin -- $LAUNCHER
ExecStartPost=-+/usr/bin/python3 $POINTER_LIB
$stop_line
Restart=always
RestartSec=5
TTYPath=/dev/tty1
TTYReset=yes
TTYVHangup=yes
TTYVTDisallocate=yes
StandardInput=tty-fail
StandardOutput=journal
StandardError=journal
UtmpIdentifier=tty1
UtmpMode=user

[Install]
WantedBy=graphical.target
UNITFILE
say "$(txt S0_1_kiosk_service "Service: {ROOT}{UNIT}" '{ROOT}' "$root" '{UNIT}' "$UNIT")"

if [ -n "$stage" ]; then
  say "$(txt S0_1_kiosk_staged_under_nothing_else "Staged under {STAGE}. Nothing else on this computer was changed." '{STAGE}' "$stage")"
  exit 0
fi

# 6. Switch the service on, and run it. A screen that runs with no changed file is left as it is.
if [ -n "$CHANGED" ]; then say "$(txt S0_1_kiosk_changed "Changed:{FILES}" '{FILES}' "$CHANGED")"
else say "$(txt S0_1_kiosk_no_change "The screen files did not change.")"
fi
case " $CHANGED " in *" $root$UNIT "*) systemctl daemon-reload ;; esac
systemctl is-enabled --quiet statecraft-kiosk.service 2>/dev/null || systemctl enable statecraft-kiosk.service >/dev/null
[ "$(systemctl get-default 2>/dev/null || true)" = graphical.target ] || systemctl set-default graphical.target >/dev/null
dm_on=0
if systemctl is-enabled display-manager.service >/dev/null 2>&1; then
  if [ "$replace_dm" = yes ]; then
    systemctl disable display-manager.service >/dev/null 2>&1 || true
    say "$(txt S0_1_kiosk_desktop_login_screen_switched "The desktop login screen is switched off from the next start.")"
  else
    dm_on=1
    say "$(txt S0_1_kiosk_box_has_desktop_login "This box has a desktop login screen. It can take the screen from the Statecraft display.")"
    say "$(txt S0_1_kiosk_set_replace_display_manager "Set REPLACE_DISPLAY_MANAGER=yes in {CONF} and run this script again to switch it off." '{CONF}' "$conf")"
    not_done "$(txt S0_1_kiosk_desktop_login_screen_stays "the desktop login screen stays on, so it can take the screen. Set REPLACE_DISPLAY_MANAGER=yes in {CONF} and run this script again." '{CONF}' "$conf")"
  fi
fi
# A desktop login screen that runs now holds the first screen until the box starts again.
if systemctl is-active --quiet display-manager.service 2>/dev/null; then dm_on=1; fi
# The screen takes the first screen (Conflicts=getty@tty1, TTYVHangup=yes). Starting it stops the
# login there and hangs up its terminal. So it is not started when this install, or any process
# above it, runs on tty1 (the tty_nr field of /proc/PID/stat is 1025: major 4, minor 1), or when
# a person is signed in on tty1. It then starts at the next start of the box.
#   KIOSK_PROC_ROOT   the /proc folder (for the tests)
tty1_in_use() {
  _tp_proc="${KIOSK_PROC_ROOT:-/proc}"
  # The walk starts at the reading program (self) and goes up through this script to PID 1.
  _tp_pid=self
  while [ -n "$_tp_pid" ] && [ "$_tp_pid" != 0 ]; do
    _tp_stat=$(cat "$_tp_proc/$_tp_pid/stat" 2>/dev/null) || break
    # The fields after the name: state ppid pgrp session tty_nr. The name can hold a space or a ")".
    # shellcheck disable=SC2086
    set -- ${_tp_stat##*) }
    [ "${5:-}" != 1025 ] || return 0
    [ "${2:-0}" != "$_tp_pid" ] || break
    _tp_pid="${2:-0}"
  done
  who 2>/dev/null | awk '$2 == "tty1" { f = 1 } END { exit !f }'
}
started=0
if [ "$dm_on" = 1 ]; then
  say "$(txt S0_1_kiosk_restart_box_start_screen "Restart the box to start the screen.")"
elif ! systemctl is-active --quiet statecraft-kiosk.service && tty1_in_use; then
  say "$(txt S0_1_kiosk_tty1 "This install runs on the first screen (tty1), or a person is signed in there. The screen is not started now, so that session stays open.")"
  say "$(txt S0_1_kiosk_tty1_how "The screen starts at the next start of the box. To start it now, run from another session: sudo systemctl start statecraft-kiosk")"
elif ! systemctl is-active --quiet statecraft-kiosk.service; then
  r0=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl start statecraft-kiosk.service; then say "$(txt S0_1_kiosk_started "The screen did not run. It is started now.")"; started=1
  else not_done "$(txt S0_1_kiosk_screen_could_not_started "the screen could not be started. Run: sudo systemctl start statecraft-kiosk")"
  fi
elif [ -n "$CHANGED" ]; then
  r0=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl restart statecraft-kiosk.service; then say "$(txt S0_1_kiosk_restarted "A screen file changed, so the screen is started again.")"; started=1
  else not_done "$(txt S0_1_kiosk_screen_could_not_started_again "the screen could not be started again. Run: sudo systemctl restart statecraft-kiosk")"
  fi
elif [ "${KIOSK_RELOAD:-0}" = "1" ]; then
  r0=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl restart statecraft-kiosk.service; then say "$(txt S0_1_kiosk_reloaded "The interface is new, so the screen is started again to load it.")"; started=1
  else not_done "$(txt S0_1_kiosk_screen_could_not_started_again "the screen could not be started again. Run: sudo systemctl restart statecraft-kiosk")"
  fi
else
  say "$(txt S0_1_kiosk_runs "The screen runs. It is not started again.")"
fi
# A started screen is checked again after the window in which systemd counts its starts
# (StartLimitIntervalUSec; systemd's default DefaultStartLimitIntervalSec is 10 s).
if [ "$started" = 1 ]; then
  w="${KIOSK_SETTLE_SECONDS:-}"
  case "$w" in ''|*[!0-9]*)
    w=$(systemctl show -p StartLimitIntervalUSec --value statecraft-kiosk.service 2>/dev/null | awk '{
      t = 0; ok = 1
      for (i = 1; i <= NF; i++) {
        v = $i; m = 0
        if (v ~ /^[0-9.]+us$/) m = 0.000001; else if (v ~ /^[0-9.]+ms$/) m = 0.001
        else if (v ~ /^[0-9.]+min$/) m = 60; else if (v ~ /^[0-9.]+h$/) m = 3600
        else if (v ~ /^[0-9.]+s$/) m = 1
        if (!m) { ok = 0; break }
        sub(/[a-z]+$/, "", v); t += v * m
      }
      if (ok && t > 0) printf "%d\n", (t == int(t)) ? t : int(t) + 1
    }')
    [ -n "$w" ] || w=10 ;;
  esac
  say "$(txt S0_1_kiosk_settle "Checking that the screen stays up ({SECONDS} seconds)..." '{SECONDS}' "$w")"
  i=0
  while [ "$i" -lt "$w" ]; do sleep 1; i=$((i + 1)); done
  r1=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl is-active --quiet statecraft-kiosk.service && [ "${r1:-0}" = "${r0:-0}" ]; then
    say "$(txt S0_1_kiosk_up "The screen runs.")"
  else
    say "$(txt S0_1_kiosk_not_up "The screen does not stay up. The last lines of its journal:")"
    n="${KIOSK_JOURNAL_LINES:-10}"
    case "$n" in ''|*[!0-9]*) n=10 ;; esac
    journalctl -u statecraft-kiosk.service -n "$n" --no-pager -o short-iso 2>/dev/null | while IFS= read -r line; do say "  $line"; done || true
    not_done "$(txt S0_1_kiosk_not_up_short "the screen does not stay up. The lines of its journal are above. Read more: journalctl -u statecraft-kiosk -n 50")"
  fi
fi

say ""
say "Done."
say "$(txt S0_1_kiosk_screen_shows_short_code "The screen shows a short code. Type it on the node under Settings, Apps and devices.")"
say "$(txt S0_1_kiosk_voice_in_room_comes "Voice in the room comes from the voice satellite (voice-assistant/README.md). It pairs the same way.")"
say "$(txt S0_1_kiosk_on_box_with_no "On a box with no desktop, the voice runs on this box: KIOSK_USER is the room account, and")"
say "$(txt S0_1_kiosk_room_user_sh_scripts "ROOM_USER={KIOSK_USER} sh scripts/install/room-headless.sh sets up the voice in the same sound session." '{KIOSK_USER}' "$kiosk_user")"
if [ -n "$NOT_DONE" ]; then
  say "$(txt S0_1_room_could_not_do "Could not do:{STEPS}" '{STEPS}' "$NOT_DONE")"
  # With no question (KIOSK_YES=1) the caller reads the exit code: 1 = a step above is left.
  [ "$yes_mode" != 1 ] || exit 1
fi
