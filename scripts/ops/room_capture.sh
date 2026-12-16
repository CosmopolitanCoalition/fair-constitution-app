#!/bin/sh
# A picture of the screen of the box (W-0797), taken from inside the full-screen session. Run on the box, over SSH.
#
#   sudo sh scripts/ops/room_capture.sh                  writes /tmp/room-capture-<date>-<time>.png
#   sudo sh scripts/ops/room_capture.sh /tmp/tv.png      writes the given file
#
# The screen runs as KIOSK_USER of /etc/statecraft-kiosk/kiosk.conf (scripts/install-kiosk-display.sh),
# in a cage session on the first screen. This script finds the session of that account at run time:
# its folder /run/user/<uid> and the wayland socket cage made there. It runs grim as that account with
# those two values and prints the path of the PNG it wrote. Copy it to your computer with scp.
# It needs root, or the screen account itself. It installs nothing and changes nothing.
#   KIOSK_USER          the screen account (default: KIOSK_USER of the settings file, then statecraft-kiosk)
#   KIOSK_CONF          the settings file (default /etc/statecraft-kiosk/kiosk.conf)
#   ROOM_RUNTIME_ROOT   the folder of the session folders (default /run/user)
#   ROOM_CAPTURE_DIR    the folder for the picture when no file is given (default TMPDIR, else /tmp)
# Exit code: 0 the picture is written, 1 it could not be taken, 3 grim is absent.
set -u

fail() { echo "room_capture: $*" >&2; exit 1; }

if ! command -v grim >/dev/null 2>&1; then
  echo "room_capture: grim is not installed, so no picture can be taken." >&2
  echo "Install it on the box: sudo apt install grim (Debian, Ubuntu, Raspberry Pi OS), sudo dnf install grim, or sudo pacman -S grim." >&2
  echo "This script installs nothing." >&2
  exit 3
fi

conf="${KIOSK_CONF:-/etc/statecraft-kiosk/kiosk.conf}"
user="${KIOSK_USER:-}"
if [ -z "$user" ] && [ -r "$conf" ]; then
  user=$(sed -n 's/^[[:space:]]*KIOSK_USER[[:space:]]*=[[:space:]]*//p' "$conf" | tail -n 1 | tr -d '\r"'"'"' ')
fi
[ -n "$user" ] || user=statecraft-kiosk
uid=$(id -u "$user" 2>/dev/null) || fail "there is no account $user. Is the screen installed (scripts/install-kiosk-display.sh)?"
runtime="${ROOM_RUNTIME_ROOT:-/run/user}/$uid"

me_uid=$(id -u)
as_screen() {
  if [ "$me_uid" = "$uid" ]; then "$@"
  elif [ "$me_uid" = 0 ]; then runuser -u "$user" -- "$@"
  else sudo -n -u "$user" "$@"
  fi
}

# The wayland socket of the session: wayland-0, wayland-1, ... The .lock files are not sockets.
sock=$(as_screen sh -c 'for s in "$1"/wayland-*; do case "$s" in *.lock) continue ;; esac; [ -e "$s" ] && basename "$s" && exit 0; done; exit 1' _ "$runtime" 2>/dev/null) \
  || fail "no screen session of $user was found in $runtime. Is statecraft-kiosk.service running? systemctl status statecraft-kiosk"

out="${1:-}"
if [ -z "$out" ]; then
  out="${ROOM_CAPTURE_DIR:-${TMPDIR:-/tmp}}/room-capture-$(date +%Y%m%d-%H%M%S).png"
fi
# grim writes the picture to its output; this account writes the file, so the screen account needs no folder.
if ! as_screen env XDG_RUNTIME_DIR="$runtime" WAYLAND_DISPLAY="$sock" grim - > "$out"; then
  rm -f "$out"
  fail "grim could not take the picture of $runtime/$sock."
fi
[ -s "$out" ] || { rm -f "$out"; fail "the picture is empty."; }
echo "$out"
