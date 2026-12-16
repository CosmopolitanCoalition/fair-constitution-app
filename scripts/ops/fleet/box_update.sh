#!/usr/bin/env bash
#
# box_update.sh (W-0795, lane fleet). Updates the node on THIS box. It asks no question.
#
# Run it in the app folder of the box:
#   bash box_update.sh --to main [--box NAME] [--remote origin]
#   bash box_update.sh --state [--box NAME]
#
# The desk runs it through scripts/ops/fleet/fleet.py over ssh. It also runs by hand on the box.
#
# The steps of an update:
#   check_tree  the code has no local change. A dirty tree is refused, nothing changes.
#   record      the commit that runs now
#   fetch       the asked branch or commit. It must be a fast-forward of the commit that runs now.
#   batch       the newest migration batch, read before migrate
#   switch      the code moves to the new commit
#   packages    composer install when composer.lock changed, npm ci when package-lock.json changed
#   interface   the interface is built when its files changed (a copy of the old build is kept)
#   migrate     php artisan migrate --force
#   restart     app, then the caches, then horizon and scheduler
#   health      /up answers and node:version --json reports the new commit
#
# Any failed step after the switch rolls back by itself:
#   back_migrate  migrate:rollback of the ONE batch this run added. When it fails, the run stops
#                 and the box needs a person. Data is never dropped on the script's own judgement.
#   back_code     git reset --hard to the recorded commit
#   back_packages the packages of the old commit, when they changed
#   back_interface the saved interface build is put back, or rebuilt from the old code
#   back_restart  restart and caches
#   back_health   /up answers and node:version reports the old commit
#
# The last line on standard output is one line of JSON:
#   {"box","from","to","state","version","commit","healthy","seconds","step"}
# state: updated | unchanged | rolled_back | needs_person | refused (nothing was changed) | state
# Progress lines go to standard error. Exit code: 0 updated, unchanged or state; 1 rolled_back or
# refused; 2 needs_person.
#
# Sizing comes from the host (cores and memory). Every value has an env override:
#   BOX_UPDATE_SLOW          the time factor (default: from cores and memory)
#   BOX_UPDATE_TIMEOUT_<STEP> the time limit of one step in seconds (FETCH, PACKAGES, INTERFACE,
#                            MIGRATE, RESTART)
#   BOX_UPDATE_HEALTH_SECONDS how long the health check waits
#   BOX_UPDATE_TICK          seconds between the "still running" lines
#   BOX_UPDATE_BUILD_MB      the memory cap of the interface build
#   BOX_UPDATE_HEALTH_URL    the health address (default http://127.0.0.1:<NGINX_HOST_PORT>/up)
#   BOX_UPDATE_STATE_DIR     where the saved interface build is kept
#   BOX_UPDATE_FAIL_STEP     the proof switch: the named step fails on purpose (for example migrate,
#                            health, or back_migrate). Used by the desk to show the rollback.
set -uo pipefail

START_SECONDS=$SECONDS
MODE=update
BOX="$(hostname 2>/dev/null || echo box)"
TARGET=""
REMOTE=origin

while [ $# -gt 0 ]; do
  case "$1" in
    --to) TARGET="${2:-}"; shift 2 ;;
    --box) BOX="${2:-}"; shift 2 ;;
    --remote) REMOTE="${2:-}"; shift 2 ;;
    --state) MODE=state; shift ;;
    *) echo "Unknown option: $1" >&2; exit 64 ;;
  esac
done

# Names reach the JSON line and git: only plain characters are taken.
BOX="$(printf '%s' "$BOX" | tr -cd 'A-Za-z0-9._-' | cut -c1-63)"
[ -n "$BOX" ] || BOX=box
case "$REMOTE" in ''|-*|*[!A-Za-z0-9._-]*) echo "The remote name is not plain." >&2; exit 64 ;; esac
if [ "$MODE" = update ]; then
  case "$TARGET" in ''|-*|*..*|*[!A-Za-z0-9._/-]*) echo "Give --to with a branch or a commit." >&2; exit 64 ;; esac
fi

say() { printf '%s\n' "$*" >&2; }

# -- host sizing ---------------------------------------------------------------
CORES="$(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)"
case "$CORES" in ''|*[!0-9]*) CORES=1 ;; esac
[ "$CORES" -ge 1 ] || CORES=1
mem_field() { awk -v k="$1" '$1==k":" {print int($2/1024)}' /proc/meminfo 2>/dev/null; }
TOTAL_MB="$(mem_field MemTotal)"; TOTAL_MB="${TOTAL_MB:-0}"
# A slow box (few cores, little memory) gets more time for every step.
if [ -n "${BOX_UPDATE_SLOW:-}" ]; then
  SLOW="$BOX_UPDATE_SLOW"
else
  SLOW=1
  [ "$CORES" -lt 8 ] && SLOW=$((SLOW + 1))
  [ "$CORES" -lt 4 ] && SLOW=$((SLOW + 1))
  [ "$TOTAL_MB" -gt 0 ] && [ "$TOTAL_MB" -lt 4096 ] && SLOW=$((SLOW + 1))
fi
limit_for() { # step base_seconds
  local var="BOX_UPDATE_TIMEOUT_$(printf '%s' "$1" | tr 'a-z' 'A-Z')"
  local v="${!var:-}"
  if [ -n "$v" ]; then echo "$v"; else echo $(( $2 * SLOW )); fi
}
TICK="${BOX_UPDATE_TICK:-30}"
HEALTH_SECONDS="${BOX_UPDATE_HEALTH_SECONDS:-$(( 90 * SLOW ))}"
HEALTH_GAP=$(( HEALTH_SECONDS / 30 )); [ "$HEALTH_GAP" -ge 1 ] || HEALTH_GAP=1; [ "$HEALTH_GAP" -le 5 ] || HEALTH_GAP=5

env_value() { # the plain value of KEY in .env, never printed
  [ -f .env ] || return 0
  sed -n "s/^$1=[[:space:]]*//p" .env | tail -n 1 | tr -d '"'"'"' \r'
}
PORT="$(env_value NGINX_HOST_PORT)"
HEALTH_URL="${BOX_UPDATE_HEALTH_URL:-http://127.0.0.1:${PORT:-8080}/up}"
STATE_DIR="${BOX_UPDATE_STATE_DIR:-${XDG_STATE_HOME:-$HOME/.local/state}/statecraft-fleet}"
WORK="$(mktemp -d 2>/dev/null || echo "${TMPDIR:-/tmp}/box_update.$$")"
mkdir -p "$WORK"
trap 'rm -rf "$WORK"' EXIT

FROM=""; TO=""; STEP=""; NEW_BATCH=""; OLD_BATCH=""
DID_COMPOSER=0; DID_NPM=0; DID_BUILD=0; SAVED_BUILD=0

# -- running one command: time limit, "still running" lines, output kept in a log -----------
# run_cmd <name> <limit seconds> <command...>. The output is in $WORK/<name>.log.
run_cmd() {
  local name="$1" limit="$2"; shift 2
  local log="$WORK/$name.log" started=$SECONDS next="$TICK" el rc pid
  if [ "${BOX_UPDATE_FAIL_STEP:-}" = "$name" ]; then
    echo "Forced failure of the step $name (BOX_UPDATE_FAIL_STEP)." > "$log"
    return 99
  fi
  "$@" > "$log" 2>&1 < /dev/null &
  pid=$!
  while kill -0 "$pid" 2>/dev/null; do
    sleep 0.5
    el=$(( SECONDS - started ))
    if [ "$el" -ge "$limit" ]; then
      command -v pkill >/dev/null 2>&1 && pkill -TERM -P "$pid" 2>/dev/null
      kill "$pid" 2>/dev/null
      wait "$pid" 2>/dev/null
      echo "The step $name took longer than ${limit}s and was stopped." >> "$log"
      return 124
    fi
    if [ "$el" -ge "$next" ]; then
      say "  $name: still running, ${el}s"
      next=$(( next + TICK ))
    fi
  done
  wait "$pid"; rc=$?
  el=$(( SECONDS - started ))
  [ "$el" -ge "$TICK" ] && say "  $name: done in ${el}s"
  return "$rc"
}
log_tail() { tail -n 5 "$WORK/$1.log" 2>/dev/null | sed 's/^/    /' >&2; }
artisan() { docker compose exec -T app php artisan "$@"; }

# -- reading the box -------------------------------------------------------------
head_commit() { git rev-parse HEAD 2>/dev/null | tail -n 1; }
VERSION=""; SEEN_COMMIT=""
read_version() {
  VERSION=""; SEEN_COMMIT=""
  run_cmd version "$(limit_for restart 60)" artisan node:version --json || return 1
  local line
  line="$(grep '^{' "$WORK/version.log" | tail -n 1)"
  SEEN_COMMIT="$(printf '%s' "$line" | sed -n 's/.*"commit":"\([0-9a-f]*\)".*/\1/p')"
  VERSION="$(printf '%s' "$line" | sed -n 's/.*"version":"\([^"]*\)".*/\1/p')"
  return 0
}
# health <commit>: /up answers and node:version reports that commit, within the health window.
health() {
  local want="$1" started=$SECONDS
  while :; do
    if run_cmd up 30 curl -fsS -m 10 -o /dev/null "$HEALTH_URL" && read_version && [ "$SEEN_COMMIT" = "$want" ]; then
      return 0
    fi
    [ $(( SECONDS - started )) -ge "$HEALTH_SECONDS" ] && return 1
    sleep "$HEALTH_GAP"
  done
}
max_batch() { # the newest migration batch, from migrate:status ("[3] Ran")
  run_cmd "$1" "$(limit_for migrate 300)" artisan migrate:status || return 1
  local b
  b="$(grep -o '\[[0-9][0-9]*\]' "$WORK/$1.log" | tr -d '[]' | sort -n | tail -n 1)"
  echo "${b:-0}"
}
changed() { # changed <a> <b> <paths...>
  local a="$1" b="$2"; shift 2
  ! git diff --quiet "$a" "$b" -- "$@" 2>/dev/null
}
dev_profile() { case ",$(env_value COMPOSE_PROFILES)," in *",dev,"*) return 0 ;; esac; return 1; }

# -- the final line ----------------------------------------------------------------
finish() { # finish <state> <healthy true|false> <exit code>
  local state="$1" healthy="$2" code="$3" commit
  commit="$(head_commit)"
  printf '{"box":"%s","from":"%s","to":"%s","state":"%s","version":"%s","commit":"%s","healthy":%s,"seconds":%d,"step":"%s"}\n' \
    "$BOX" "$FROM" "$TO" "$state" "$VERSION" "$commit" "$healthy" $(( SECONDS - START_SECONDS )) "$STEP"
  exit "$code"
}

if [ ! -f artisan ] || [ ! -e .git ]; then
  say "This folder is not the app folder of a node."
  STEP=folder; finish needs_person false 2
fi

# -- state only ----------------------------------------------------------------------
if [ "$MODE" = state ]; then
  FROM="$(head_commit)"; TO="$FROM"; STEP=state
  if health "$FROM"; then finish state true 0; fi
  finish state false 0
fi

# refuse <message>: nothing was changed. The health of the running code is still read.
refuse() {
  say "$1"
  [ -n "$FROM" ] || FROM="$(head_commit)"
  if health "$FROM"; then finish refused true 1; fi
  finish refused false 1
}

# -- the rollback --------------------------------------------------------------------
build_interface() { # the build, with a memory cap from the free memory of the host
  local avail build_mb heap_mb
  avail="$(mem_field MemAvailable)"; avail="${avail:-0}"
  [ "$avail" -gt 0 ] || avail=$(( TOTAL_MB / 2 ))
  build_mb="${BOX_UPDATE_BUILD_MB:-$(( avail * 75 / 100 ))}"
  [ "$TOTAL_MB" -gt 0 ] && [ "$build_mb" -gt $(( TOTAL_MB * 75 / 100 )) ] && build_mb=$(( TOTAL_MB * 75 / 100 ))
  [ "$build_mb" -ge 256 ] || build_mb=256
  heap_mb=$(( build_mb * 75 / 100 ))
  say "  Building the interface (memory cap ${build_mb}m, node heap ${heap_mb}m)."
  run_cmd "$1" "$(limit_for interface 900)" \
    env MEM_VITE="${build_mb}m" docker compose run --rm --no-deps -e NODE_OPTIONS="--max-old-space-size=${heap_mb}" vite npm run build || return 1
  rm -f public/hot
}
restart_all() { # restart_all <name>: app, its caches, then the queue and the scheduler
  run_cmd "$1" "$(limit_for restart 300)" docker compose restart app || return 1
  run_cmd "$1_caches" "$(limit_for restart 300)" artisan optimize:clear || return 1
  if [ "$HAD_CONFIG_CACHE" = 1 ]; then
    run_cmd "$1_config" "$(limit_for restart 300)" artisan config:cache || return 1
  fi
  run_cmd "$1_workers" "$(limit_for restart 300)" docker compose restart horizon scheduler || return 1
}
needs_person() {
  say "THIS BOX NEEDS A PERSON. The step $STEP failed during the rollback. Nothing more was done."
  log_tail "$STEP"
  read_version || true
  finish needs_person false 2
}
roll_back() {
  local failed="$STEP"
  say "The step $failed failed. Rolling back to ${FROM:0:12}."
  log_tail "$failed"
  if [ -n "$OLD_BATCH" ]; then
    STEP=back_batch
    NEW_BATCH="$(max_batch back_batch)" || needs_person
    if [ "$NEW_BATCH" -gt "$OLD_BATCH" ]; then
      if [ "$NEW_BATCH" -ne $(( OLD_BATCH + 1 )) ]; then
        say "  More than one new migration batch is on the box. It is not rolled back by a script."
        needs_person
      fi
      STEP=back_migrate
      run_cmd back_migrate "$(limit_for migrate 1800)" artisan migrate:rollback --batch="$NEW_BATCH" --force || needs_person
      say "  The database changes of batch $NEW_BATCH were taken back."
    fi
  fi
  STEP=back_code
  run_cmd back_code 120 git reset --hard -q "$FROM" || needs_person
  if [ "$DID_COMPOSER" = 1 ]; then
    STEP=back_packages
    run_cmd back_packages "$(limit_for packages 900)" docker compose exec -T app composer install --no-interaction --prefer-dist --optimize-autoloader || needs_person
  fi
  if [ "$DID_NPM" = 1 ]; then
    STEP=back_npm
    run_cmd back_npm "$(limit_for packages 900)" docker compose run --rm --no-deps vite npm ci --no-audit --no-fund || needs_person
  fi
  if [ "$DID_BUILD" = 1 ]; then
    STEP=back_interface
    if [ "$SAVED_BUILD" = 1 ] && rm -rf public/build 2>/dev/null && cp -a "$STATE_DIR/build.prev" public/build 2>/dev/null; then
      say "  The saved interface build is back."
    else
      say "  The saved interface build could not be put back. Building it from the old code."
      build_interface back_interface || needs_person
    fi
  fi
  STEP=back_restart
  restart_all back_restart || needs_person
  STEP=back_health
  if health "$FROM"; then
    STEP="$failed"
    say "Rolled back. The box runs ${FROM:0:12} again."
    finish rolled_back true 1
  fi
  needs_person
}
step_or_roll() { "$@" || roll_back; }

# -- the update -----------------------------------------------------------------------
HAD_CONFIG_CACHE=0; [ -f bootstrap/cache/config.php ] && HAD_CONFIG_CACHE=1

STEP=check_tree
if ! run_cmd check_tree 120 git status --porcelain --untracked-files=no; then
  say "git status failed."; log_tail check_tree; finish refused false 1
fi
if [ -s "$WORK/check_tree.log" ]; then
  refuse "The code on this box has local changes. Nothing was changed. A person must keep or drop them first."
fi

STEP=record
FROM="$(head_commit)"
[ -n "$FROM" ] || { say "The current commit could not be read."; finish refused false 1; }
say "Box $BOX runs ${FROM:0:12}."

STEP=fetch
if run_cmd fetch "$(limit_for fetch 300)" git fetch -q "$REMOTE" "$TARGET"; then
  TO="$(git rev-parse FETCH_HEAD 2>/dev/null | tail -n 1)"
elif printf '%s' "$TARGET" | grep -Eq '^[0-9a-f]{7,40}$' && run_cmd fetch "$(limit_for fetch 300)" git fetch -q "$REMOTE"; then
  TO="$(git rev-parse --verify -q "$TARGET^{commit}" 2>/dev/null | tail -n 1)"
fi
if [ -z "$TO" ]; then
  log_tail fetch
  refuse "The code $TARGET could not be fetched. Nothing was changed."
fi

if [ "$TO" = "$FROM" ]; then
  STEP=health
  say "The box already runs ${TO:0:12}."
  if health "$FROM"; then finish unchanged true 0; fi
  finish unchanged false 0
fi
if ! git merge-base --is-ancestor "$FROM" "$TO" 2>/dev/null; then
  refuse "${TO:0:12} is not a fast-forward of ${FROM:0:12}. Nothing was changed."
fi
say "Updating to ${TO:0:12}."

STEP=batch
OLD_BATCH_READ="$(max_batch batch)" || { log_tail batch; refuse "The migration batch could not be read. Nothing was changed."; }

STEP=switch
if git symbolic-ref -q HEAD >/dev/null 2>&1; then
  step_or_roll run_cmd switch 120 git merge --ff-only -q "$TO"
else
  step_or_roll run_cmd switch 120 git checkout -q --detach "$TO"
fi

STEP=packages
if changed "$FROM" "$TO" composer.lock; then
  DID_COMPOSER=1
  step_or_roll run_cmd packages "$(limit_for packages 900)" docker compose exec -T app composer install --no-interaction --prefer-dist --optimize-autoloader
fi
if changed "$FROM" "$TO" package-lock.json; then
  DID_NPM=1
  step_or_roll run_cmd packages "$(limit_for packages 900)" docker compose run --rm --no-deps vite npm ci --no-audit --no-fund
fi

STEP=interface
if dev_profile; then
  say "  Developer profile: the Vite dev server serves the interface. No build."
elif [ "${BOX_UPDATE_FAIL_STEP:-}" = interface ] || changed "$FROM" "$TO" resources/js resources/css package.json package-lock.json vite.config.js || [ ! -f public/build/manifest.json ]; then
  if [ -d public/build ]; then
    mkdir -p "$STATE_DIR" && rm -rf "$STATE_DIR/build.prev" && cp -a public/build "$STATE_DIR/build.prev" && SAVED_BUILD=1
  fi
  DID_BUILD=1
  step_or_roll build_interface interface
fi

STEP=migrate
OLD_BATCH="$OLD_BATCH_READ"
step_or_roll run_cmd migrate "$(limit_for migrate 1800)" artisan migrate --force

STEP=restart
step_or_roll restart_all restart

STEP=health
if [ "${BOX_UPDATE_FAIL_STEP:-}" = health ] || ! health "$TO"; then
  say "The node did not answer with ${TO:0:12} in time."
  roll_back
fi

STEP=done
say "Updated. The box runs ${TO:0:12}."
finish updated true 0
