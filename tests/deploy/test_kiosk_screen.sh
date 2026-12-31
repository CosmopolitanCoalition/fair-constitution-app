#!/usr/bin/env bash
#
# test_kiosk_screen.sh - the start gate and the watch of a Statecraft screen (W-0549).
#
# Runs the REAL kiosk/screen-wait.sh, kiosk/kiosk.sh and scripts/install-kiosk-display.sh (with
# --stage) in temp folders. curl, the browser, sleep, pkill and stat are stubs on PATH. The curl stub
# answers with the HTTP codes of a list, one per call. The browser stub logs the address it gets and
# then waits until it is stopped. No display, no browser, no network and no system file is used.
#
#   (1) the wait gate     no answer, 502 and 503 keep the starting page; the node page opens only
#                         after two answers below 500 in a row; 302, 401 and 404 count as ready;
#                         the check does not check the certificate (-k); a node that is up opens
#                         with no starting page first.
#   (2) the starting page a data address with "This box is starting" in it, no file address.
#                         The node page opens through this page, which asks again when no answer comes.
#   (3) no give-up        60 tries with no answer: still waiting, never more than
#                         KIOSK_POLL_MAX_SECONDS between tries, no node page.
#   (4) the reload        the node stops answering three times in a row: starting page; it answers
#                         again: the node page opens again. One failed try alone changes nothing.
#                         After a failed try the next try waits KIOSK_WATCH_SECONDS, not 1 second.
#   (5) a closed browser  starts again by itself.
#   (6) kiosk.sh          the Sway window: same gate on the urls.conf address, --class of the name,
#                         TV mode trades the key for a sign-in link only after the gate.
#   (7) installer, no question  KIOSK_YES=1 with no settings file writes NODE_URL from the port of
#                         NGINX_HOST_PORT in .env and KIOSK_USER from the owner of the code folder;
#                         the start program and screen-wait.sh are written; the staged start
#                         program waits on <NODE_URL>/pair and then opens the pair page.
#   (8) installer, kept   a settings file that is there is used as it is.
#   (9) installer, asked  with no settings file and no KIOSK_YES it stops with a plain line.
#  (10) gate off          KIOSK_GATE=off and a name in gate-off: no check, the page opens at once.
#  (11) bad settings      0 and a word are not used; the default is used and said.
#  (12) one per name      a second kiosk.sh stops the first one and its browser (real waits).
#  (13) installer, every run  on a box (KIOSK_FS_ROOT, systemctl stub): the first run writes the
#                         files and starts the screen, then checks that it stays up; a second run
#                         changes nothing and starts nothing; a changed screen-wait.sh or start
#                         program is written again and the screen is started again; a screen that
#                         does not run is started; one that does not stay up is named with its journal;
#                         on tty1 (a process above the install, or a person signed in there) the screen
#                         is not started; a desktop login screen that is on or runs: not started, a
#                         restart of the box is asked.
#  (14) the desk driver port (W-0740)  KIOSK_DRIVE_PORT is empty in the example and no browser gets
#                         a debugging flag by default; a port number gives the port on 127.0.0.1
#                         only, for kiosk.sh (the name "statecraft" only) and for the start program
#                         of the installer; an address, a host name, a flag or a number out of range
#                         is refused, said in a log line, and the port stays off.
#  (15) camera            the browser of the node page gets the camera and microphone options: no
#                         question on the screen, sound with no press; an http address that is not
#                         this box is named as the one trusted address; localhost and https are not
#                         named; a second name gets none; an empty camera file and CAMERA=no turn it off.
#
#  (16) the stop          the service file has a stop command that signals the start program (the
#                         child of the full-screen session); with it a session that waits for the
#                         start program ends in seconds, and the browser is stopped. Found on
#                         Discovery (Raspberry Pi 3B+): each stop ran into the 90 second time-out.
#  (17) the lock rule (operator ruling 2026-12-23, desk-tool-on-locked-screen)  the rule "no developer
#                         tools" is off only while the desk tool port is set: port empty = value 2;
#                         a valid port = value 1 and every other rule the same; a port that is not
#                         valid, a removed port = value 2 again; the service runs the writer as root
#                         before each start of the screen; the writer reads only the settings file
#                         under /etc, never a file of the display account; LOCK_BROWSER=no removes
#                         the rules file with or without a port.
#
# Run from the repo:  bash tests/deploy/test_kiosk_screen.sh
#
export KIOSK_DRM_DIR=/nonexistent # the test does not depend on the screen of this computer
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
LIB="$REPO/kiosk/screen-wait.sh"
KIOSK="$REPO/kiosk/kiosk.sh"
INSTALL="$REPO/scripts/install-kiosk-display.sh"
for f in "$LIB" "$KIOSK" "$INSTALL"; do [[ -f "$f" ]] || { echo "FATAL: $f not found" >&2; exit 2; }; done

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }

# make_ws CODES...: a temp folder with the stubs. Each code is the answer of one curl call, in order;
# the last code repeats. 000 = no connection, late = the time-out.
make_ws() {
  local ws; ws="$(mktemp -d)"
  mkdir -p "$ws/bin"
  printf '%s\n' "$@" > "$ws/codes"
  echo 0 > "$ws/codes.pos"
  echo 0 > "$ws/args.n"
  : > "$ws/log"
  cat > "$ws/bin/curl" <<'STUB'
#!/usr/bin/env bash
url="${!#}"
if [[ "$*" == *kiosk/ticket* ]]; then
  echo "CURL-TICKET $url" >> "$STUB_DIR/log"
  printf '{"url":"http:\\/\\/localhost:8080\\/kiosk\\/enter?t=one-time"}'
  exit 0
fi
pos=$(cat "$STUB_DIR/codes.pos"); n=$(wc -l < "$STUB_DIR/codes")
line=$((pos + 1)); [[ $line -le $n ]] || line=$n
code=$(sed -n "${line}p" "$STUB_DIR/codes")
echo $((pos + 1)) > "$STUB_DIR/codes.pos"
echo "CURL $url $code" >> "$STUB_DIR/log"
echo "$*" > "$STUB_DIR/args"
printf '%s' "$code"
[[ "$code" != 000 ]] || exit 7
[[ "$code" != late ]] || exit 28
exit 0
STUB
  cat > "$ws/bin/chromium" <<'STUB'
#!/usr/bin/env bash
echo $$ > "$STUB_DIR/browser.pid"
# The node page opens through the starting page: the stub logs the node address that this page opens.
last="${!#}"; go=""
[[ "$last" != data:* ]] || go=$(printf '%s' "${last#*base64,}" | base64 -d 2>/dev/null | sed -n 's/.*<script>var u="\([^"]*\)".*/\1/p')
[[ -z "$go" ]] || printf '%s' "$last" > "$STUB_DIR/opening"
echo "BROWSER ${go:-$last} :: $*" >> "$STUB_DIR/log"
[[ "${STUB_BROWSER_EXIT:-0}" == 1 ]] && exit 0
exec tail -f /dev/null
STUB
  cat > "$ws/bin/sleep" <<'STUB'
#!/usr/bin/env bash
echo "SLEEP $1" >> "$STUB_DIR/log"
[[ -z "${STUB_SLEEP_REAL:-}" ]] || exec /usr/bin/env -i /bin/sleep "$STUB_SLEEP_REAL"
exit 0
STUB
  cat > "$ws/bin/pkill" <<'STUB'
#!/usr/bin/env bash
echo "PKILL $*" >> "$STUB_DIR/log"
exit 1
STUB
  cat > "$ws/bin/stat" <<'STUB'
#!/usr/bin/env bash
echo "${STUB_OWNER:-roomtester}"
STUB
  chmod +x "$ws/bin/"*
  echo "$ws"
}

# run_lib WS ROUNDS: the library with a minimal caller, like the start program of the installer.
run_lib() {
  local ws="$1" rounds="$2"
  cat > "$ws/caller.sh" <<EOF
here="$(dirname "$LIB")"
. "$LIB"
screen_target() { SCREEN_URL="http://node.test/pair?kind=tv"; }
screen_browser() { exec chromium --kiosk "\$1"; }
screen_supervise "http://node.test/pair"
EOF
  env PATH="$ws/bin:$PATH" STUB_DIR="$ws" KIOSK_ROUNDS="$rounds" sh "$ws/caller.sh" 2> "$ws/err"
}

# A run ends one try after the last page opens, so the browser stub has time to log its address.
# browsers WS: the addresses the browser got, one per line; the starting page is shown as STARTING.
browsers() { sed -n 's/^BROWSER \([^ ]*\) ::.*/\1/p' "$1/log" | sed 's/^data:text\/html.*/STARTING/'; }

echo "(1) the wait gate"
WS=$(make_ws 000 502 503 200 500 200 200)
run_lib "$WS" 8
assert_eq "starting page first, node page only after two answers in a row" "$(browsers "$WS" | tr '\n' ' ')" "STARTING http://node.test/pair?kind=tv "
opened_at=$(grep -n '^BROWSER http' "$WS/log" | head -1 | cut -d: -f1)
seventh=$(grep -n '^CURL .* 200$' "$WS/log" | sed -n 3p | cut -d: -f1)
[[ -n "$opened_at" && -n "$seventh" && "$opened_at" -gt "$seventh" ]] && pass "the node page opens after the second 200 in a row" || fail "the node page opened before two answers in a row"
assert_contains "the check asks the page address" "$WS/log" "CURL http://node.test/pair 000"
assert_contains "the wait is said in plain words" "$WS/err" "does not answer yet (502)"
assert_contains "the check does not check the certificate" "$WS/args" "-k"
WS=$(make_ws 302 302)
run_lib "$WS" 3
assert_eq "a redirect counts as ready" "$(browsers "$WS" | tail -1)" "http://node.test/pair?kind=tv"
WS=$(make_ws 401 404)
run_lib "$WS" 3
assert_eq "401 and 404 count as ready (the server runs)" "$(browsers "$WS" | tail -1)" "http://node.test/pair?kind=tv"
WS=$(make_ws 200)
run_lib "$WS" 3
assert_eq "a node that is up opens with no starting page first" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv "

echo "(2) the starting page"
WS=$(make_ws 000)
run_lib "$WS" 2
start_url=$(sed -n 's/^BROWSER \(data:[^ ]*\) ::.*/\1/p' "$WS/log" | head -1)
[[ "$start_url" == data:text/html* ]] && pass "the starting page is a data address" || fail "the starting page is not a data address: $start_url"
printf '%s' "${start_url#*base64,}" | base64 -d 2>/dev/null | grep -Fq "This box is starting" && pass "it says: This box is starting" || fail "the starting page text is missing"
assert_absent "no file address" "$WS/log" "file://"
STATECRAFT_SEAL_FILE="$REPO/kiosk/seal-small.png" sh -c '. "$1/kiosk/screen-wait.sh"; screen_starting_url http://node.test/' sh "$REPO" > "$WS/seal"
cut -d, -f2 "$WS/seal" | base64 -d 2>/dev/null | grep -Fq '<img alt="" src="data:image/png;base64,' && pass "the starting page shows the seal" || fail "the starting page has no seal"
[ "$(wc -c < "$WS/seal")" -lt 100000 ] && pass "the address of the page fits the browser start line" || fail "the address of the page is too long"

WS=$(make_ws 200)
run_lib "$WS" 3
page=$(cut -d, -f2 "$WS/opening" 2>/dev/null | base64 -d 2>/dev/null)
[[ "$page" == *"This box is starting"* ]] && pass "the node page opens through the starting page, so a slow answer never shows a white screen" || fail "the node page opens with nothing on the screen"
[[ "$page" == *'location.replace(u);setTimeout(g,w)'*'w=45000'* || "$page" == *'w=45000'*'location.replace(u);setTimeout(g,w)'* ]] && pass "it asks again when no answer came" || fail "it does not ask again"

echo "(3) no give-up"
WS=$(make_ws 000)
KIOSK_POLL_MAX_SECONDS=10 run_lib "$WS" 60
assert_eq "60 tries, still the starting page only" "$(browsers "$WS" | sort -u | tr '\n' ' ')" "STARTING "
assert_eq "the starting page opened, and once more after the busy first minute, not again" "$(browsers "$WS" | wc -l | tr -d ' ')" "2"
assert_eq "60 tries were made" "$(grep -c '^CURL ' "$WS/log")" "60"
maxwait=$(sed -n 's/^SLEEP //p' "$WS/log" | sort -n | tail -1)
assert_eq "the longest wait is KIOSK_POLL_MAX_SECONDS" "$maxwait" "10"

echo "(4) the reload"
WS=$(make_ws 200 200 200 200 000 200 200 000 000 000 000 200 200 200)
run_lib "$WS" 14
assert_eq "node, then starting after three failed tries, then node again" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv STARTING http://node.test/pair?kind=tv "
assert_contains "the stop is said in plain words" "$WS/err" "the node stopped answering (000)"
WS=$(make_ws 200 200 200 000 000 200 200 200 200)
run_lib "$WS" 9
assert_eq "a node that fails right after the page opened: the page opens again (it can be the 502 page)" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv http://node.test/pair?kind=tv "
assert_contains "that is said in plain words" "$WS/err" "the page opens again"
WS=$(make_ws 200 200 200 000 200 502 000 200 200 200)
run_lib "$WS" 10
assert_eq "and when it fails again the starting page comes first" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv STARTING http://node.test/pair?kind=tv "
WS=$(make_ws 200 200 200 200 000 200 200 200)
run_lib "$WS" 8
assert_eq "one failed try alone does not change the page" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv "
watch=$(grep -c '^SLEEP 15$' "$WS/log")
[[ "$watch" -ge 1 ]] && pass "an open node page is checked every KIOSK_WATCH_SECONDS (15)" || fail "no watch wait of 15 seconds"

WS=$(make_ws 200 200 200 200 late late late late late late 200)
run_lib "$WS" 11
assert_eq "answers that are only late do not close the open page" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv "
WS=$(make_ws 200 200 200 200 late)
run_lib "$WS" 25
assert_eq "twenty late answers in a row close it" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv STARTING "

echo "(4b) the keyboard layout before each start of the browser"
WS=$(make_ws 200 200 200)
printf '#!/usr/bin/env bash\necho "KEYS ${1##*/} $2" >> "$STUB_DIR/log"; echo ready\n' > "$WS/bin/python3"; chmod +x "$WS/bin/python3"
run_lib "$WS" 3
grep -q "KEYS screen-keys.py 120" "$WS/log" && [ "$(grep -nE '^KEYS' "$WS/log" | head -1 | cut -d: -f1)" -lt "$(grep -nE '^BROWSER' "$WS/log" | head -1 | cut -d: -f1)" ] && pass "the screen gets its keyboard layout before the browser starts" || fail "no keyboard layout before the browser"
python3 -c 'import ast,sys; ast.parse(open(sys.argv[1]).read())' "$REPO/kiosk/screen-keys.py" && pass "screen-keys.py is a sound program" || fail "screen-keys.py has a fault"

WS=$(make_ws 200 200 000 000 000)
run_lib "$WS" 6
assert_eq "after a failed try the next tries wait 15 seconds each" "$(sed -n 's/^SLEEP //p' "$WS/log" | head -4 | tr '\n' ' ')" "1 15 15 15 "
assert_eq "so the starting page comes back only after the third failed try" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv STARTING "

echo "(4c) the kernel ends the page because the memory is full"
WS=$(make_ws 200)
printf 'oom 0\noom_kill 0\n' > "$WS/events"
printf '#!/usr/bin/env bash\necho "SLEEP $1" >> "$STUB_DIR/log"; [ "$(grep -c "^SLEEP" "$STUB_DIR/log")" != 4 ] || printf "oom 0\\noom_kill 1\\n" > "$STUB_DIR/events"\n' > "$WS/bin/sleep"; chmod +x "$WS/bin/sleep"
SCREEN_MEMORY_EVENTS="$WS/events" run_lib "$WS" 9
assert_eq "the page opens again one time" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv http://node.test/pair?kind=tv "
assert_contains "it is said in plain words" "$WS/err" "because the memory was full"

echo "(5) a closed browser"
WS=$(make_ws 200)
STUB_BROWSER_EXIT=1 STUB_SLEEP_REAL=0.3 run_lib "$WS" 5
n=$(browsers "$WS" | grep -c '^http://node.test')
[[ "$n" -ge 2 ]] && pass "the node page opened again after the browser closed ($n times)" || fail "the browser did not start again ($n)"
assert_contains "it is said in plain words" "$WS/err" "the browser closed; it starts again"

echo "(6) kiosk.sh"
WS=$(make_ws 000 200 200)
mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
printf 'statecraft=http://localhost:8080/workspace\nreference=https://reference.test\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=4 sh "$KIOSK" statecraft 2> "$WS/err"
assert_eq "desktop mode: starting page, then the urls.conf address" "$(browsers "$WS" | tr '\n' ' ')" "STARTING http://localhost:8080/workspace "
assert_contains "the window class is the name" "$WS/log" "--class=statecraft"
assert_contains "the gate asks the urls.conf address" "$WS/log" "CURL http://localhost:8080/workspace 000"
[[ ! -e "$WS/run/statecraft-kiosk-statecraft.pid" ]] && pass "the pid file goes when the screen stops" || fail "the pid file stays after the screen stopped"
WS=$(make_ws 000 200 200)
mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
printf 'statecraft=http://localhost:8080/workspace\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
echo tv > "$WS/home/.config/statecraft-kiosk/mode"
echo test-device-key > "$WS/home/.config/statecraft-kiosk/kiosk_key"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=4 sh "$KIOSK" statecraft 2> "$WS/err"
assert_eq "TV mode: the sign-in link opens after the gate" "$(browsers "$WS" | tr '\n' ' ')" "STARTING http://localhost:8080/kiosk/enter?t=one-time "
ticket_at=$(grep -n '^CURL-TICKET' "$WS/log" | head -1 | cut -d: -f1)
second_ok=$(grep -n '^CURL .* 200$' "$WS/log" | sed -n 2p | cut -d: -f1)
[[ -n "$ticket_at" && -n "$second_ok" && "$ticket_at" -gt "$second_ok" ]] && pass "the one-time link is asked for only after the node answers" || fail "the link was asked for before the gate"
assert_contains "TV mode uses its own profile" "$WS/log" "profile-statecraft-tv"

echo "(7) installer, no question"
WS=$(make_ws 000 200 200)
APP="$WS/app"
mkdir -p "$APP/scripts" "$APP/kiosk"
cp "$INSTALL" "$APP/scripts/install-kiosk-display.sh"
mkdir -p "$APP/scripts/install"; cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$APP/scripts/install/"
cp "$REPO/scripts/kiosk-display.conf.example" "$APP/scripts/"
cp "$LIB" "$APP/kiosk/screen-wait.sh"; cp "$REPO/kiosk/browser-policy.sh" "$REPO/kiosk/pointer-corner.py" "$APP/kiosk/"
printf 'APP_KEY=x\nNGINX_HOST_PORT=127.0.0.1:8181\n' > "$APP/.env"
STAGE="$WS/stage"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_OWNER=roomtester KIOSK_YES=1 KIOSK_USER= sh "$APP/scripts/install-kiosk-display.sh" --stage "$STAGE" > "$WS/out" 2>&1
rc=$?
assert_eq "the staged install ends with 0" "$rc" "0"
CONF="$STAGE/etc/statecraft-kiosk/kiosk.conf"
assert_contains "NODE_URL from the port in .env" "$CONF" "NODE_URL=http://localhost:8181"
assert_contains "KIOSK_USER is the owner of the code folder" "$CONF" "KIOSK_USER=roomtester"
assert_contains "the values are reported" "$WS/out" "Settings written from this box: NODE_URL=http://localhost:8181, KIOSK_USER=roomtester"
[[ -f "$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" ]] && pass "screen-wait.sh is installed" || fail "screen-wait.sh is not installed"
LAUNCH="$STAGE/usr/local/bin/statecraft-kiosk-browser"
assert_absent "the start program has no fixed wait as the gate" "$LAUNCH" "/up"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" STATECRAFT_KIOSK_CONF="$CONF" \
  STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" KIOSK_ROUNDS=4 sh "$LAUNCH" 2> "$WS/err"
assert_contains "the start program waits on <NODE_URL>/pair" "$WS/log" "CURL http://localhost:8181/pair 000"
assert_eq "then opens the pair page" "$(browsers "$WS" | tail -1 | sed 's/?.*//')" "http://localhost:8181/pair"
# W-0741: the box code of the device service of this account goes into the pair address, when there is one.
assert_absent "with no device service the pair address carries no box code" "$WS/log" "box="
mkdir -p "$WS/home/.config/statecraft-device"
printf '%s\n' 0123456789abcdef0123456789abcdef > "$WS/home/.config/statecraft-device/box_code"
: > "$WS/log"; echo 0 > "$WS/codes.pos"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= STATECRAFT_KIOSK_CONF="$CONF" \
  STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" KIOSK_ROUNDS=4 sh "$LAUNCH" 2> "$WS/err"
assert_contains "with a device service the pair address carries the box code" "$WS/log" "kind=tv&screen=tv&box=0123456789abcdef0123456789abcdef"
printf 'not a code\n' > "$WS/home/.config/statecraft-device/box_code"
: > "$WS/log"; echo 0 > "$WS/codes.pos"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= STATECRAFT_KIOSK_CONF="$CONF" \
  STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" KIOSK_ROUNDS=4 sh "$LAUNCH" 2> "$WS/err"
assert_absent "a file that holds no box code adds nothing" "$WS/log" "box="
WS2=$(make_ws 200)
cp -r "$APP" "$WS2/app"; rm -f "$WS2/app/.env"
env PATH="$WS2/bin:$PATH" STUB_DIR="$WS2" STUB_OWNER=root SUDO_USER=statecraft KIOSK_YES=1 KIOSK_USER= sh "$WS2/app/scripts/install-kiosk-display.sh" --stage "$WS2/stage" > "$WS2/out" 2>&1
assert_contains "no .env: port 8080" "$WS2/stage/etc/statecraft-kiosk/kiosk.conf" "NODE_URL=http://localhost:8080"
assert_contains "a code folder of root: the account that ran sudo" "$WS2/stage/etc/statecraft-kiosk/kiosk.conf" "KIOSK_USER=statecraft"
WS3=$(make_ws 200)
cp -r "$APP" "$WS3/app"
env PATH="$WS3/bin:$PATH" STUB_DIR="$WS3" STUB_OWNER=roomtester KIOSK_USER= sh "$WS3/app/scripts/install-kiosk-display.sh" --stage "$WS3/stage" --yes > "$WS3/out" 2>&1
assert_contains "--yes is the same switch" "$WS3/stage/etc/statecraft-kiosk/kiosk.conf" "NODE_URL=http://localhost:8181"

echo "(8) installer, kept"
mkdir -p "$WS3/stage2/etc/statecraft-kiosk"
printf 'NODE_URL=http://192.0.2.10:8080\nKIOSK_USER=anna\n' > "$WS3/stage2/etc/statecraft-kiosk/kiosk.conf"
env PATH="$WS3/bin:$PATH" STUB_DIR="$WS3" KIOSK_YES=1 KIOSK_USER= sh "$WS3/app/scripts/install-kiosk-display.sh" --stage "$WS3/stage2" > "$WS3/out2" 2>&1
assert_contains "the settings file is kept" "$WS3/stage2/etc/statecraft-kiosk/kiosk.conf" "NODE_URL=http://192.0.2.10:8080"
assert_absent "nothing is written over it" "$WS3/out2" "Settings written from this box"

echo "(9) installer, asked"
WS4=$(make_ws 200)
cp -r "$APP" "$WS4/app"
env PATH="$WS4/bin:$PATH" STUB_DIR="$WS4" KIOSK_YES= KIOSK_USER= sh "$WS4/app/scripts/install-kiosk-display.sh" --stage "$WS4/stage" > "$WS4/out" 2>&1
rc=$?
[[ "$rc" != 0 ]] && pass "with no settings file and no KIOSK_YES it stops" || fail "it did not stop"
assert_contains "the line names the switch" "$WS4/out" "Or run it with KIOSK_YES=1"

echo "(10) gate off"
WS=$(make_ws 000)
KIOSK_GATE=off run_lib "$WS" 60
assert_eq "KIOSK_GATE=off: the page opens at once" "$(browsers "$WS" | tr '\n' ' ')" "http://node.test/pair?kind=tv "
assert_absent "KIOSK_GATE=off: no check is made" "$WS/log" "CURL "
WS=$(make_ws 000)
mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
printf 'statecraft=http://localhost:8080/workspace\nreference=https://reference.test\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
printf 'reference\r\n' > "$WS/home/.config/statecraft-kiosk/gate-off"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=60 sh "$KIOSK" reference 2> "$WS/err"
assert_eq "a name in gate-off opens at once" "$(browsers "$WS" | tr '\n' ' ')" "https://reference.test "
WS=$(make_ws 000)
mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
printf 'statecraft=http://localhost:8080/workspace\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
printf 'reference\n' > "$WS/home/.config/statecraft-kiosk/gate-off"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=2 sh "$KIOSK" statecraft 2> "$WS/err"
assert_eq "a name not in gate-off keeps the gate" "$(browsers "$WS" | tr '\n' ' ')" "STARTING "

echo "(11) bad settings"
WS=$(make_ws 000)
KIOSK_POLL_MAX_SECONDS=0 run_lib "$WS" 8
assert_eq "KIOSK_POLL_MAX_SECONDS=0 is not used: the waits grow to 10" "$(sed -n 's/^SLEEP //p' "$WS/log" | sort -n | tail -1)" "10"
assert_contains "it is said" "$WS/err" "KIOSK_POLL_MAX_SECONDS=0 is not a whole number of 1 or more; 10 is used"
WS=$(make_ws 000 200 200)
KIOSK_WATCH_SECONDS=ten run_lib "$WS" 4
rc=$?
assert_eq "a word does not stop the screen" "$rc" "0"
assert_eq "and the node page opens" "$(browsers "$WS" | tail -1)" "http://node.test/pair?kind=tv"

echo "(12) one per name"
WS=$(make_ws 200)
mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
printf 'statecraft=http://localhost:8080/workspace\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_SLEEP_REAL=0.2 HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" sh "$KIOSK" statecraft 2> "$WS/err1" &
first=$!
for _ in $(seq 1 50); do grep -q '^BROWSER http' "$WS/log" 2>/dev/null && break; /bin/sleep 0.1; done
pidfile_pid=$(cat "$WS/run/statecraft-kiosk-statecraft.pid" 2>/dev/null)
assert_eq "the first screen wrote its pid" "$pidfile_pid" "$first"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_SLEEP_REAL=0.2 HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=3 sh "$KIOSK" statecraft 2> "$WS/err2"
gone=1; kill -0 "$first" 2>/dev/null && gone=0
assert_eq "the second kiosk.sh stopped the first one" "$gone" "1"
assert_contains "the first one stopped its browser" "$WS/err1" "shows the node page"
assert_eq "the second one opened its own browser" "$(browsers "$WS" | grep -c '^http')" "2"
kill "$first" 2>/dev/null; wait "$first" 2>/dev/null
echo "OTHER-PROGRAM" > /dev/null
/bin/sleep 30 & other=$!
echo "$other" > "$WS/run/statecraft-kiosk-statecraft.pid"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=2 sh "$KIOSK" statecraft 2> "$WS/err3"
alive=0; kill -0 "$other" 2>/dev/null && alive=1
assert_eq "a pid that is not a kiosk.sh of this name is not stopped" "$alive" "1"
kill "$other" 2>/dev/null; wait "$other" 2>/dev/null

echo "(13) installer, every run"
WS=$(make_ws 200)
APP="$WS/app"
mkdir -p "$APP/scripts/install" "$APP/kiosk" "$WS/fs" "$WS/state" "$WS/khome"
cp "$INSTALL" "$APP/scripts/install-kiosk-display.sh"
mkdir -p "$APP/scripts/install"; cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$APP/scripts/install/"
cp "$REPO/scripts/kiosk-display.conf.example" "$APP/scripts/"
cp "$REPO/scripts/install/setup_text.env" "$APP/scripts/install/"
cp "$LIB" "$APP/kiosk/screen-wait.sh"; cp "$REPO/kiosk/browser-policy.sh" "$REPO/kiosk/pointer-corner.py" "$APP/kiosk/"
printf 'APP_KEY=x\nNGINX_HOST_PORT=8080\n' > "$APP/.env"
cat > "$WS/bin/id" <<'STUB'
#!/usr/bin/env bash
case "$1" in
  -u) [[ -z "${2:-}" ]] && { echo 0; exit 0; }; [[ -e "$STUB_DIR/state/user" ]] && { echo 1001; exit 0; }; exit 1;;
  -nG) cat "$STUB_DIR/state/groups" 2>/dev/null | tr '\n' ' '; echo;;
esac
STUB
cat > "$WS/bin/getent" <<'STUB'
#!/usr/bin/env bash
case "$1 $2" in
  "passwd roomtester") [[ -e "$STUB_DIR/state/user" ]] && { echo "roomtester:x:1001:1001::$STUB_DIR/khome:/bin/bash"; exit 0; }; exit 2;;
  "group video"|"group audio") echo "$2:x:44:"; exit 0;;
esac
exit 2
STUB
cat > "$WS/bin/useradd" <<'STUB'
#!/usr/bin/env bash
echo "USERADD $*" >> "$STUB_DIR/log"; touch "$STUB_DIR/state/user"
STUB
cat > "$WS/bin/usermod" <<'STUB'
#!/usr/bin/env bash
echo "USERMOD $*" >> "$STUB_DIR/log"; [[ "$1" == -aG ]] && echo "$2" >> "$STUB_DIR/state/groups"; exit 0
STUB
printf '#!/usr/bin/env bash\nexit 0\n' > "$WS/bin/passwd"
printf '#!/usr/bin/env bash\nexec tail -f /dev/null\n' > "$WS/bin/cage"
cat > "$WS/bin/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "SYSTEMCTL $*" >> "$STUB_DIR/log"
st="$STUB_DIR/state"
case "$*" in
  "is-active --quiet statecraft-kiosk.service") [[ -e "$st/active" ]];;
  "is-enabled --quiet statecraft-kiosk.service") [[ -e "$st/enabled" ]];;
  "is-active --quiet display-manager.service") [[ -e "$st/dm_active" ]];;
  "is-enabled display-manager.service") [[ -e "$st/dm_enabled" ]] || exit 3;;
  "disable display-manager.service") rm -f "$st/dm_enabled";;
  "enable statecraft-kiosk.service") touch "$st/enabled";;
  "get-default") cat "$st/default" 2>/dev/null || echo multi-user.target;;
  "set-default graphical.target") echo graphical.target > "$st/default";;
  "start statecraft-kiosk.service"|"restart statecraft-kiosk.service")
    if [[ -e "$st/broken" ]]; then rm -f "$st/active"; n=$(cat "$st/restarts" 2>/dev/null || echo 0); echo $((n + 1)) > "$st/restarts"
    else touch "$st/active"; fi;;
  "show -p NRestarts --value statecraft-kiosk.service") cat "$st/restarts" 2>/dev/null || echo 0;;
  "show -p StartLimitIntervalUSec --value statecraft-kiosk.service") echo 10s;;
esac
STUB
cat > "$WS/bin/journalctl" <<'STUB'
#!/usr/bin/env bash
echo "JOURNALCTL $*" >> "$STUB_DIR/log"
echo "2026-12-17T06:00:00+0000 box cage[1]: test line: failed to open the display"
STUB
cat > "$WS/bin/who" <<'STUB'
#!/usr/bin/env bash
cat "$STUB_DIR/state/who" 2>/dev/null; exit 0
STUB
chmod +x "$WS/bin/"*
# A /proc of its own: the reading program (self) has no terminal and its parent is PID 1.
mkdir -p "$WS/proc/self"
echo "4242 (cat) R 1 4242 4242 0 -1 4194304" > "$WS/proc/self/stat"
run_install() {
  : > "$WS/log"
  env PATH="$WS/bin:$PATH" STUB_DIR="$WS" KIOSK_FS_ROOT="$WS/fs" KIOSK_PROC_ROOT="$WS/proc" KIOSK_YES=1 KIOSK_USER=roomtester "$@" \
    sh "$APP/scripts/install-kiosk-display.sh" > "$WS/out" 2>&1
}
fs_sums() { ( cd "$WS/fs" && find . -type f | sort | while read -r f; do printf '%s %s\n' "$(cksum < "$f")" "$f"; done ); }
run_install; rc=$?
assert_eq "the first run ends with 0" "$rc" "0"
[[ -f "$WS/fs/usr/local/lib/statecraft-kiosk/screen-wait.sh" && -f "$WS/fs/usr/local/bin/statecraft-kiosk-browser" ]] && pass "the start program and screen-wait.sh are installed" || fail "the start program or screen-wait.sh is absent"
assert_contains "the unit is read again"            "$WS/log" "SYSTEMCTL daemon-reload"
assert_contains "the screen is turned on"           "$WS/log" "SYSTEMCTL enable statecraft-kiosk.service"
assert_contains "the screen is started (Voyager: installed and not started)" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
assert_contains "it is said"                        "$WS/out" "The screen did not run. It is started now."
assert_contains "the stay-up check waits the start window" "$WS/out" "Checking that the screen stays up (10 seconds)..."
assert_eq "the wait is ten waits of one second" "$(grep -c '^SLEEP 1$' "$WS/log")" "10"
assert_contains "the screen runs"                   "$WS/out" "The screen runs."
before="$(fs_sums)"
run_install; rc=$?
assert_eq "the second run ends with 0" "$rc" "0"
assert_eq "no file changed" "$(fs_sums)" "$before"
assert_contains "it says nothing changed"           "$WS/out" "The screen files did not change."
assert_absent   "no daemon-reload"                  "$WS/log" "daemon-reload"
assert_absent   "no enable"                         "$WS/log" "SYSTEMCTL enable"
assert_absent   "no start"                          "$WS/log" "SYSTEMCTL start"
assert_absent   "a screen that is fine is not started again" "$WS/log" "SYSTEMCTL restart"
assert_absent   "no group is added again"           "$WS/log" "USERMOD"
assert_absent   "no stay-up wait"                   "$WS/log" "SLEEP"
assert_contains "it says the screen runs"           "$WS/out" "The screen runs. It is not started again."
echo "# a new line" >> "$APP/kiosk/screen-wait.sh"
run_install; rc=$?
assert_contains "a changed screen-wait.sh is installed again" "$WS/fs/usr/local/lib/statecraft-kiosk/screen-wait.sh" "# a new line"
assert_contains "the change is named"               "$WS/out" "/usr/local/lib/statecraft-kiosk/screen-wait.sh"
assert_contains "the screen is started again"       "$WS/log" "SYSTEMCTL restart statecraft-kiosk.service"
assert_contains "it is said"                        "$WS/out" "A screen file changed, so the screen is started again."
assert_absent   "the unit did not change: no daemon-reload" "$WS/log" "daemon-reload"
echo "# changed by hand" >> "$WS/fs/usr/local/bin/statecraft-kiosk-browser"
run_install
assert_absent   "a start program changed by hand is written again" "$WS/fs/usr/local/bin/statecraft-kiosk-browser" "# changed by hand"
assert_contains "and the screen is started again"   "$WS/log" "SYSTEMCTL restart statecraft-kiosk.service"
rm -f "$WS/state/active"
run_install
assert_contains "a screen that does not run is started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
assert_absent   "with no file changed"              "$WS/out" "Changed:"
rm -f "$WS/state/active"; touch "$WS/state/broken"
run_install; rc=$?
assert_eq "a screen that does not stay up: exit 1" "$rc" "1"
assert_contains "it is named"                       "$WS/out" "The screen does not stay up. The last lines of its journal:"
assert_contains "with the last lines of its journal" "$WS/out" "test line: failed to open the display"
assert_contains "and how to read more"              "$WS/out" "journalctl -u statecraft-kiosk -n 50"
rm -f "$WS/state/broken" "$WS/state/restarts"
# The install runs on tty1: a process above it has tty_nr 1025 (major 4, minor 1). The name has a space and a ")".
rm -f "$WS/state/active"
echo "4242 (cat) R 777 4242 4242 0 -1 4194304" > "$WS/proc/self/stat"
mkdir -p "$WS/proc/777"; echo "777 (sudo (x) y) S 1 777 777 1025 777 4194560" > "$WS/proc/777/stat"
run_install; rc=$?
assert_eq "on tty1: exit 0" "$rc" "0"
assert_absent   "on tty1: the screen is not started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
assert_contains "on tty1: it is said"               "$WS/out" "This install runs on the first screen (tty1), or a person is signed in there."
assert_contains "on tty1: and how to start it"      "$WS/out" "run from another session: sudo systemctl start statecraft-kiosk"
assert_contains "on tty1: the screen is still turned on for the next start" "$WS/log" "SYSTEMCTL is-enabled --quiet statecraft-kiosk.service"
echo "4242 (cat) R 1 4242 4242 0 -1 4194304" > "$WS/proc/self/stat"
# A person is signed in on tty1, and this install runs over SSH.
echo "anna     tty1         2026-12-17 06:00" > "$WS/state/who"
run_install
assert_absent   "a person on tty1: the screen is not started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
assert_contains "a person on tty1: it is said"      "$WS/out" "The screen is not started now, so that session stays open."
echo "anna     pts/0        2026-12-17 06:00 (192.0.2.5)" > "$WS/state/who"
run_install
assert_contains "a person on pts/0 only: the screen is started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
rm -f "$WS/state/who"
# A desktop login screen is turned on: the screen is not started, and a restart of the box is asked.
rm -f "$WS/state/active"; touch "$WS/state/dm_enabled"
run_install; rc=$?
assert_eq "a desktop login screen: exit 1 (a step is left)" "$rc" "1"
assert_absent   "a desktop login screen: the screen is not started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
assert_contains "it says the login screen can take the screen" "$WS/out" "This box has a desktop login screen. It can take the screen from the Statecraft display."
assert_contains "it asks for a restart of the box"  "$WS/out" "Restart the box to start the screen."
# REPLACE_DISPLAY_MANAGER=yes with a login screen that runs now: it is turned off, and the box restarts first.
sed -i 's/^REPLACE_DISPLAY_MANAGER=.*//' "$WS/fs/etc/statecraft-kiosk/kiosk.conf"
echo "REPLACE_DISPLAY_MANAGER=yes" >> "$WS/fs/etc/statecraft-kiosk/kiosk.conf"
touch "$WS/state/dm_active"
run_install; rc=$?
assert_eq "login screen turned off: exit 0" "$rc" "0"
assert_contains "the login screen is turned off"   "$WS/log" "SYSTEMCTL disable display-manager.service"
assert_absent   "one that runs now: the screen is not started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"
assert_contains "it asks for a restart of the box"  "$WS/out" "Restart the box to start the screen."
rm -f "$WS/state/dm_active"
run_install
assert_contains "after the restart (no login screen runs): the screen is started" "$WS/log" "SYSTEMCTL start statecraft-kiosk.service"

echo "(14) the desk driver port"
assert_contains "the example has the setting, empty" "$REPO/scripts/kiosk-display.conf.example" "KIOSK_DRIVE_PORT="
assert_eq "empty in the example = off by default" "$(sed -n 's/^KIOSK_DRIVE_PORT=//p' "$REPO/scripts/kiosk-display.conf.example")" ""
assert_contains "the reason is written beside the setting" "$REPO/scripts/kiosk-display.conf.example" "through an SSH tunnel, by a person who already has the account"
# No script in the display folder and no installer line names another listen address.
for f in "$KIOSK" "$LIB" "$INSTALL"; do
  n=$(grep -c -- '--remote-debugging-address=' "$f"); m=$(grep -c -- '--remote-debugging-address=127\.0\.0\.1' "$f")
  assert_eq "$(basename "$f"): every debugging address is 127.0.0.1" "$n" "$m"
  assert_absent "$(basename "$f"): no flag that opens the port to other origins" "$f" "remote-allow-origins"
done
assert_eq "the address is written in one place only" "$(cat "$KIOSK" "$INSTALL" | grep -c -- '--remote-debugging-address=')" "0"
# drive_run VALUE [name] [where]: kiosk.sh with the setting; where = env (default), user (the file in ~/.config) .
drive_run() {
  WS=$(make_ws 200)
  mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
  printf 'statecraft=http://localhost:8080/workspace\nreference=https://reference.test\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
  local envport="$1"
  if [[ "${3:-env}" == user ]]; then printf 'KIOSK_DRIVE_PORT=%s\r\n' "$1" > "$WS/home/.config/statecraft-kiosk/kiosk.conf"; envport=""; fi
  env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=3 KIOSK_DRIVE_PORT="$envport" sh "$KIOSK" "${2:-statecraft}" 2> "$WS/err"
}
drive_run ""
assert_absent "kiosk.sh, nothing set: no debugging flag" "$WS/log" "remote-debugging"
assert_contains "kiosk.sh keeps its own profile folder (the port needs one)" "$WS/log" "--user-data-dir=$WS/home/.config/statecraft-kiosk/profile-statecraft"
drive_run 9222
assert_contains "kiosk.sh, a port: the address is 127.0.0.1" "$WS/log" "--remote-debugging-address=127.0.0.1 --remote-debugging-port=9222 "
assert_eq "one address flag for each browser start" "$(grep -c '^BROWSER' "$WS/log")" "$(grep -c -- '--remote-debugging-address=127\.0\.0\.1 ' "$WS/log")"
drive_run 9333 statecraft user
assert_contains "kiosk.sh reads the setting from its settings file" "$WS/log" "--remote-debugging-address=127.0.0.1 --remote-debugging-port=9333 "
drive_run 9222 reference
assert_absent "the second window gets no port" "$WS/log" "remote-debugging"
for bad in "0.0.0.0" "0.0.0.0:9222" "192.0.2.7:9222" "9222 --remote-debugging-address=0.0.0.0" "--remote-debugging-address=0.0.0.0" "box.example.org" "9222;id" "80" "70000" "99999999999999999999" "-1" "9222.5"; do
  drive_run "$bad"
  assert_absent "refused: '$bad' gives no debugging flag" "$WS/log" "remote-debugging"
  assert_absent "refused: '$bad' puts no other address on the command line" "$WS/log" "0.0.0.0"
  assert_contains "refused: '$bad' is said" "$WS/err" "KIOSK_DRIVE_PORT is not a whole number from 1024 to 65535; the desk driver port stays off"
  [[ "$(grep -c '^BROWSER http://localhost:8080/workspace ' "$WS/log")" -ge 1 ]] && pass "refused: '$bad' still opens the page" || fail "refused: '$bad' the page did not open"
done
drive_run "0.0.0.0:9222" statecraft user
assert_absent "refused from the settings file too" "$WS/log" "remote-debugging"
# The start program of the installer reads the same setting from /etc/statecraft-kiosk/kiosk.conf.
WS=$(make_ws 200)
APP="$WS/app"; mkdir -p "$APP/scripts" "$APP/kiosk"
cp "$INSTALL" "$APP/scripts/"; mkdir -p "$APP/scripts/install"; cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$APP/scripts/install/"; cp "$REPO/scripts/kiosk-display.conf.example" "$APP/scripts/"; cp "$LIB" "$APP/kiosk/"; cp "$REPO/kiosk/browser-policy.sh" "$REPO/kiosk/pointer-corner.py" "$APP/kiosk/"
STAGE="$WS/stage"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_OWNER=roomtester KIOSK_YES=1 KIOSK_USER= KIOSK_NODE_URL=http://localhost:8181 sh "$APP/scripts/install-kiosk-display.sh" --stage "$STAGE" > "$WS/out" 2>&1
CONF="$STAGE/etc/statecraft-kiosk/kiosk.conf"; LAUNCH="$STAGE/usr/local/bin/statecraft-kiosk-browser"
[[ -f "$LAUNCH" ]] && pass "the start program is staged" || fail "no staged start program (see $WS/out)"
launch_run() {
  : > "$WS/log"; echo 0 > "$WS/codes.pos"
  env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" STATECRAFT_KIOSK_CONF="$CONF" \
    STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" KIOSK_ROUNDS=3 sh "$LAUNCH" 2> "$WS/err"
}
assert_eq "the written settings file keeps the port off" "$(sed -n 's/^KIOSK_DRIVE_PORT=//p' "$CONF")" ""
launch_run
assert_absent "start program, nothing set: no debugging flag" "$WS/log" "remote-debugging"
assert_contains "the start program has its own profile folder" "$WS/log" "--user-data-dir=$WS/home/.local/share/statecraft-kiosk/profile"
echo "KIOSK_DRIVE_PORT=9222" >> "$CONF"
launch_run
assert_contains "start program, a port: the address is 127.0.0.1" "$WS/log" "--remote-debugging-address=127.0.0.1 --remote-debugging-port=9222 "
echo "KIOSK_DRIVE_PORT=0.0.0.0:9222" >> "$CONF"
launch_run
assert_absent "start program: an address is refused" "$WS/log" "remote-debugging"
assert_contains "start program: it is said" "$WS/err" "the desk driver port stays off"
echo "(15) camera and microphone of the box"
kiosk_run() { # kiosk_run NAME URLS-LINE [camera-file-content|-]
  WS=$(make_ws 200 200)
  mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/run"
  printf '%s\n' "$2" | tr ' ' '\n' > "$WS/home/.config/statecraft-kiosk/urls.conf"
  [[ "${3:--}" == "-" ]] || printf '%s' "${3#EMPTY}" > "$WS/home/.config/statecraft-kiosk/camera"
  env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=3 sh "$KIOSK" "$1" 2> "$WS/err"
}
kiosk_run statecraft "statecraft=http://localhost:8080/workspace"
assert_contains "the node page gets the camera with no question" "$WS/log" "--use-fake-ui-for-media-stream"
assert_contains "the sound of a call plays with no press" "$WS/log" "--autoplay-policy=no-user-gesture-required"
assert_absent "localhost is not named as a trusted address" "$WS/log" "--unsafely-treat-insecure-origin-as-secure"
kiosk_run statecraft "statecraft=http://192.168.1.20:8080/workspace?x=1"
assert_contains "an http home-network address is named, with no path" "$WS/log" "--unsafely-treat-insecure-origin-as-secure=http://192.168.1.20:8080 "
kiosk_run statecraft "statecraft=https://node.example.org/workspace"
assert_contains "an https address gets the camera" "$WS/log" "--use-fake-ui-for-media-stream"
assert_absent "an https address is not named as a trusted address" "$WS/log" "--unsafely-treat-insecure-origin-as-secure"
kiosk_run reference "statecraft=http://localhost:8080/workspace reference=http://192.168.1.30/page"
assert_contains "the second name opens its page" "$WS/log" "BROWSER http://192.168.1.30/page"
assert_absent "the second name gets no camera" "$WS/log" "--use-fake-ui-for-media-stream"
assert_absent "the second name is not a trusted address" "$WS/log" "--unsafely-treat-insecure-origin-as-secure"
kiosk_run reference "reference=http://192.168.1.30/page" "reference"
assert_contains "a name in the camera file gets the camera" "$WS/log" "--unsafely-treat-insecure-origin-as-secure=http://192.168.1.30 "
kiosk_run statecraft "statecraft=http://localhost:8080/workspace" "EMPTY"
assert_absent "an empty camera file turns the camera off" "$WS/log" "--use-fake-ui-for-media-stream"
# W-0545: the screen share of a call needs no chooser. The portal setting is written once and a file a person made stays.
kiosk_run statecraft "statecraft=http://localhost:8080/workspace"
PORTAL="$WS/home/.config/xdg-desktop-portal-wlr/config"
assert_contains "the portal gives the screen with no chooser" "$PORTAL" "chooser_type=none"
assert_contains "the portal setting is in the screencast part" "$PORTAL" "[screencast]"
WS=$(make_ws 200 200)
mkdir -p "$WS/home/.config/statecraft-kiosk" "$WS/home/.config/xdg-desktop-portal-wlr" "$WS/run"
echo "statecraft=http://localhost:8080/workspace" > "$WS/home/.config/statecraft-kiosk/urls.conf"
printf '[screencast]\noutput_name=HDMI-A-1\n' > "$WS/home/.config/xdg-desktop-portal-wlr/config"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" XDG_CONFIG_HOME= XDG_RUNTIME_DIR="$WS/run" KIOSK_ROUNDS=3 sh "$KIOSK" statecraft 2> "$WS/err"
assert_contains "a portal file a person made stays" "$WS/home/.config/xdg-desktop-portal-wlr/config" "output_name=HDMI-A-1"
assert_absent "a portal file a person made is not changed" "$WS/home/.config/xdg-desktop-portal-wlr/config" "chooser_type"
kiosk_run statecraft "statecraft=http://localhost:8080/workspace" "EMPTY"
[[ ! -e "$WS/home/.config/xdg-desktop-portal-wlr/config" ]] && pass "no camera: no portal setting is written" || fail "no camera: no portal setting is written"
for p in xdg-desktop-portal xdg-desktop-portal-wlr pipewire wireplumber; do
  assert_contains "the stick carries $p" "$REPO/scripts/install/usb/packages.list" "$p"
done
assert_contains "the display install names the screen share programs" "$INSTALL" "xdg-desktop-portal xdg-desktop-portal-wlr pipewire wireplumber"
# The start program of a box with no desktop reads the same function and the setting CAMERA.
WS=$(make_ws 200 200)
APP="$WS/app"; mkdir -p "$APP/scripts" "$APP/kiosk"
cp "$INSTALL" "$APP/scripts/install-kiosk-display.sh"; mkdir -p "$APP/scripts/install"; cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$APP/scripts/install/"; cp "$REPO/scripts/kiosk-display.conf.example" "$APP/scripts/"; cp "$LIB" "$APP/kiosk/screen-wait.sh"; cp "$REPO/kiosk/browser-policy.sh" "$REPO/kiosk/pointer-corner.py" "$APP/kiosk/"
printf 'APP_KEY=x\nNGINX_HOST_PORT=127.0.0.1:8181\n' > "$APP/.env"
STAGE="$WS/stage"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_OWNER=roomtester KIOSK_YES=1 KIOSK_USER= sh "$APP/scripts/install-kiosk-display.sh" --stage "$STAGE" > "$WS/out" 2>&1
LAUNCH="$STAGE/usr/local/bin/statecraft-kiosk-browser"
CONF="$STAGE/etc/statecraft-kiosk/kiosk.conf"
sed -i 's#^NODE_URL=.*#NODE_URL=http://192.168.1.20:8181#' "$CONF"
: > "$WS/log"; echo 0 > "$WS/codes.pos"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" STATECRAFT_KIOSK_CONF="$CONF" STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" KIOSK_ROUNDS=3 sh "$LAUNCH" 2> "$WS/err"
assert_contains "the start program gives the pair page the camera" "$WS/log" "--use-fake-ui-for-media-stream"
assert_contains "the start program names the http node address" "$WS/log" "--unsafely-treat-insecure-origin-as-secure=http://192.168.1.20:8181 "
echo "CAMERA=no" >> "$CONF"
: > "$WS/log"; echo 0 > "$WS/codes.pos"
env PATH="$WS/bin:$PATH" STUB_DIR="$WS" HOME="$WS/home" STATECRAFT_KIOSK_CONF="$CONF" STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" KIOSK_ROUNDS=3 sh "$LAUNCH" 2> "$WS/err"
assert_contains "CAMERA=no: the page still opens" "$WS/log" "BROWSER http://192.168.1.20:8181/pair"
assert_absent "CAMERA=no: no camera option" "$WS/log" "--use-fake-ui-for-media-stream"
assert_contains "CAMERA=no: music asked for by voice still plays with no press" "$WS/log" "--autoplay-policy=no-user-gesture-required"

echo "(16) the stop of the screen"
UNITF="$STAGE/etc/systemd/system/statecraft-kiosk.service"
assert_contains "the service file has a stop command for the start program" "$UNITF" 'ExecStop=-/usr/bin/pkill -TERM -P $MAINPID'
exec_line=$(grep -n '^ExecStart=' "$UNITF" | cut -d: -f1); stop_line=$(grep -n '^ExecStop=' "$UNITF" | cut -d: -f1)
[[ -n "$stop_line" && "$stop_line" -gt "$exec_line" ]] && pass "the stop command is in the service part" || fail "the stop command is in the service part"
if [[ -x /usr/bin/pkill ]]; then
  # A stand-in for the full-screen session: it starts the start program and waits for it, as cage does.
  : > "$WS/log"; echo 0 > "$WS/codes.pos"; rm -f "$WS/browser.pid"
  env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_SLEEP_REAL=0.2 HOME="$WS/home" STATECRAFT_KIOSK_CONF="$CONF" \
    STATECRAFT_KIOSK_LIB="$STAGE/usr/local/lib/statecraft-kiosk/screen-wait.sh" \
    bash -c 'sh "$0" 2> "$1/err16" & wait $!' "$LAUNCH" "$WS" &
  session=$!
  for _ in $(seq 1 100); do grep -q '^BROWSER http' "$WS/log" 2>/dev/null && break; /bin/sleep 0.1; done
  assert_contains "the start program opened the page" "$WS/log" "BROWSER http"
  browser_pid=$(cat "$WS/browser.pid" 2>/dev/null)
  running=0; [[ -n "$browser_pid" ]] && kill -0 "$browser_pid" 2>/dev/null && running=1
  assert_eq "the browser runs before the stop command" "$running" "1"
  # The stop command of the service file, with the number of the session in place of $MAINPID.
  stop_cmd=$(sed -n 's/^ExecStop=-//p' "$UNITF")
  MAINPID=$session; eval "$stop_cmd"
  gone=0; for _ in $(seq 1 100); do kill -0 "$session" 2>/dev/null || { gone=1; break; }; /bin/sleep 0.1; done
  assert_eq "the session ends within 10 seconds of the stop command" "$gone" "1"
  alive=0; kill -0 "$browser_pid" 2>/dev/null && alive=1
  assert_eq "the browser was stopped" "$alive" "0"
  # When the stop command failed, nothing of this case stays behind.
  /usr/bin/pkill -TERM -P "$session" 2>/dev/null
  kill "$session" "$browser_pid" 2>/dev/null; wait "$session" 2>/dev/null
else
  echo "  (no /usr/bin/pkill on this machine: the stop command is checked as text only)"
fi

echo "(17) the lock rule follows the desk tool port"
WS=$(make_ws 200 200)
APP="$WS/app"; mkdir -p "$APP/scripts" "$APP/kiosk"
cp "$INSTALL" "$APP/scripts/install-kiosk-display.sh"; mkdir -p "$APP/scripts/install"; cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$APP/scripts/install/"; cp "$REPO/scripts/kiosk-display.conf.example" "$APP/scripts/"; cp "$LIB" "$APP/kiosk/screen-wait.sh"; cp "$REPO/kiosk/browser-policy.sh" "$REPO/kiosk/pointer-corner.py" "$APP/kiosk/"
printf 'APP_KEY=x\nNGINX_HOST_PORT=127.0.0.1:8181\n' > "$APP/.env"
STAGE="$WS/stage"
stage_install() { env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_OWNER=roomtester KIOSK_YES=1 KIOSK_USER= sh "$APP/scripts/install-kiosk-display.sh" --stage "$STAGE" > "$WS/out" 2>&1; }
stage_install
CONF="$STAGE/etc/statecraft-kiosk/kiosk.conf"; UNITF="$STAGE/etc/systemd/system/statecraft-kiosk.service"
WRITER="$STAGE/usr/local/lib/statecraft-kiosk/browser-policy.sh"
POLDIRS="etc/chromium/policies/managed etc/chromium-browser/policies/managed etc/opt/chrome/policies/managed"
# tools_values: the value of the developer tools rule in each of the three folders, on one line.
tools_values() { for d in $POLDIRS; do sed -n 's/^ *"DeveloperToolsAvailability": \([0-9]*\),$/\1/p' "$STAGE/$d/statecraft-kiosk.json" 2>/dev/null || true; done | tr '\n' ' '; }
# pre_start: the step the service runs as root before each start of the screen. HOME holds a settings
# file of the display account that names a port: the writer must not read it.
pre_start() { mkdir -p "$WS/home/.config/statecraft-kiosk"; echo "KIOSK_DRIVE_PORT=9333" > "$WS/home/.config/statecraft-kiosk/kiosk.conf"
  env HOME="$WS/home" XDG_CONFIG_HOME="$WS/home/.config" KIOSK_DRIVE_PORT=9444 sh "$WRITER" --root "$STAGE" > "$WS/pol" 2>&1; }
set_port() { sed -i '/^KIOSK_DRIVE_PORT=/d' "$CONF"; [[ "$1" == "-" ]] || echo "KIOSK_DRIVE_PORT=$1" >> "$CONF"; }
[[ -x "$WRITER" ]] && pass "the writer of the rules is installed" || fail "the writer of the rules is not installed (see $WS/out)"
assert_eq "port empty: the developer tools are off in the three folders" "$(tools_values)" "2 2 2 "
assert_absent "port empty: no note on the developer tools" "$WS/out" "developer tools of the browser are allowed"
cp "$STAGE/etc/chromium/policies/managed/statecraft-kiosk.json" "$WS/locked.json"
pre_line=$(grep -n '^ExecStartPre=-+/bin/sh /usr/local/lib/statecraft-kiosk/browser-policy.sh$' "$UNITF" | cut -d: -f1)
start_line=$(grep -n '^ExecStart=' "$UNITF" | cut -d: -f1)
[[ -n "$pre_line" && -n "$start_line" && "$pre_line" -lt "$start_line" ]] && pass "the service runs the writer as root before each start of the screen" || fail "the service has no root pre-start step for the rules"
assert_contains "the service moves the pointer into the corner after each start of the screen" "$UNITF" "ExecStartPost=-+/usr/bin/python3 /usr/local/lib/statecraft-kiosk/pointer-corner.py"
[[ -x "$STAGE/usr/local/lib/statecraft-kiosk/pointer-corner.py" ]] && pass "the pointer program is installed" || fail "the pointer program is not installed"
assert_contains "the display itself runs as the display account" "$UNITF" "User=roomtester"
pre_start; rc=$?
assert_eq "pre-start, port empty in /etc: ends with 0" "$rc" "0"
assert_eq "a port in the display account's own file or in the environment does not turn the rule off" "$(tools_values)" "2 2 2 "
assert_eq "the state line: off" "$(sh "$WRITER" --root "$STAGE" --state)" "tools=off port="
set_port 9222
stage_install
assert_eq "a valid port, install run: the developer tools are allowed" "$(tools_values)" "1 1 1 "
assert_contains "the install says so" "$WS/out" "the developer tools of the browser are allowed"
assert_eq "only the one rule differs from the locked file" "$(diff "$WS/locked.json" "$STAGE/etc/chromium/policies/managed/statecraft-kiosk.json" | grep -c '^[<>]')" "2"
for rule in '"PrintingEnabled": false' '"DownloadRestrictions": 3' '"AllowFileSelectionDialogs": false' '"IncognitoModeAvailability": 1' '"devtools://*"' '"file://*"' '"chrome://*"'; do
  assert_contains "with the port set the rule stays: $rule" "$STAGE/etc/opt/chrome/policies/managed/statecraft-kiosk.json" "$rule"
done
assert_eq "the state line: on" "$(sh "$WRITER" --root "$STAGE" --state)" "tools=on port=9222"
set_port -
pre_start
assert_eq "the port is removed, screen restart only: the developer tools are off again" "$(tools_values)" "2 2 2 "
assert_contains "the change is said" "$WS/pol" "browser rules: on, the developer tools are off"
cmp -s "$WS/locked.json" "$STAGE/etc/chromium/policies/managed/statecraft-kiosk.json" && pass "the file is the locked file again, byte for byte" || fail "the file differs from the locked file"
set_port 9222
pre_start
assert_eq "the port is set, screen restart only: allowed" "$(tools_values)" "1 1 1 "
assert_contains "the change is said" "$WS/pol" "the developer tools are allowed while the desk tool port 9222 is set"
for bad in "0.0.0.0:9222" "80" "99999" "9222 --no-sandbox" "nine" "1023" "65536" "-1"; do
  set_port 9222; pre_start
  set_port "$bad"; pre_start
  assert_eq "a port that is not valid ('$bad'): the developer tools are off" "$(tools_values)" "2 2 2 "
done
set_port ""
pre_start
assert_eq "KIOSK_DRIVE_PORT= with no value: off" "$(tools_values)" "2 2 2 "
set_port 9222
sed -i 's/^LOCK_BROWSER=.*/LOCK_BROWSER=no/' "$CONF"; grep -q '^LOCK_BROWSER=no' "$CONF" || echo "LOCK_BROWSER=no" >> "$CONF"
pre_start
left=0; for d in $POLDIRS; do [[ -e "$STAGE/$d/statecraft-kiosk.json" ]] && left=1; done
assert_eq "LOCK_BROWSER=no: the rules file is removed" "$left" "0"
assert_eq "the state line: rules off" "$(sh "$WRITER" --root "$STAGE" --state)" "rules=off"
sed -i 's/^LOCK_BROWSER=.*/LOCK_BROWSER=yes/' "$CONF"; set_port -
pre_start
assert_eq "LOCK_BROWSER=yes again: the rules are back, tools off" "$(tools_values)" "2 2 2 "
env PATH="$WS/bin:$PATH" sh "$APP/scripts/install-kiosk-display.sh" --stage "$STAGE" --remove > "$WS/out" 2>&1
[[ ! -e "$WRITER" ]] && pass "--remove takes the writer away" || fail "--remove left the writer"

echo ""
if [[ "$FAILS" -gt 0 ]]; then echo "$FAILS check(s) failed."; exit 1; fi
echo "All checks passed."
