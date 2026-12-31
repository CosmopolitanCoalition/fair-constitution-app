#!/usr/bin/env bash
#
# box_update.sh (W-0795, lane fleet). Updates the node on THIS box. It asks no question.
#
# Run it in the app folder of the box:
#   bash box_update.sh --to main [--box NAME] [--remote origin]
#   bash box_update.sh --state [--box NAME]
#   bash box_update.sh --to main --build-archive /path/to/interface.tar.gz
#
# The desk runs it through scripts/ops/fleet/fleet.py over ssh. It also runs by hand on the box.
# One update at a time runs in one app folder: a second one is refused and changes nothing.
#
# The steps of an update:
#   lock        no other update runs in this app folder. Otherwise refused, nothing changes.
#   check_tree  the code has no local change. A dirty tree is refused, nothing changes.
#   record      the commit that runs now
#   fetch       the asked branch or commit. It must be a fast-forward of the commit that runs now.
#   batch       the newest migration batch, read before migrate
#   switch      the code moves to the new commit
#   packages    composer install when composer.lock changed, npm ci when package-lock.json changed
#   interface   the interface is built when its files changed (a copy of the old build is kept).
#               With --build-archive the box builds nothing: it puts in the interface that the
#               control machine built for the same commit (for a box with too little memory).
#   migrate     php artisan migrate --force
#   restart     app, then the caches, then horizon and scheduler. The web server is made again when
#               its settings files (docker/nginx) are not the ones it runs with
#   health      /up answers and node:version --json reports the new commit
#
# A failed lock, check_tree, fetch or batch step is refused: nothing was changed, so the box keeps
# its former commit and its former migration batch.
# Any failed step from the switch on rolls back by itself:
#   back_wait     after a step ran out of time: wait until no migration runs in the app container.
#                 When one still runs, the box needs a person.
#   back_batch    the newest batch. When artisan does not start on the new code, the code and the
#                 packages go back first and the batch is read with the old code (back_batch_old).
#                 A batch the old code cannot take back needs a person.
#   back_migrate  migrate:rollback of the ONE batch this run added. When it fails, the run stops
#                 and the box needs a person. Data is never dropped on the script's own judgement.
#   back_code     git reset --hard to the recorded commit, then the files a failed switch wrote are
#                 removed: only the paths the new commit adds that were not on disk before the
#                 switch (they were untracked then). Never a blanket clean.
#   back_packages the packages of the old commit, when they changed
#   back_interface the saved interface build and locale files (public/build, public/i18n) are put
#                 back, or rebuilt from the old code
#   back_restart  restart and caches
#   back_health   /up answers and node:version reports the old commit
#
# The last line on standard output is one line of JSON:
#   {"box","from","to","state","version","commit","healthy","seconds","step"}
# A folder with no .env and with a room service is a helper box (a satellite): the code and the room services only.
# --state adds: "kind" (node or satellite; a satellite also "services"), "pending" (database changes that did not run, -1 = not read), "tree" (clean or
# N_changed) and "display" (the path of the page the display shows, on, or none).
# state: updated | unchanged | rolled_back | needs_person | refused (nothing was changed) | state
# Progress lines go to standard error. Exit code: 0 updated, unchanged or state; 1 rolled_back or
# refused; 2 needs_person.
# The run that holds the lock also keeps its lines and its final JSON line in update.log in the
# state folder of the app folder (see BOX_UPDATE_STATE_DIR). When the link to the control machine
# ends, the run goes on to its end (an update or a rollback) and writes only to that log. --state
# prints the final line of the last update, or says that it has none yet.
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
#   BOX_UPDATE_STATE_DIR     the folder for the saved interface build and the lock. Each app folder
#                            gets its own place in it, so two app folders of one account never share.
#   BOX_UPDATE_FAIL_STEP     the proof switch: the named step fails on purpose. Used by the desk to
#                            show the rollback. The steps switch, packages, interface, migrate and
#                            restart fail AFTER their work ran, so the rollback really takes it back
#                            (migrate:rollback of the new batch for migrate). lock, check_tree, fetch
#                            and batch fail before their work and are refused. A rollback step such as
#                            back_migrate fails before its work and shows the needs_person stop.
set -uo pipefail

START_SECONDS=$SECONDS
MODE=update
BOX="$(hostname 2>/dev/null || echo box)"
TARGET=""
REMOTE=origin

BUILD_ARCHIVE=""
while [ $# -gt 0 ]; do
  case "$1" in
    --to) TARGET="${2:-}"; shift 2 ;;
    --box) BOX="${2:-}"; shift 2 ;;
    --remote) REMOTE="${2:-}"; shift 2 ;;
    --state) MODE=state; shift ;;
    --build-archive) BUILD_ARCHIVE="${2:-}"; shift 2 ;;
    *) echo "Unknown option: $1" >&2; exit 64 ;;
  esac
done
case "$BUILD_ARCHIVE" in
  '') ;;
  -*|*..*|*[!A-Za-z0-9._/~-]*) echo "The path of the built interface is not plain." >&2; exit 64 ;;
esac

# Names reach the JSON line and git: only plain characters are taken.
BOX="$(printf '%s' "$BOX" | tr -cd 'A-Za-z0-9._-' | cut -c1-63)"
[ -n "$BOX" ] || BOX=box
case "$REMOTE" in ''|-*|*[!A-Za-z0-9._-]*) echo "The remote name is not plain." >&2; exit 64 ;; esac
if [ "$MODE" = update ]; then
  case "$TARGET" in ''|-*|*..*|*[!A-Za-z0-9._/-]*) echo "Give --to with a branch or a commit." >&2; exit 64 ;; esac
fi

# Progress goes to standard error and, once the lock is taken, to the log of this app folder
# ($STATE_DIR/update.log). When the desk link ends (ssh stopped, or the keep-alive gave up), a write
# to standard error fails. The script does not stop then: it writes only to the log from that point
# and ends its update or its rollback. A hang-up is ignored, also by the steps the script starts.
RUN_LOG=""; LINK_GONE=0; LINK_MOVED=0
say() {
  if [ "$LINK_GONE" = 0 ] && ! printf '%s\n' "$*" >&2 2>/dev/null; then LINK_GONE=1; fi
  [ -z "$RUN_LOG" ] || printf '%s\n' "$*" >> "$RUN_LOG" 2>/dev/null
  if [ "$LINK_GONE" = 1 ] && [ "$LINK_MOVED" = 0 ]; then
    # From here on, every other write of the script goes to the log (or nowhere before the lock).
    LINK_MOVED=1
    exec 1>>"${RUN_LOG:-/dev/null}" 2>&1
    say "The link to the control machine ended. The run goes on. Its lines are in this log."
  fi
  return 0
}
# A failed write to the closed link sets the flag; the signal alone does not end the script.
trap 'LINK_GONE=1' PIPE
trap '' HUP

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
# The value may hold the address the port is bound to (127.0.0.1:8080, a box behind a tunnel) and a remark.
PORT="$(env_value NGINX_HOST_PORT | sed 's/#.*//; s/.*://' | tr -cd '0-9')"
HEALTH_URL="${BOX_UPDATE_HEALTH_URL:-http://127.0.0.1:${PORT:-8080}/up}"
STATE_BASE="${BOX_UPDATE_STATE_DIR:-${XDG_STATE_HOME:-$HOME/.local/state}/statecraft-fleet}"
# One place per app folder: the folder name plus a checksum of its full path.
APP_DIR="$(pwd -P 2>/dev/null || pwd)"
APP_KEY="$(basename "$APP_DIR" | tr -cd 'A-Za-z0-9._-' | cut -c1-40)-$(printf '%s' "$APP_DIR" | cksum | cut -d' ' -f1)"
STATE_DIR="$STATE_BASE/$APP_KEY"
WORK="$(mktemp -d 2>/dev/null || echo "${TMPDIR:-/tmp}/box_update.$$")"
mkdir -p "$WORK"
LOCK_DIR=""
cleanup() {
  rm -rf "$WORK"
  if [ -n "$LOCK_DIR" ]; then rm -rf "$LOCK_DIR"; fi
}
trap cleanup EXIT

FROM=""; TO=""; STEP=""; NEW_BATCH=""; OLD_BATCH=""
DID_COMPOSER=0; DID_NPM=0; DID_BUILD=0; SAVED_BUILD=0

# -- running one command: time limit, "still running" lines, output kept in a log -----------
# run_cmd <name> <limit seconds> <command...>. The output is in $WORK/<name>.log.
TIMED_OUT=""
# after_step <name>: a main step whose forced failure comes after its work ran.
after_step() { case "$1" in switch|packages|interface|migrate|restart) return 0 ;; esac; return 1; }
run_cmd() {
  local name="$1" limit="$2"; shift 2
  local log="$WORK/$name.log" started=$SECONDS next="$TICK" el rc pid
  # The proof switch. The main steps from the switch on fail after their work (see fail_after).
  if [ "${BOX_UPDATE_FAIL_STEP:-}" = "$name" ] && ! after_step "$name"; then
    echo "Forced failure of the step $name (BOX_UPDATE_FAIL_STEP)." > "$log"
    return 99
  fi
  # A command inside the app container gets the same limit there (see in_app).
  RUN_LIMIT="$limit"
  # The child does not keep the lock (descriptor 9) open after the script ends.
  "$@" > "$log" 2>&1 < /dev/null 9>&- &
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
log_tail() {
  local l
  while IFS= read -r l; do say "    $l"; done < <(tail -n 5 "$WORK/$1.log" 2>/dev/null)
}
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

# -- a helper box (W-0795) ---------------------------------------------------------------
# A helper box (a satellite) holds the code and runs room services only: the voice loop, the device
# control, a display. It runs no node: no .env, no containers, no database. Its update is the code
# and a restart of its room services, and its health is that every room service it has runs.
# BOX_UPDATE_KIND=node|satellite overrides what the folder shows.
SAT_UNITS="statecraft-voice statecraft-device statecraft-voice-satellite"
sat_ctl() { XDG_RUNTIME_DIR="${XDG_RUNTIME_DIR:-/run/user/$(id -u)}" systemctl --user "$@"; }
# sat_units: the room services this box has (a unit file of the box account).
sat_units() {
  local u
  for u in $SAT_UNITS; do sat_ctl cat "$u.service" >/dev/null 2>&1 && echo "$u"; done
  return 0
}
# A folder with no .env and no room service is not a helper box: it is a node that lost its settings
# file. It stays a node, so it is never reported healthy with nothing checked.
KIND="${BOX_UPDATE_KIND:-}"
if [ -z "$KIND" ]; then if [ ! -e .env ] && [ -n "$(sat_units)" ]; then KIND=satellite; else KIND=node; fi; fi
# sat_services: "voice:active,device:failed" for the final line. Empty when the box has none.
sat_services() {
  local u out=""
  for u in $(sat_units); do
    out="$out${out:+,}${u#statecraft-}:$(sat_ctl is-active "$u.service" 2>/dev/null | head -n 1 | tr -cd 'a-z')"
  done
  echo "$out"
}
sat_health() { # every room service of the box runs
  local u
  for u in $(sat_units); do sat_ctl is-active --quiet "$u.service" || return 1; done
  return 0
}
sat_restart() { # sat_restart <name>
  local units
  units="$(sat_units | sed 's/$/.service/' | tr '\n' ' ')"
  [ -n "$units" ] || return 0
  # shellcheck disable=SC2086
  run_cmd "$1" "$(limit_for restart 300)" sat_ctl restart $units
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
  if [ "$KIND" = satellite ]; then
    # A helper box: the code is at that commit and every room service runs.
    VERSION=""
    while :; do
      SEEN_COMMIT="$(head_commit)"
      if [ "$SEEN_COMMIT" = "$want" ] && sat_health; then return 0; fi
      [ $(( SECONDS - started )) -ge "$HEALTH_SECONDS" ] && return 1
      sleep "$HEALTH_GAP"
    done
  fi
  while :; do
    if run_cmd up 30 curl -fsS -m 10 -o /dev/null "$HEALTH_URL" && read_version && [ "$SEEN_COMMIT" = "$want" ]; then
      return 0
    fi
    [ $(( SECONDS - started )) -ge "$HEALTH_SECONDS" ] && return 1
    sleep "$HEALTH_GAP"
  done
}
max_batch() { # the newest migration batch, from migrate:status ("[3] Ran")
  if [ "$KIND" = satellite ]; then echo 0; return 0; fi   # a helper box has no database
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

# -- what the read-only mode also reads (--state) ---------------------------------------
STATE_EXTRA=""
# pending_count: the number of database changes that did not run yet. -1 when it cannot be read.
pending_count() {
  run_cmd pending "$(limit_for migrate 300)" artisan migrate:status || { echo -1; return 0; }
  grep -c 'Pending' "$WORK/pending.log" 2>/dev/null || true
}
# tree_state: clean, or the number of changed and new files. Nothing of the files is printed.
tree_state() {
  local n
  n="$(git status --porcelain 2>/dev/null | grep -c . || true)"
  if [ "${n:-0}" -eq 0 ] 2>/dev/null; then echo clean; else echo "${n}_changed"; fi
}
# The files the build reads: the interface code, its styles, the Blade views (a Tailwind source,
# see resources/css), the build setup and the locale bundler.
INTERFACE_PATHS="resources/js resources/css resources/views package.json package-lock.json vite.config.js scripts/i18n"
# interface_old: true when the built interface is older than the code it is made from. A box whose code
# was moved by hand keeps its former build, and every page then runs old interface code.
interface_old() {
  local coded built
  [ "$KIND" = node ] && ! dev_profile || return 1
  coded="$(git log -1 --format=%ct -- $INTERFACE_PATHS 2>/dev/null | tr -cd '0-9')"
  [ -n "$coded" ] || return 1
  built="$(stat -c %Y public/build/manifest.json 2>/dev/null)"
  [ "${built:-0}" -lt "$coded" ]
}
interface_state() { if interface_old; then echo old; else echo current; fi; }
# display_page: the page the display of this box shows.
#   a path        the desk driver port is on (KIOSK_DRIVE_PORT) and the browser told its page.
#                 Only the path is kept: never the question-mark part (a one-time sign-in link).
#   on            a display browser runs and the driver port is off, so its page cannot be read
#   none          no display browser runs on this box
display_page() {
  local port="" f conf page
  conf="${BOX_UPDATE_KIOSK_CONF:-${XDG_CONFIG_HOME:-$HOME/.config}/statecraft-kiosk/kiosk.conf}"
  for f in "$conf" /etc/statecraft-kiosk/kiosk.conf; do
    [ -z "$port" ] || break
    [ -r "$f" ] && port="$(sed -n 's/^[[:space:]]*KIOSK_DRIVE_PORT[[:space:]]*=[[:space:]]*//p' "$f" | tail -n 1 | tr -cd '0-9')"
  done
  if [ -n "$port" ] && [ "$port" -ge 1024 ] 2>/dev/null && [ "$port" -le 65535 ] 2>/dev/null; then
    page="$(curl -fsS -m 5 "http://127.0.0.1:$port/json/list" 2>/dev/null | tr -d '\n' | sed 's/},[[:space:]]*{/}\n{/g' \
      | grep '"type":[[:space:]]*"page"' | grep -v '"url":[[:space:]]*"devtools:' | head -n 1 \
      | sed -n 's/.*"url":[[:space:]]*"[a-z]*:\/\/[^/"]*\([^"?#]*\).*/\1/p' | tr -cd 'A-Za-z0-9/._~-' | cut -c1-120)"
    if [ -n "$page" ]; then echo "$page"; return 0; fi
  fi
  if command -v pgrep >/dev/null 2>&1 && pgrep -f -- '(chromium|chrome).*--(kiosk|app=|class=statecraft)' >/dev/null 2>&1; then echo on; else echo none; fi
}

# -- the final line ----------------------------------------------------------------
finish() { # finish <state> <healthy true|false> <exit code>
  local state="$1" healthy="$2" code="$3" commit json
  commit="$(head_commit)"
  json="$(printf '{"box":"%s","from":"%s","to":"%s","state":"%s","version":"%s","commit":"%s","healthy":%s,"seconds":%d,"step":"%s"}' \
    "$BOX" "$FROM" "$TO" "$state" "$VERSION" "$commit" "$healthy" $(( SECONDS - START_SECONDS )) "$STEP")"
  # The read-only mode adds what it read: pending database changes, the tree, the page of the display.
  if [ -n "$STATE_EXTRA" ]; then json="${json%\}},$STATE_EXTRA}"; fi
  if [ -n "$RUN_LOG" ] && [ "$LINK_MOVED" = 0 ]; then printf '%s\n' "$json" >> "$RUN_LOG" 2>/dev/null; fi
  printf '%s\n' "$json" 2>/dev/null
  exit "$code"
}

if [ ! -f artisan ] || [ ! -e .git ]; then
  say "This folder is not the app folder of a node."
  STEP=folder; finish needs_person false 2
fi

# -- state only ----------------------------------------------------------------------
if [ "$MODE" = state ]; then
  FROM="$(head_commit)"; TO="$FROM"; STEP=state
  if [ -f "$STATE_DIR/update.log" ]; then
    last="$(grep '^{' "$STATE_DIR/update.log" 2>/dev/null | tail -n 1)"
    if [ -n "$last" ]; then say "The last update in this app folder ended: $last"
    else say "The last update in this app folder has no final line yet. It may still run. Log: $STATE_DIR/update.log"; fi
  fi
  if [ "$KIND" = node ] && [ ! -r .env ]; then
    # The node cannot be read by this account: no port, and docker compose stops on the same file.
    say "This account cannot read the settings file .env of the app folder, or the file is not there. The state of the node cannot be read by this account. A person gives this account read access, or names an account that has it."
    STEP=env_not_readable
    STATE_EXTRA="\"kind\":\"node\",\"pending\":-1,\"tree\":\"$(tree_state)\",\"display\":\"$(display_page)\""
    finish state false 0
  fi
  ok=false
  if health "$FROM"; then ok=true; fi
  STEP=state
  if [ "$KIND" = satellite ]; then
    STATE_EXTRA="\"kind\":\"satellite\",\"services\":\"$(sat_services)\",\"pending\":-1,\"tree\":\"$(tree_state)\",\"display\":\"$(display_page)\""
  else
    STATE_EXTRA="\"kind\":\"node\",\"interface\":\"$(interface_state)\",\"pending\":$(pending_count),\"tree\":\"$(tree_state)\",\"display\":\"$(display_page)\""
  fi
  finish state "$ok" 0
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
  if [ "${BOX_UPDATE_FAIL_STEP:-}" = "$1" ] && ! after_step "$1"; then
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
  say "  The interface could not be built on this box. A box with little memory can take the interface"
  say "  that the control machine built: build it there for the same commit, then run"
  say "  fleet.py update --interface-from-desk, or this script with --build-archive <file>."
  return 1
}

# The interface that the control machine built (--build-archive). The archive holds build/,
# i18n/ (when the desk has it; without it the box keeps its own locale files) and the file
# fleet-build-commit with the commit it was built for.
# The files get the owner of the box's public folder.
as_owner_of_public() { # runs a command; with "sudo -n" when this account cannot write public/
  # Each folder can have its own owner: a build in the container leaves folders of root.
  if [ -w public ] && { [ ! -e public/build ] || [ -w public/build ]; } && { [ ! -e public/i18n ] || [ -w public/i18n ]; }; then "$@"; else sudo -n "$@"; fi
}
put_desk_build() { # put_desk_build <name>
  local name="$1" log="$WORK/$1.log" x="$WORK/desk_build" stamp owner
  : > "$log"
  rm -rf "$x" && mkdir -p "$x" || return 1
  if ! tar --no-same-owner -xzf "$BUILD_ARCHIVE" -C "$x" >> "$log" 2>&1; then
    echo "The built interface from the control machine could not be opened." | tee -a "$log" >&2
    return 1
  fi
  if [ ! -f "$x/build/manifest.json" ]; then
    echo "The built interface from the control machine has no build/manifest.json." | tee -a "$log" >&2
    return 1
  fi
  stamp="$(tr -cd '0-9a-f' < "$x/fleet-build-commit" 2>/dev/null)"
  if [ "$stamp" != "$TO" ]; then
    echo "The built interface from the control machine is for commit ${stamp:0:12}, but this box moves to ${TO:0:12}. Build the interface on the control machine at ${TO:0:12} and send it again." | tee -a "$log" >&2
    return 1
  fi
  owner="$(stat -c '%u:%g' public 2>/dev/null)"
  {
    as_owner_of_public rm -rf public/build &&
    as_owner_of_public cp -R "$x/build" public/build &&
    { [ ! -d "$x/i18n" ] || { as_owner_of_public rm -rf public/i18n && as_owner_of_public cp -R "$x/i18n" public/i18n; }; } &&
    { [ -z "$owner" ] || [ "$(id -u):$(id -g)" = "$owner" ] ||
      as_owner_of_public chown -R "$owner" public/build $([ -d public/i18n ] && echo public/i18n); }
  } >> "$log" 2>&1 < /dev/null || {
    echo "The built interface could not be put in public/build with the owner of public/ ($owner). This account needs write access there, or sudo with no password." | tee -a "$log" >&2
    return 1
  }
  rm -f public/hot
  say "  The interface built on the control machine is in place (commit ${TO:0:12})."
}
restart_all() { # restart_all <name>: app, its caches, then the queue and the scheduler
  if [ "$KIND" = satellite ]; then sat_restart "$1"; return $?; fi   # a helper box: its room services
  run_cmd "$1" "$(limit_for restart 300)" docker compose restart app || return 1
  run_cmd "$1_caches" "$(limit_for restart 300)" artisan optimize:clear || return 1
  if [ "$HAD_CONFIG_CACHE" = 1 ]; then
    run_cmd "$1_config" "$(limit_for restart 300)" artisan config:cache || return 1
  fi
  # A small box also keeps the list of all addresses (light-install.sh). optimize:clear removed the old one.
  if grep -qs "^COMPOSE_FILE=docker-compose.light" .env; then run_cmd "$1_routes" "$(limit_for restart 300)" artisan route:cache || return 1; fi
  # The queue is "horizon" on a full box and "worker" on a small one.
  local queue=horizon
  if grep -qs "^COMPOSE_FILE=docker-compose.light" .env; then queue=worker; fi
  run_cmd "$1_workers" "$(limit_for restart 300)" docker compose restart "$queue" scheduler || return 1
  # Docker can lose the state of a container that it restarts on a busy box: it then stops each new start after two
  # seconds, for ever (the clock of Discovery, 2026-12-31). A new container of the same part runs.
  sleep "${BOX_UPDATE_SETTLE_SECONDS:-10}"
  local part
  for part in "$queue" scheduler; do
    [ -n "$(docker compose ps -q --status restarting "$part" 2>/dev/null </dev/null)" ] || continue
    say "  The part $part does not stay on. It is made again."
    run_cmd "$1_$part" "$(limit_for restart 300)" docker compose up -d --no-deps --no-build --force-recreate "$part" || return 1
  done
  if web_settings_old; then
    say "  The web server has old settings. It is made again."
    run_cmd "$1_web" "$(limit_for restart 300)" docker compose up -d --no-deps --force-recreate nginx || return 1
  fi
}
# web_settings_old: does the web server run with other settings than the code on disk? It reads the files of
# docker/nginx one time, at its start, and a file that the code moved to a new version stays the old one inside
# the container. A new file is not there at all: on a box that ran for weeks, the name of the signing program led
# to the app (W-1115). A box with no web server container answers no.
web_settings_old() {
  local f
  [ -n "$(docker compose ps -q nginx 2>/dev/null </dev/null)" ] || return 1
  for f in docker/nginx/default.conf docker/nginx/signing.conf; do
    [ -f "$f" ] && docker compose config nginx 2>/dev/null </dev/null | grep -q "/${f##*/}\$" || continue
    [ "$(docker compose exec -T nginx cat "/etc/nginx/conf.d/${f##*/}" 2>/dev/null </dev/null)" = "$(cat "$f")" ] || return 0
  done
  return 1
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
  # Another git command on the box can hold the index for a short time. It is waited for, never removed.
  local try=1
  until run_cmd back_code 120 git reset --hard -q "$FROM"; do
    if [ "$try" -ge 6 ] || ! grep -q 'index\.lock' "$WORK/back_code.log"; then needs_person; fi
    say "  Another git command holds the code of this box. Trying again."
    try=$((try + 1)); sleep "${BOX_UPDATE_LOCK_SECONDS:-20}"
  done
  remove_switch_created
  CODE_BACK=1
}

# The paths the switch adds: in the new commit, not in the recorded one. A path of them that is
# on disk before the switch was untracked then and is kept. A failed switch can leave the others
# as untracked files, which a reset does not remove (on a box: migrations that then show as
# pending). The rollback removes exactly those, and the folders made for them when empty.
SWITCH_ADDED=(); declare -A SWITCH_KEPT=(); declare -A SWITCH_NEW_DIRS=()
record_switch_paths() {
  local p d
  while IFS= read -r -d '' p; do
    [ -n "$p" ] || continue
    SWITCH_ADDED+=("$p")
    if [ -e "$p" ] || [ -L "$p" ]; then SWITCH_KEPT["$p"]=1; fi
    d="$(dirname -- "$p")"
    while [ "$d" != "." ] && [ "$d" != "/" ] && [ ! -e "$d" ]; do
      SWITCH_NEW_DIRS["$d"]=1
      d="$(dirname -- "$d")"
    done
  done < <(git diff --name-only --no-renames --diff-filter=A -z "$FROM" "$TO" 2>/dev/null)
  return 0
}
remove_switch_created() {
  local p n=0 d
  for p in ${SWITCH_ADDED[@]+"${SWITCH_ADDED[@]}"}; do
    [ -n "${SWITCH_KEPT[$p]:-}" ] && continue
    if [ -L "$p" ] || [ -f "$p" ]; then
      # A file git tracks at the recorded commit is never removed.
      git ls-files --error-unmatch -- "$p" >/dev/null 2>&1 && continue
      rm -f -- "$p" && n=$((n + 1))
    fi
  done
  # The deepest folders first. rmdir removes a folder only when it is empty.
  while IFS= read -r d; do
    [ -n "$d" ] && rmdir -- "$d" 2>/dev/null || true
  done < <(for d in "${!SWITCH_NEW_DIRS[@]}"; do printf '%s\n' "$d"; done | awk '{ print length($0) "\t" $0 }' | sort -rn | cut -f2-)
  if [ "$n" -gt 0 ]; then say "  Removed $n file(s) that the failed switch had written."; fi
  return 0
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
# fail_after <step>: the proof switch for a main step. Its work ran; now the step fails on purpose.
fail_after() {
  if [ "${BOX_UPDATE_FAIL_STEP:-}" = "$1" ]; then
    STEP="$1"
    echo "Forced failure of the step $1 after its work ran (BOX_UPDATE_FAIL_STEP)." >> "$WORK/$1.log"
    roll_back
  fi
}

# take_lock: one update at a time in this app folder. flock when the box has it, else a lock
# folder that holds the process number. A lock folder of a process that no longer runs is taken
# over, so a killed run never blocks the next one.
take_lock() {
  mkdir -p "$STATE_DIR" || return 1
  if command -v flock >/dev/null 2>&1; then
    exec 9> "$STATE_DIR/update.lock" || return 1
    flock -n 9 && return 0
    return 2
  fi
  local d="$STATE_DIR/update.lock.d" pid
  if mkdir "$d" 2>/dev/null; then echo $$ > "$d/pid"; LOCK_DIR="$d"; return 0; fi
  pid="$(tr -cd '0-9' < "$d/pid" 2>/dev/null)"
  if [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; then return 2; fi
  say "  A lock of a run that no longer runs was found. It is taken over."
  rm -rf "$d" && mkdir "$d" 2>/dev/null || return 2
  echo $$ > "$d/pid"; LOCK_DIR="$d"
}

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
  as_owner_of_public rm -rf public/build && as_owner_of_public cp -a "$STATE_DIR/build.prev" public/build || return 1
  as_owner_of_public rm -rf public/i18n || return 1
  if [ -d "$STATE_DIR/i18n.prev" ]; then
    as_owner_of_public cp -a "$STATE_DIR/i18n.prev" public/i18n || return 1
  elif [ ! -f "$STATE_DIR/i18n.absent" ]; then
    return 1
  fi
}

# -- the update -----------------------------------------------------------------------
HAD_CONFIG_CACHE=0; [ -f bootstrap/cache/config.php ] && HAD_CONFIG_CACHE=1

STEP=lock
if [ "${BOX_UPDATE_FAIL_STEP:-}" = lock ]; then
  refuse "Forced failure of the step lock (BOX_UPDATE_FAIL_STEP). Nothing was changed."
fi
take_lock; LOCK_RC=$?
if [ "$LOCK_RC" = 2 ]; then
  refuse "Another update runs in this app folder now. Nothing was changed. Wait until it ends."
elif [ "$LOCK_RC" != 0 ]; then
  refuse "The lock folder $STATE_DIR could not be made. Nothing was changed."
fi
# This run holds the lock: its lines from here on are kept in the log of this app folder.
if : > "$STATE_DIR/update.log" 2>/dev/null; then RUN_LOG="$STATE_DIR/update.log"; fi
say "Update started $(date -u '+%Y-%m-%dT%H:%M:%SZ' 2>/dev/null) to $TARGET."
if [ -n "$BUILD_ARCHIVE" ] && [ ! -f "$BUILD_ARCHIVE" ]; then
  refuse "The built interface $BUILD_ARCHIVE is not on this box. Nothing was changed."
fi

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

OLD_BUILD=0
if [ "$TO" = "$FROM" ] && interface_old; then
  OLD_BUILD=1
  say "The box already runs ${TO:0:12}, but its built interface is older than this code. The interface is made again."
elif [ "$TO" = "$FROM" ]; then
  STEP=health
  say "The box already runs ${TO:0:12}."
  if health "$FROM"; then finish unchanged true 0; fi
  finish unchanged false 0
fi
if ! git merge-base --is-ancestor "$FROM" "$TO" 2>/dev/null; then
  refuse "${TO:0:12} is not a fast-forward of ${FROM:0:12}. Nothing was changed."
fi
[ "$OLD_BUILD" = 1 ] || say "Updating to ${TO:0:12}."

STEP=batch
OLD_BATCH_READ="$(max_batch batch)" || { log_tail batch; refuse "The migration batch could not be read. Nothing was changed."; }

STEP=switch
record_switch_paths
if git symbolic-ref -q HEAD >/dev/null 2>&1; then
  step_or_roll run_cmd switch 120 git merge --ff-only -q "$TO"
else
  step_or_roll run_cmd switch 120 git checkout -q --detach "$TO"
fi
fail_after switch

# A helper box has no packages, no built interface and no database: the next three steps are for a node.
STEP=packages
if [ "$KIND" = satellite ]; then
  :
elif changed "$FROM" "$TO" composer.lock; then
  DID_COMPOSER=1
  step_or_roll run_cmd packages "$(limit_for packages 900)" in_app composer install --no-interaction --prefer-dist --optimize-autoloader
fi
if [ "$KIND" = node ] && changed "$FROM" "$TO" package-lock.json; then
  DID_NPM=1
  step_or_roll run_cmd packages "$(limit_for packages 900)" in_vite npm ci --no-audit --no-fund
fi
fail_after packages

STEP=interface
if [ "$KIND" = satellite ]; then
  :
elif [ -n "$BUILD_ARCHIVE" ]; then
  if [ -d public/build ]; then save_build || say "  The interface build could not be saved. A rollback builds it from the old code."; fi
  DID_BUILD=1
  step_or_roll put_desk_build interface
elif dev_profile; then
  say "  Developer profile: the Vite dev server serves the interface. No build."
elif [ "${BOX_UPDATE_FAIL_STEP:-}" = interface ] || [ "$OLD_BUILD" = 1 ] || changed "$FROM" "$TO" $INTERFACE_PATHS || [ ! -f public/build/manifest.json ]; then
  if [ -d public/build ]; then save_build || say "  The interface build could not be saved. A rollback builds it from the old code."; fi
  DID_BUILD=1
  step_or_roll build_interface interface
fi
fail_after interface

STEP=migrate
if [ "$KIND" = node ]; then
  OLD_BATCH="$OLD_BATCH_READ"
  step_or_roll run_cmd migrate "$(limit_for migrate 1800)" artisan migrate --force
fi
fail_after migrate

STEP=restart
step_or_roll restart_all restart
fail_after restart

STEP=health
if [ "${BOX_UPDATE_FAIL_STEP:-}" = health ] || ! health "$TO"; then
  say "The node did not answer with ${TO:0:12} in time."
  roll_back
fi

STEP=done
say "Updated. The box runs ${TO:0:12}."
finish updated true 0
