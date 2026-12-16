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
S="$STUB_STATE"; echo "docker $*" >> "$S/calls"
b="$(cat "$S/batch")"
case "$*" in
  *"node:version --json"*) printf '{"version":"v-test","commit":"%s"}\n' "$(cat "$S/head")" ;;
  *"migrate:status"*) echo "  2026_01_01_000000_first ........ [1] Ran"; echo "  2026_01_02_000000_last ......... [$b] Ran" ;;
  *"migrate:rollback"*) [ -f "$S/fail_rollback" ] && exit 1; echo $((b - 1)) > "$S/batch" ;;
  *"migrate --force"*)
    # A failure after one migration of the new batch ran: the batch exists, partly applied.
    echo $((b + 1)) > "$S/batch"
    [ -f "$S/fail_migrate" ] && { echo "SQLSTATE: forced test failure"; exit 1; }
    exit 0 ;;
  *"npm run build"*) mkdir -p public/build; echo "build of $(cat "$S/head")" > public/build/manifest.json ;;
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

echo
if [ "$FAILS" -eq 0 ]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED" >&2; exit 1
