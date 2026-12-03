#!/bin/sh
# Full-screen browser window for a node display (Sway on Wayland).
# usage: kiosk.sh <name>
# The address for <name> is read from ~/.config/statecraft-kiosk/urls.conf (lines: name=https://address).
# Mode (file ~/.config/statecraft-kiosk/mode):
#   desktop (default)  the page opens as it is; the person signs in with a password, as on any computer.
#   tv                 for the name "statecraft" only: the device key in ~/.config/statecraft-kiosk/kiosk_key
#                      is traded for a one-time sign-in link, so the display signs itself in.
# Each name and mode has its own browser profile, so sign-ins stay separate.
name="$1"
conf="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-kiosk"
mode=$(cat "$conf/mode" 2>/dev/null || echo desktop)
url=$(sed -n "s/^$name=//p" "$conf/urls.conf" | head -1)
[ -n "$url" ] || { echo "no address for $name in $conf/urls.conf" >&2; exit 1; }
profile="$conf/profile-$name"
if [ "$name" = statecraft ] && [ "$mode" = tv ] && [ -r "$conf/kiosk_key" ]; then
  base=$(printf '%s' "$url" | sed -E 's#^(https?://[^/]+).*#\1#')
  ticket=$(curl -s -m 20 -X POST "$base/api/v1/kiosk/ticket" -H "Authorization: Bearer $(cat "$conf/kiosk_key")" \
    -H 'Accept: application/json' -H 'Content-Type: application/json' -d '{"to":"/workspace"}' | sed -n 's/.*"url":"\([^"]*\)".*/\1/p' | tr -d '\\')
  if [ -n "$ticket" ]; then url="$ticket"; profile="$profile-tv"; else echo "no sign-in link; opening the normal page" >&2; fi
fi
exec chromium --ozone-platform=wayland --class="$name" --user-data-dir="$profile" \
  --kiosk --noerrdialogs --disable-infobars --no-first-run --password-store=basic \
  --disable-session-crashed-bubble --overscroll-history-navigation=0 "$url"
