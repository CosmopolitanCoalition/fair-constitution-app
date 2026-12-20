#!/usr/bin/env bash
#
# test_box_update_switch_cleanup.sh: W-0729 repair. Runs the REAL scripts/ops/fleet/box_update.sh
# on a REAL git repository (made here in a temporary folder) with docker and curl replaced by stubs.
# A git wrapper on PATH makes the switch fail half way: it writes the files of the new commit and
# then fails, so the new files are untracked when the rollback starts. This is what a "Permission
# denied" during a real switch leaves behind. It asserts:
#   (1) the rollback removes exactly the files the failed switch wrote: the paths the new commit
#       adds that were not on disk before the switch, and the folders made for them when empty
#   (2) an untracked file that was already at a path the new commit adds is kept
#   (3) an untracked file at a path the new commit does not touch is kept, and git ignored files too
#   (4) the tracked files are back at the recorded commit, and the run says rolled_back
#   (5) a switch that completes and a later step that fails (BOX_UPDATE_FAIL_STEP=restart) leaves
#       no file of the new commit either, and keeps the unrelated untracked file
#
# Run from the repository:  bash tests/deploy/test_box_update_switch_cleanup.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$(cd "$HERE/../.." && pwd)/scripts/ops/fleet/box_update.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: box_update.sh not found at $SCRIPT" >&2; exit 2; }
command -v git >/dev/null 2>&1 || { echo "FATAL: git is needed" >&2; exit 2; }
REAL_GIT="$(command -v git)"

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
eq() { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (expected '$3', got '$2')"; }
exists() { [ -e "$2" ] && pass "$1" || fail "$1 (missing: $2)"; }
absent() { [ -e "$2" ] && fail "$1 (still there: $2)" || pass "$1"; }

ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT

# make_case <dir>: a repository with an old and a new commit, a remote that holds the new one, stubs.
make_case() {
  local d="$1" g=(env GIT_AUTHOR_NAME=t GIT_AUTHOR_EMAIL=t@example.org GIT_COMMITTER_NAME=t GIT_COMMITTER_EMAIL=t@example.org "$REAL_GIT")
  mkdir -p "$d/bin" "$d/s" "$d/app"
  (
    cd "$d/app" || exit 1
    "${g[@]}" init -q -b main .
    "${g[@]}" config core.autocrlf false
    mkdir -p database/migrations public/build
    echo "<?php" > artisan
    printf 'NGINX_HOST_PORT=8099\n' > .env
    printf '.env\nignored/\npublic/build/\n' > .gitignore
    echo "old" > database/migrations/2027_01_01_000000_old.php
    echo "app v1" > app.txt
    "${g[@]}" add -A && "${g[@]}" commit -q -m old
    echo "old build" > public/build/manifest.json
    "${g[@]}" branch -q oldmark
    echo "new one" > database/migrations/2027_01_02_000000_new_one.php
    echo "new two" > database/migrations/2027_01_03_000000_new_two.php
    mkdir -p brand/new/deep && echo "deep" > brand/new/deep/file.txt
    echo "already here" > kept_before.txt
    echo "app v2" > app.txt
    "${g[@]}" add -A && "${g[@]}" commit -q -m new
    "${g[@]}" rev-parse HEAD > "$d/s/new"
    "${g[@]}" rev-parse oldmark > "$d/s/old"
    "${g[@]}" clone -q --bare . "$d/remote.git"
    "${g[@]}" reset -q --hard oldmark
    "${g[@]}" remote add origin "$d/remote.git"
    # Untracked files on the box before the update.
    echo "mine" > kept_before.txt
    echo "unrelated" > unrelated.txt
    mkdir -p ignored && echo "ignored" > ignored/data.txt
  ) || return 1

  # The git wrapper: a merge with the stub file "partial" writes the new files, then fails.
  cat > "$d/bin/git" <<EOF
#!/usr/bin/env bash
if [ "\$1" = merge ] && [ -f "$d/s/partial" ]; then
  # Like a real switch, it never writes over an untracked file. It writes the rest, then stops.
  t="\${!#}"
  "$REAL_GIT" diff --name-only --no-renames -z HEAD "\$t" | while IFS= read -r -d '' p; do
    if [ -e "\$p" ] && ! "$REAL_GIT" ls-files --error-unmatch -- "\$p" >/dev/null 2>&1; then continue; fi
    "$REAL_GIT" checkout -q "\$t" -- "\$p" 2>/dev/null
  done
  "$REAL_GIT" reset -q
  echo "error: unable to unlink old 'storage/app/.gitignore': Permission denied" >&2
  exit 128
fi
exec "$REAL_GIT" "\$@"
EOF
  cat > "$d/bin/docker" <<'EOF'
#!/usr/bin/env bash
case "$*" in
  "compose top app") echo "UID PID PPID C STIME TTY TIME CMD"; exit 0 ;;
  *"node:version --json"*) printf '{"version":"v-test","commit":"%s"}\n' "$(git rev-parse HEAD)" ;;
  *"migrate:status"*) echo "  2027_01_01_000000_old ........ [3] Ran" ;;
  *) exit 0 ;;
esac
EOF
  cat > "$d/bin/curl" <<'EOF'
#!/usr/bin/env bash
exit 0
EOF
  chmod +x "$d/bin/git" "$d/bin/docker" "$d/bin/curl"
}

run_case() {
  local d="$1"; shift
  ( cd "$d/app" && env PATH="$d/bin:$PATH" HOME="$d" BOX_UPDATE_TICK=1 BOX_UPDATE_HEALTH_SECONDS=1 \
      BOX_UPDATE_STATE_DIR="$d/state" "$@" bash "$SCRIPT" --to main --box test ) > "$d/out" 2> "$d/err"
  echo $? > "$d/rc"
}
field() { tail -n 1 "$1/out" | sed -n "s/.*\"$2\":\"\{0,1\}\([^\",}]*\)\"\{0,1\}[,}].*/\1/p"; }

echo "(1-4) a switch that fails half way"
D="$ROOT/partial"; make_case "$D" || { echo "FATAL: the test repository could not be made" >&2; exit 2; }
touch "$D/s/partial"
run_case "$D"
eq "exit 1" "$(cat "$D/rc")" 1
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "step switch" "$(field "$D" step)" switch
eq "code at the recorded commit" "$(cd "$D/app" && "$REAL_GIT" rev-parse HEAD)" "$(cat "$D/s/old")"
absent "new migration one removed" "$D/app/database/migrations/2027_01_02_000000_new_one.php"
absent "new migration two removed" "$D/app/database/migrations/2027_01_03_000000_new_two.php"
absent "new deep file removed" "$D/app/brand/new/deep/file.txt"
absent "the folders made for it removed" "$D/app/brand"
exists "the old migration stays" "$D/app/database/migrations/2027_01_01_000000_old.php"
exists "the migrations folder stays" "$D/app/database/migrations"
eq "untracked file at an added path is kept" "$(cat "$D/app/kept_before.txt")" mine
eq "unrelated untracked file is kept" "$(cat "$D/app/unrelated.txt")" unrelated
exists "ignored file is kept" "$D/app/ignored/data.txt"
exists "the .env is kept" "$D/app/.env"
eq "tracked file back to the old content" "$(cat "$D/app/app.txt")" "app v1"
eq "nothing else untracked" "$(cd "$D/app" && "$REAL_GIT" status --porcelain | sort | tr '\n' ' ')" "?? kept_before.txt ?? unrelated.txt "
grep -Fq "Removed 3 file(s)" "$D/out" "$D/err" 2>/dev/null && pass "the run says what it removed" || fail "the run says what it removed"

echo "(5) a later step fails after a full switch"
D="$ROOT/restart"; make_case "$D" || { echo "FATAL: the test repository could not be made" >&2; exit 2; }
# No untracked file stands at a path the new commit adds, so the switch itself completes.
rm -f "$D/app/kept_before.txt"
run_case "$D" BOX_UPDATE_FAIL_STEP=restart
eq "step restart" "$(field "$D" step)" restart
eq "state rolled_back" "$(field "$D" state)" rolled_back
eq "code at the recorded commit" "$(cd "$D/app" && "$REAL_GIT" rev-parse HEAD)" "$(cat "$D/s/old")"
absent "new migration removed" "$D/app/database/migrations/2027_01_02_000000_new_one.php"
absent "new deep folder removed" "$D/app/brand"
eq "unrelated untracked file is kept" "$(cat "$D/app/unrelated.txt")" unrelated

echo
if [ "$FAILS" -gt 0 ]; then echo "FAILED: $FAILS" >&2; exit 1; fi
echo "All box update switch cleanup checks passed."
