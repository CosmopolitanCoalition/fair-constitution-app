#!/bin/sh
# ready-screen.sh - shows the installer on the screen of a PC that was started from the stick.
# statecraft-install-screen.service runs it as the account of the box, on the first screen.
# With a graphics part it shows the installer page full screen. When the page cannot show
# (no graphics part, or the screen program stops at once, twice), it shows the same steps as text.
url="http://localhost:${READY_PORT:-8080}/"
count="${XDG_RUNTIME_DIR:-/tmp}/statecraft-install-screen.count"
n="$(cat "$count" 2>/dev/null || echo 0)"
case "$n" in ''|*[!0-9]*) n=0 ;; esac
i=0
until curl -fsS -o /dev/null "${url}api/state" 2>/dev/null; do i=$((i + 1)); [ "$i" -lt 60 ] || break; sleep 1; done
if [ "$n" -lt 2 ] && ls /dev/dri/card* >/dev/null 2>&1 && command -v cage >/dev/null 2>&1; then
  browser=""
  for b in chromium chromium-browser; do if command -v "$b" >/dev/null 2>&1; then browser="$b"; break; fi; done
  if [ -n "$browser" ]; then
    t0="$(date +%s)"
    WLR_RENDERER=pixman cage -- "$browser" --ozone-platform=wayland --disable-gpu --user-data-dir="${XDG_RUNTIME_DIR:-/tmp}/statecraft-install-browser" \
      --kiosk --noerrdialogs --disable-infobars --no-first-run --password-store=basic \
      --disable-session-crashed-bubble --overscroll-history-navigation=0 "$url"
    if [ $(( $(date +%s) - t0 )) -lt 20 ]; then echo $((n + 1)) > "$count"; fi
    exit 1
  fi
fi
exec sh /opt/statecraft-ready/ready-text.sh
