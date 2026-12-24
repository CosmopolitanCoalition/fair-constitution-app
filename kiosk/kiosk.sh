#!/bin/sh
# Full-screen browser window for a node display (Sway on Wayland).
# usage: kiosk.sh <name>
# The address for <name> is read from ~/.config/statecraft-kiosk/urls.conf (lines: name=https://address).
# Mode (file ~/.config/statecraft-kiosk/mode):
#   desktop (default)  the page opens as it is; the person signs in with a password, as on any computer.
#   tv                 for the name "statecraft" only: the device key in ~/.config/statecraft-kiosk/kiosk_key
#                      is traded for a one-time sign-in link, so the display signs itself in.
# Each name and mode has its own browser profile, so sign-ins stay separate.
#
# The page opens only when its address answers (kiosk/screen-wait.sh). Until then the window shows
# "This box is starting". When the address stops answering, the window goes back to that page and
# opens the address again when it answers. When the browser closes, it starts again.
# One kiosk.sh runs per name: a new one stops the one before it (kiosk/mode.sh uses this).
# A name in ~/.config/statecraft-kiosk/gate-off (one name per line) opens with no check (KIOSK_GATE=off).
# Use it for an address that the check cannot see as ready. KIOSK_GATE=off in the environment does
# the same for every name.
# Camera and microphone: the browser of a name in ~/.config/statecraft-kiosk/camera (one name per
# line) gives its page the camera and the microphone of the box with no question on the screen, so
# a call in a room works on a display with no keyboard. With no such file the name "statecraft" has
# it and no other name. An empty file turns it off for every name. See screen_media_flags in screen-wait.sh.
#
# The desk driver port (KIOSK_DRIVE_PORT, off by default). A line KIOSK_DRIVE_PORT=9222 in
# ~/.config/statecraft-kiosk/kiosk.conf, or in /etc/statecraft-kiosk/kiosk.conf, starts the browser
# of the name "statecraft" with its remote debugging port on that number, on 127.0.0.1 only. The
# desk then moves the focus, presses keys and measures the page as a person with a remote does
# (scripts/ops/fleet/kiosk_drive.mjs). The port can read and steer the signed-in page, so it never
# listens on the network: it is reached only through an SSH tunnel, by a person who already has the
# account of this box. Only a port number can be set. The address is fixed (kiosk/screen-wait.sh).
name="$1"
[ -n "$name" ] || { echo "usage: kiosk.sh <name>" >&2; exit 2; }
here=$(cd "$(dirname "$0")" && pwd)
conf="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-kiosk"
mode=$(cat "$conf/mode" 2>/dev/null || echo desktop)
url=$(sed -n "s/^$name=//p" "$conf/urls.conf" | head -1)
[ -n "$url" ] || { echo "no address for $name in $conf/urls.conf" >&2; exit 1; }
base_profile="$conf/profile-$name"
if [ -r "$conf/gate-off" ] && tr -d '\r' < "$conf/gate-off" | grep -qxF -- "$name"; then KIOSK_GATE=off; fi
if [ -e "$conf/camera" ]; then camera_names=$(tr -d '\r' < "$conf/camera"); else camera_names=statecraft; fi
if printf '%s\n' "$camera_names" | grep -qxF -- "$name"; then KIOSK_CAMERA=on; else KIOSK_CAMERA=off; fi
. "$here/screen-wait.sh"
# The start page speaks the language of this box (CGA_SETUP_LANG in .env); none = English.
words_lang=$(sed -n 's/^CGA_SETUP_LANG=\([A-Za-z-]*\).*/\1/p' "$here/../.env" 2>/dev/null | tail -n 1)
SCREEN_WORDS="$here/../scripts/install/setup_text.${words_lang:-en}.env"
# The desk driver port: the name "statecraft" only (two browsers cannot share one port).
drive_flags=""
if [ "$name" = statecraft ]; then
  drive_port="${KIOSK_DRIVE_PORT:-}"
  for f in "$conf/kiosk.conf" /etc/statecraft-kiosk/kiosk.conf; do
    [ -z "$drive_port" ] || break
    [ -r "$f" ] && drive_port=$(sed -n 's/^[[:space:]]*KIOSK_DRIVE_PORT[[:space:]]*=[[:space:]]*//p' "$f" | tail -n 1 | tr -d '\r' | sed 's/[[:space:]]*$//')
  done
  drive_flags=$(screen_drive_flags "$drive_port")
fi

# One screen per name. The one before stops first, with its browser.
pidfile="${XDG_RUNTIME_DIR:-$conf}/statecraft-kiosk-$name.pid"
old=$(cat "$pidfile" 2>/dev/null)
# The pid is stopped only when it is still a kiosk.sh of this name. After a restart of the box the
# same number can belong to another program.
is_screen() {
  [ -r "/proc/$1/cmdline" ] && tr '\0' ' ' < "/proc/$1/cmdline" | grep -q "kiosk\.sh $name\( \|\$\)"
}
if [ -n "$old" ] && [ "$old" != $$ ] && kill -0 "$old" 2>/dev/null && is_screen "$old"; then
  kill "$old" 2>/dev/null
  n=0
  while kill -0 "$old" 2>/dev/null && [ "$n" -lt 40 ]; do sleep 1; n=$((n + 1)); done
  kill -9 "$old" 2>/dev/null
fi
# A browser of this name that a kiosk.sh of an older version started with exec.
pkill -f -- "--class=$name( |\$)" 2>/dev/null
printf '%s\n' $$ > "$pidfile"
# screen_cleanup: when this screen stops, the pid file goes, unless a newer screen wrote it.
screen_cleanup() { [ "$(cat "$pidfile" 2>/dev/null)" != $$ ] || rm -f "$pidfile"; }

profile="$base_profile"
# screen_target: the address to open now. In TV mode a new one-time sign-in link is asked for at each open.
screen_target() {
  SCREEN_URL="$url"; profile="$base_profile"
  if [ "$name" = statecraft ] && [ "$mode" = tv ] && [ -r "$conf/kiosk_key" ]; then
    base=$(printf '%s' "$url" | sed -E 's#^(https?://[^/]+).*#\1#')
    answer=$(curl -s -m 20 -X POST "$base/api/v1/kiosk/ticket" -H "Authorization: Bearer $(cat "$conf/kiosk_key")" \
      -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"to":"/workspace"}')
    ticket=$(printf '%s' "$answer" | sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | tr -d '\\')
    # W-0741: the node names the id of this display's key. The device service of this box takes it as its own
    # display, so USB drives and Bluetooth work with no file to edit by hand. A failure here never stops the display.
    display=$(printf '%s' "$answer" | sed -n 's/.*"display":"\([A-Za-z0-9-]*\)".*/\1/p')
    if [ -n "$display" ] && [ -r "$here/../device-control/display_key.py" ] && command -v python3 >/dev/null 2>&1; then
      python3 "$here/../device-control/display_key.py" "$display" >/dev/null 2>&1 || true
    fi
    if [ -n "$ticket" ]; then SCREEN_URL="$ticket"; profile="$base_profile-tv"; else echo "no sign-in link; opening the normal page" >&2; fi
  fi
}
screen_browser() {
  # $drive_flags is empty, or the two fixed flags of the desk driver port. It is not quoted on purpose.
  exec chromium --ozone-platform=wayland --class="$name" --user-data-dir="$profile" $drive_flags \
    --kiosk --noerrdialogs --disable-infobars --no-first-run --password-store=basic \
    --disable-session-crashed-bubble --overscroll-history-navigation=0 $(screen_media_flags "$url") "$1"
}
# The screen share of a call needs no chooser on this display (screen-wait.sh).
screen_share_setup
screen_supervise "$url"
