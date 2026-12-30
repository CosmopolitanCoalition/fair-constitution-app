#!/usr/bin/env bash
#
# test_get_started_contracts.sh — get-started.sh contract harness (stub phase).
#
# Runs the REAL get-started.sh in an isolated temp dir with `docker` and `git` stubbed on
# PATH. The docker stub answers `docker info` with a chosen host size and FAILS every
# `docker compose` call, so a normal start stops at the first container step: no Docker, no
# network, no browser and no live world is touched. `--rederive` never reaches that step.
#
# Contracts (operator orders 2026-09-18, WoS demo box flags 1 and 3):
#
#   (1) update check   — a normal start still runs `git pull --ff-only`.
#   (2) --rederive     — never pulls (it re-measures the host; the code stays), exits 0.
#   (3) --no-pull      — never pulls.
#   (4) CGA_NO_PULL=1  — in .env, or in the shell: never pulls (a box that takes code only
#                        on the desk's GOOD TO PULL).
#   (5) flag order     — `--no-pull --rederive` still takes the rederive branch.
#   (6) needs kept     — 16 GB geodata host (the demo box shape): Horizon, the login service
#                        and the scheduler hold their needs, no donor is used, the caps fit.
#   (7) new supervisor — a seventh supervisor in config/horizon.php raises the Horizon need.
#   (8) small host     — a 4 GB host holds every floor but not every need: the script says so,
#                        names the order and the host that holds every need, never over-commits.
#   (8b) tiny host     — a 2 GB host cannot hold the floors: it stops in plain words, writes no
#                        cap and starts nothing.
#   (8c) --show-memory — prints the memory table, changes nothing (setup flow wave V2).
#   (8d) installed box — a 4 GB board that an earlier run sized (the ledger names its host) is
#                        below the floors: it keeps running, caps inside the budget, no stop.
#   The profile cases: a stopped database keeps the established profile; a reachable one gives
#   the profile from the facts (map loaded, mapping work, geodata work, map source files).
#   The whole size family is swept by tests/deploy/test_sizing_family.sh.
#
# The boot check (operator order 2026-09-19: the cloud boxes resize themselves):
#
#   (9)  --boot, same host   — nothing is re-derived, nothing is recreated, nothing is pulled.
#   (10) --boot, RAM changed — every ledger value re-derives, the RUNNING services (and only
#                              those) are recreated, the config cache is re-baked, Horizon restarts.
#   (11) --boot, cores only  — a resize that keeps the RAM still re-derives (the cores trigger).
#   (12) --print-boot-unit   — the systemd unit runs `get-started.sh --boot` after docker.service.
#
# The setup flow (W-0770, W-0771):
#
#   (13) the addresses       — every run writes CGA_LAN_URL=http://<lan-ip>:<port> (no path) to .env,
#                              fills a blank DB_PASSWORD and APP_KEY, keeps a set one.
#   (14) --print-host-units  — prints the program runner and the device control units; installs nothing.
#   (17) the map data        — a first install writes CGA_MAP_DATA=hold; only a light install leaves it out.
#   (18) CGA_BOX_SPEECH      — the USB box names its voice: the speech file joins COMPOSE_FILE before the
#                              memory plan, only when the image and the files are here; an error of that
#                              part does not stop the install.
#   (15) --no-host-units     — accepted; the full host unit cases are tests/deploy/test_host_units.sh.
#
# Run from the repo:  bash tests/deploy/test_get_started_contracts.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
# The installer waits for the web app, reads the database changes with retries and watches for
# restart loops. With the stubs of this file nothing starts, so the waits are zero here.
export CGA_APP_WAIT_SECONDS=0 CGA_APP_WAIT_STEP_SECONDS=0 CGA_LOOP_WATCH_SECONDS=0
SCRIPT="$REPO/get-started.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: get-started.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }
assert_ge()       { (( $2 >= $3 )) && pass "$1 ($2 >= $3)" || fail "$1 (want >= $3 got $2)"; }
assert_le()       { (( $2 <= $3 )) && pass "$1 ($2 <= $3)" || fail "$1 (want <= $3 got $2)"; }

env_mb() { grep -E "^$2=" "$1" | tail -1 | cut -d= -f2- | tr -d 'mMB'; }

# make_workspace <host_mb> <profile> [extra .env line]
make_workspace() {
  local host_mb="$1" profile="$2" extra="${3:-}"
  local ws; ws="$(mktemp -d)"
  cp "$SCRIPT" "$ws/get-started.sh"
  : > "$ws/docker-compose.yml"
  mkdir -p "$ws/.git" "$ws/config" "$ws/routes" "$ws/bin" "$ws/scripts/install"
  cp "$REPO/config/horizon.php" "$ws/config/horizon.php"
  cp "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/setup_text.env" "$ws/scripts/install/"
  cp "$REPO/routes/console.php" "$ws/routes/console.php"
  printf 'APP_KEY=base64:x\n' > "$ws/.env.example"
  {
    printf 'APP_KEY=base64:x\n'
    printf 'ARCHIVE_PATH=/srv/archive\n'
    printf 'CGA_MEM_PROFILE=%s\n' "$profile"
    [[ -n "$extra" ]] && printf '%s\n' "$extra"
  } > "$ws/.env"

  cat > "$ws/bin/git" <<'GIT'
#!/usr/bin/env bash
echo "$*" >> "$GIT_LOG"
case "$1" in rev-parse) echo deadbeef;; esac
exit 0
GIT
  cat > "$ws/bin/docker" <<DOCKER
#!/usr/bin/env bash
full="\$*"
[[ -n "\${DOCKER_LOG:-}" ]] && echo "\$full" >> "\$DOCKER_LOG"
case "\$full" in
  "info --format {{.MemTotal}}") echo \$(( \${STUB_HOST_MB:-$host_mb} * 1048576 )); exit 0;;
  "info --format {{.NCPU}}")     echo "\${STUB_NCPU:-8}"; exit 0;;
  info*)                          exit 0;;
  "compose version"*)             exit 0;;
esac
[[ "\${STUB_COMPOSE_OK:-0}" == "1" ]] || exit 1
case "\$full" in
  # The boot check reads the parts that run and the parts that keep starting again in one call.
  *"ps --services --status running"*) printf 'app\nhorizon\npostgres\n'; exit 0;;
  *"--status restarting"*)        exit 0;;
  # The voice of the box: its image, its volume and its files (case 18).
  *"config --images piper"*)      [[ "\${STUB_PIPER_IMAGE:-0}" == "1" ]] && echo rhasspy/wyoming-piper:latest; exit 0;;
  "image inspect rhasspy"*)       [[ "\${STUB_PIPER_IMAGE:-0}" == "1" ]]; exit;;
  "run --rm --pull never"*)       [[ "\${STUB_VOICE_FILES:-0}" == "1" ]]; exit;;
  "compose up -d")                [[ "\${STUB_PIPER_BROKEN:-0}" == "1" ]] && grep -q '^COMPOSE_FILE=.*speech' "$ws/.env" && exit 1; exit 0;;
  *psql*)                         [[ "\${STUB_DB_AVAILABLE:-0}" == "1" ]] || exit 1; printf 'db=ok\\ndb_mb=%s\\n%s\\n' "\${STUB_DB_MB:-40}" "\${STUB_DB_FACTS:-}" | tr ' ' '\\n'; exit 0;;
  # The web app container: the first STUB_APP_FAILS calls fail (the container is being made again).
  *"exec -T app test -f vendor/autoload.php"*)
    n=\$(( \$(cat "$ws/app_calls" 2>/dev/null || echo 0) + 1 )); echo "\$n" > "$ws/app_calls"
    (( n > \${STUB_APP_FAILS:-0} )) && exit 0 || exit 1;;
  # The list of database changes: the first STUB_STATUS_FAILS calls fail. Then it lists one
  # applied change and STUB_PENDING changes that wait, until "migrate --force" ran.
  *"artisan migrate:status"*)
    n=\$(( \$(cat "$ws/status_calls" 2>/dev/null || echo 0) + 1 )); echo "\$n" > "$ws/status_calls"
    (( n > \${STUB_STATUS_FAILS:-0} )) || exit 1
    echo "  Migration name .......................................... Batch / Status"
    echo "  2026_07_05_000000_baseline ................................... [1] Ran"
    if [[ ! -f "$ws/migrated" ]]; then
      for (( i = 0; i < \${STUB_PENDING:-0}; i++ )); do echo "  2026_12_16_00000\${i}_change ................................... Pending"; done
    fi
    exit 0;;
  *"artisan migrate --force"*)    [[ "\${STUB_MIGRATE_NOOP:-0}" == "1" ]] || : > "$ws/migrated"; exit 0;;
  *)                              exit 0;;
esac
DOCKER
  # The web page of the box answers at once. With the real curl and no web server on port 8080 (the
  # app container) every case waits the 40 minutes of the first build.
  printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/curl"
  chmod +x "$ws/bin/git" "$ws/bin/docker" "$ws/bin/curl"
  echo "$ws"
}

# run_case <workspace> [VAR=val ...] -- <args...> ; echoes the exit code.
run_case() {
  local ws="$1"; shift
  local -a envs=()
  while [[ $# -gt 0 && "$1" != "--" ]]; do envs+=("$1"); shift; done
  [[ "${1:-}" == "--" ]] && shift
  : > "$ws/git.log"; : > "$ws/docker.log"
  ( cd "$ws" && env "${envs[@]}" PATH="$ws/bin:$PATH" GIT_LOG="$ws/git.log" DOCKER_LOG="$ws/docker.log" \
      bash "$ws/get-started.sh" "$@" > "$ws/out.log" 2>&1 < /dev/null )
  echo $?
}

echo "== (1) a normal start still checks for updates =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" --)"
assert_contains "git pull --ff-only ran"      "$WS/git.log" "pull --ff-only"
rm -rf "$WS"

echo "== (2) --rederive never pulls =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" -- --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
assert_absent   "no git fetch"                "$WS/git.log" "fetch"
assert_contains "says why"                    "$WS/out.log" "Update check skipped (--rederive"
assert_contains "took the rederive branch"    "$WS/out.log" "Measuring this computer again."
assert_contains "names the required cache refresh" "$WS/out.log" "php artisan config:cache"
rm -rf "$WS"

echo "== the profile comes from the facts; a stopped database keeps the established profile =="
WS="$(make_workspace 16384 mapping)"
RC="$(run_case "$WS" -- --rederive)"
assert_eq "offline rederive exits successfully" "$RC" "0"
assert_contains "mapping retained when database is stopped" "$WS/.env" "CGA_MEM_PROFILE=mapping"
assert_contains "the table says the last profile is kept" "$WS/out.log" "The profile of the last check is kept."
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_DB_FACTS="map_rows=0 mapping_work=0 geodata_work=0" -- --rederive)"
assert_contains "reachable empty database with no map files selects serving" "$WS/.env" "CGA_MEM_PROFILE=serving"
assert_contains "the automatic value is recorded" "$WS/.env" "CGA_MEM_PROFILE_AUTO=serving"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_DB_FACTS="map_rows=1 mapping_work=1 geodata_work=0" -- --rederive)"
assert_contains "queued mapping work selects mapping" "$WS/.env" "CGA_MEM_PROFILE=mapping"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_DB_FACTS="map_rows=1 mapping_work=0 geodata_work=1" -- --rederive)"
assert_contains "running geodata work selects geodata" "$WS/.env" "CGA_MEM_PROFILE=geodata"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_DB_FACTS="map_rows=1 mapping_work=0 geodata_work=0" -- --rederive)"
assert_contains "a loaded map with no work selects serving" "$WS/.env" "CGA_MEM_PROFILE=serving"
assert_contains "the reason is printed" "$WS/out.log" "The map data is loaded and no map work is waiting"
assert_contains "the map fact is stored" "$WS/.env" "CGA_MAP_LOADED=1"
rm -rf "$WS"
WS="$(make_workspace 16384 serving)"
mkdir -p "$WS/maps/geoBoundaries_repo"
printf 'ARCHIVE_PATH=%s\n' "$WS/maps" >> "$WS/.env"
sed -i.bak '/^CGA_MEM_PROFILE=/d' "$WS/.env" && rm -f "$WS/.env.bak"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_DB_FACTS="map_rows=0" -- --rederive)"
assert_contains "map source files and no map select geodata" "$WS/.env" "CGA_MEM_PROFILE=geodata"
rm -rf "$WS"

echo "== (17) the map data and the communities of Earth (W-0793) =="
WS="$(make_workspace 16384 serving)"; rm -f "$WS/.env"
RC="$(run_case "$WS" -- --no-pull --full)"
assert_eq       "a first full install holds the map data" "$(grep '^CGA_MAP_DATA=' "$WS/.env")" "CGA_MAP_DATA=hold"
assert_contains "it says so"                  "$WS/out.log" "This box holds the map data and the communities of Earth."
rm -f "$WS/.env"
RC="$(run_case "$WS" -- --no-pull --full --no-map-data)"
assert_eq       "a full install never leaves it out" "$(grep '^CGA_MAP_DATA=' "$WS/.env")" "CGA_MAP_DATA=hold"
assert_contains "it says why"                 "$WS/out.log" "A full install always holds the map data"
rm -rf "$WS"
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" -- --no-pull)"
assert_absent   "an installed box keeps its state" "$WS/.env" "CGA_MAP_DATA="
rm -rf "$WS"
WS="$(make_workspace 1024 light)"; rm -f "$WS/.env"
cat > "$WS/scripts/install/light-install.sh" <<'LIGHT'
echo light-install ran
LIGHT
RC="$(run_case "$WS" CGA_VERSION=9.9.9 -- --no-pull --light --no-host-units)"
assert_eq       "a first light install with no terminal holds it" "$(grep '^CGA_MAP_DATA=' "$WS/.env")" "CGA_MAP_DATA=hold"
RC="$(run_case "$WS" CGA_VERSION=9.9.9 -- --no-pull --light --no-map-data --no-host-units)"
assert_eq       "--no-map-data leaves it out"  "$(grep '^CGA_MAP_DATA=' "$WS/.env")" "CGA_MAP_DATA=leave_out"
assert_contains "it names the place to get it later" "$WS/out.log" "open Tools to add in the app"
RC="$(run_case "$WS" CGA_VERSION=9.9.9 -- --no-pull --no-host-units)"
assert_eq       "the next run keeps the choice" "$(grep '^CGA_MAP_DATA=' "$WS/.env")" "CGA_MAP_DATA=leave_out"
RC="$(run_case "$WS" CGA_VERSION=9.9.9 -- --no-pull --map-data --no-host-units)"
assert_eq       "--map-data takes it again"    "$(grep '^CGA_MAP_DATA=' "$WS/.env")" "CGA_MAP_DATA=hold"
rm -rf "$WS"
( eval "$(sed -n '/^has_tty() {/p' "$SCRIPT")"; ASSUME_YES=1; ! has_tty ) && pass "--yes asks nothing, also at a terminal" || fail "--yes asks nothing, also at a terminal"

echo "== (3) --no-pull never pulls =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" -- --no-pull)"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
assert_contains "says why"                    "$WS/out.log" "Update check skipped (--no-pull"
rm -rf "$WS"

echo "== (4a) CGA_NO_PULL=1 in .env never pulls =="
WS="$(make_workspace 16384 serving "CGA_NO_PULL=1")"
RC="$(run_case "$WS" --)"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
rm -rf "$WS"

echo "== (4b) CGA_NO_PULL=1 in the shell never pulls =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" CGA_NO_PULL=1 --)"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
rm -rf "$WS"

echo "== (5) --no-pull --rederive still takes the rederive branch =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" -- --no-pull --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "took the rederive branch"    "$WS/out.log" "Measuring this computer again."
assert_absent   "no git pull"                 "$WS/git.log" "pull"
rm -rf "$WS"

echo "== (6) 16 GB geodata host: every service keeps its need and the caps fit =="
WS="$(make_workspace 15990 geodata)"
RC="$(run_case "$WS" -- --rederive)"
SUPS="$(grep -cE "^        'supervisor-[a-z0-9-]+' => \[" "$REPO/config/horizon.php")"
MASTER=$(( 15990 * 16 / 1024 )); (( MASTER > 256 )) && MASTER=256
NEED_HZ=$(( MASTER + (SUPS + 2 * SUPS - 1) * 64 + 2 * 192 ))
assert_eq       "exit 0"                      "$RC" "0"
assert_ge       "MEM_HORIZON holds the Horizon need" "$(env_mb "$WS/.env" MEM_HORIZON)" "$NEED_HZ"
assert_ge       "the login service holds its need"  "$(env_mb "$WS/.env" MEM_MAS)" "128"
assert_ge       "the clock holds its need (64 + 12 x 64)" "$(env_mb "$WS/.env" MEM_SCHEDULER)" "832"
grep -qE "Every part gets its (need|full share)" "$WS/out.log" && pass "says the needs are kept" || fail "says the needs are kept"
assert_absent   "no donor, no restoration"    "$WS/out.log" "gives up"
BUDGET=$(( 15990 * 80 / 100 ))
SUM=0   # the services a LAN box runs (no dev server, no voice SFU, no public edge)
for k in POSTGRES_MEM_LIMIT MEM_HORIZON MEM_APP ETL_MEM_LIMIT MEM_REDIS_CACHE MEM_REDIS_QUEUE \
         MEM_MATRIX MEM_SCHEDULER MEM_MAS MEM_NGINX; do
  v="$(env_mb "$WS/.env" "$k")"; SUM=$(( SUM + ${v:-0} ))
done
assert_le       "the running caps fit the budget" "$SUM" "$BUDGET"
rm -rf "$WS"

echo "== (7) a new supervisor raises the Horizon need =="
WS="$(make_workspace 15990 geodata)"
sed -i.bak "s#^        'supervisor-prewarm' => \[#        'supervisor-extra' => [],\n        'supervisor-prewarm' => [#" "$WS/config/horizon.php" && rm -f "$WS/config/horizon.php.bak"
RC="$(run_case "$WS" -- --rederive)"
NEED_HZ7=$(( MASTER + ((SUPS + 1) + 2 * (SUPS + 1) - 1) * 64 + 2 * 192 ))
assert_ge       "MEM_HORIZON follows the larger tree" "$(env_mb "$WS/.env" MEM_HORIZON)" "$NEED_HZ7"
rm -rf "$WS"

echo "== (8) a 5 GB host holds the floors, not the needs, and is told so =="
# The background jobs start with their whole idle tree (the true floor, Voyager 2026-12-16), so
# and the clock starts with room for the tick, its six engine pumps and two branches (576 MB,
# Voyager 2026-12-17), the floors of the full install need a host of 5042 MB. A 4 GB host stops
# (the sizing family test sweeps that); a 5 GB host holds the floors.
WS="$(make_workspace 5120 geodata)"
RC="$(run_case "$WS" -- --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "the shortfall is stated"     "$WS/out.log" "are larger than the budget"
assert_contains "the order is named"          "$WS/out.log" "in this order: map builder"
assert_contains "the host for every need is named" "$WS/out.log" "holds every need"
assert_ge       "the background jobs hold their start need" "$(env_mb "$WS/.env" MEM_HORIZON)" "$(( 64 + (1 + SUPS + 2 * SUPS - 1) * 64 ))"
SUM=0
for k in POSTGRES_MEM_LIMIT MEM_HORIZON MEM_APP ETL_MEM_LIMIT MEM_REDIS_CACHE MEM_REDIS_QUEUE \
         MEM_MATRIX MEM_SCHEDULER MEM_MAS MEM_NGINX; do
  v="$(env_mb "$WS/.env" "$k")"; SUM=$(( SUM + ${v:-0} ))
done
assert_le       "the host is never over-committed" "$SUM" "$(( 5120 * 80 / 100 ))"
rm -rf "$WS"

echo "== (8b) a 2 GB host cannot hold the floors: it stops, writes no cap, starts nothing =="
WS="$(make_workspace 2048 geodata)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull)"
[[ "$RC" != "0" ]] && pass "exit is not 0" || fail "exit is not 0"
assert_contains "said in plain words"         "$WS/out.log" "This computer is too small for the full install."
assert_absent   "no cap written"              "$WS/.env" "MEM_HORIZON="
assert_absent   "nothing started"             "$WS/docker.log" "compose up"
rm -rf "$WS"

echo "== (8d) an installed full box below the floors keeps running inside the budget =="
# The ledger names the host: an earlier run sized and started this box (a 4 GB board on the public files).
WS="$(make_workspace 3916 serving)"
printf 'DERIVED_HOST_MB=3916\nCOMPOSE_FILE=docker-compose.yml:docker-compose.public.yml\n' >> "$WS/.env"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_absent   "no stop"                     "$WS/out.log" "This computer is too small for the full install."
assert_contains "says it keeps running"       "$WS/out.log" "so it keeps running"
# The budget (3132 MB) cannot hold every start need (4080 MB). The script chooses in the order
# of the work of the box. The parts the box cannot run without take 2625 MB, so 507 MB are left.
# The clock (start need 576 MB: the tick, the six engine pumps and two branches, Voyager
# 2026-12-17) and the background jobs (1216 MB) do not fit: they are NOT STARTED
# (CGA_SCALE_SCHEDULER=0, CGA_SCALE_HORIZON=0) and keep a cap at their start need, because a cap
# below it makes the part stop and start again without end. Before the clock floor counted the
# pumps (320 MB), the clock started on this box. The caps of the parts that run stay in the budget.
HZ_FLOOR=$(( 64 + (1 + SUPS + 2 * SUPS - 1) * 64 ))
assert_contains "names the parts that are not started" "$WS/out.log" "These parts do not fit and are not started: clock, background jobs."
assert_contains "the table marks the part"    "$WS/out.log" "not started"
assert_contains "the part is kept off"        "$WS/.env" "CGA_SCALE_HORIZON=0"
assert_contains "the clock is kept off"       "$WS/.env" "CGA_SCALE_SCHEDULER=0"
assert_ge       "the part that is off keeps a cap at its start need" "$(env_mb "$WS/.env" MEM_HORIZON)" "$HZ_FLOOR"
assert_ge       "the database runs at its start need" "$(env_mb "$WS/.env" POSTGRES_MEM_LIMIT)" "1024"
assert_eq       "the clock that is off keeps a cap at its start need" "$(env_mb "$WS/.env" MEM_SCHEDULER)" "576"
assert_ge       "the queue runs at its start need"    "$(env_mb "$WS/.env" MEM_REDIS_QUEUE)" "240"
# A part that is not started holds no memory: the clock and the background jobs are not counted.
SUM=0; for k in POSTGRES_MEM_LIMIT MEM_APP ETL_MEM_LIMIT MEM_REDIS_CACHE MEM_REDIS_QUEUE MEM_MATRIX MEM_MAS MEM_NGINX MEM_LIVEKIT MEM_EDGE; do
  v="$(env_mb "$WS/.env" "$k")"; SUM=$(( SUM + ${v:-0} ))
done
assert_ge       "caps are written"            "$SUM" "1"
(( SUM <= 3916 * 80 / 100 )) && pass "caps of the running parts ${SUM} MB fit the budget" || fail "caps of the running parts ${SUM} MB exceed the budget $(( 3916 * 80 / 100 )) MB"
# The same box after a move to a larger host: the part is started again.
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_HOST_MB=7873 -- --rederive)"
assert_contains "a larger host starts the part again" "$WS/.env" "CGA_SCALE_HORIZON=1"
rm -rf "$WS"

echo "== (8d2) the choice does not depend on the place of a part in the order =="
# Review 2026-12-16: the background jobs fit at their turn, and the parts after them in the
# order (calls, public edge, map builder) then did not. Every part got a share below its start
# need. Budget 3500 MB of 4375: without the background jobs the start needs (2608 MB) fit.
for HOST in 4375 4625; do
  WS="$(make_workspace "$HOST" serving)"
  printf 'DERIVED_HOST_MB=%s\nCOMPOSE_FILE=docker-compose.yml:docker-compose.public.yml\n' "$HOST" >> "$WS/.env"
  RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --rederive)"
  assert_eq       "host $HOST: exit 0"          "$RC" "0"
  assert_absent   "host $HOST: no proportional share" "$WS/out.log" "Each part gets a share of the budget in proportion to its start need."
  assert_contains "host $HOST: the background jobs are not started" "$WS/.env" "CGA_SCALE_HORIZON=0"
  for kv in POSTGRES_MEM_LIMIT:1024 MEM_APP:128 ETL_MEM_LIMIT:96 MEM_SCHEDULER:576 MEM_REDIS_CACHE:128 MEM_REDIS_QUEUE:240 MEM_MATRIX:160 MEM_MAS:128 MEM_NGINX:32 MEM_LIVEKIT:256 MEM_EDGE:128; do
    assert_ge     "host $HOST: ${kv%%:*} holds its start need" "$(env_mb "$WS/.env" "${kv%%:*}")" "${kv##*:}"
  done
  SUM=0; for k in POSTGRES_MEM_LIMIT MEM_APP ETL_MEM_LIMIT MEM_SCHEDULER MEM_REDIS_CACHE MEM_REDIS_QUEUE MEM_MATRIX MEM_MAS MEM_NGINX MEM_LIVEKIT MEM_EDGE; do
    v="$(env_mb "$WS/.env" "$k")"; SUM=$(( SUM + ${v:-0} ))
  done
  assert_le       "host $HOST: the caps of the running parts fit the budget" "$SUM" "$(( HOST * 80 / 100 ))"
  rm -rf "$WS"
done

echo "== (8e) an installed box too small for the database and the web app shares the budget and says so =="
WS="$(make_workspace 1900 serving)"
printf 'DERIVED_HOST_MB=1900\n' >> "$WS/.env"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "says each part gets a share" "$WS/out.log" "Each part gets a share of the budget in proportion to its start need."
assert_contains "the table marks the parts"   "$WS/out.log" "below its start need"
assert_absent   "no part is turned off"       "$WS/.env" "CGA_SCALE_HORIZON=0"
rm -rf "$WS"

echo "== (8f) THE VOYAGER CASE: 7873 MB, 4 cores, map data loaded, a 26 GB database, 6 supervisors, speech services =="
# Voyager 2026-12-16: the background jobs died 18 times at a 1089 MB cap. Their idle tree is 18
# PHP processes. The cap must hold it, and the database cap must be above the clock cap.
WS="$(make_workspace 7873 serving)"
sed -i.bak '/^CGA_MEM_PROFILE=/d' "$WS/.env" && rm -f "$WS/.env.bak"
printf 'COMPOSE_FILE=docker-compose.yml:docker-compose.voice-assistant.yml\n' >> "$WS/.env"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_NCPU=4 STUB_DB_MB=26592 STUB_DB_FACTS="map_rows=1 map_accepted=1 mapping_work=0 geodata_work=0" -- --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_eq       "six supervisors"             "$SUPS" "6"
assert_eq       "the start need of the background jobs is 1216 MB" "$HZ_FLOOR" "1216"
assert_contains "the profile is serving"      "$WS/.env" "CGA_MEM_PROFILE=serving"
assert_contains "the budget is 6298 of 7873"  "$WS/out.log" "Memory plan in MB. Budget 6298 of 7873. Profile: serving."
V_HZ="$(env_mb "$WS/.env" MEM_HORIZON)"; V_PG="$(env_mb "$WS/.env" POSTGRES_MEM_LIMIT)"; V_SC="$(env_mb "$WS/.env" MEM_SCHEDULER)"
assert_ge       "the background jobs cap is at or above the start need" "$V_HZ" "$HZ_FLOOR"
assert_ge       "the background jobs cap is above the 1089 MB that failed" "$V_HZ" "1090"
# Wave V9 (2026-12-17): two needs of this box became true, and the plan changed with them.
#   the web app   Its need was a fixed 128 MB. The desk set 512 MB by hand under load. Its start
#                 need is now 465 MB (the 4 workers the pool starts with). Its need is 1600 MB:
#                 the limit at which docker/php/entrypoint.sh runs the full pool of 16 workers,
#                 with the one worker size the entrypoint reads (64 MB).
#   speech        The three speech services are parts of the plan (start needs 980, 256 and
#                 128 MB). Speech to text starts at its largest measured size, because its swap
#                 bound is its memory limit. Before, the plan and the speech limits were
#                 9369 MB on this box.
#   the clock     Its start need holds the tick, the six engine pumps and two branches:
#                 64 + 8 x 64 = 576 MB (Voyager 2026-12-17: at 320 MB the ticks took 25 to
#                 54 seconds and entries did not start; at 444 MB a tick took 2.0 seconds).
# The start needs are then 5397 MB of the budget of 6298 MB, and 901 MB are left. The full
# need of the database is 1662 MB above its start need, so it does not fit. The parts are
# served strictly in the order of the box's work (Voyager 2026-12-17): the database is first,
# so it gets all that is left (1024 + 517 = 1509 MB) and the parts after it keep their start
# needs. With the clock at 320 MB the database got 2181 MB.
assert_eq       "the database gets all that is left" "$V_PG" "1509"
assert_eq       "the background jobs keep their start need" "$V_HZ" "$HZ_FLOOR"
assert_eq       "the clock keeps its start need" "$V_SC" "576"
assert_contains "no part gets its full need, said without a list" "$WS/out.log" "The needs (9913 MB) are larger than the budget. Each part gets what it needs to start. A computer with 12392 MB holds every need."
assert_contains "the part that gets the rest is named" "$WS/out.log" "The part database is next in the order. It gets all that is left: 1509 MB of its need of 2686 MB. The parts after it get what they need to start."
assert_absent   "no empty list is printed"    "$WS/out.log" "in this order: -"
assert_ge       "the database is the largest part" "$V_PG" "$(( V_HZ + 1 ))"
assert_ge       "the database cap is above the clock cap" "$V_PG" "$(( V_SC + 1 ))"
assert_ge       "the clock cap holds its start need" "$V_SC" "576"
assert_contains "the table row shows the true start need" "$WS/out.log" "$(printf '%-22s %7s' 'background jobs' "$HZ_FLOOR")"
assert_contains "the table row shows the clock's floor and need" "$WS/out.log" "$(printf '%-22s %7s %7s' 'clock' 576 832)"
assert_contains "the table row shows the web app's floor and need" "$WS/out.log" "$(printf '%-22s %7s %7s' 'web app' 465 1600)"
assert_contains "the table row shows speech to text" "$WS/out.log" "$(printf '%-22s %7s %7s' 'speech to text' 980 1024)"
assert_contains "the table row shows live speech to text" "$WS/out.log" "$(printf '%-22s %7s %7s' 'live speech to text' 256 512)"
assert_contains "the table row shows text to speech" "$WS/out.log" "$(printf '%-22s %7s %7s' 'text to speech' 512 512)"
assert_contains "the shortfall is stated"     "$WS/out.log" "The needs (9913 MB) are larger than the budget."
assert_contains "the size that holds every need is named" "$WS/out.log" "A computer with 12392 MB holds every need."
assert_absent   "no part is turned off"       "$WS/.env" "CGA_SCALE_HORIZON=0"
V_AP="$(env_mb "$WS/.env" MEM_APP)"; V_VW="$(env_mb "$WS/.env" VOICE_WHISPER_MEM)"; V_VL="$(env_mb "$WS/.env" VOICE_LIVE_MEM)"; V_VP="$(env_mb "$WS/.env" VOICE_PIPER_MEM)"
assert_eq       "the web app keeps its start need" "${V_AP:-0}" "465"
assert_ge       "speech to text holds its largest measured size" "${V_VW:-0}" "980"
assert_ge       "live speech to text holds its start need" "${V_VL:-0}" "256"
assert_ge       "text to speech holds its start need" "${V_VP:-0}" "512"
SUM=0; for k in POSTGRES_MEM_LIMIT MEM_HORIZON MEM_APP ETL_MEM_LIMIT MEM_SCHEDULER MEM_REDIS_CACHE MEM_REDIS_QUEUE MEM_MATRIX MEM_MAS MEM_NGINX VOICE_WHISPER_MEM VOICE_LIVE_MEM VOICE_PIPER_MEM; do
  v="$(env_mb "$WS/.env" "$k")"; SUM=$(( SUM + ${v:-0} ))
done
assert_le       "the caps with the speech services fit the budget" "$SUM" "6298"
assert_absent   "no line says speech is outside the plan" "$WS/out.log" "The speech services are not in this plan"
assert_contains "the per-process size is written for the operator" "$WS/.env" "CGA_MEM_HORIZON_MB_PER_PROCESS=64"

echo "== (8f2) the Voyager case with no speech services and two branches of the clock (CGA_CLOCK_BRANCHES=2) =="
# A workspace of its own: case (8g) below goes on with the workspace of (8f).
# Until wave V9 every part got its need here (6265 MB of 6298 MB) with the web app counted at
# 128 MB. With the true web app need (1600 MB, the full pool of 16 workers) the needs are
# 7737 MB: the database gets its full need, first in the order of the box's work. The web app
# is next and its full need does not fit, so it gets all that is left (465 + 571 = 1036 MB) and
# the parts after it keep their start needs (Voyager 2026-12-17). CGA_MEM_APP_NEED_MB or
# CGA_FPM_WORKER_MB in .env changes the need.
WS2="$(make_workspace 7873 serving)"
sed -i.bak '/^CGA_MEM_PROFILE=/d' "$WS2/.env" && rm -f "$WS2/.env.bak"
printf 'CGA_CLOCK_BRANCHES=2\n' >> "$WS2/.env"
RC="$(run_case "$WS2" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_NCPU=4 STUB_DB_MB=26592 STUB_DB_FACTS="map_rows=1 map_accepted=1 mapping_work=0 geodata_work=0" -- --rederive)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "the clock need is 64 + 10 x 64" "$WS2/out.log" "$(printf '%-22s %7s %7s' 'clock' 576 704)"
assert_eq       "the database gets its full need" "$(env_mb "$WS2/.env" POSTGRES_MEM_LIMIT)" "2686"
assert_eq       "the web app gets all that is left" "$(env_mb "$WS2/.env" MEM_APP)" "1036"
assert_contains "the part that gets the rest is named" "$WS2/out.log" "The part web app is next in the order. It gets all that is left: 1036 MB of its need of 1600 MB."
assert_eq       "the clock keeps its start need" "$(env_mb "$WS2/.env" MEM_SCHEDULER)" "576"
assert_contains "the web app row shows the start need and the need" "$WS2/out.log" "$(printf '%-22s %7s %7s' 'web app' 465 1600)"
assert_contains "the shortfall is stated"     "$WS2/out.log" "The needs (7737 MB) are larger than the budget."
assert_contains "the database gets its full need first" "$WS2/out.log" "in this order: database."
assert_ge       "the clock cap holds its start need" "$(env_mb "$WS2/.env" MEM_SCHEDULER)" "576"
assert_ge       "the background jobs cap holds its start need" "$(env_mb "$WS2/.env" MEM_HORIZON)" "$HZ_FLOOR"
rm -rf "$WS2"

echo "== (8g) a stored cap below the start need is measured again on a run that changes nothing else =="
# The .env of Voyager held MEM_HORIZON=1089m in the ledger. A boot check on the same host
# measures again and says why.
sed -i.bak 's/^MEM_HORIZON=.*/MEM_HORIZON=1089m/' "$WS/.env" && rm -f "$WS/.env.bak"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_NCPU=4 STUB_DB_MB=26592 STUB_DB_FACTS="map_rows=1 map_accepted=1 mapping_work=0 geodata_work=0" -- --boot)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "says why"                    "$WS/out.log" "The memory limit of the part background jobs (1089 MB) is below what it needs to start (1216 MB). Every memory value is measured again."
assert_ge       "the cap is at or above the start need again" "$(env_mb "$WS/.env" MEM_HORIZON)" "$HZ_FLOOR"
# A cap set by hand (taken out of the ledger) is kept, and the script says it is too low.
sed -i.bak 's/^MEM_HORIZON=.*/MEM_HORIZON=1089m/; s/^\(DERIVED_KEYS=.*\)MEM_HORIZON,/\1/' "$WS/.env" && rm -f "$WS/.env.bak"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_NCPU=4 STUB_DB_MB=26592 STUB_DB_FACTS="map_rows=1 map_accepted=1 mapping_work=0 geodata_work=0" -- --rederive)"
assert_contains "a cap set by hand is kept"   "$WS/.env" "MEM_HORIZON=1089m"
assert_contains "the script says it is too low" "$WS/out.log" "is set by hand to 1089 MB. That is below what it needs to start (1216 MB)."
rm -rf "$WS"

echo "== (8h) a tunable per-process size moves the start need =="
WS="$(make_workspace 16384 serving "CGA_MEM_HORIZON_MB_PER_PROCESS=80")"
RC="$(run_case "$WS" -- --rederive)"
assert_contains "the table row follows the variable" "$WS/out.log" "$(printf '%-22s %7s' 'background jobs' "$(( 64 + (1 + SUPS + 2 * SUPS - 1) * 80 ))")"
rm -rf "$WS"

echo "== (8c) --show-memory prints the table and changes nothing =="
WS="$(make_workspace 7900 serving)"
printf 'CGA_MEM_PROFILE_AUTO=serving\nDB_PASSWORD=   # chosen per box\n' >> "$WS/.env"
cp "$WS/.env" "$WS/env.before"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_DB_AVAILABLE=1 STUB_DB_FACTS="map_rows=1" -- --show-memory)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "prints the table"            "$WS/out.log" "Memory plan in MB. Budget 6320 of 7900. Profile: serving."
assert_contains "prints the database row"     "$WS/out.log" "database"
assert_contains "says nothing changes"        "$WS/out.log" "Nothing is changed."
assert_eq       ".env is unchanged"           "$(cat "$WS/.env")" "$(cat "$WS/env.before")"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
assert_absent   "nothing started"             "$WS/docker.log" "compose up"
rm -rf "$WS"

echo "== (8i) database changes: the app is waited for, a failed status is unknown, the apply is verified =="
# Voyager 2026-12-16: 11 changes were pending and none was applied, because the status call
# ran while the web app container was being made again, and the failure read as "none pending".
# full_case <workspace> [VAR=val ...]: a whole run with no network and no real wait.
full_ws() {
  local ws; ws="$(make_workspace 16384 serving)"
  printf 'DERIVED_HOST_MB=16384\n' >> "$ws/.env"
  for p in curl sleep xdg-open open; do printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/$p"; done
  chmod +x "$ws/bin/"*
  echo "$ws"
}
WS="$(full_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PENDING=11 STUB_STATUS_FAILS=2 STUB_APP_FAILS=3 CGA_APP_WAIT_SECONDS=30 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "it waits for the web app and says so" "$WS/out.log" "Waiting for the web app to start (at most 30 seconds)..."
assert_ge       "the app was asked again after the failures" "$(cat "$WS/app_calls")" "4"
assert_ge       "the status was read again after the failures" "$(cat "$WS/status_calls")" "3"
assert_contains "the pending changes are counted" "$WS/out.log" "Applying 11 new database changes..."
assert_contains "the changes are applied"     "$WS/docker.log" "compose exec -T app php artisan migrate --force"
assert_contains "zero pending is verified"    "$WS/out.log" "Every database change is applied."
assert_contains "the workers load the new code" "$WS/docker.log" "compose restart horizon scheduler"
rm -rf "$WS"

WS="$(full_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PENDING=11 STUB_STATUS_FAILS=999 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "status never readable: exit 0" "$RC" "0"
assert_contains "status never readable: it is unknown, not none" "$WS/out.log" "The list of database changes could not be read. Applying database changes now"
assert_contains "status never readable: the apply runs" "$WS/docker.log" "compose exec -T app php artisan migrate --force"
assert_contains "status never readable: the check by hand is named" "$WS/out.log" "docker compose exec app php artisan migrate:status"
assert_absent   "status never readable: no false all-applied" "$WS/out.log" "Every database change is applied."
rm -rf "$WS"

WS="$(full_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PENDING=11 STUB_MIGRATE_NOOP=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_contains "the apply did not work: the count that is left is said" "$WS/out.log" "11 database changes are still not applied."
assert_absent   "the apply did not work: no false all-applied" "$WS/out.log" "Every database change is applied."
rm -rf "$WS"

WS="$(full_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "nothing pending: exit 0"     "$RC" "0"
assert_absent   "nothing pending: no apply"   "$WS/docker.log" "artisan migrate --force"
assert_absent   "nothing pending: no terminal error line" "$WS/out.log" "No such device or address"
rm -rf "$WS"

echo "== (8i2) a plain run applies a plan that changed in the code; a value set by hand stays =="
# Voyager 2026-12-17: the code raised a start need and the box kept the old value until
# --rederive ran by hand. A value in the ledger follows the code on every run.
WS="$(full_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "first run: exit 0"           "$RC" "0"
MAS_NOW="$(grep -E '^MEM_MAS=' "$WS/.env" | cut -d= -f2)"
sed -i.bak 's/^MEM_MAS=.*/MEM_MAS=100m/; s/^MEM_NGINX=.*/MEM_NGINX=40m/; s/^\(DERIVED_KEYS=.*\)MEM_NGINX,/\1/' "$WS/.env" && rm -f "$WS/.env.bak"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "plain run: exit 0"           "$RC" "0"
assert_contains "plain run: the ledger value follows the code" "$WS/.env" "MEM_MAS=$MAS_NOW"
assert_contains "plain run: one line names the change" "$WS/out.log" "The memory plan in the code changed."
assert_contains "plain run: the value is named" "$WS/out.log" "Changed MEM_MAS from 100m to $MAS_NOW."
sed 's/\x1b\[[0-9;]*m//g' "$WS/out.log" | grep -E '^ +sign-in service .*changed, was 100m' >/dev/null && pass "plain run: the table marks the row" || fail "plain run: the table does not mark the sign-in service row"
assert_contains "plain run: the value set by hand stays" "$WS/.env" "MEM_NGINX=40m"
assert_contains "plain run: the config cache is built with the new values" "$WS/docker.log" "artisan config:cache"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_absent   "next run: no change line"    "$WS/out.log" "The memory plan in the code changed."
rm -rf "$WS"

echo "== (8j) a part in a restart loop is named with the reason =="
WS="$(full_ws)"
# docker stub for this case: two containers. fc_horizon starts again between the two readings
# and was stopped for memory; fc_app had one program stopped for memory and kept running.
cat > "$WS/bin/docker-loop" <<'LOOP'
case "$full" in
  "compose ps -a -q") printf 'aaa\nbbb\nccc\n'; exit 0;;
  inspect*)
    n=$(( $(cat "$LOOP_DIR/inspect_calls" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$LOOP_DIR/inspect_calls"
    echo "/fc_postgres 0 false false 0 2816475136"
    echo "/fc_app 0 true false 0 134217728"
    if (( n == 1 )); then echo "/fc_horizon 17 true false 137 1141899264"; else echo "/fc_horizon 18 true true 137 1141899264"; fi
    exit 0;;
esac
LOOP
sed -i.bak "s#^full=\"\\\$\\*\"#full=\"\$*\"; LOOP_DIR=\"$WS\"; . \"$WS/bin/docker-loop\"#" "$WS/bin/docker" && rm -f "$WS/bin/docker.bak"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "the exit code is 3"          "$RC" "3"
assert_contains "the part is named with the count and the limit" "$WS/out.log" "The part fc_horizon stops and starts again without end (18 starts, 1 in this check). It was stopped for memory: its limit is 1089 MB and it needs more."
assert_contains "a program stopped inside a running part is named" "$WS/out.log" "A program inside the part fc_app was stopped for memory (limit 128 MB). The part itself kept running."
assert_absent   "a healthy part is not named" "$WS/out.log" "fc_postgres"
assert_contains "the summary says it"         "$WS/out.log" "One or more parts do not stay up."
rm -rf "$WS"

WS="$(full_ws)"
cat > "$WS/bin/docker-loop" <<'LOOP'
case "$full" in
  "compose ps -a -q") printf 'aaa\n'; exit 0;;
  inspect*) n=$(( $(cat "$LOOP_DIR/inspect_calls" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$LOOP_DIR/inspect_calls"
    echo "/fc_mas $(( 8 + n )) false false 1 104857600"; exit 0;;
esac
LOOP
sed -i.bak "s#^full=\"\\\$\\*\"#full=\"\$*\"; LOOP_DIR=\"$WS\"; . \"$WS/bin/docker-loop\"#" "$WS/bin/docker" && rm -f "$WS/bin/docker.bak"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "a loop for another reason: exit 3" "$RC" "3"
assert_contains "a loop for another reason names the exit code and the log" "$WS/out.log" "Its last exit code is 1. It was not stopped for memory. Read why:  docker logs --tail 50 fc_mas"
rm -rf "$WS"

WS="$(full_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "no container list: exit 0, no check" "$RC" "0"
rm -rf "$WS"

echo "== (8j2) the boot check: old restarts of a part that was not made again are not a loop =="
# Review 2026-12-16: Compose makes again only the parts whose settings changed. fc_mas was not
# made again (same ID) and holds 9 old restarts: no loop. fc_horizon was made again (new ID).
boot_ws() { # horizon restart count after the recreate
  local ws; ws="$(make_workspace 8192 serving)"
  printf 'DERIVED_HOST_MB=4096\n' >> "$ws/.env"
  cat > "$ws/bin/docker-loop" <<LOOP
case "\$full" in
  "compose ps -a -q") printf 'aaa\nbbb\n'; exit 0;;
  inspect*)
    n=\$(( \$(cat "\$LOOP_DIR/inspect_calls" 2>/dev/null || echo 0) + 1 )); echo "\$n" > "\$LOOP_DIR/inspect_calls"
    echo "/fc_mas 9 false false 0 104857600 id_mas_1"
    if (( n == 1 )); then echo "/fc_horizon 18 true false 137 1141899264 id_hz_1"; else echo "/fc_horizon $1 false false 0 1275068416 id_hz_2"; fi
    exit 0;;
esac
LOOP
  sed -i.bak "s#^full=\"\\\$\\*\"#full=\"\$*\"; LOOP_DIR=\"$ws\"; . \"$ws/bin/docker-loop\"#" "$ws/bin/docker" && rm -f "$ws/bin/docker.bak"
  echo "$ws"
}
WS="$(boot_ws 0)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --boot)"
assert_contains "the boot check made the parts again" "$WS/out.log" "Host changed: recreating the running services"
assert_eq       "old restarts, no new one: exit 0" "$RC" "0"
assert_absent   "the part that was not made again is not named" "$WS/out.log" "fc_mas"
assert_contains "no loop is reported"         "$WS/out.log" "No part is in a restart loop."
rm -rf "$WS"
WS="$(boot_ws 2)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --boot)"
assert_eq       "a part made again that starts again: exit 3" "$RC" "3"
assert_contains "the part made again counts from zero" "$WS/out.log" "The part fc_horizon stops and starts again without end (2 starts, 2 in this check)."
assert_absent   "the part that was not made again is not named" "$WS/out.log" "fc_mas"
rm -rf "$WS"

echo "== (8j3) the clock line: its process count against its normal count, and the memory limits =="
# The restart check does not see a clock whose runs stack: that container never starts again
# (Voyager 2026-12-16, 332 processes). clock_ws <process lines of the clock> <docker info answer>
# <inspect lines: name memory memory-plus-swap>.
clock_ws() {
  local ws; ws="$(full_ws)"
  printf '%s\n' "$1" > "$ws/clock_top"; printf '%s\n' "$2" > "$ws/clock_info"; printf '%s\n' "$3" > "$ws/clock_limits"
  cat > "$ws/bin/docker-loop" <<'LOOP'
case "$full" in
  "compose ps -a -q") printf 'aaa\nsched1\n'; exit 0;;
  "compose ps -q scheduler") echo sched1; exit 0;;
  "compose ps -q") printf 'aaa\nsched1\n'; exit 0;;
  "top sched1") echo "UID PID PPID C STIME TTY TIME CMD"; cat "$LOOP_DIR/clock_top"; exit 0;;
  "info --format {{.MemoryLimit}} {{.SwapLimit}}") cat "$LOOP_DIR/clock_info"; exit 0;;
  inspect*MemorySwap*) cat "$LOOP_DIR/clock_limits"; exit 0;;
  inspect*) echo "/fc_scheduler 0 false false 0 738197504 id_sched_1"; exit 0;;
esac
LOOP
  sed -i.bak "s#^full=\"\\\$\\*\"#full=\"\$*\"; LOOP_DIR=\"$ws\"; . \"$ws/bin/docker-loop\"#" "$ws/bin/docker" && rm -f "$ws/bin/docker.bak"
  echo "$ws"
}
NORMAL_MAX="$( . "$REPO/scripts/install/light_lib.sh"; cga_clock_normal_max "$REPO/routes/console.php" )"
REST="root 1 0 0 22:36 ? 00:00:00 /sbin/docker-init -- /usr/local/bin/fc-entrypoint.sh php artisan clock:work
root 7 1 0 22:36 ? 00:00:01 php artisan clock:work
root 90 7 0 22:47 ? 00:00:00 /usr/local/bin/php artisan clock:tick
root 91 90 0 22:47 ? 00:00:00 php artisan timers:fire"
WS="$(clock_ws "$REST" "true true" "/fc_scheduler 738197504 738197504
/fc_etl 0 0")"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_eq       "a healthy clock: exit 0"     "$RC" "0"
assert_contains "the healthy clock is counted against its normal count" "$WS/out.log" "The clock runs 4 programs. Its normal count is at most $NORMAL_MAX."
assert_absent   "a bounded part is not named" "$WS/out.log" "no swap bound"
assert_absent   "no limit line on a box that holds its limits" "$WS/out.log" "This box does not"
assert_absent   "the check starts nothing"    "$WS/docker.log" "force-recreate"
rm -rf "$WS"

# Three runs of the schedule alive at one time: the old command, runs stack. The count is small.
STACK="root 1 0 0 22:36 ? 00:00:00 /sbin/docker-init -- /usr/local/bin/fc-entrypoint.sh php artisan schedule:work
root 7 1 0 22:36 ? 00:00:01 php artisan schedule:work
root 20 7 0 22:44 ? 00:00:00 sh -c '/usr/local/bin/php' 'artisan' schedule:run
root 21 20 0 22:44 ? 00:00:09 /usr/local/bin/php artisan schedule:run
root 30 7 0 22:45 ? 00:00:00 sh -c '/usr/local/bin/php' 'artisan' schedule:run
root 31 30 0 22:45 ? 00:00:07 /usr/local/bin/php artisan schedule:run
root 41 40 0 22:46 ? 00:00:03 /usr/local/bin/php artisan schedule:run"
WS="$(clock_ws "$STACK" "true true" "/fc_scheduler 738197504 738197504")"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_contains "runs that stack are named at a small count" "$WS/out.log" "The clock runs 7 programs. Its normal count is at most $NORMAL_MAX. 3 runs of the schedule are alive at one time: earlier runs did not end. Start the clock again:  docker compose up -d --force-recreate scheduler"
assert_absent   "the check is read-only: nothing is started again" "$WS/docker.log" "force-recreate"
rm -rf "$WS"

# The Voyager count: 332 processes.
MANY="$(for i in $(seq 1 332); do echo "root $i 1 0 20:00 ? 00:00:00 /usr/local/bin/php artisan messages:deliver"; done)"
WS="$(clock_ws "$MANY" "true true" "/fc_scheduler 1302331392 -1
/fc_whisper 2147483648 4294967296
/fc_app 134217728 134217728")"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_contains "a count above the normal count is named" "$WS/out.log" "The clock runs 332 programs. Its normal count is at most $NORMAL_MAX."
assert_contains "parts with a limit and no swap bound are named" "$WS/out.log" "These parts have a memory limit and no swap bound: fc_scheduler fc_whisper. Make them again so the bound applies:  docker compose up -d --force-recreate"
rm -rf "$WS"
WS="$(clock_ws "$REST" "true true" "/fc_scheduler 1302331392 8589934592")"
printf 'CGA_MEMSWAP=8g\n' >> "$WS/.env"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_absent   "the owner's own swap size is not a fault" "$WS/out.log" "no swap bound"
rm -rf "$WS"

# A kernel that does not hold the limits (Vinculum 2026-12-16: a Raspberry Pi 5, "false false").
WS="$(clock_ws "$REST" "false false" "/fc_scheduler 0 -1")"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_contains "a box that does not hold memory limits says so" "$WS/out.log" "This box does not hold the parts to their memory limits: the memory control of the kernel is off."
rm -rf "$WS"
WS="$(clock_ws "$REST" "true false" "/fc_scheduler 1302331392 -1")"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --no-pull --no-boot-unit --no-host-units)"
assert_contains "a box that does not bound swap says so" "$WS/out.log" "This box does not bound the swap of the parts"
rm -rf "$WS"

echo "== (8k) a question with no terminal gives the default and prints no error =="
# /dev/tty exists with no terminal too; opening it fails with "No such device or address".
if ( : < /dev/tty ) 2>/dev/null; then
  echo "  SKIP: this run has a terminal"
else
  ASK_OUT="$( ( eval "$(sed -n '/^has_tty() /p; /^ask() {/,/^}/p' "$SCRIPT")"; ask 'Question? ' 'the-default' ) 2>&1 < /dev/null )"
  assert_eq     "the default is returned and nothing else is printed" "$ASK_OUT" "the-default"
fi

echo "== (9) --boot on the same host changes nothing =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --rederive)"          # the ledger is derived on a 16 GB, 8 core host
BEFORE="$(grep -E '^(MEM_|POSTGRES_MEM_LIMIT|PG_)' "$WS/.env" | sort)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 -- --boot)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "says the host is unchanged"  "$WS/out.log" "Host unchanged"
assert_absent   "nothing recreated"           "$WS/docker.log" "compose up"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
assert_eq       "no derived value moved"      "$(grep -E '^(MEM_|POSTGRES_MEM_LIMIT|PG_)' "$WS/.env" | sort)" "$BEFORE"

echo "== (10) --boot after a RAM resize re-derives and recreates the running services =="
PG_BEFORE="$(env_mb "$WS/.env" POSTGRES_MEM_LIMIT)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_HOST_MB=32768 -- --boot)"
PG_AFTER="$(env_mb "$WS/.env" POSTGRES_MEM_LIMIT)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "names the RAM change"        "$WS/out.log" "The memory of this computer changed (16384 MB to 32768 MB)."
assert_ge       "the postgres cap grew"       "$PG_AFTER" "$(( PG_BEFORE + 1 ))"
assert_contains "only the running services are recreated" "$WS/docker.log" "compose up -d app horizon postgres"
assert_contains "the config cache is re-baked" "$WS/docker.log" "artisan config:cache"
assert_contains "Horizon restarts"            "$WS/docker.log" "compose restart horizon scheduler"
assert_absent   "no interface build"          "$WS/docker.log" "npm run build"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
assert_eq       "the ledger names the new host" "$(env_mb "$WS/.env" DERIVED_HOST_MB)" "32768"

echo "== (11) --boot after a cores-only resize re-derives too =="
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_HOST_MB=32768 STUB_NCPU=16 -- --boot)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "names the cores change"      "$WS/out.log" "The number of processor cores changed (8 to 16)."
assert_eq       "the postgres workers follow the cores" "$(env_mb "$WS/.env" PG_MAX_WORKER_PROCESSES)" "16"
assert_contains "the running services are recreated" "$WS/docker.log" "compose up -d app horizon postgres"
rm -rf "$WS"

echo "== (12) --print-boot-unit =="
WS="$(make_workspace 16384 serving)"
RC="$(run_case "$WS" -- --print-boot-unit)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "runs after Docker"           "$WS/out.log" "After=docker.service"
assert_contains "runs the boot check"         "$WS/out.log" "get-started.sh --boot"
assert_contains "is a oneshot"                "$WS/out.log" "Type=oneshot"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
rm -rf "$WS"

echo "== (13) the addresses and the blank settings =="
WS="$(make_workspace 16384 serving "NGINX_HOST_PORT=127.0.0.1:8085")"
printf 'DB_PASSWORD=   # chosen per box\nCGA_LAN_URL=http://10.9.9.9:8085\n' >> "$WS/.env"
printf '#!/usr/bin/env bash\necho "1.1.1.1 via 10.1.2.1 dev eth0 src 10.1.2.3 uid 1000"\n' > "$WS/bin/ip"
chmod +x "$WS/bin/ip"
RC="$(run_case "$WS" -- --no-pull)"
assert_contains "CGA_LAN_URL follows the new address, no path" "$WS/.env" "CGA_LAN_URL=http://10.1.2.3:8085"
assert_absent   "the old address is gone"     "$WS/.env" "10.9.9.9"
assert_eq       "one CGA_LAN_URL line"        "$(grep -c '^CGA_LAN_URL=' "$WS/.env")" "1"
DBP="$(grep -E '^DB_PASSWORD=' "$WS/.env" | tail -1 | cut -d= -f2-)"
[[ "$DBP" =~ ^[0-9a-f]{48}$ ]] && pass "a blank DB_PASSWORD gets a random value" || fail "a blank DB_PASSWORD gets a random value (got '$DBP')"
assert_contains "a set APP_KEY is kept"       "$WS/.env" "APP_KEY=base64:x"
RC="$(run_case "$WS" -- --no-pull)"
assert_eq       "a set DB_PASSWORD is kept"   "$(grep -E '^DB_PASSWORD=' "$WS/.env" | tail -1 | cut -d= -f2-)" "$DBP"
rm -rf "$WS"

echo "== (14) --print-host-units =="
WS="$(make_workspace 16384 serving)"
mkdir -p "$WS/device-control"
cp "$REPO/device-control/statecraft-device.service" "$WS/device-control/statecraft-device.service"
RC="$(run_case "$WS" -- --print-host-units)"
assert_eq       "exit 0"                      "$RC" "0"
assert_contains "the program runner"          "$WS/out.log" "bundle_supervisor.py --report-every 60"
assert_contains "it restarts always"          "$WS/out.log" "Restart=always"
assert_contains "the device control from the app folder" "$WS/out.log" "$WS/device-control/device_control.py"
assert_absent   "no git pull"                 "$WS/git.log" "pull"
rm -rf "$WS"

echo "== (15) --no-host-units is accepted =="
grep -q -- '--no-host-units)' "$SCRIPT" && pass "the flag is parsed" || fail "the flag is parsed"
grep -q 'NO_HOST_UNITS" != "1"' "$SCRIPT" && pass "the flag skips the host units" || fail "the flag skips the host units"

echo "== (18) the voice of the box starts with the other parts (CGA_BOX_SPEECH) =="
speech_ws() { local w; w="$(full_ws)"; : > "$w/docker-compose.speech.yml"; printf '#!/usr/bin/env bash\nexit 0\n' > "$w/bin/sleep"; chmod +x "$w/bin/sleep"; echo "$w"; }
SPEECH_ARGS=(--no-pull --no-boot-unit --no-host-units)
WS="$(speech_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PIPER_IMAGE=1 STUB_VOICE_FILES=1 CGA_BOX_SPEECH=en_US-ljspeech-high -- "${SPEECH_ARGS[@]}")"
assert_eq       "voice present: exit 0"       "$RC" "0"
assert_contains "voice present: the speech file is in the list" "$WS/.env" "COMPOSE_FILE=docker-compose.yml:docker-compose.speech.yml"
assert_contains "voice present: the voice is named" "$WS/.env" "VOICE_PIPER_VOICE=en_US-ljspeech-high"
assert_contains "voice present: the plan counts it" "$WS/.env" "VOICE_PIPER_MEM=1024m"
assert_contains "voice present: the check loads nothing from the network" "$WS/docker.log" "run --rm --pull never --network none"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PIPER_IMAGE=1 STUB_VOICE_FILES=1 CGA_BOX_SPEECH=en_US-ljspeech-high -- "${SPEECH_ARGS[@]}")"
assert_eq       "second run: the file is in the list one time" "$(grep -c '^COMPOSE_FILE=docker-compose.yml:docker-compose.speech.yml$' "$WS/.env")" "1"
rm -rf "$WS"
for MISSING in "STUB_PIPER_IMAGE=0 STUB_VOICE_FILES=1" "STUB_PIPER_IMAGE=1 STUB_VOICE_FILES=0"; do
  WS="$(speech_ws)"
  # shellcheck disable=SC2086
  RC="$(run_case "$WS" STUB_COMPOSE_OK=1 $MISSING CGA_BOX_SPEECH=en_US-ljspeech-high -- "${SPEECH_ARGS[@]}")"
  assert_eq     "$MISSING: exit 0"            "$RC" "0"
  assert_absent "$MISSING: the speech file stays out" "$WS/.env" "docker-compose.speech.yml"
  rm -rf "$WS"
done
WS="$(speech_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PIPER_IMAGE=1 STUB_VOICE_FILES=1 -- "${SPEECH_ARGS[@]}")"
assert_absent   "no CGA_BOX_SPEECH: nothing is added" "$WS/.env" "docker-compose.speech.yml"
rm -rf "$WS"
WS="$(speech_ws)"
RC="$(run_case "$WS" STUB_COMPOSE_OK=1 STUB_PIPER_IMAGE=1 STUB_VOICE_FILES=1 STUB_PIPER_BROKEN=1 CGA_BOX_SPEECH=en_US-ljspeech-high -- "${SPEECH_ARGS[@]}")"
assert_eq       "the voice cannot start: the install goes on" "$RC" "0"
assert_contains "the voice cannot start: the list has the main file only" "$WS/.env" "COMPOSE_FILE=docker-compose.yml"
assert_absent   "the voice cannot start: the speech file is out again" "$WS/.env" "docker-compose.speech.yml"
rm -rf "$WS"

echo "== (16) the files the memory plan depends on =="
# The boot check gives a part that keeps starting again its new limit too.
grep -q 'ps --services --status running --status restarting' "$SCRIPT" && pass "the boot check reads the parts that keep starting again" || fail "the boot check reads the parts that keep starting again"
# A part the budget cannot hold is kept off through docker-compose.yml.
grep -q 'scale: ${CGA_SCALE_HORIZON:-1}' "$REPO/docker-compose.yml" && pass "docker-compose.yml reads CGA_SCALE_HORIZON" || fail "docker-compose.yml reads CGA_SCALE_HORIZON"
grep -q 'scale: ${CGA_SCALE_SCHEDULER:-1}' "$REPO/docker-compose.yml" && pass "docker-compose.yml reads CGA_SCALE_SCHEDULER" || fail "docker-compose.yml reads CGA_SCALE_SCHEDULER"
# The per-process size of the plan (64 MB) is true only with the command-line code cache off
# (56 MB measured; 66 MB with it on). The image default and the entrypoint both turn it off.
grep -qE '^opcache\.enable_cli[[:space:]]*=[[:space:]]*0' "$REPO/docker/php/php-local.ini" && pass "php-local.ini turns the command-line code cache off" || fail "php-local.ini turns the command-line code cache off"
grep -qE '^opcache\.enable[[:space:]]*=[[:space:]]*1' "$REPO/docker/php/php-local.ini" && pass "php-local.ini keeps the web code cache on" || fail "php-local.ini keeps the web code cache on"
grep -q "printf 'opcache.enable_cli = %s" "$REPO/docker/php/entrypoint.sh" && pass "the entrypoint writes the command-line setting at each start" || fail "the entrypoint writes the command-line setting at each start"
[[ "$(grep -c 'CGA_CLI_OPCACHE: ${CGA_CLI_OPCACHE:-0}' "$REPO/docker-compose.yml")" == "2" ]] && pass "the queue service and the clock get CGA_CLI_OPCACHE" || fail "the queue service and the clock get CGA_CLI_OPCACHE"
# The entrypoint block itself, run against a temp folder: off by default, on with CGA_CLI_OPCACHE=1.
CLI_DIR="$(mktemp -d)"
CLI_BLOCK="$(awk '/^cli_ini=/{on=1} on{print} on && /^fi$/{exit}' "$REPO/docker/php/entrypoint.sh" | sed "s#^cli_ini=.*#cli_ini=$CLI_DIR/zzz-cli.ini#")"
( eval "$CLI_BLOCK" ) 2>/dev/null
assert_contains "the entrypoint block: off by default" "$CLI_DIR/zzz-cli.ini" "opcache.enable_cli = 0"
( CGA_CLI_OPCACHE=1; eval "$CLI_BLOCK" ) 2>/dev/null
assert_contains "the entrypoint block: CGA_CLI_OPCACHE=1 turns it on" "$CLI_DIR/zzz-cli.ini" "opcache.enable_cli = 1"
rm -rf "$CLI_DIR"

echo ""
if [[ "$FAILS" -eq 0 ]]; then
  echo "ALL GET-STARTED CONTRACT CASES PASSED"
  exit 0
else
  echo "$FAILS ASSERTION(S) FAILED"
  exit 1
fi
