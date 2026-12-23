#!/usr/bin/env bash
#
# test_box_update.sh: lane fleet (W-0795). Runs the REAL scripts/ops/fleet/box_update.sh with git,
# docker and curl replaced by stubs on PATH. The stubs keep the commit, the migration batch and the
# interface build in small state files, so the test reads what the script really did.
# No Docker, no network and no real repository is touched. It asserts:
#   (1) the happy path: the code moves to the new commit, migrate adds one batch, the services
#       restart, the final JSON line says updated and healthy
#   (2) a failed migrate rolls back: the batch this run added is rolled back, the code is reset to
#       the recorded commit, the saved interface build is back, the JSON says rolled_back
#   (3) a failed health check rolls back the same way
#   (4) a dirty tree is refused: nothing is fetched, nothing restarts, the commit is unchanged
#   (5) the proof switch BOX_UPDATE_FAIL_STEP=restart rolls back
#   (6) a failed migration rollback stops: needs_person, exit 2, the code is not reset
#   (7) --state reads the commit and the health and changes nothing
#   (8) artisan does not start on the new code and no batch was added: a plain code rollback
#   (9) artisan does not start on the new code and a batch was added: needs_person
#   (10) a failed interface build retries with the workers stopped, the cap is at least 1536 MB
#   (11) migrate runs out of time and still runs in the container: needs_person, nothing reset
#   (12) migrate runs out of time and the container is quiet: rolled_back
#   (14) the code is at the target but the built interface is older than it: built again, not "unchanged"
#   (15) the sent interface when only public/i18n belongs to another account
#   (16) another git command holds the index during the rollback
#   (2) also checks that public/i18n comes back with the saved build
#
# Run from the repository:  bash tests/deploy/test_box_update.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$(cd "$HERE/../.." && pwd)/scripts/ops/fleet/box_update.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: box_update.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
eq() { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (expected '$3', got '$2')"; }
has()    { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
hasnot() { grep -Fq -- "$3" "$2" && fail "$1 (present: $3)" || pass "$1"; }

OLD=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
NEW=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT

# make_case <dir>: an app folder, the stubs and their state.
make_case() {
  local d="$1"
  mkdir -p "$d/bin" "$d/s" "$d/app/.git" "$d/app/public/build" "$d/app/bootstrap/cache"
  echo "<?php" > "$d/app/artisan"
  printf 'NGINX_HOST_PORT=8099\n' > "$d/app/.env"
  echo "old build" > "$d/app/public/build/manifest.json"
  mkdir -p "$d/app/public/i18n"
  echo "old i18n" > "$d/app/public/i18n/en.json"
  echo "old only" > "$d/app/public/i18n/xx.json"
  echo "$OLD" > "$d/s/head"
  echo "$NEW" > "$d/s/remote_head"
  echo 3 > "$d/s/batch"
  printf 'resources/js\n' > "$d/s/changed"
  : > "$d/s/calls"

  cat > "$d/bin/git" <<'EOF'
#!/usr/bin/env bash
S="$STUB_STATE"; echo "git $*" >> "$S/calls"
last="${!#}"
case "$1" in
  status) cat "$S/dirty" 2>/dev/null; exit 0 ;;
  rev-parse)
    case "$2" in
      HEAD) cat "$S/head" ;;
      FETCH_HEAD) cat "$S/fetch_head" ;;
      *) exit 1 ;;
    esac ;;
  fetch) cp "$S/remote_head" "$S/fetch_head" ;;
  merge-base) exit 0 ;;
  log) cat "$S/interface_time" 2>/dev/null ;;
  symbolic-ref) echo refs/heads/main ;;
  reset) n="$(cat "$S/lock_tries" 2>/dev/null || echo 0)"
    if [ "$n" -gt 0 ]; then echo $((n - 1)) > "$S/lock_tries"; echo "fatal: Unable to create '.git/index.lock': File exists."; exit 128; fi
    echo "$last" > "$S/head" ;;
  merge|checkout) echo "$last" > "$S/head" ;;
  diff)
    seen=0
    for a in "$@"; do
      if [ "$seen" = 1 ] && grep -qx -- "$a" "$S/changed"; then exit 1; fi
      [ "$a" = "--" ] && seen=1
    done
    exit 0 ;;
  *) exit 0 ;;
esac
EOF
  cat > "$d/bin/docker" <<'EOF'
#!/usr/bin/env bash
S="$STUB_STATE"; echo "docker $* MEM_VITE=${MEM_VITE:-}" >> "$S/calls"
b="$(cat "$S/batch")"
case "$*" in
  "compose top app")
    [ -f "$S/top_fail" ] && exit 1
    echo "UID PID PPID C STIME TTY TIME CMD"
    echo "www-data 10 1 0 10:00 ? 00:00:00 php-fpm: pool www"
    [ -f "$S/migrate_running" ] && echo "www-data 99 1 0 10:00 ? 00:00:09 php artisan migrate --force"
    exit 0 ;;
esac
# artisan does not start on a broken commit (a parse error in the new code).
if [ -f "$S/broken_head" ] && [ "$(cat "$S/head")" = "$(cat "$S/broken_head")" ] && [[ "$*" == *"php artisan"* ]]; then
  [[ "$*" == *"migrate --force"* ]] && [ -f "$S/add_batch_when_broken" ] && echo $((b + 1)) > "$S/batch"
  echo "PHP Parse error: syntax error in app/Providers/Test.php"; exit 255
fi
case "$*" in
  *"node:version --json"*) printf '{"version":"v-test","commit":"%s"}\n' "$(cat "$S/head")" ;;
  *"migrate:status"*) echo "  2026_01_01_000000_first ........ [1] Ran"; echo "  2026_01_02_000000_last ......... [$b] Ran" ;;
  *"migrate:rollback"*) [ -f "$S/fail_rollback" ] && exit 1; echo $((b - 1)) > "$S/batch" ;;
  *"migrate --force"*)
    [ -f "$S/slow_migrate" ] && { sleep 30; exit 0; }
    # A failure after one migration of the new batch ran: the batch exists, partly applied.
    echo $((b + 1)) > "$S/batch"
    [ -f "$S/fail_migrate" ] && { echo "SQLSTATE: forced test failure"; exit 1; }
    exit 0 ;;
  *"npm run build"*)
    if [ -f "$S/build_fail_once" ]; then rm -f "$S/build_fail_once"; echo "Killed"; exit 137; fi
    mkdir -p public/build public/i18n; echo "build of $(cat "$S/head")" > public/build/manifest.json
    echo "i18n of $(cat "$S/head")" > public/i18n/en.json; rm -f public/i18n/xx.json ;;
  *) exit 0 ;;
esac
EOF
  cat > "$d/bin/curl" <<'EOF'
#!/usr/bin/env bash
S="$STUB_STATE"; echo "curl $*" >> "$S/calls"
case "$*" in *"/json/list"*) printf '[ {\n "type": "page",\n "url": "devtools://devtools/x"\n}, {\n "title": "Rooms",\n "type": "page",\n "url": "http://127.0.0.1:8099/workspace/rooms?t=one-time-secret#x"\n} ]\n'; exit 0 ;; esac
[ -f "$S/bad_head" ] && [ "$(cat "$S/head")" = "$(cat "$S/bad_head")" ] && exit 22
exit 0
EOF
  chmod +x "$d/bin/git" "$d/bin/docker" "$d/bin/curl"
}

# run_case <dir> [env assignments...] -- <script args...>. Output: $d/out (stdout), $d/err, $d/rc.
run_case() {
  local d="$1"; shift
  local envs=()
  while [ $# -gt 0 ] && [ "$1" != "--" ]; do envs+=("$1"); shift; done
  shift
  ( cd "$d/app" && env PATH="$d/bin:$PATH" STUB_STATE="$d/s" HOME="$d" BOX_UPDATE_TICK=1 BOX_UPDATE_HEALTH_SECONDS=1 \
      BOX_UPDATE_STATE_DIR="$d/state" "${envs[@]}" bash "$SCRIPT" "$@" ) > "$d/out" 2> "$d/err"
  echo $? > "$d/rc"
}
field() { tail -n 1 "$1/out" | sed -n "s/.*\"$2\":\"\{0,1\}\([^\",}]*\)\"\{0,1\}[,}].*/\1/p"; }

echo "(1) happy path"
D="$ROOT/happy"; make_case "$D"; run_case "$D" -- --to main --box one
eq "exit 0" "$(cat "$D/rc")" 0
eq "state updated" "$(field "$D" state)" updated
eq "commit is new" "$(field "$D" commit)" "$NEW"
eq "from is old" "$(field "$D" from)" "$OLD"
eq "healthy" "$(field "$D" healthy)" true
eq "version read" "$(field "$D" version)" v-test
eq "box name" "$(field "$D" box)" one
eq "code at new commit" "$(cat "$D/s/head")" "$NEW"
eq "one batch added" "$(cat "$D/s/batch")" 4
has "interface built" "$D/app/public/build/manifest.json" "build of $NEW"
has "app restarted" "$D/s/calls" "docker compose restart app"
has "workers restarted" "$D/s/calls" "docker compose restart horizon scheduler"
has "health address from .env" "$D/s/calls" "http://127.0.0.1:8099/up"
hasnot "no rollback" "$D/s/calls" "migrate:rollback"
eq "one JSON line" "$(grep -c '^{' "$D/out")" 1

echo "(2) failed migrate rolls back"
D="$ROOT/migrate"; make_case "$D"; touch "$D/s/fail_migrate"; run_case "$D" -- --to main --box two
eq "exit 1" "$(cat "$D/rc")" 1
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step migrate" "$(field "$D" step)" migrate
eq "commit is the recorded one" "$(field "$D" commit)" "$OLD"
eq "healthy on the old code" "$(field "$D" healthy)" true
eq "code reset" "$(cat "$D/s/head")" "$OLD"
has "rollback of the batch this run added" "$D/s/calls" "migrate:rollback --batch=4 --force"
eq "batch back to 3" "$(cat "$D/s/batch")" 3
has "reset to the recorded commit" "$D/s/calls" "git reset --hard -q $OLD"
has "saved build restored" "$D/app/public/build/manifest.json" "old build"
has "saved locale file restored" "$D/app/public/i18n/en.json" "old i18n"
has "deleted stale locale file restored" "$D/app/public/i18n/xx.json" "old only"

echo "(3) failed health check rolls back"
D="$ROOT/health"; make_case "$D"; echo "$NEW" > "$D/s/bad_head"; run_case "$D" -- --to main --box three
eq "exit 1" "$(cat "$D/rc")" 1
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step health" "$(field "$D" step)" health
eq "commit is the recorded one" "$(field "$D" commit)" "$OLD"
eq "code reset" "$(cat "$D/s/head")" "$OLD"
eq "batch back to 3" "$(cat "$D/s/batch")" 3
has "saved build restored" "$D/app/public/build/manifest.json" "old build"
eq "healthy on the old code" "$(field "$D" healthy)" true

echo "(4) dirty tree is refused"
D="$ROOT/dirty"; make_case "$D"; echo " M app/Foo.php" > "$D/s/dirty"; run_case "$D" -- --to main --box four
eq "exit 1" "$(cat "$D/rc")" 1
eq "state refused" "$(field "$D" state)" refused
eq "step check_tree" "$(field "$D" step)" check_tree
eq "code unchanged" "$(cat "$D/s/head")" "$OLD"
hasnot "nothing fetched" "$D/s/calls" "git fetch"
hasnot "nothing restarted" "$D/s/calls" "restart"
hasnot "nothing migrated" "$D/s/calls" "migrate --force"
eq "batch unchanged" "$(cat "$D/s/batch")" 3
has "build unchanged" "$D/app/public/build/manifest.json" "old build"
has "says local changes" "$D/err" "local changes"

echo "(5) proof switch rolls back"
D="$ROOT/forced"; make_case "$D"; run_case "$D" BOX_UPDATE_FAIL_STEP=restart -- --to main --box five
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step restart" "$(field "$D" step)" restart
eq "code reset" "$(cat "$D/s/head")" "$OLD"
eq "batch back to 3" "$(cat "$D/s/batch")" 3

echo "(6) failed migration rollback needs a person"
D="$ROOT/person"; make_case "$D"; touch "$D/s/fail_migrate" "$D/s/fail_rollback"; run_case "$D" -- --to main --box six
eq "exit 2" "$(cat "$D/rc")" 2
eq "state needs_person" "$(field "$D" state)" needs_person
eq "step back_migrate" "$(field "$D" step)" back_migrate
eq "code not reset" "$(cat "$D/s/head")" "$NEW"
hasnot "no reset" "$D/s/calls" "git reset"
has "says a person is needed" "$D/err" "NEEDS A PERSON"

echo "(7) state only"
D="$ROOT/state"; make_case "$D"; run_case "$D" -- --state --box seven
eq "exit 0" "$(cat "$D/rc")" 0
eq "state" "$(field "$D" state)" state
eq "commit" "$(field "$D" commit)" "$OLD"
eq "healthy" "$(field "$D" healthy)" true
hasnot "nothing fetched" "$D/s/calls" "git fetch"
hasnot "nothing restarted" "$D/s/calls" "restart"
# W-0795: the read-only mode also gives the pending database changes, the tree and the display.
has "pending count" "$D/out" '"pending":0'
has "tree clean" "$D/out" '"tree":"clean"'
has "the display is named" "$D/out" '"display":"'
hasnot "nothing migrated" "$D/s/calls" "migrate --force"
# A changed tree is counted, and the page of the display is read from the driver port: the path only.
D="$ROOT/state2"; make_case "$D"; printf ' M app/Foo.php\n?? new.txt\n' > "$D/s/dirty"
echo "KIOSK_DRIVE_PORT=9222" > "$D/kiosk.conf"
run_case "$D" BOX_UPDATE_KIOSK_CONF="$D/kiosk.conf" -- --state --box seven
has "tree counted" "$D/out" '"tree":"2_changed"'
has "the path of the display page" "$D/out" '"display":"/workspace/rooms"'
hasnot "no value of a one-time link" "$D/out" "one-time-secret"
hasnot "with no driver port no path is read" "$ROOT/state/out" '"display":"/'

echo "(7b) a helper box (no .env): the code and the room services only"
# The room services of the box account: two are installed, one is not.
sat_stub() {
  cat > "$1/bin/systemctl" <<'STUB'
#!/usr/bin/env bash
S="$STUB_STATE"; echo "systemctl $*" >> "$S/calls"
new_code() { [ "$(cat "$S/head")" = "$(cat "$S/remote_head")" ]; }
case "$*" in
  *"cat statecraft-voice.service"*|*"cat statecraft-device.service"*) exit 0 ;;
  *" cat "*) exit 1 ;;
  *"is-active --quiet"*) [ -f "$S/voice_down" ] && [[ "$*" == *statecraft-voice.service* ]] && exit 3; exit 0 ;;
  *"is-active"*) if [ -f "$S/voice_down" ] && [[ "$*" == *statecraft-voice.service* ]]; then echo failed; else echo active; fi ;;
  *restart*) if [ -f "$S/voice_fails_on_new" ] && new_code; then touch "$S/voice_down"; else rm -f "$S/voice_down"; fi ;;
esac
exit 0
STUB
  chmod +x "$1/bin/systemctl"; rm -f "$1/app/.env"
}
D="$ROOT/sat_state"; make_case "$D"; sat_stub "$D"; run_case "$D" -- --state --box helper
eq "state" "$(field "$D" state)" state
eq "healthy by its room services" "$(field "$D" healthy)" true
has "kind satellite" "$D/out" '"kind":"satellite"'
has "its services" "$D/out" '"services":"voice:active,device:active"'
hasnot "no container is asked" "$D/s/calls" "docker"
D="$ROOT/sat_update"; make_case "$D"; sat_stub "$D"; run_case "$D" -- --to main --box helper
eq "state updated" "$(field "$D" state)" updated
eq "commit is new" "$(cat "$D/s/head")" "$NEW"
has "room services restarted" "$D/s/calls" "restart statecraft-voice.service statecraft-device.service"
hasnot "no container, no migration, no build" "$D/s/calls" "docker"
D="$ROOT/sat_fail"; make_case "$D"; sat_stub "$D"; touch "$D/s/voice_fails_on_new"; run_case "$D" -- --to main --box helper
eq "a room service that does not run on the new code: rolled back" "$(field "$D" state)" rolled_back
eq "the code is back" "$(cat "$D/s/head")" "$OLD"
eq "healthy on the former code" "$(field "$D" healthy)" true
D="$ROOT/sat_forced"; make_case "$D"; sat_stub "$D"; run_case "$D" BOX_UPDATE_FAIL_STEP=restart -- --to main --box helper
eq "forced failure on a helper box: rolled back" "$(field "$D" state)" rolled_back
eq "the code is back" "$(cat "$D/s/head")" "$OLD"

D="$ROOT/no_env"; make_case "$D"; sat_stub "$D"
printf '#!/usr/bin/env bash\nexit 1\n' > "$D/bin/systemctl"   # no room service on this box
run_case "$D" -- --state --box lost
eq "no .env and no room service: not a helper box, not healthy" "$(field "$D" healthy)" false
eq "the step says why" "$(field "$D" step)" env_not_readable
has "it stays a node" "$D/out" '"kind":"node"'

if [ "$(id -u)" != 0 ] && D="$ROOT/env_closed" && make_case "$D" && chmod 000 "$D/app/.env" && ! cat "$D/app/.env" >/dev/null 2>&1; then
  run_case "$D" -- --state --box closed
  eq "a settings file this account cannot read: said at once" "$(field "$D" step)" env_not_readable
  eq "not healthy" "$(field "$D" healthy)" false
  hasnot "no container is asked" "$D/s/calls" "docker"
  chmod 600 "$D/app/.env"
fi

echo "(8) artisan does not start on the new code: plain code rollback"
D="$ROOT/broken"; make_case "$D"; echo "$NEW" > "$D/s/broken_head"; run_case "$D" -- --to main --box eight
eq "exit 1" "$(cat "$D/rc")" 1
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step migrate" "$(field "$D" step)" migrate
eq "code reset" "$(cat "$D/s/head")" "$OLD"
eq "batch unchanged" "$(cat "$D/s/batch")" 3
hasnot "no migration rollback" "$D/s/calls" "migrate:rollback"
has "saved build restored" "$D/app/public/build/manifest.json" "old build"
has "batch read again with the old code" "$D/err" "read again with the old code"
eq "healthy on the old code" "$(field "$D" healthy)" true

echo "(9) artisan does not start on the new code but a batch was added: needs a person"
D="$ROOT/brokenbatch"; make_case "$D"; echo "$NEW" > "$D/s/broken_head"; touch "$D/s/add_batch_when_broken"
run_case "$D" -- --to main --box nine
eq "exit 2" "$(cat "$D/rc")" 2
eq "state needs_person" "$(field "$D" state)" needs_person
eq "step back_batch_old" "$(field "$D" step)" back_batch_old
hasnot "no migration rollback" "$D/s/calls" "migrate:rollback"
eq "batch left as it is" "$(cat "$D/s/batch")" 4

echo "(10) the interface build gets the measured floor and a second try with the workers stopped"
D="$ROOT/build"; make_case "$D"; touch "$D/s/build_fail_once"; run_case "$D" -- --to main --box ten
eq "state updated" "$(field "$D" state)" updated
has "workers stopped for the second try" "$D/s/calls" "compose stop horizon scheduler etl"
has "workers started after the second try" "$D/s/calls" "compose start horizon scheduler etl"
low="$(grep -o 'MEM_VITE=[0-9]*m' "$D/s/calls" | tr -dc '0-9\n' | sort -n | head -n 1)"
[ -n "$low" ] && [ "$low" -ge 1536 ] && pass "build cap at least 1536 MB ($low)" || fail "build cap at least 1536 MB (got '$low')"
has "build of the new code" "$D/app/public/build/manifest.json" "build of $NEW"

echo "(11) migrate runs out of time and still runs in the container: needs a person"
D="$ROOT/slowbusy"; make_case "$D"; touch "$D/s/slow_migrate" "$D/s/migrate_running"
run_case "$D" BOX_UPDATE_TIMEOUT_MIGRATE=5 BOX_UPDATE_QUIET_SECONDS=2 -- --to main --box eleven
eq "exit 2" "$(cat "$D/rc")" 2
eq "state needs_person" "$(field "$D" state)" needs_person
eq "step back_wait" "$(field "$D" step)" back_wait
eq "code not reset" "$(cat "$D/s/head")" "$NEW"
hasnot "no migration rollback" "$D/s/calls" "migrate:rollback"
hasnot "no reset" "$D/s/calls" "git reset"
has "migrate carries its own limit in the container" "$D/s/calls" "exec -T app timeout -k 20 5 php artisan migrate --force"

echo "(12) migrate runs out of time and the container is quiet: rolls back"
D="$ROOT/slowquiet"; make_case "$D"; touch "$D/s/slow_migrate"
run_case "$D" BOX_UPDATE_TIMEOUT_MIGRATE=5 BOX_UPDATE_QUIET_SECONDS=2 -- --to main --box twelve
eq "exit 1" "$(cat "$D/rc")" 1
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "code reset" "$(cat "$D/s/head")" "$OLD"
has "container checked" "$D/s/calls" "docker compose top app"

echo "(13) the web port is bound to one address (a box behind a tunnel): the health address holds one host and one port"
D="$ROOT/boundport"; make_case "$D"; printf 'NGINX_HOST_PORT=127.0.0.1:8099\n' > "$D/app/.env"
run_case "$D" -- --state --box thirteen
eq "healthy" "$(field "$D" healthy)" true
has "the health address" "$D/s/calls" "http://127.0.0.1:8099/up"
hasnot "no address in the place of the port" "$D/s/calls" "127.0.0.1:127.0.0.1"

echo "(14) the code is at the target, but the built interface is older than the code: it is made again"
D="$ROOT/oldbuild"; make_case "$D"; echo "$NEW" > "$D/s/head"; : > "$D/s/changed"
touch -d @1000 "$D/app/public/build/manifest.json"; echo 2000 > "$D/s/interface_time"
run_case "$D" -- --state --box fourteen
has "the state says it" "$D/out" '"interface":"old"'
run_case "$D" -- --to main --box fourteen
eq "state updated" "$(field "$D" state)" updated
eq "healthy" "$(field "$D" healthy)" true
has "the interface is built" "$D/app/public/build/manifest.json" "build of $NEW"
has "it says why" "$D/err" "older than this code"
: > "$D/s/calls"; run_case "$D" -- --to main --box fourteen
eq "the next update changes nothing" "$(field "$D" state)" unchanged
hasnot "no second build" "$D/s/calls" "npm run build"
D="$ROOT/oldbuild_fail"; make_case "$D"; echo "$NEW" > "$D/s/head"; touch -d @1000 "$D/app/public/build/manifest.json"; echo 2000 > "$D/s/interface_time"
run_case "$D" BOX_UPDATE_FAIL_STEP=interface -- --to main --box fourteen
eq "a failed build: rolled back" "$(field "$D" state)" rolled_back
has "the former build is back" "$D/app/public/build/manifest.json" "old build"
eq "healthy" "$(field "$D" healthy)" true

echo "(15) the sent interface on a box where only the locale folder belongs to another account: sudo is used, not a rollback"
D="$ROOT/i18nowner"; make_case "$D"; mkdir -p "$D/sent/build" "$D/sent/i18n"
echo "sent build" > "$D/sent/build/manifest.json"; echo "sent i18n" > "$D/sent/i18n/en.json"; echo "$NEW" > "$D/sent/fleet-build-commit"
tar -czf "$D/sent.tgz" -C "$D/sent" build i18n fleet-build-commit
printf '#!/usr/bin/env bash\necho "sudo $*" >> "$STUB_STATE/calls"; shift; chmod -R u+w public/i18n 2>/dev/null; "$@"\n' > "$D/bin/sudo"; chmod +x "$D/bin/sudo"
chmod 555 "$D/app/public/i18n"
if [ ! -w "$D/app/public/i18n" ]; then
  run_case "$D" -- --to main --box fifteen --build-archive "$D/sent.tgz"
  eq "state updated" "$(field "$D" state)" updated
  has "the sent build is in place" "$D/app/public/build/manifest.json" "sent build"
  has "the sent locale file is in place" "$D/app/public/i18n/en.json" "sent i18n"
  has "sudo for the folder of the other account" "$D/s/calls" "sudo -n rm -rf public/build"
else
  echo "  SKIP: this account writes every folder, so the case cannot be made here"
fi
chmod -R u+w "$D" 2>/dev/null

echo "(16) another git command holds the index during a rollback: tried again; a lock that stays needs a person"
D="$ROOT/lock"; make_case "$D"; echo 2 > "$D/s/lock_tries"
run_case "$D" BOX_UPDATE_FAIL_STEP=restart BOX_UPDATE_LOCK_SECONDS=0 -- --to main --box sixteen
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "code reset" "$(cat "$D/s/head")" "$OLD"
D="$ROOT/lockstays"; make_case "$D"; echo 99 > "$D/s/lock_tries"
run_case "$D" BOX_UPDATE_FAIL_STEP=restart BOX_UPDATE_LOCK_SECONDS=0 -- --to main --box sixteen
eq "state needs_person" "$(field "$D" state)" needs_person
eq "step back_code" "$(field "$D" step)" back_code

echo
if [ "$FAILS" -eq 0 ]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED" >&2; exit 1
