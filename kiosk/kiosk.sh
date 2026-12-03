#!/bin/sh
# Full-screen browser window for a node display (Sway on Wayland).
# usage: kiosk.sh <name>
# The address for <name> is read from ~/.config/statecraft-kiosk/urls.conf (lines: name=https://address).
# Each name has its own browser profile, so sign-ins stay separate.
name="$1"
conf="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-kiosk"
url=$(sed -n "s/^$name=//p" "$conf/urls.conf" | head -1)
[ -n "$url" ] || { echo "no address for $name in $conf/urls.conf" >&2; exit 1; }
exec chromium --ozone-platform=wayland --class="$name" --user-data-dir="$conf/profile-$name" \
  --kiosk --noerrdialogs --disable-infobars --no-first-run --password-store=basic \
  --disable-session-crashed-bubble --overscroll-history-navigation=0 "$url"
