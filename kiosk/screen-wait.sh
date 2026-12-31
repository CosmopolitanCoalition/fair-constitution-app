# The start gate and the watch of a Statecraft screen (W-0549). Read by kiosk/kiosk.sh (a Sway desktop)
# and by the start program that scripts/install-kiosk-display.sh writes (a box with no desktop).
# It is read with ".", never run alone. It needs curl and base64.
#
# What it does:
#   1. Before the page opens, it asks the page address until the server answers with an HTTP code
#      below 500. A code below 500 (also 401, 403, 404 or 429) means the server runs and the browser
#      can show its own answer. A connection error, a time-out and a code of 500 or more (a 502 from
#      nginx while the app starts, a 503 while the app is down for work) all count as "not ready".
#      The check does not check the certificate (curl -k): it sends no data, and the browser still
#      checks the certificate of the page. While it waits, the screen shows a plain local page:
#      "This box is starting". There is no time after which it stops asking.
#   2. When the server answers READY_CHECKS times in a row, the page opens. The second answer is
#      asked 1 second after the first, so a box that is up opens the page with no starting page first.
#   3. While the page is open it asks again at every watch (KIOSK_WATCH_SECONDS). After FAILED_CHECKS
#      failed tries in a row the screen goes back to the starting page. With the defaults that is
#      about 30 seconds after the first failed try (two more watches of 15 seconds), plus the time-out
#      of each try. An answer that is only late (the time-out) closes the page after 20 tries, because a
#      box with much work still runs. A short stop of the server, such as a container restart in a deploy, does not
#      close the page. The page opens again when the server answers again.
#      A page counts as open after SETTLED_CHECKS good tries in a row. When a try fails before that, the
#      page can be the error page of the web server ("502 Bad Gateway"), which stays for ever: the page opens
#      once more as soon as the server answers. Found on the test PC of the install image, 2026-12-27: after a
#      power cut the programs answered, started again 5 seconds later, and the page opened in that gap.
#      The first starting page after the start of the box opens once more after SCREEN_FIRST_AGAIN seconds of
#      waiting. In the first minute the disk is so busy that a part of the browser can crash, and then the
#      window stays white and empty ("Network service crashed", the same test PC, 2026-12-27).
#   4. When the browser closes or stops, it starts again.
#   5. KIOSK_GATE=off: no check at all. The page opens at once and only step 4 applies. Use it for
#      an address that the check cannot see as ready.
#
# Each try is one page request to the server. On a Statecraft node a page request also makes one
# short session (it ends after SESSION_LIFETIME). At one try every 15 seconds that is 4 requests and
# 4 sessions a minute for each screen.
#
# The caller defines two functions before it calls screen_supervise:
#   screen_target    sets SCREEN_URL to the node page to open now (called at each open)
#   screen_browser   runs the browser in the foreground with the address in $1 (use exec)
# It can also define screen_cleanup, which runs when the screen is stopped.
#
# Settings. Each one comes from the environment, so a box can change it with no code change.
# The values come from a measurement: Defiant (a large database on a spinning disk) needed about
# 120 seconds after a power cycle before its own site answered. A poll of at most 10 seconds adds at
# most 10 seconds to that wait. A value that is not a whole number, or is below its lowest value,
# is not used: the default is used and a log line says so.
#   KIOSK_POLL_MAX_SECONDS   the longest wait between two tries while the node does not answer (10, lowest 1)
#   KIOSK_WATCH_SECONDS      the wait between two tries while the node page is open (15, lowest 1)
#   KIOSK_CHECK_TIMEOUT      the longest time one try waits for an answer, in seconds (15, lowest 1)
#   KIOSK_READY_CHECKS       answers in a row before the node page opens (2, lowest 1)
#   KIOSK_FAILED_CHECKS      failed tries in a row before the starting page comes back (3, lowest 1)
#   KIOSK_GATE               on (default) or off
#   KIOSK_DRIVE_PORT         read by the callers, not here: see screen_drive_flags below
#   KIOSK_ROUNDS             only for tests: stop after this many tries. Empty = never stop.

SCREEN_T0=$(date +%s)
# screen_media_flags URL: the browser options that let the page at URL use the camera and the
# microphone of the box (a call in a room). Printed on one line. With KIOSK_CAMERA=off only the autoplay option is left.
#   --use-fake-ui-for-media-stream   the browser gives the page the real camera and microphone with
#                                    no question on the screen. A screen with no keyboard cannot answer one.
#   --autoplay-policy=...            the sound of a call, and music asked for by voice, play with no press on the
#                                    screen. Without it the player opens and stays at 0:00 (Voyager, 2026-12-23).
#   --unsafely-treat-insecure-origin-as-secure=ORIGIN
#                                    only for an http address that is not this box itself (localhost).
#                                    A browser gives a camera only to an https page or a localhost page.
#                                    The option names the one address of the node, no other.
screen_media_flags() {
  printf '%s' '--autoplay-policy=no-user-gesture-required'
  [ "${KIOSK_CAMERA:-on}" != off ] || return 0
  printf '%s' ' --use-fake-ui-for-media-stream'
  case "$1" in
    http://localhost|http://localhost[:/]*|http://127.0.0.1|http://127.0.0.1[:/]*|'http://[::1]'*) ;;
    http://*) printf ' --unsafely-treat-insecure-origin-as-secure=%s' "$(printf '%s' "$1" | sed -E 's#^(http://[^/?]+).*#\1#')" ;;
  esac
}

# screen_share_setup: the screen share of a call (W-0545), for a display with no keyboard.
# On Wayland the browser gets the picture of the screen from the desktop portal
# (the packages xdg-desktop-portal and xdg-desktop-portal-wlr, with pipewire and wireplumber).
# The portal of a wlroots desktop (Sway, cage) asks which screen with a chooser program. A remote
# cannot answer it. The setting chooser_type=none gives the first screen with no question. The
# question of the browser itself is answered by --use-fake-ui-for-media-stream (screen_media_flags).
# The file is written only when it is absent, so a file a person made stays. Nothing is written
# when KIOSK_CAMERA=off. Proven on a Sway display, 2026-12-20: "Share screen" by remote gave the
# whole screen, 1920 by 1080, with no chooser.
screen_share_setup() {
  [ "${KIOSK_CAMERA:-on}" != off ] || return 0
  _sp="${XDG_CONFIG_HOME:-$HOME/.config}/xdg-desktop-portal-wlr"
  [ ! -e "$_sp/config" ] || return 0
  mkdir -p "$_sp" 2>/dev/null || return 0
  printf '[screencast]\nchooser_type=none\nmax_fps=30\n' > "$_sp/config" 2>/dev/null || true
}

screen_log() { printf '[screen %ss] %s\n' "$(( $(date +%s) - SCREEN_T0 ))" "$*" >&2; }

# screen_num NAME VALUE DEFAULT LOWEST: VALUE when it is a whole number not below LOWEST, else DEFAULT.
screen_num() {
  case "$2" in
    '') printf '%s' "$3"; return ;;
    *[!0-9]*) ;;
    *) if [ "$2" -ge "$4" ]; then printf '%s' "$2"; return; fi ;;
  esac
  screen_log "$1=$2 is not a whole number of $4 or more; $3 is used"
  printf '%s' "$3"
}

# screen_drive_flags VALUE: the two browser flags of the desk driver port (KIOSK_DRIVE_PORT), or nothing.
# The port lets a program read and steer the page, so it listens on 127.0.0.1 only. The address is
# fixed here and no setting can change it: VALUE is used only when it is a whole number from 1024 to
# 65535. Any other text (an address, a host name, a flag) is refused, a log line says so, and the
# port stays off. Empty = off.
screen_drive_flags() {
  case "$1" in
    '') return 0 ;;
    *[!0-9]*) ;;
    *) if [ "${#1}" -le 5 ] && [ "$1" -ge 1024 ] && [ "$1" -le 65535 ]; then
         printf '%s' "--remote-debugging-address=127.0.0.1 --remote-debugging-port=$1"; return 0
       fi ;;
  esac
  screen_log "KIOSK_DRIVE_PORT is not a whole number from 1024 to 65535; the desk driver port stays off"
}

SCREEN_POLL_MAX=$(screen_num KIOSK_POLL_MAX_SECONDS "${KIOSK_POLL_MAX_SECONDS:-}" 10 1)
SCREEN_WATCH=$(screen_num KIOSK_WATCH_SECONDS "${KIOSK_WATCH_SECONDS:-}" 15 1)
SCREEN_CHECK_TIMEOUT=$(screen_num KIOSK_CHECK_TIMEOUT "${KIOSK_CHECK_TIMEOUT:-}" 15 1)
SCREEN_READY_CHECKS=$(screen_num KIOSK_READY_CHECKS "${KIOSK_READY_CHECKS:-}" 2 1)
SCREEN_FAILED_CHECKS=$(screen_num KIOSK_FAILED_CHECKS "${KIOSK_FAILED_CHECKS:-}" 3 1)
SCREEN_ROUNDS=$(screen_num KIOSK_ROUNDS "${KIOSK_ROUNDS:-}" "" 1)
case "${KIOSK_GATE:-on}" in
  off|OFF|no|0) SCREEN_GATE=off; SCREEN_READY_CHECKS=1 ;;
  *) SCREEN_GATE=on ;;
esac
SCREEN_BPID=""
SCREEN_SHOWING=none
SCREEN_FIRST_AGAIN=40
SCREEN_LATE_CHECKS=20     # tries in a row without an answer in time after which an open page closes
SCREEN_SETTLED_CHECKS=2   # good tries in a row after which the page in the window is a real page

# screen_code URL: the HTTP code of one try. 000 = no connection. late = no answer inside the time-out.
# With KIOSK_GATE=off there is no try: the answer is always 200.
screen_code() {
  [ "$SCREEN_GATE" = on ] || { printf '200'; return; }
  _sc=$(curl -s -k -o /dev/null -m "$SCREEN_CHECK_TIMEOUT" -w '%{http_code}' "$1" 2>/dev/null)
  [ $? != 28 ] || { printf 'late'; return; }
  case "$_sc" in [0-9][0-9][0-9]) printf '%s' "$_sc" ;; *) printf '000' ;; esac
}

# screen_ready_code CODE: any HTTP answer below 500 means the server runs. 000, late and 5xx mean not ready.
screen_ready_code() { case "$1" in [1-4][0-9][0-9]) return 0 ;; esac; return 1; }

# screen_word KEY "fallback": a line of the start page in the language of this box. SCREEN_WORDS is a
# setup_text file (scripts/i18n/installer_text.mjs makes one for each language); the caller names it.
# With no file, or no line for KEY, the English text is used. The three signs of HTML are escaped.
screen_word() {
  _sw=""
  if [ -n "${SCREEN_WORDS:-}" ] && [ -f "$SCREEN_WORDS" ]; then
    _sw=$(grep -m1 "^$1=" "$SCREEN_WORDS" 2>/dev/null | tr -d '\r' || true); _sw="${_sw#*=}"
  fi
  printf '%s' "${_sw:-$2}" | sed -e 's/&/\&amp;/g' -e 's/</\&lt;/g' -e 's/>/\&gt;/g'
}
# screen_words_are NAME DEFAULT: the first lines of a language file say "# lang=es" and "# dir=ltr".
screen_words_are() {
  _sa=$(sed -n "s/^# $1=\([A-Za-z-]*\).*/\1/p" "${SCREEN_WORDS:-/dev/null}" 2>/dev/null | head -n 1)
  printf '%s' "${_sa:-$2}"
}

# screen_starting_url [NODE_URL]: the local starting page as a data address. It needs no file and no network,
# and the browser rules of the display (no file addresses) do not block it.
# With NODE_URL the page also opens the node page by itself. A browser keeps the page it shows until the
# answer of the next page arrives, so a slow node shows "This box is starting" and never an empty white
# screen. When no answer came in 45 seconds the page asks again (then after 90, 180 and 360 seconds, and
# every 360 seconds): a request that hangs can stay open for an hour at the web server. Found on the test PC
# of the install image, 2026-12-26: a white screen for 8 minutes while the disk was busy; F5 opened the page.
screen_starting_url() {
  _su_go=""
  if [ -n "${1:-}" ]; then
    _su_go='<script>var u="'"$(printf '%s' "$1" | sed -e 's/[\\"]/\\&/g' -e 's/</\\u003c/g')"'",w=45000;function g(){location.replace(u);setTimeout(g,w);w=Math.min(w*2,360000)}g()</script>'
  fi
  _su_title=$(screen_word S0_1_screen_starting "This box is starting")
  # The seal of Statecraft in the same colour as the picture before it (seal-screen.py). The page has no file
  # address, so the small picture is inside the page.
  _su_seal=""
  _su_file="${STATECRAFT_SEAL_FILE:-/usr/local/lib/statecraft-kiosk/seal-small.png}"
  [ ! -r "$_su_file" ] || _su_seal='<img alt="" src="data:image/png;base64,'"$(base64 < "$_su_file" | tr -d '\n')"'">'
  html='<!doctype html><html lang="'"$(screen_words_are lang en)"'" dir="'"$(screen_words_are dir ltr)"'"><head><meta charset="utf-8"><title>'"$_su_title"'</title>
<style>html,body{height:100%;margin:0}body{display:flex;align-items:center;justify-content:center;background:#643264;color:#fff;font:1.6rem/1.5 system-ui,sans-serif;text-align:center}h1{font-size:2.6rem;margin:0 0 1rem}p{margin:.4rem 2rem;color:#eadfea}img{width:176px;height:176px;margin:0 0 1.5rem}</style>
</head><body><main>'"$_su_seal"'<h1>'"$_su_title"'</h1><p>'"$(screen_word S0_1_screen_opens "The screen opens by itself when the box is ready.")"'</p><p>'"$(screen_word S0_1_screen_wait "This can take some minutes after a power cut.")"'</p></main>'"$_su_go"'</body></html>'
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

# screen_keys: a browser that starts while the screen has no keyboard layout crashes, so it gets one first (screen-keys.py).
# The program says "ready" and holds the layout for two minutes in the background.
screen_keys() {
  _sk="${lib:+${lib%/*}/screen-keys.py}"
  [ -r "$_sk" ] || _sk="${here:-}/screen-keys.py"
  [ -r "$_sk" ] && command -v python3 >/dev/null 2>&1 || return 0
  _sk=$(python3 "$_sk" 120 2>/dev/null &)
  [ -z "$_sk" ] || screen_log "the screen had no keyboard layout: $_sk"
}

# screen_show starting|node URL: replace the browser with one on URL.
screen_show() {
  screen_stop_browser
  screen_keys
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

# screen_kills: how many programs of this account the kernel ended because the box had no memory left. Empty when the
# kernel does not tell. The browser stays when its page is ended, with a grey sad page that nobody closes (Discovery, 2026-12-31).
screen_kills() {
  sed -n 's/^oom_kill \([0-9]*\)$/\1/p' "${SCREEN_MEMORY_EVENTS:-/sys/fs/cgroup/user.slice/user-$(id -u).slice/memory.events}" 2>/dev/null
}

# screen_end: the cleanup of the caller, when it defined one.
screen_end() { if command -v screen_cleanup >/dev/null 2>&1; then screen_cleanup; fi; }

# screen_supervise CHECK_URL: the gate and the watch. It runs until the screen is stopped.
screen_supervise() {
  check="$1"
  ok=0; bad=0; delay=1; rounds=0; good=0; doubt=no; waited=0; kills=$(screen_kills)
  trap 'screen_stop_browser; screen_end; exit 0' TERM INT HUP
  while :; do
    # The real page must answer before the screen opens. While it is open, the small health page of the
    # node is asked: the real page cost a Raspberry Pi 3 more than a second of work at each look.
    case "$SCREEN_SHOWING:$check" in node:*/pair) code=$(screen_code "${check%/pair}/up") ;; *) code=$(screen_code "$check") ;; esac
    if screen_ready_code "$code"; then ok=$((ok + 1)); bad=0; else bad=$((bad + 1)); ok=0; fi
    # A box with much work answers late. That is no stop: the open page stays, with its music or its film.
    limit="$SCREEN_FAILED_CHECKS"
    [ "$code" != late ] || [ "$limit" -ge "$SCREEN_LATE_CHECKS" ] || limit="$SCREEN_LATE_CHECKS"
    if [ "$SCREEN_SHOWING" = node ] && [ "$good" -lt "$SCREEN_SETTLED_CHECKS" ]; then
      if [ "$bad" -gt 0 ]; then good=0; doubt=yes; else good=$((good + 1)); fi
      if [ "$doubt" = yes ] && [ "$ok" -gt 0 ]; then
        screen_log "the node failed right after the page opened; the page opens again"
        SCREEN_SHOWING=stale
      fi
    fi
    # The kernel ended a program of the screen for memory: the page can be gone, so it opens again.
    more=$(screen_kills)
    if [ "$more" != "$kills" ]; then
      kills="$more"
      if [ "$SCREEN_SHOWING" = node ]; then
        screen_log "the kernel ended a program of the screen because the memory was full; the page opens again"
        SCREEN_SHOWING=stale
      fi
    fi
    # A browser that closed or stopped is started again.
    if [ -n "$SCREEN_BPID" ] && ! kill -0 "$SCREEN_BPID" 2>/dev/null; then
      wait "$SCREEN_BPID" 2>/dev/null
      screen_log "the browser closed; it starts again"
      SCREEN_BPID=""; SCREEN_SHOWING=none
    fi
    if [ "$ok" -ge "$SCREEN_READY_CHECKS" ] && [ "$SCREEN_SHOWING" != node ]; then
      screen_target
      screen_log "the node answers ($code)"
      screen_show node "$(screen_starting_url "$SCREEN_URL")"
      good=0; doubt=no; waited=done
    elif { [ "$SCREEN_SHOWING" = none ] && [ "$ok" = 0 ]; } || { [ "$SCREEN_SHOWING" = stale ] && [ "$ok" = 0 ]; } || { [ "$SCREEN_SHOWING" = node ] && [ "$bad" -ge "$limit" ]; }; then
      [ "$SCREEN_SHOWING" = none ] || screen_log "the node stopped answering ($code)"
      screen_show starting "$(screen_starting_url)"
    fi
    rounds=$((rounds + 1))
    if [ -n "$SCREEN_ROUNDS" ] && [ "$rounds" -ge "$SCREEN_ROUNDS" ]; then
      screen_stop_browser
      screen_end
      return 0
    fi
    if [ "$SCREEN_SHOWING" = node ]; then
      # An open page is asked at every watch, also after a failed try, so a short stop does not close it.
      delay=1
      [ "$bad" = 0 ] || screen_log "the node at $check did not answer ($code), $bad of $limit; next try in $SCREEN_WATCH seconds"
      screen_pause "$SCREEN_WATCH"
    else
      # A first answer is confirmed at once; no answer waits longer each time, up to KIOSK_POLL_MAX_SECONDS.
      if [ "$ok" -gt 0 ]; then delay=1
      else screen_log "the node at $check does not answer yet ($code); next try in $delay seconds"; fi
      # waited: seconds on the first starting page; "done" = it was opened again, or a node page was open.
      if [ "$waited" != done ] && [ "$ok" = 0 ]; then
        waited=$((waited + delay))
        if [ "$waited" -gt "$SCREEN_FIRST_AGAIN" ]; then
          waited=done
          screen_log "the first starting page opens once more"
          screen_show starting "$(screen_starting_url)"
        fi
      fi
      screen_pause "$delay"
      delay=$((delay * 2)); [ "$delay" -le "$SCREEN_POLL_MAX" ] || delay="$SCREEN_POLL_MAX"
    fi
  done
}
