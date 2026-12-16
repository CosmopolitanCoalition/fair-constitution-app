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
#   back_wait     after a step ran out of time: wait until no migration runs in the app container.
#                 When one still runs, the box needs a person.
#   back_batch    the newest batch. When artisan does not start on the new code, the code and the
#                 packages go back first and the batch is read with the old code (back_batch_old).
#                 A batch the old code cannot take back needs a person.
#   back_migrate  migrate:rollback of the ONE batch this run added. When it fails, the run stops
#                 and the box needs a person. Data is never dropped on the script's own judgement.
#   back_code     git reset --hard to the recorded commit
#   back_packages the packages of the old commit, when they changed
#   back_interface the saved interface build and locale files (public/build, public/i18n) are put
#                 back, or rebuilt from the old code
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
#   BOX_UPDATE_BUILD_MB      the memory cap of the interface build (default: 75% of free memory,
#                            between 1536 and 6144 MB; a failed build retries with the workers stopped)
#   BOX_UPDATE_QUIET_SECONDS how long the rollback waits for a stopped migration to end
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
TIMED_OUT=""
run_cmd() {
  local name="$1" limit="$2"; shift 2
  local log="$WORK/$name.log" started=$SECONDS next="$TICK" el rc pid
  if [ "${BOX_UPDATE_FAIL_STEP:-}" = "$name" ]; then
    echo "Forced failure of the step $name (BOX_UPDATE_FAIL_STEP)." > "$log"
    return 99
  fi
  # A command inside the app container gets the same limit there (see in_app).
  RUN_LIMIT="$limit"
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
      TIMED_OUT="$name"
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
# Stopping "docker compose exec" on the box does not stop the process inside the container.
# So the command in the container carries its own time limit (coreutils timeout in the app
# image), and after a step timed out the rollback waits until the container is quiet.
RUN_LIMIT=600
in_app() { docker compose exec -T app timeout -k 20 "$RUN_LIMIT" "$@"; }
artisan() { in_app php artisan "$@"; }
# app_quiet: no migration command runs in the app container. Fails when it cannot be read.
app_quiet() {
  local top
  top="$(docker compose top app 2>/dev/null)" || return 1
  ! printf '%s\n' "$top" | grep -q 'artisan migrate'
}
QUIET_SECONDS="${BOX_UPDATE_QUIET_SECONDS:-$(( 60 * SLOW ))}"
wait_app_quiet() {
  local started=$SECONDS
  while :; do
    app_quiet && return 0
    [ $(( SECONDS - started )) -ge "$QUIET_SECONDS" ] && return 1
    sleep 2
  done
}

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
in_vite() { docker compose run --rm --no-deps vite timeout -k 20 "$RUN_LIMIT" "$@"; }
# The memory cap of the interface build, the same way get-started.sh reads it: 75% of the memory
# free at this moment, between 1536 MB and 6144 MB. A production build of this interface needs
# about 1 GB of heap and peaked at 2.3 GB on a blank 8 GB machine (get-started.sh, 2026-12-16).
BUILD_MB=0; HEAP_MB=0
interface_caps() {
  local avail
  avail="$(mem_field MemAvailable)"; avail="${avail:-0}"
  [ "$avail" -gt 0 ] || avail=$(( ${TOTAL_MB:-0} > 0 ? TOTAL_MB / 2 : 2048 ))
  BUILD_MB="${BOX_UPDATE_BUILD_MB:-$(( avail * 75 / 100 ))}"
  if [ -z "${BOX_UPDATE_BUILD_MB:-}" ]; then
    [ "$BUILD_MB" -ge 1536 ] || BUILD_MB=1536
    [ "$BUILD_MB" -le 6144 ] || BUILD_MB=6144
  fi
  HEAP_MB=$(( BUILD_MB * 75 / 100 ))
}
run_build() { # run_build <name>
  say "  Building the interface (memory cap ${BUILD_MB}m, node heap ${HEAP_MB}m)."
  run_cmd "$1" "$(limit_for interface 900)" \
    env MEM_VITE="${BUILD_MB}m" docker compose run --rm --no-deps -e NODE_OPTIONS="--max-old-space-size=${HEAP_MB}" \
    vite timeout -k 20 "$(limit_for interface 900)" npm run build
}
build_interface() { # build_interface <name>. When the build fails, the workers stop for one more try.
  if [ "${BOX_UPDATE_FAIL_STEP:-}" = "$1" ]; then
    echo "Forced failure of the step $1 (BOX_UPDATE_FAIL_STEP)." > "$WORK/$1.log"
    return 99
  fi
  interface_caps
  if run_build "$1"; then rm -f public/hot; return 0; fi
  say "  The interface build did not finish. The workers stop for one more try with more memory."
  run_cmd "$1_stop" "$(limit_for restart 300)" docker compose stop horizon scheduler etl || true
  interface_caps
  if run_build "$1_retry"; then
    rm -f public/hot
    run_cmd "$1_start" "$(limit_for restart 300)" docker compose start horizon scheduler etl || true
    return 0
  fi
  run_cmd "$1_start" "$(limit_for restart 300)" docker compose start horizon scheduler etl || true
  cp "$WORK/$1_retry.log" "$WORK/$1.log" 2>/dev/null
  return 1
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
CODE_BACK=0; PACKAGES_BACK=0
back_code() {
  [ "$CODE_BACK" = 1 ] && return 0
  STEP=back_code
  run_cmd back_code 120 git reset --hard -q "$FROM" || needs_person
  CODE_BACK=1
}
back_packages() {
  [ "$PACKAGES_BACK" = 1 ] && return 0
  if [ "$DID_COMPOSER" = 1 ]; then
    STEP=back_packages
    run_cmd back_packages "$(limit_for packages 900)" in_app composer install --no-interaction --prefer-dist --optimize-autoloader || needs_person
  fi
  if [ "$DID_NPM" = 1 ]; then
    STEP=back_npm
    run_cmd back_npm "$(limit_for packages 900)" in_vite npm ci --no-audit --no-fund || needs_person
  fi
  PACKAGES_BACK=1
}
roll_back() {
  local failed="$STEP"
  say "The step $failed failed. Rolling back to ${FROM:0:12}."
  log_tail "$failed"
  if [ "$TIMED_OUT" = migrate ]; then
    # The step was stopped on the box. Its process in the container may still run.
    STEP=back_wait
    say "  Waiting until no migration runs in the app container."
    if ! wait_app_quiet; then
      echo "A migration still runs in the app container, or the container could not be read." > "$WORK/back_wait.log"
      needs_person
    fi
  fi
  if [ -n "$OLD_BATCH" ]; then
    STEP=back_batch
    if NEW_BATCH="$(max_batch back_batch)"; then
      if [ "$NEW_BATCH" -gt "$OLD_BATCH" ]; then
        if [ "$NEW_BATCH" -ne $(( OLD_BATCH + 1 )) ]; then
          say "  More than one new migration batch is on the box. It is not rolled back by a script."
          needs_person
        fi
        STEP=back_migrate
        run_cmd back_migrate "$(limit_for migrate 1800)" artisan migrate:rollback --batch="$NEW_BATCH" --force || needs_person
        say "  The database changes of batch $NEW_BATCH were taken back."
      fi
    else
      # artisan does not start on the new code (a parse error, a bad provider, a bad config).
      # The batch is read again with the old code. When the new code added no batch, this is a
      # plain code rollback. A batch the old code cannot take back needs a person.
      say "  The migration batch cannot be read with the new code. It is read again with the old code."
      back_code
      back_packages
      STEP=back_batch_old
      NEW_BATCH="$(max_batch back_batch_old)" || needs_person
      if [ "$NEW_BATCH" -gt "$OLD_BATCH" ]; then
        echo "The new code added batch $NEW_BATCH, but artisan does not start on the new code. Its migrations are not in the old code." > "$WORK/back_batch_old.log"
        needs_person
      fi
    fi
  fi
  back_code
  back_packages
  if [ "$DID_BUILD" = 1 ]; then
    STEP=back_interface
    if [ "$SAVED_BUILD" = 1 ] && restore_saved_build; then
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

# The build writes public/build and the locale files in public/i18n (vite.config.js runs
# scripts/i18n/bundle_locales.mjs, which also deletes stale locale files). Both are ignored by
# git, so both are saved before a build and put back on a rollback.
save_build() {
  SAVED_BUILD=0
  mkdir -p "$STATE_DIR" || return 1
  rm -rf "$STATE_DIR/build.prev" "$STATE_DIR/i18n.prev" "$STATE_DIR/i18n.absent" || return 1
  cp -a public/build "$STATE_DIR/build.prev" || return 1
  if [ -d public/i18n ]; then
    cp -a public/i18n "$STATE_DIR/i18n.prev" || return 1
  else
    : > "$STATE_DIR/i18n.absent" || return 1
  fi
  SAVED_BUILD=1
}
restore_saved_build() {
  rm -rf public/build && cp -a "$STATE_DIR/build.prev" public/build || return 1
  rm -rf public/i18n || return 1
  if [ -d "$STATE_DIR/i18n.prev" ]; then
    cp -a "$STATE_DIR/i18n.prev" public/i18n || return 1
  elif [ ! -f "$STATE_DIR/i18n.absent" ]; then
    return 1
  fi
}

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
  step_or_roll run_cmd packages "$(limit_for packages 900)" in_app composer install --no-interaction --prefer-dist --optimize-autoloader
fi
if changed "$FROM" "$TO" package-lock.json; then
  DID_NPM=1
  step_or_roll run_cmd packages "$(limit_for packages 900)" in_vite npm ci --no-audit --no-fund
fi

STEP=interface
if dev_profile; then
  say "  Developer profile: the Vite dev server serves the interface. No build."
elif [ "${BOX_UPDATE_FAIL_STEP:-}" = interface ] || changed "$FROM" "$TO" resources/js resources/css package.json package-lock.json vite.config.js scripts/i18n || [ ! -f public/build/manifest.json ]; then
  if [ -d public/build ]; then save_build || say "  The interface build could not be saved. A rollback builds it from the old code."; fi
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
