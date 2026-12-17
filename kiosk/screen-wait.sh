# The start gate and the watch of a Statecraft screen (W-0549). Read by kiosk/kiosk.sh (a Sway desktop)
# and by the start program that scripts/install-kiosk-display.sh writes (a box with no desktop).
# It is read with ".", never run alone. It needs curl and base64.
#
# What it does:
#   1. Before the node page opens, it asks the node page address until the node answers with a
#      success or a redirect code (200 to 399). A connection error, a time-out and a code of 400 or
#      more all count as "not ready". While it waits, the screen shows a plain local page:
#      "This box is starting". There is no time after which it stops asking.
#   2. When the node answers READY_CHECKS times in a row, the node page opens.
#   3. While the node page is open it asks the node again at every watch. When the node does not
#      answer FAILED_CHECKS times in a row, the screen goes back to the starting page, and the node
#      page opens again when the node answers again. A page that failed to load does not stay.
#   4. When the browser closes or stops, it starts again.
#
# The caller defines two functions before it calls screen_supervise:
#   screen_target    sets SCREEN_URL to the node page to open now (called at each open)
#   screen_browser   runs the browser in the foreground with the address in $1 (use exec)
#
# Settings. Each one comes from the environment, so a box can change it with no code change.
# The values come from a measurement: Defiant (a large database on a spinning disk) needed about
# 120 seconds after a power cycle before its own site answered. A poll of at most 10 seconds adds at
# most 10 seconds to that wait, and one local request every 10 seconds costs nothing measurable.
#   KIOSK_POLL_MAX_SECONDS   the longest wait between two tries while the node does not answer (10)
#   KIOSK_WATCH_SECONDS      the wait between two tries while the node page is open (15)
#   KIOSK_CHECK_TIMEOUT      the longest time one try waits for an answer, in seconds (15)
#   KIOSK_READY_CHECKS       answers in a row before the node page opens (2)
#   KIOSK_FAILED_CHECKS      failed tries in a row before the starting page comes back (3)
#   KIOSK_ROUNDS             only for tests: stop after this many tries. Empty = never stop.

SCREEN_POLL_MAX="${KIOSK_POLL_MAX_SECONDS:-10}"
SCREEN_WATCH="${KIOSK_WATCH_SECONDS:-15}"
SCREEN_CHECK_TIMEOUT="${KIOSK_CHECK_TIMEOUT:-15}"
SCREEN_READY_CHECKS="${KIOSK_READY_CHECKS:-2}"
SCREEN_FAILED_CHECKS="${KIOSK_FAILED_CHECKS:-3}"
SCREEN_ROUNDS="${KIOSK_ROUNDS:-}"
SCREEN_BPID=""
SCREEN_SHOWING=none
SCREEN_T0=$(date +%s)

screen_log() { printf '[screen %ss] %s\n' "$(( $(date +%s) - SCREEN_T0 ))" "$*" >&2; }

# screen_code URL: the HTTP code of one try. 000 = no answer (connection error or time-out).
screen_code() {
  _sc=$(curl -s -o /dev/null -m "$SCREEN_CHECK_TIMEOUT" -w '%{http_code}' "$1" 2>/dev/null)
  case "$_sc" in [0-9][0-9][0-9]) printf '%s' "$_sc" ;; *) printf '000' ;; esac
}

# screen_ready_code CODE: success (2xx) and redirect (3xx) mean ready.
screen_ready_code() { case "$1" in 2[0-9][0-9]|3[0-9][0-9]) return 0 ;; esac; return 1; }

# screen_starting_url: the local starting page as a data address. It needs no file and no network,
# and the browser rules of the display (no file addresses) do not block it.
screen_starting_url() {
  html='<!doctype html><html lang="en"><head><meta charset="utf-8"><title>This box is starting</title>
<style>html,body{height:100%;margin:0}body{display:flex;align-items:center;justify-content:center;background:#0d1117;color:#e6edf3;font:1.6rem/1.5 system-ui,sans-serif;text-align:center}h1{font-size:2.6rem;margin:0 0 1rem}p{margin:.4rem 2rem;color:#9da7b3}</style>
</head><body><main><h1>This box is starting</h1><p>The screen opens by itself when the box is ready.</p><p>This can take some minutes after a power cut.</p></main></body></html>'
  printf 'data:text/html;charset=utf-8;base64,%s' "$(printf '%s' "$html" | base64 | tr -d '\n')"
}

# screen_stop_browser: stop the browser this screen started, and wait until it is gone, so the next
# browser gets the profile. A browser that does not stop after 30 tries of one second is killed.
screen_stop_browser() {
  [ -n "$SCREEN_BPID" ] || return 0
  kill "$SCREEN_BPID" 2>/dev/null
  _si=0
  while kill -0 "$SCREEN_BPID" 2>/dev/null && [ "$_si" -lt 30 ]; do
    sleep 1; _si=$((_si + 1))
  done
  kill -9 "$SCREEN_BPID" 2>/dev/null
  wait "$SCREEN_BPID" 2>/dev/null
  SCREEN_BPID=""
}

# screen_show starting|node URL: replace the browser with one on URL.
screen_show() {
  screen_stop_browser
  screen_browser "$2" &
  SCREEN_BPID=$!
  SCREEN_SHOWING="$1"
  screen_log "shows the $1 page (browser $SCREEN_BPID)"
}

# screen_pause SECONDS: a wait that a stop signal ends at once.
screen_pause() {
  sleep "$1" &
  wait $! 2>/dev/null
}

# screen_supervise CHECK_URL: the gate and the watch. It runs until the screen is stopped.
screen_supervise() {
  check="$1"
  ok=0; bad=0; delay=1; rounds=0
  trap 'screen_stop_browser; exit 0' TERM INT HUP
  while :; do
    code=$(screen_code "$check")
    if screen_ready_code "$code"; then ok=$((ok + 1)); bad=0; else bad=$((bad + 1)); ok=0; fi
    # A browser that closed or stopped is started again.
    if [ -n "$SCREEN_BPID" ] && ! kill -0 "$SCREEN_BPID" 2>/dev/null; then
      wait "$SCREEN_BPID" 2>/dev/null
      screen_log "the browser closed; it starts again"
      SCREEN_BPID=""; SCREEN_SHOWING=none
    fi
    if [ "$ok" -ge "$SCREEN_READY_CHECKS" ] && [ "$SCREEN_SHOWING" != node ]; then
      screen_target
      screen_log "the node answers ($code)"
      screen_show node "$SCREEN_URL"
    elif [ "$SCREEN_SHOWING" = none ] || { [ "$SCREEN_SHOWING" = node ] && [ "$bad" -ge "$SCREEN_FAILED_CHECKS" ]; }; then
      [ "$SCREEN_SHOWING" = none ] || screen_log "the node stopped answering ($code)"
      screen_show starting "$(screen_starting_url)"
    fi
    rounds=$((rounds + 1))
    if [ -n "$SCREEN_ROUNDS" ] && [ "$rounds" -ge "$SCREEN_ROUNDS" ]; then
      screen_stop_browser
      return 0
    fi
    if [ "$SCREEN_SHOWING" = node ] && [ "$bad" = 0 ]; then
      delay=1
      screen_pause "$SCREEN_WATCH"
    else
      # A first answer is confirmed at once; no answer waits longer each time, up to KIOSK_POLL_MAX_SECONDS.
      if [ "$ok" -gt 0 ]; then delay=1
      else screen_log "the node at $check does not answer yet ($code); next try in $delay seconds"; fi
      screen_pause "$delay"
      delay=$((delay * 2)); [ "$delay" -le "$SCREEN_POLL_MAX" ] || delay="$SCREEN_POLL_MAX"
    fi
  done
}
