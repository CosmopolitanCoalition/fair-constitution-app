#!/usr/bin/env bash
# The role users of box_test_users.sh (plan item PLAN-user-types, row W-0795), with a stand-in for docker.
#
#   bash tests/deploy/test_box_test_users.sh
#
# (1) "roles" takes the lines the command wrote in the container into the users file: mode 600, one
#     line per kind, the other kinds stay, a kind that comes again is replaced.
# (2) no password reaches the output, and the file in the container is removed.
# (3) a refused command (a live box) leaves the users file as it was; so does a run that found nobody.
# (4) a value with a sign of the shell is refused before the container is asked.
set -uo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"
WS="$(mktemp -d)"; trap 'rm -rf "$WS"' EXIT
fails=0; n=0
ok() { n=$((n + 1)); if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: wanted [$3], got [$2]"; fails=$((fails + 1)); fi; }
mkdir -p "$WS/bin" "$WS/app" "$WS/in"; : > "$WS/app/artisan"
cat > "$WS/bin/docker" <<'STUB'
#!/usr/bin/env bash
# ps names the container; exec runs php (the stand-in command), cat and rm on the folder $WS/in.
echo "$*" >> "$WS/calls"
case "$1" in
  compose) exit 1 ;;
  ps) echo fc_app; exit 0 ;;
  exec) while [ "$1" != fc_app ]; do shift; done; shift ;;
esac
case "$1" in
  php) for a in "$@"; do case "$a" in --out=*) f="$WS/in/$(basename "${a#--out=}")" ;; esac; done
       [ "${STUB_REFUSE:-}" = yes ] && { echo "REFUSED"; exit 1; }
       cp "$WS/lines" "$f"; printf 'speaker\tfound\tR-09,R-10\n' ;;
  cat) cat "$WS/in/$(basename "$2")" ;;
  rm) rm -f "$WS/in/$(basename "$3")" ;;
esac
STUB
chmod +x "$WS/bin/docker"
export WS PATH="$WS/bin:$PATH" BOX_TEST_USERS_FILE="$WS/users"
run() { (cd "$WS/app" && bash "$REPO/scripts/ops/fleet/box_test_users.sh" "$@") > "$WS/out" 2>&1; }

printf 'owner\towner@example.org\told-owner\nspeaker\tx@demo.invalid\told-speaker\n' > "$WS/users"; chmod 600 "$WS/users"
printf 'speaker\tsim-1@demo.invalid\tnew-speaker\tR-09,R-10\njudge\tsim-2@demo.invalid\tnew-judge\tR-19\n' > "$WS/lines"
run roles --fill --place riverton; ok "roles runs" "$?" 0
ok "one line per kind, the owner stays" "$(cut -f1 "$WS/users" | tr '\n' ' ')" "owner speaker judge "
ok "the speaker is the new one, with the roles" "$(awk -F'\t' '$1 == "speaker" { print $3, $4 }' "$WS/users")" "new-speaker R-09,R-10"
[ "$(uname -s | cut -c1-5)" = MINGW ] || ok "mode 600" "$(stat -c %a "$WS/users")" 600
ok "no password in the output" "$(grep -c 'new-\|old-\|sim-' "$WS/out")" 0
ok "nothing is left in the container" "$(ls "$WS/in" | wc -l | tr -d ' ')" 0
ok "the command got the place" "$(grep -c 'demo:role-users --out=/tmp/role-users-[0-9a-f]* --fill --place riverton' "$WS/calls")" 1

cp "$WS/users" "$WS/kept"
STUB_REFUSE=yes run roles; ok "a refused box fails" "$?" 1
ok "a refused box changes nothing" "$(cmp "$WS/users" "$WS/kept" && echo same)" same
: > "$WS/lines"; run roles; ok "a run that found nobody" "$(cmp "$WS/users" "$WS/kept" && echo same)" same
: > "$WS/calls"; run roles --place 'x;id'; ok "a value with a sign of the shell is refused" "$?" 2
ok "the container was not asked" "$(wc -l < "$WS/calls" | tr -d ' ')" 0
run list; ok "list names the kinds only" "$(tr '\n' ' ' < "$WS/out")" "$([ "$(uname -s | cut -c1-5)" = MINGW ] && [ "$(stat -c %a "$WS/users")" != 600 ] && printf 'The file is not mode 600. Run: chmod 600 %s ' "$WS/users")owner speaker judge "
echo "$n checks, $fails failed"; [ "$fails" = 0 ]
