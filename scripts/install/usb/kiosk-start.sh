#!/bin/sh
# kiosk-start.sh - starts the screen of the box (the service statecraft-kiosk runs it).
#
# The screen is drawn with the graphics part of the PC. On some graphics parts that does not
# start: the screen program ends at once and the person sees an empty screen that flickers.
# So: when the screen ends in under 20 seconds, this box draws its screen with the processor
# until its next start. That works on every PC.
browser=/usr/local/bin/statecraft-kiosk-browser
# During the first start of the box the screen shows which step the box is doing (ready-status.py).
SCREEN_STATUS_URL=http://127.0.0.1:8079/; export SCREEN_STATUS_URL
STATECRAFT_KIOSK_LIB=/usr/local/lib/statecraft-kiosk/ready-screen-lib.sh; export STATECRAFT_KIOSK_LIB
# The seal stays on the screen until the browser has drawn its first page (seal-screen.py).
K=/usr/local/lib/statecraft-kiosk
open_screen() { cage -- sh -c '[ ! -f "$2/seal.png" ] || python3 "$2/seal-screen.py" "$2/seal.png" 90 & exec "$1"' sh "$browser" "$K"; }
# The choice holds until the box starts again, so every start of the box tries the graphics part first.
state="${XDG_RUNTIME_DIR:-/tmp}/statecraft-kiosk"
soft="$state/soft-screen"
if [ ! -f "$soft" ] && [ "${KIOSK_SOFT_SCREEN:-}" != 1 ]; then
  t0=$(date +%s)
  open_screen
  code=$?
  [ $(( $(date +%s) - t0 )) -lt 20 ] || exit "$code"
  mkdir -p "$state" && : > "$soft"
  echo "kiosk-start: the screen ended after under 20 seconds. This box now draws its screen with the processor." >&2
fi
WLR_RENDERER=pixman; export WLR_RENDERER
WLR_NO_HARDWARE_CURSORS=1; export WLR_NO_HARDWARE_CURSORS
# The browser reads this in /etc/chromium.d/statecraft-soft-screen and then draws with the processor too.
STATECRAFT_SOFT_SCREEN=1; export STATECRAFT_SOFT_SCREEN
open_screen
