#!/usr/bin/env bash
# box_test_users.sh - the test users of a box, for the test harness of the desk (work row W-0795).
#
# It runs ON A BOX, in the app folder of the node. It keeps one file, ~/.statecraft-test-users,
# mode 600, one line per kind of test user: kind, sign-in name, password, separated by tabs.
# desk_walk.mjs reads that file over SSH and types the two values into the sign-in page.
# Every password is made on the box from random bytes. Nothing of the file is ever printed.
#
#   bash box_test_users.sh list             the kinds the file holds (the kinds only)
#   bash box_test_users.sh make <kind>      make an account for that kind (for example resident,
#                                           member, guest) with a generated name and password
#   bash box_test_users.sh adopt <kind> <sign-in name> <file>
#                                           take an account that exists: its password is the first
#                                           line of <file> (mode 600), for example the owner account
#                                           of a test box with ~/.statecraft-test-owner
#   bash box_test_users.sh roles [--fill] [--place <slug>] [--kinds a,b]
#                                           one made-up person per role (speaker, judge, governor ...):
#                                           php artisan demo:role-users on a demo class box. Each one gets
#                                           a new password. --fill makes missing offices through the forms.
#                                           A fourth column keeps the roles of the person.
#   bash box_test_users.sh drop <kind>      take the line of that kind out of the file (the account stays)
#
# The desk sends it like the update script: ssh <box> 'cd <app folder> && bash -s -- make resident' < box_test_users.sh
# An account made here is a plain account with no role and no residency: a role comes from records,
# and "roles" takes the people who hold one.
# Use it on a test box or a demo box only. It refuses a box whose .env says APP_ENV=production
# unless BOX_TEST_USERS_ALLOW=yes is set by the person who owns the box.
set -uo pipefail
umask 077
FILE="${BOX_TEST_USERS_FILE:-$HOME/.statecraft-test-users}"
say() { printf '%s\n' "$*" >&2; }
kind_ok() { case "$1" in ''|*[!a-z0-9_-]*) return 1 ;; esac; [ "${#1}" -le 32 ]; }
keep_mode() { touch "$FILE" && chmod 600 "$FILE"; }
without() { # the file without the line of that kind
  [ -f "$FILE" ] || return 0
  awk -F'\t' -v k="$1" '$1 != k' "$FILE" > "$FILE.new" && chmod 600 "$FILE.new" && mv "$FILE.new" "$FILE"
}
# The app container: the compose service "app", or (a box whose account cannot read the compose
# settings) the running container named by BOX_TEST_USERS_CONTAINER or the one whose name ends in app.
find_app() {
  if docker compose ps -q app >/dev/null 2>&1 && [ -n "$(docker compose ps -q app 2>/dev/null)" ]; then
    in_app() { docker compose exec -T -e DESK_TEST_LOGIN -e DESK_TEST_SECRET -e DESK_TEST_KIND app "$@"; }
  else
    box="${BOX_TEST_USERS_CONTAINER:-$(docker ps --format '{{.Names}}' 2>/dev/null | grep -E '(^|[-_])app(-1)?$' | head -n 1)}"
    [ -n "$box" ] || { say "The app container of the node was not found."; exit 1; }
    in_app() { docker exec -i -e DESK_TEST_LOGIN -e DESK_TEST_SECRET -e DESK_TEST_KIND "$box" "$@"; }
  fi
}
cmd="${1:-}"; kind="${2:-}"
case "$cmd" in
  list)
    [ -f "$FILE" ] || { echo "no test users on this box"; exit 0; }
    [ "$(stat -c %a "$FILE" 2>/dev/null)" = 600 ] || say "The file is not mode 600. Run: chmod 600 $FILE"
    cut -f1 "$FILE"
    ;;
  make)
    kind_ok "$kind" || { say "make needs a kind in small letters, for example resident"; exit 2; }
    [ -f artisan ] || { say "Run this in the app folder of the node."; exit 2; }
    if grep -q '^APP_ENV=production' .env 2>/dev/null && [ "${BOX_TEST_USERS_ALLOW:-}" != yes ]; then
      say "This box is a live box (APP_ENV=production). No test user is made here."; exit 1
    fi
    rand="$(head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    login="desk-$kind-${rand:0:8}@example.org"
    secret="${rand:8:32}Aa1!"
    # The two values go to the app in the environment of the command, never on a command line.
    find_app
    if ! DESK_TEST_LOGIN="$login" DESK_TEST_SECRET="$secret" DESK_TEST_KIND="$kind" \
        in_app php artisan tinker --execute='
          $u = \App\Models\User::create(["name" => "Desk test ".getenv("DESK_TEST_KIND"), "display_name" => "Desk test ".getenv("DESK_TEST_KIND"), "email" => getenv("DESK_TEST_LOGIN"), "password" => getenv("DESK_TEST_SECRET"), "terms_accepted_at" => now()]);
          $u->forceFill(["email_verified_at" => now()])->save();
          echo "made";' 2>/dev/null | grep -q made; then
      say "The account was not made."; exit 1
    fi
    keep_mode; without "$kind"
    printf '%s\t%s\t%s\n' "$kind" "$login" "$secret" >> "$FILE"
    echo "made a test user of the kind $kind"
    ;;
  roles)
    shift
    [ -f artisan ] || { say "Run this in the app folder of the node."; exit 2; }
    for a in "$@"; do case "$a" in *[!A-Za-z0-9_,=-]*) say "The value $a holds a sign that is not allowed."; exit 2 ;; esac; done
    find_app
    # The command writes the sign-in lines to a new file inside the container (mode 600). They come
    # out through a pipe into the users file and the file in the container is removed, also on a stop.
    # The command itself refuses a box that is not a demo class box.
    inside="/tmp/role-users-$(head -c 16 /dev/urandom | od -An -tx1 | tr -d ' \n')"
    trap 'in_app rm -f "$inside" >/dev/null 2>&1' EXIT
    in_app php "${BOX_TEST_USERS_ARTISAN:-artisan}" demo:role-users --out="$inside" "$@" </dev/null || exit 1
    keep_mode
    fresh="$FILE.roles"; : > "$fresh"; chmod 600 "$fresh"
    in_app cat "$inside" </dev/null > "$fresh" || { rm -f "$fresh"; say "The sign-in lines were not read."; exit 1; }
    awk -F'\t' 'FILENAME == ARGV[1] { new[$1] = 1; next } !($1 in new)' "$fresh" "$FILE" > "$FILE.new" && cat "$fresh" >> "$FILE.new" \
      && chmod 600 "$FILE.new" && mv "$FILE.new" "$FILE"
    n="$(grep -c . "$fresh")"; rm -f "$fresh"
    echo "the users file holds $n role users of this run"
    ;;
  adopt)
    login="${3:-}"; from="${4:-}"
    kind_ok "$kind" || { say "adopt needs a kind in small letters"; exit 2; }
    [ -n "$login" ] && [ -r "$from" ] || { say "adopt needs a sign-in name and a file that holds the password"; exit 2; }
    [ "$(stat -c %a "$from" 2>/dev/null)" = 600 ] || { say "The password file is not mode 600."; exit 1; }
    case "$login" in *$'\t'*) say "The sign-in name holds a tab."; exit 2 ;; esac
    keep_mode; without "$kind"
    printf '%s\t%s\t%s\n' "$kind" "$login" "$(head -n 1 "$from" | tr -d '\r\n')" >> "$FILE"
    echo "took the account for the kind $kind"
    ;;
  drop)
    kind_ok "$kind" || { say "drop needs a kind"; exit 2; }
    without "$kind"; echo "the kind $kind is out of the file"
    ;;
  *) say "use: box_test_users.sh list | make <kind> | roles [--fill] [--place <slug>] [--kinds a,b] | adopt <kind> <sign-in name> <file> | drop <kind>"; exit 2 ;;
esac
