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
# The writer of the browser rules (kiosk/browser-policy.sh). This script runs it, and the display
# service runs it as root before each start of the screen.
POLICY_LIB=/usr/local/lib/statecraft-kiosk/browser-policy.sh
APP_DIR=$(cd "$(dirname "$0")/.." && pwd)
UNIT=/etc/systemd/system/statecraft-kiosk.service
PAM=/etc/pam.d/statecraft-kiosk
# Lane sec-box (W-0659): the browser rules of the display. Chromium and Google Chrome read these folders.
POLICY_NAME=statecraft-kiosk.json
POLICY_DIRS="/etc/chromium/policies/managed /etc/chromium-browser/policies/managed /etc/opt/chrome/policies/managed"

say() { printf '%s\n' "$*"; }
fail() { printf 'install-kiosk-display: %s\n' "$*" >&2; exit 1; }
# txt KEY "fallback" [{NAME} value ...]: the line KEY of scripts/install/setup_text.env, or the fallback.
TEXT_FILE="$(cd "$(dirname "$0")" && pwd)/install/setup_text.env"
fill_in() {
  _fi_rest="$1"; _fi_out=""
  while :; do
    case "$_fi_rest" in *"$2"*) ;; *) break ;; esac
    _fi_out="$_fi_out${_fi_rest%%"$2"*}$3"
    _fi_rest="${_fi_rest#*"$2"}"
  done
  printf '%s' "$_fi_out$_fi_rest"
}
txt() {
  _tx_text="$2"
  if [ -f "$TEXT_FILE" ]; then
    _tx_line=$(grep -m1 -E "^$1=" "$TEXT_FILE" 2>/dev/null | tr -d '\r' || true)
    [ -z "$_tx_line" ] || _tx_text="${_tx_line#*=}"
  fi
  shift 2
  while [ $# -ge 2 ]; do _tx_text=$(fill_in "$_tx_text" "$1" "$2"); shift 2; done
  printf '%s' "$_tx_text"
}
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

yes_mode="${KIOSK_YES:-0}"

mode=install
stage=""
source_conf=""
while [ $# -gt 0 ]; do
  case "$1" in
    --remove) mode=remove ;;
    --stage) [ $# -ge 2 ] || fail "--stage needs a folder"; stage="$2"; shift ;;
    --yes) yes_mode=1 ;;
    -h|--help) sed -n '2,40p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    -*) fail "unknown option $1" ;;
    *) source_conf="$1" ;;
  esac
  shift
done

# With --stage every path sits under the given folder and no system command runs.
root="${stage%/}"
[ -n "$stage" ] || root="${KIOSK_FS_ROOT:-}"
root="${root%/}"
[ -n "$stage" ] || [ "$(id -u)" = 0 ] || fail "run this script as root (sudo), or use --stage DIR to only write the files"

if [ "$mode" = remove ]; then
  if [ -z "$stage" ] && command -v systemctl >/dev/null 2>&1; then
    systemctl disable --now statecraft-kiosk.service >/dev/null 2>&1 || true
  fi
  rm -f "$root$UNIT" "$root$PAM" "$root$LAUNCHER" "$root$LIB" "$root$POLICY_LIB"
  for d in $POLICY_DIRS; do rm -f "$root$d/$POLICY_NAME"; done
  if [ -z "$stage" ] && command -v systemctl >/dev/null 2>&1; then systemctl daemon-reload || true; fi
  say "The display session is removed. The settings file and the display account are kept."
  say "Remove the device on the node too: Settings, Apps and devices."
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
  [ -r "$example" ] || fail "the example settings file $example is absent. Run this script from the code folder."
  d_url=$(derive_node_url); d_user=$(derive_user)
  mkdir -p "$root$ETC_DIR"
  awk -v u="$d_url" -v k="$d_user" '/^KIOSK_USER=/ {print "KIOSK_USER=" k; next} {print} /^# NODE_URL=/ {print "NODE_URL=" u}' "$example" > "$conf.statecraft-gen"
  put_file "$conf" 644 < "$conf.statecraft-gen"
  rm -f "$conf.statecraft-gen"
  say "Settings written from this box: NODE_URL=$d_url, KIOSK_USER=$d_user"
fi
[ -r "$source_conf" ] || fail "no settings file at $source_conf. Copy scripts/kiosk-display.conf.example, set NODE_URL, and give the copy to this script. Or run it with KIOSK_YES=1 to write the settings from this box."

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

[ -n "$node_url" ] || fail "NODE_URL is not set in $source_conf"
printf '%s' "$node_url" | grep -Eq '^https?://[A-Za-z0-9._-]+(:[0-9]+)?$' || fail "NODE_URL must look like https://node.example or http://192.0.2.10:8080, with no path. It is: $node_url"
case "$layout" in standard|car) ;; *) fail "LAYOUT must be standard or car. It is: $layout" ;; esac
case "$lock_browser" in yes|no) ;; *) fail "LOCK_BROWSER must be yes or no. It is: $lock_browser" ;; esac
printf '%s' "$kiosk_user" | grep -Eq '^[a-z_][a-z0-9_-]{0,30}$' || fail "KIOSK_USER is not a valid account name: $kiosk_user"

# 1. The settings file in its fixed place.
mkdir -p "$root$ETC_DIR"
if [ "$source_conf" != "$conf" ]; then
  put_file "$conf" 644 < "$source_conf"
fi
chmod 644 "$conf"
say "Settings: $conf"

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
    [ "$install_packages" = yes ] || fail "these programs are absent:$missing. Install them, or set INSTALL_PACKAGES=yes."
    say "Installing:$missing"
    # shellcheck disable=SC2086
    if command -v apt-get >/dev/null 2>&1; then
      # A box that never read the package lists gets them once, then the install runs again.
      DEBIAN_FRONTEND=noninteractive apt-get install -y $missing \
        || { apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y $missing; } \
        || fail "the programs$missing could not be installed. Check the network of the box, then run: sudo apt-get install$missing"
    elif command -v dnf >/dev/null 2>&1; then
      dnf install -y $missing
    elif command -v pacman >/dev/null 2>&1; then
      pacman -S --needed --noconfirm $missing
    elif command -v zypper >/dev/null 2>&1; then
      zypper --non-interactive install $missing
    else
      fail "no known package program on this box. Install by hand:$missing"
    fi
  fi
  # The screen share of a call (W-0545): the desktop portal gives the browser the picture of the
  # screen. The screen works without it, so a failed install here is a note, not a stop.
  if [ ! -e /usr/share/xdg-desktop-portal/portals/wlr.portal ]; then
    share_pkgs="xdg-desktop-portal xdg-desktop-portal-wlr pipewire wireplumber"
    if [ "$install_packages" = yes ] && command -v apt-get >/dev/null 2>&1; then
      say "Installing: $share_pkgs"
      # shellcheck disable=SC2086
      DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends $share_pkgs \
        || say "Note: the screen share programs could not be installed. A call on this screen cannot share the screen. Run: sudo apt-get install $share_pkgs"
    else
      say "Note: a call on this screen cannot share the screen until these programs are installed: $share_pkgs"
    fi
  fi
  command -v cage >/dev/null 2>&1 || fail "cage is still absent after the install"
  [ -n "$(find_browser)" ] || fail "no browser found. Install Chromium, or set BROWSER in the settings file."
  command -v systemctl >/dev/null 2>&1 || fail "this script needs systemd (systemctl)"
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
    say "Account made: $kiosk_user (no password, no shell, cannot sign in by hand)"
  else
    # An account that was there before is not changed. Its shell is reported, so the owner can decide.
    shell_now=$(getent passwd "$kiosk_user" | cut -d: -f7)
    case "$shell_now" in
      */nologin|*/false) ;;
      *) say "Note: the account $kiosk_user has the shell $shell_now. That is right when it is also the room voice account (scripts/install/room-headless.sh)."
         say "      A screen-only account needs none: sudo usermod -s $no_shell $kiosk_user" ;;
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
[ -r "$APP_DIR/kiosk/screen-wait.sh" ] || fail "kiosk/screen-wait.sh is absent in $APP_DIR. Run this script from the code folder."
mkdir -p "$root$(dirname "$LIB")"
put_file "$root$LIB" 644 < "$APP_DIR/kiosk/screen-wait.sh"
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
# The desk driver port (KIOSK_DRIVE_PORT, off by default): 127.0.0.1 only, a port number only.
drive_flags=$(screen_drive_flags "$(setting KIOSK_DRIVE_PORT)")
# W-0741: the box code of the device service of this account (device-control/display_key.py), when there is one.
# The node hands it back to the device service with the display that opens here, so the USB drives and Bluetooth
# of this box answer this display. With no device service the address is as before.
box_code() {
  f="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-device/box_code"
  if [ -r "$f" ]; then tr -cd 'a-f0-9' < "$f" | cut -c1-32; fi
}
screen_target() {
  box=$(box_code)
  SCREEN_URL="$url/pair?name=$name&layout=$layout&kind=tv"
  [ "${#box}" != 32 ] || SCREEN_URL="$SCREEN_URL&box=$box"
}
screen_browser() {
  # $drive_flags is empty, or the two fixed flags of the desk driver port. It is not quoted on purpose.
  exec "$browser" --ozone-platform=wayland --user-data-dir="$profile" $drive_flags \
    --kiosk --noerrdialogs --disable-infobars --no-first-run --password-store=basic \
    --disable-session-crashed-bubble --overscroll-history-navigation=0 $(screen_media_flags "$url") "$1"
}
# The screen share of a call needs no chooser on this display (screen-wait.sh).
screen_share_setup
screen_supervise "$url/pair"
LAUNCH
say "Start program: $root$LAUNCHER (with $root$LIB)"

# 4b. Lane sec-box (W-0659): the browser rules. They turn off the developer tools, the print
# dialog, downloads, the file chooser, private and guest windows, and the file, view-source and
# browser-internal addresses. They apply to every Chromium and Chrome on this box, so a box that
# is also a desktop computer sets LOCK_BROWSER=no.
# Operator ruling 2026-12-23 (desk-tool-on-locked-screen): the rule "no developer tools" is off only
# while the desk tool port (KIOSK_DRIVE_PORT) is set to a valid number. One program writes the rules
# from the settings file (kiosk/browser-policy.sh). It runs here, and the display service runs it as
# root before each start of the screen, so the rule follows the setting with no install run.
[ -r "$APP_DIR/kiosk/browser-policy.sh" ] || fail "kiosk/browser-policy.sh is absent in $APP_DIR. Run this script from the code folder."
put_file "$root$POLICY_LIB" 755 < "$APP_DIR/kiosk/browser-policy.sh"
policy_out=$(KIOSK_POLICY_DIRS="$POLICY_DIRS" sh "$APP_DIR/kiosk/browser-policy.sh" --root "$root" --conf "$conf") || fail "the browser rules could not be written"
for f in $(printf '%s\n' "$policy_out" | sed -n 's/^changed //p'); do CHANGED="$CHANGED $f"; done
case "$(KIOSK_POLICY_DIRS="$POLICY_DIRS" sh "$APP_DIR/kiosk/browser-policy.sh" --root "$root" --conf "$conf" --state)" in
  rules=off) say "Browser rules: off (LOCK_BROWSER=no)" ;;
  tools=on*) say "Browser rules: $POLICY_NAME in each browser policy folder"
             say "Note: the desk tool port is set (KIOSK_DRIVE_PORT), so the developer tools of the browser are allowed. Empty the setting and restart the screen when the desk run ends." ;;
  *) say "Browser rules: $POLICY_NAME in each browser policy folder" ;;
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
say "Service: $root$UNIT"

if [ -n "$stage" ]; then
  say "Staged under $stage. Nothing else on this computer was changed."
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
    say "The desktop login screen is switched off from the next start."
  else
    dm_on=1
    say "This box has a desktop login screen. It can take the screen from the display."
    say "Set REPLACE_DISPLAY_MANAGER=yes in $conf and run this script again to switch it off."
    not_done "the desktop login screen stays on, so it can take the screen. Set REPLACE_DISPLAY_MANAGER=yes in $conf and run this script again."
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
  say "Restart the box to start the screen."
elif ! systemctl is-active --quiet statecraft-kiosk.service && tty1_in_use; then
  say "$(txt S0_1_kiosk_tty1 "This install runs on the first screen (tty1), or a person is signed in there. The screen is not started now, so that session stays open.")"
  say "$(txt S0_1_kiosk_tty1_how "The screen starts at the next start of the box. To start it now, run from another session: sudo systemctl start statecraft-kiosk")"
elif ! systemctl is-active --quiet statecraft-kiosk.service; then
  r0=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl start statecraft-kiosk.service; then say "$(txt S0_1_kiosk_started "The screen did not run. It is started now.")"; started=1
  else not_done "the screen could not be started. Run: sudo systemctl start statecraft-kiosk"
  fi
elif [ -n "$CHANGED" ]; then
  r0=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl restart statecraft-kiosk.service; then say "$(txt S0_1_kiosk_restarted "A screen file changed, so the screen is started again.")"; started=1
  else not_done "the screen could not be started again. Run: sudo systemctl restart statecraft-kiosk"
  fi
elif [ "${KIOSK_RELOAD:-0}" = "1" ]; then
  r0=$(systemctl show -p NRestarts --value statecraft-kiosk.service 2>/dev/null || true)
  if systemctl restart statecraft-kiosk.service; then say "$(txt S0_1_kiosk_reloaded "The interface is new, so the screen is started again to load it.")"; started=1
  else not_done "the screen could not be started again. Run: sudo systemctl restart statecraft-kiosk"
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
say "The screen shows a short code. Type it on the node under Settings, Apps and devices."
say "Voice in the room comes from the voice satellite (voice-assistant/README.md). It pairs the same way."
say "On a box with no desktop, the voice runs on this box: KIOSK_USER is the room account, and"
say "ROOM_USER=$kiosk_user sh scripts/install/room-headless.sh sets up the voice in the same sound session."
if [ -n "$NOT_DONE" ]; then
  say "Could not do:$NOT_DONE"
  # With no question (KIOSK_YES=1) the caller reads the exit code: 1 = a step above is left.
  [ "$yes_mode" != 1 ] || exit 1
fi
