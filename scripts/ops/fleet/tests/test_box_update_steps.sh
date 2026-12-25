#!/usr/bin/env bash
#
# test_box_update_steps.sh: lane fleet (W-0795, wave V7). Runs the REAL scripts/ops/fleet/box_update.sh
# with git, docker and curl replaced by stubs on PATH (the same stubs as tests/deploy/test_box_update.sh).
# It asserts:
#   (1) every proof-switch step leaves the box on its former commit and its former migration batch
#   (2) --fail-step migrate runs migrate, then takes the new batch back with migrate:rollback
#   (3) --fail-step packages rolls back also when no package file changed
#   (4) a change in resources/views alone builds the interface (a Tailwind source)
#   (5) two app folders with one state folder keep separate saved builds
#   (6) a second update in the same app folder is refused while the first runs
#   (7) a lock folder of a process that no longer runs is taken over (only without flock)
#   (8) --build-archive puts in the interface that the control machine built (the chown to the owner
#       of public/ needs a second account and is not tested here)
#   (9) --build-archive for another commit rolls back with a plain message
#   (10) a build that fails twice names the way to take the interface from the control machine
#   (11) the link to the control machine ends during a step: the run still rolls back to its end,
#        and the log of the app folder holds its lines and its final line (read again by --state)
#   (12) an archive with no i18n/ keeps the locale files of the box
#
# Run from the repository:  bash scripts/ops/fleet/tests/test_box_update_steps.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$(cd "$HERE/.." && pwd)/box_update.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: box_update.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
eq() { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (expected '$3', got '$2')"; }
has()    { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
hasnot() { grep -Fq -- "$3" "$2" && fail "$1 (present: $3)" || pass "$1"; }
oneof() { case " $3 " in *" $2 "*) pass "$1" ;; *) fail "$1 (got '$2', expected one of: $3)" ;; esac; }

OLD=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
NEW=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT

make_case() {
  local d="$1"
  mkdir -p "$d/bin" "$d/s" "$d/app/.git" "$d/app/public/build" "$d/app/bootstrap/cache"
  echo "<?php" > "$d/app/artisan"
  printf 'NGINX_HOST_PORT=8099\n' > "$d/app/.env"
  echo "old build" > "$d/app/public/build/manifest.json"
  mkdir -p "$d/app/public/i18n"
  echo "old i18n" > "$d/app/public/i18n/en.json"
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
  symbolic-ref) echo refs/heads/main ;;
  merge|checkout|reset) echo "$last" > "$S/head" ;;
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
    echo "UID PID PPID C STIME TTY TIME CMD"
    exit 0 ;;
esac
case "$*" in
  *"node:version --json"*) printf '{"version":"v-test","commit":"%s"}\n' "$(cat "$S/head")" ;;
  *"migrate:status"*) echo "  2026_01_01_000000_first ........ [1] Ran"; echo "  2026_01_02_000000_last ......... [$b] Ran" ;;
  *"migrate:rollback"*) echo $((b - 1)) > "$S/batch" ;;
  *"migrate --force"*)
    [ -f "$S/slow_migrate" ] && { sleep 30; exit 0; }
    echo $((b + 1)) > "$S/batch"; exit 0 ;;
  *"npm run build"*)
    if [ -f "$S/build_fail_always" ]; then echo "Killed"; exit 137; fi
    mkdir -p public/build public/i18n; echo "build of $(cat "$S/head")" > public/build/manifest.json
    echo "i18n of $(cat "$S/head")" > public/i18n/en.json ;;
  "compose ps -q nginx"*) [ -d "$S/web" ] && echo web1; exit 0 ;;
  "compose config nginx"*) for f in docker/nginx/*.conf; do echo "target: /etc/nginx/conf.d/${f##*/}"; done ;;
  "compose exec -T nginx cat"*) for last; do :; done; cat "$S/web/${last##*/}" ;;
  "compose up -d --no-deps --force-recreate nginx"*) cp docker/nginx/*.conf "$S/web/" ;;
  *) exit 0 ;;
esac
EOF
  cat > "$d/bin/curl" <<'EOF'
#!/usr/bin/env bash
S="$STUB_STATE"; echo "curl $*" >> "$S/calls"
[ -f "$S/bad_head" ] && [ "$(cat "$S/head")" = "$(cat "$S/bad_head")" ] && exit 22
exit 0
EOF
  chmod +x "$d/bin/git" "$d/bin/docker" "$d/bin/curl"
}

# run_case <dir> [env assignments...] -- <script args...>. Output: $d/out, $d/err, $d/rc.
run_case() {
  local d="$1"; shift
  local envs=()
  while [ $# -gt 0 ] && [ "$1" != "--" ]; do envs+=("$1"); shift; done
  shift
  ( cd "$d/app" && env PATH="$d/bin:$PATH" STUB_STATE="$d/s" HOME="$d" BOX_UPDATE_TICK=1 BOX_UPDATE_HEALTH_SECONDS=1 \
      BOX_UPDATE_STATE_DIR="${STATE_BASE_OVERRIDE:-$d/state}" "${envs[@]}" bash "$SCRIPT" "$@" ) > "$d/out" 2> "$d/err"
  echo $? > "$d/rc"
}
field() { tail -n 1 "$1/out" | sed -n "s/.*\"$2\":\"\{0,1\}\([^\",}]*\)\"\{0,1\}[,}].*/\1/p"; }

echo "(1) every proof-switch step keeps the former commit and the former batch"
for step in lock check_tree fetch batch switch packages interface migrate restart health; do
  D="$ROOT/f_$step"; make_case "$D"; run_case "$D" BOX_UPDATE_FAIL_STEP="$step" -- --to main --box f
  eq "$step: commit kept" "$(cat "$D/s/head")" "$OLD"
  eq "$step: batch kept" "$(cat "$D/s/batch")" 3
  eq "$step: reported commit" "$(field "$D" commit)" "$OLD"
  oneof "$step: state" "$(field "$D" state)" "refused rolled_back"
  eq "$step: exit 1" "$(cat "$D/rc")" 1
  has "$step: old build in place" "$D/app/public/build/manifest.json" "old build"
done

echo "(2) --fail-step migrate takes the new batch back"
D="$ROOT/f_migrate"
has "migrate ran" "$D/s/calls" "php artisan migrate --force"
has "rollback of batch 4" "$D/s/calls" "migrate:rollback --batch=4 --force"
eq "step migrate" "$(field "$D" step)" migrate

echo "(3) --fail-step packages rolls back with no package change"
D="$ROOT/f_packages"
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step packages" "$(field "$D" step)" packages

echo "(4) a change in resources/views alone builds the interface"
D="$ROOT/views"; make_case "$D"; printf 'resources/views\n' > "$D/s/changed"; run_case "$D" -- --to main --box v
eq "state updated" "$(field "$D" state)" updated
has "interface built" "$D/app/public/build/manifest.json" "build of $NEW"

echo "(5) two app folders with one state folder keep separate saved builds"
SHARED="$ROOT/shared_state"
A="$ROOT/folder_a"; make_case "$A"; echo "old build A" > "$A/app/public/build/manifest.json"
B="$ROOT/folder_b"; make_case "$B"; echo "old build B" > "$B/app/public/build/manifest.json"
STATE_BASE_OVERRIDE="$SHARED" run_case "$A" -- --to main --box a
STATE_BASE_OVERRIDE="$SHARED" run_case "$B" -- --to main --box b
eq "two keyed folders" "$(find "$SHARED" -mindepth 1 -maxdepth 1 -type d | wc -l | tr -d ' ')" 2
eq "A kept its own build" "$(grep -rl 'old build A' "$SHARED" | wc -l | tr -d ' ')" 1
eq "B kept its own build" "$(grep -rl 'old build B' "$SHARED" | wc -l | tr -d ' ')" 1
hasnot "no shared build.prev" <(ls "$SHARED") "build.prev"

echo "(6) a second update in the same app folder is refused while the first runs"
D="$ROOT/lock"; make_case "$D"; touch "$D/s/slow_migrate"
( cd "$D/app" && env PATH="$D/bin:$PATH" STUB_STATE="$D/s" HOME="$D" BOX_UPDATE_TICK=1 BOX_UPDATE_HEALTH_SECONDS=1 \
    BOX_UPDATE_STATE_DIR="$D/state" BOX_UPDATE_TIMEOUT_MIGRATE=8 bash "$SCRIPT" --to main --box first ) > "$D/out1" 2> "$D/err1" &
FIRST=$!
for _ in $(seq 1 120); do grep -q "migrate --force" "$D/s/calls" && break; sleep 0.5; done
has "first run reached migrate" "$D/s/calls" "migrate --force"
fetches_before="$(grep -c 'git fetch' "$D/s/calls")"
run_case "$D" -- --to main --box second
eq "second refused" "$(field "$D" state)" refused
eq "second step lock" "$(field "$D" step)" lock
has "second says another update runs" "$D/err" "Another update runs"
eq "second fetched nothing" "$(grep -c 'git fetch' "$D/s/calls")" "$fetches_before"
wait "$FIRST"
oneof "first run ended on its own" "$(tail -n 1 "$D/out1" | sed -n 's/.*"state":"\([a-z_]*\)".*/\1/p')" "rolled_back updated"
run_case "$D" BOX_UPDATE_FAIL_STEP=health -- --to main --box third
hasnot "the lock is free after the first run" "$D/err" "Another update runs"

echo "(7) a lock folder of a process that no longer runs is taken over"
if command -v flock >/dev/null 2>&1; then
  pass "skipped: this machine has flock, which frees the lock when the process ends"
else
  D="$ROOT/stale"; make_case "$D"
  key_dir="$(cd "$D/app" && p="$(pwd -P)"; echo "$(basename "$p" | tr -cd 'A-Za-z0-9._-' | cut -c1-40)-$(printf '%s' "$p" | cksum | cut -d' ' -f1)")"
  mkdir -p "$D/state/$key_dir/update.lock.d"; echo 999999 > "$D/state/$key_dir/update.lock.d/pid"
  run_case "$D" -- --to main --box stale
  eq "state updated" "$(field "$D" state)" updated
  has "says it took the lock over" "$D/err" "taken over"
fi

echo "(8) --build-archive puts in the interface from the control machine"
pack() { # pack <dir> <commit>
  mkdir -p "$1/pack/build" "$1/pack/i18n"
  echo "desk build" > "$1/pack/build/manifest.json"; echo "desk i18n" > "$1/pack/i18n/en.json"
  echo "$2" > "$1/pack/fleet-build-commit"
  tar -czf "$1/desk.tar.gz" -C "$1/pack" build i18n fleet-build-commit
}
D="$ROOT/desk"; make_case "$D"; pack "$D" "$NEW"
run_case "$D" -- --to main --box desk --build-archive "$D/desk.tar.gz"
eq "state updated" "$(field "$D" state)" updated
has "desk build in place" "$D/app/public/build/manifest.json" "desk build"
has "desk locale files in place" "$D/app/public/i18n/en.json" "desk i18n"
hasnot "no build on the box" "$D/s/calls" "npm run build"
eq "same owner as public (one test account, so this does not test the chown)" "$(stat -c '%u' "$D/app/public/build/manifest.json")" "$(stat -c '%u' "$D/app/public")"
has "the archive is left for the caller" <(ls "$D") "desk.tar.gz"

echo "(9) --build-archive for another commit rolls back"
D="$ROOT/deskold"; make_case "$D"; pack "$D" "$OLD"
run_case "$D" -- --to main --box deskold --build-archive "$D/desk.tar.gz"
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step interface" "$(field "$D" step)" interface
eq "commit kept" "$(cat "$D/s/head")" "$OLD"
has "old build back" "$D/app/public/build/manifest.json" "old build"
has "plain message" "$D/err" "Build the interface on the control machine"

echo "(10) a build that fails twice names the control machine"
D="$ROOT/oom"; make_case "$D"; touch "$D/s/build_fail_always"
run_case "$D" -- --to main --box oom
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "commit kept" "$(cat "$D/s/head")" "$OLD"
has "names the desk mode" "$D/err" "--interface-from-desk"
has "old build back" "$D/app/public/build/manifest.json" "old build"

echo "(11) the link to the control machine ends during a step"
D="$ROOT/link"; make_case "$D"; touch "$D/s/slow_migrate"
# Standard output and standard error go to one pipe, as over ssh. The reader closes after the interface
# line, so the link ends after the code moved and before migrate.
( cd "$D/app" && env PATH="$D/bin:$PATH" STUB_STATE="$D/s" HOME="$D" BOX_UPDATE_TICK=1 BOX_UPDATE_HEALTH_SECONDS=1 \
    BOX_UPDATE_STATE_DIR="$D/state" BOX_UPDATE_TIMEOUT_MIGRATE=4 bash "$SCRIPT" --to main --box link 2>&1 \
  | sed '/Building the interface/q' > "$D/first" )
LOG="$(find "$D/state" -name update.log | head -n 1)"
[ -n "$LOG" ] && pass "the run kept a log" || fail "the run kept a log"
LOG="${LOG:-/dev/null}"
eq "commit kept" "$(cat "$D/s/head")" "$OLD"
eq "batch kept" "$(cat "$D/s/batch")" 3
has "the link ended after the code moved" "$D/s/calls" "git merge --ff-only"
has "the log says the link ended" "$LOG" "The link to the control machine ended"
has "the rollback ran to its end" "$LOG" "Rolled back. The box runs"
eq "final line in the log" "$(grep '^{' "$LOG" | tail -n 1 | sed -n 's/.*"state":"\([a-z_]*\)".*/\1/p')" rolled_back
eq "one final line" "$(grep -c '^{' "$LOG")" 1
run_case "$D" -- --state --box link
has "--state names the last update" "$D/err" '"state":"rolled_back"'

echo "(12) an archive with no i18n/ keeps the locale files of the box"
D="$ROOT/noi18n"; make_case "$D"
mkdir -p "$D/pack/build"; echo "desk build" > "$D/pack/build/manifest.json"; echo "$NEW" > "$D/pack/fleet-build-commit"
tar -czf "$D/desk.tar.gz" -C "$D/pack" build fleet-build-commit
run_case "$D" -- --to main --box noi18n --build-archive "$D/desk.tar.gz"
eq "state updated" "$(field "$D" state)" updated
has "desk build in place" "$D/app/public/build/manifest.json" "desk build"
has "locale files kept" "$D/app/public/i18n/en.json" "old i18n"

echo "(13) the web server is made again when its settings are old, and only then"
D="$ROOT/web"; make_case "$D"; mkdir -p "$D/app/docker/nginx" "$D/s/web"
echo "new settings" > "$D/app/docker/nginx/default.conf"; echo "new name" > "$D/app/docker/nginx/signing.conf"
echo "old settings" > "$D/s/web/default.conf"
run_case "$D" -- --to main --box web
eq "state updated" "$(field "$D" state)" updated
has "the web server has the new settings" "$D/s/web/default.conf" "new settings"
has "the web server has the new file" "$D/s/web/signing.conf" "new name"
eq "made again one time" "$(grep -c 'force-recreate nginx' "$D/s/calls")" 1
D="$ROOT/web2"; make_case "$D"; mkdir -p "$D/app/docker/nginx" "$D/s/web"
echo "same" > "$D/app/docker/nginx/default.conf"; echo "same" > "$D/s/web/default.conf"
run_case "$D" -- --to main --box web2
eq "state updated" "$(field "$D" state)" updated
eq "left alone" "$(grep -c 'force-recreate nginx' "$D/s/calls")" 0

echo
if [ "$FAILS" -eq 0 ]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED" >&2; exit 1
