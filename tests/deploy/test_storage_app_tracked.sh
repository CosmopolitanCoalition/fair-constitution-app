#!/usr/bin/env bash
#
# test_storage_app_tracked.sh: W-0729 repair. On a box, storage/ and storage/app belong to
# www-data and the account that runs git is not in that group. git can never write a tracked
# file there, so a commit that adds or changes a tracked file under storage/app breaks the box
# update at its switch step ("Permission denied"). This guard fails when git tracks any file
# under storage/app other than the three that were there before (902d65f07), or when one of
# those three changed.
#
# Run from the repository:  bash tests/deploy/test_storage_app_tracked.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
cd "$REPO" || exit 2
git rev-parse --git-dir >/dev/null 2>&1 || { echo "FATAL: not a git repository: $REPO" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }

ALLOWED="storage/app/.gitignore
storage/app/private/.gitignore
storage/app/public/.gitignore"

echo "Tracked files under storage/app"
actual="$(git ls-files storage/app | sort)"
if [ "$actual" = "$ALLOWED" ]; then
  pass "only the three ignore files are tracked"
else
  fail "git tracks other files under storage/app. A box update cannot write there. Tracked now:
$actual"
fi

# The content of the three files as it was before (git blob ids at 902d65f07).
check_blob() { # check_blob <path> <blob id>
  local have
  have="$(git ls-files -s -- "$1" | awk '{print $2}')"
  [ "$have" = "$2" ] && pass "$1 is unchanged" || fail "$1 changed (blob $have, expected $2). A box update cannot write it."
}
if git cat-file -e 902d65f07 2>/dev/null; then
  while IFS= read -r path; do
    check_blob "$path" "$(git rev-parse "902d65f07:$path")"
  done <<< "$ALLOWED"
else
  echo "  NOTE: commit 902d65f07 is not in this clone; the content check is skipped."
fi

echo
if [ "$FAILS" -gt 0 ]; then echo "FAILED: $FAILS" >&2; exit 1; fi
echo "storage/app holds no new tracked file."
