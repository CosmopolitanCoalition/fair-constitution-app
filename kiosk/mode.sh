#!/bin/sh
# usage: mode.sh desktop|tv|toggle
# Switches the Statecraft window between desktop mode (password sign-in) and TV mode (the display signs itself in).
conf="${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-kiosk"
mkdir -p "$conf"
cur=$(cat "$conf/mode" 2>/dev/null || echo desktop)
case "$1" in
  desktop|tv) new="$1" ;;
  toggle) [ "$cur" = tv ] && new=desktop || new=tv ;;
  *) echo "usage: mode.sh desktop|tv|toggle" >&2; exit 2 ;;
esac
printf '%s\n' "$new" > "$conf/mode"
here=$(dirname "$0")
# The new kiosk.sh stops the one before it and its browser, then opens the page in the new mode.
swaymsg "exec $here/kiosk.sh statecraft" >/dev/null 2>&1 || nohup "$here/kiosk.sh" statecraft >/dev/null 2>&1 &
echo "mode: $new"
