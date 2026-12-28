# ready-screen-lib.sh - the waiting page of the box screen, for a box made from the USB image.
#
# kiosk-start.sh gives this file to the screen in place of screen-wait.sh. It is screen-wait.sh with
# one change: while the page of the first start (ready-status.py, SCREEN_STATUS_URL) answers, the
# waiting page is that page. It tells the person which step the box is doing. When it does not
# answer, the waiting page is the usual "This box is starting".
_rs_lib="$(dirname "$lib")/screen-wait.sh"
eval "$(sed 's/^screen_starting_url() {/screen_starting_plain() {/' "$_rs_lib")"
screen_starting_url() {
  if [ -z "${1:-}" ] && [ -n "${SCREEN_STATUS_URL:-}" ] && curl -fs -m 2 -o /dev/null "$SCREEN_STATUS_URL" 2>/dev/null; then
    printf '%s' "$SCREEN_STATUS_URL"; return 0
  fi
  screen_starting_plain "$@"
}
