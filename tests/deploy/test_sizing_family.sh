#!/usr/bin/env bash
#
# test_sizing_family.sh — THE SIZE-FAMILY GATE for the host-derived memory caps.
#
# Operator order 2026-09-19: "the formulas for derivation need to not have problems", on every
# size, known in advance. This harness runs the REAL get-started.sh in temp dirs with `docker`
# and `git` stubbed (no Docker, no network, no live world) and holds each result to the laws
# below. The runs go in parallel (SIZING_JOBS, default the cores of this computer, at most 8).
#
#   bash tests/deploy/test_sizing_family.sh            # the gate (exit 1 on any breach)
#
# PART A, the families, every closed profile pinned by hand (CGA_MEM_PROFILE_PIN=1):
#   cloud  Azure Dalsv7, 2 GiB a core, deployed public (the TLS edge and the voice SFU run):
#          D2als D4als D8als D16als D32als D48als D64als D96als (measured MemTotal, not nominal)
#   lan    Raspberry Pi / small LAN box, no edge, no voice: 1, 2, 4, 8 GB
#
# PART B, the profile detected by facts (setup flow wave V2): hosts of 1, 2, 4, 8, 16 and 64 GB,
#   each with the map data loaded and not loaded, with the database reachable and not. When the
#   database is not reachable and the map is loaded, .env holds the facts of an earlier check.
#
# PART C, the profile over two runs: a provisional profile is detected again on the next run; an
#   operator pin (in .env, or in the shell) stays; a public box stays serving while map work runs;
#   a light box too small for the full install keeps its light install on --full.
#
# PART E, the first start of the USB box: the database is down and .env holds no fact. The facts come
#   in the environment (CGA_FIRST_DB_MB, CGA_FIRST_MAP_LOADED), with and without the voice of the box
#   (docker-compose.speech.yml). Hosts of 4, 6, 8 and 16 GB.
#
# PART D, static checks: the peak of the schedule on a sample file (cga_sched_peak), and no
#   number in the allocator that names a host size.
#
# Laws (each an assertion):
#   L1 fit        the caps of the services the box runs sum to no more than the budget.
#   L2 needs      when the needs fit the budget, every running service's cap >= its need.
#   L3 floors     no cap is below its service's floor (so never zero: Docker reads 0 as
#                 "uncapped"; never negative).
#   L4 monotonic  within a family and profile, no service's cap falls as the host grows.
#   L5 honest     a host whose needs do not fit says so and names the host that holds them; a
#                 host whose floors do not fit stops with a plain message, writes no cap, and
#                 starts nothing.
#   L6 lanes      the Horizon cap funds the whole tree of the lanes HostCapacity grants it
#                 (the PHP model is mirrored here; tests/Unit/HostCapacityLanesTest.php pins it).
#   L7 database   on 8 GB with the map data loaded the database cap is larger than the scheduler
#                 cap and not under the database need, unless the table marks that row.
#   L8 profile    the facts give the profile; no reachable database gives a provisional one.
#
# The floors and needs are re-stated here on purpose (an independent statement of the contract,
# not a read of the script's own variables):
#   service      floor                       need
#   postgres     1024                        1024 + 64 MB a GB on disk, at most 50% of the budget
#   horizon      64 + 3 x sups x 64          master + (sups + 2 x sups - 1) x 64 + 2 x 192
#                (the whole idle tree: the master, each supervisor and each idle lane, 3 x sups
#                processes of 64 MB, and 64 MB of shared pages. Voyager 2026-12-16: 18 restarts
#                at a 1089 MB cap, which was above the old floor of master + 2 x sups x 64.)
#   app          465                         1600 on 4 cores and more (465 on 1 core, 930 on 2)
#                (php-fpm sizes its pool from its limit: a quarter of the limit is the code cache,
#                96 to 256 MB; 80% of the limit less the code cache is the budget; one worker is
#                planned with 64 MB. The floor holds the 4 workers the pool starts with. The need
#                is the limit at which that rule runs the full pool, 16 workers and at most 4 a
#                core, with the same 64 MB a worker. Voyager 2026-12-16: 128 MB did not hold
#                under load. The desk set 512 MB by hand; that limit holds 4 workers by this rule.)
#   etl          96                          96
#   scheduler    64 + (peak + 2) x 64,       64 + 64 x (peak entries with a process of their own + 6)
#                at least 64 + 4 x 64
#                (the clock: one live tick, no second copy of an entry. The floor holds the tick,
#                every entry with a process of its own that is switched on, and two branches:
#                576 with the six pumps, 320 with the pumps off. Voyager 2026-12-17: at 320 MB
#                with six pumps on the ticks took 25 to 54 seconds. The need holds four branches
#                and every ->ownProcess() entry of the busiest minute. 64 MB a process: 56 MB
#                measured on Voyager 2026-12-16.)
#   redis cache  128                         256
#   redis queue  240                         480 (192 MB queue + persistence headroom)
#   matrix       128                         160
#   mas          128                         128
#   nginx        32                          32
#   voice SFU    256                         256      (cloud only)
#   TLS edge     128                         128      (cloud only)
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
# The installer waits for the web app, reads the database changes with retries and watches for
# restart loops. With the stubs of this file nothing starts, so the waits are zero here.
export CGA_APP_WAIT_SECONDS=0 CGA_APP_WAIT_STEP_SECONDS=0 CGA_LOOP_WATCH_SECONDS=0
# shellcheck source=../../scripts/install/light_lib.sh
. "$REPO/scripts/install/light_lib.sh"

JOBS="${SIZING_JOBS:-$(nproc 2>/dev/null || echo 4)}"
(( JOBS > 8 )) && JOBS=8
(( JOBS < 1 )) && JOBS=1

CLOUD="D2als:3916:2 D4als:7937:4 D8als:15988:8 D16als:32090:16 D32als:64300:32 D48als:96500:48 D64als:128700:64 D96als:193000:96"
LAN="Pi-1G:920:4 Pi-2G:1900:4 Pi-4G:3790:4 Pi-8G:7800:4"
PROFILES="geodata mapping serving"
# VOY is Voyager (7873 MB, 4 cores, the map data loaded): the box the true Horizon floor was found on.
MATRIX="1G:920 2G:1900 4G:3790 8G:7900 VOY:7873 16G:15988 64G:64300"
DB_MB_LOADED=30000

FAILS=0
CHECKS=0
breach() { echo "  BREACH: $1" >&2; FAILS=$((FAILS + 1)); }
ok() { CHECKS=$((CHECKS + 1)); }
clampi() { local v=$1; (( v < $2 )) && v=$2; (( v > $3 )) && v=$3; echo "$v"; }

SUPS="$(grep -cE "^        'supervisor-[a-z0-9-]+' => \[" "$REPO/config/horizon.php")"
PEAK="$(cga_sched_peak "$REPO/routes/console.php")"
NEED_SCHED=$(( 64 + (PEAK + 6) * 64 ))
FLOOR_SCHED=$(( 64 + (PEAK + 2) * 64 )); (( FLOOR_SCHED < 64 + 4 * 64 )) && FLOOR_SCHED=$(( 64 + 4 * 64 ))

# The web app, stated here on its own (not read from the script): the smallest limit at which
# 80% of the limit, less a code cache of a quarter of the limit (96 to 256 MB), holds <workers>
# workers of <each> MB (64 for the start need and for the need: one worker size). Result in R.
app_limit_R() { local w=$1 each=${2:-64} l=1 c
  while :; do c=$(( l / 4 )); (( c < 96 )) && c=96; (( c > 256 )) && c=256
    (( (l * 80 / 100 - c) >= w * each )) && break; l=$(( l + 1 )); done
  R=$l; }
app_limit_R 4 64; APP_FLOOR=$R
declare -A APP_NEED_BY_CORES=()
app_need_R() { local cores=$1 w
  if [[ -z "${APP_NEED_BY_CORES[$cores]:-}" ]]; then
    w=$(( cores * 4 )); (( w > 16 )) && w=16; (( w < 4 )) && w=4
    app_limit_R "$w" 64; (( R < APP_FLOOR )) && R=$APP_FLOOR; APP_NEED_BY_CORES[$cores]=$R
  fi
  R=${APP_NEED_BY_CORES[$cores]}; }

# Pure arithmetic, result in R (no subshell: a fork costs ~40 ms under Git Bash on Windows).
fleet_R() { local aw=$1 d l p
  d=$(( (aw + 2) / 3 )); (( d < 2 )) && d=2
  l=$aw; (( l > 7 )) && l=7; (( l < 2 )) && l=2
  p=$(( (aw + 3) / 4 )); (( p > 4 )) && p=4; (( p < 1 )) && p=1
  R=$(( d + l + aw + aw + aw + p )); }
# hz_need_R <lanes> <master> [lane MB]: the Horizon tree (HostCapacity::horizonNeedMb). The lane
# size defaults to the recycle floor (256); a third lane and after is charged at 400 (laneWorkMb).
hz_need_R() { local aw=$1 master=$2 lane=${3:-256}; fleet_R "$aw"; R=$(( master + (SUPS + R) * 64 + aw * (lane - 64) )); }

ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT

# make_ws <name> <host_mb> <ncpu> <family>: a code folder with the stubs. The docker stub answers
# psql only when the file db_up exists, with the lines of the file facts.
make_ws() {
  local ws="$ROOT/$1" host_mb=$2 ncpu=$3 family=$4
  mkdir -p "$ws/.git" "$ws/config" "$ws/routes" "$ws/bin" "$ws/scripts/install"
  cp "$REPO/get-started.sh" "$ws/"; : > "$ws/docker-compose.yml"
  cp "$REPO/config/horizon.php" "$ws/config/"; cp "$REPO/routes/console.php" "$ws/routes/"
  cp "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/setup_text.env" "$ws/scripts/install/"
  printf 'APP_KEY=x\n' > "$ws/.env.example"
  { printf 'APP_KEY=x\nDB_PASSWORD=x\nARCHIVE_PATH=/srv/no-archive-here\n'
    [[ "$family" == cloud ]] && printf 'COMPOSE_FILE=docker-compose.yml:docker-compose.public.yml\n'
  } > "$ws/.env"
  printf '#!/usr/bin/env bash\nexit 0\n' > "$ws/bin/git"
  cat > "$ws/bin/docker" <<DOCKER
#!/usr/bin/env bash
echo "\$*" >> "$ws/docker.log"
case "\$*" in
  "info --format {{.MemTotal}}") echo $(( host_mb * 1048576 ));;
  "info --format {{.NCPU}}") echo $ncpu;;
  info*|"compose version"*) exit 0;;
  *"compose ps"*) exit 0;;
  *psql*) [ -f "$ws/db_up" ] || exit 1; cat "$ws/facts"; exit 0;;
  *) exit 1;;
esac
DOCKER
  chmod +x "$ws/bin/"*
  echo "$ws"
}
facts_file() { # <ws> <loaded 1|0>
  if [[ "$2" == 1 ]]; then
    printf 'db=ok\ndb_mb=%s\nmap_rows=1\nmap_accepted=1\ngeodata_work=0\nmapping_work=0\nnode_kind=full\njoined=0\n' "$DB_MB_LOADED" > "$1/facts"
  else
    printf 'db=ok\ndb_mb=40\nmap_rows=0\nmap_accepted=0\ngeodata_work=0\nmapping_work=0\nnode_kind=\njoined=0\n' > "$1/facts"
  fi
}
# run <ws> [VAR=val ...] -- <args>: one run, its exit code in <ws>/rc.N (N counts the runs).
run() {
  local ws="$1"; shift
  local -a envs=()
  while [[ $# -gt 0 && "$1" != "--" ]]; do envs+=("$1"); shift; done
  [[ "${1:-}" == "--" ]] && shift
  local n; n=$(( $(ls "$ws" | grep -c '^rc\.') + 1 ))
  ( cd "$ws" && env "${envs[@]}" PATH="$ws/bin:$PATH" bash get-started.sh "$@" > "out.$n" 2>&1 < /dev/null ); echo $? > "$ws/rc.$n"
}
throttle() { while (( $(jobs -rp | wc -l) >= JOBS )); do wait -n 2>/dev/null || true; done; }
val() { grep -E "^$2=" "$1/.env" | tail -1 | cut -d= -f2 | tr -d 'mMbB'; }

# floors_R / needs_R <host_mb> <family> <pg_need>: the sums the box's services hold.
sums() { # host_mb family pg_need [ncpu] -> SUM_FLOOR SUM_NEED MASTER NEED_HZ FLOOR_HZ APP_NEED
  local host_mb=$1 family=$2 pg_need=$3
  app_need_R "${4:-4}"; APP_NEED=$R
  MASTER=$(clampi $(( host_mb * 16 / 1024 )) 64 256)
  hz_need_R 2 "$MASTER"; NEED_HZ=$R
  FLOOR_HZ=$(( 64 + (1 + SUPS + 2 * SUPS - 1) * 64 ))
  SUM_FLOOR=$(( 1024 + FLOOR_HZ + APP_FLOOR + 96 + FLOOR_SCHED + 128 + 240 + 128 + 128 + 32 ))
  SUM_NEED=$(( pg_need + NEED_HZ + APP_NEED + 96 + NEED_SCHED + 256 + 480 + 160 + 128 + 32 ))
  if [[ "$family" == cloud ]]; then SUM_FLOOR=$(( SUM_FLOOR + 384 )); SUM_NEED=$(( SUM_NEED + 384 )); fi
}
# pg_need_for <host_mb> <db_mb>: 1024 + 64 MB a GB on disk, at most half the budget, never under 1024.
pg_need_for() {
  local budget=$(( $1 * 80 / 100 )) n=1024
  if (( ${2:-0} > 0 )); then n=$(( 1024 + $2 * 64 / 1024 )); (( n > budget * 50 / 100 )) && n=$(( budget * 50 / 100 )); (( n < 1024 )) && n=1024; fi
  echo "$n"
}

# check_caps <tag> <ws> <out> <host_mb> <family> <pg_need> <rc> [ncpu]: laws L1, L2, L3, L5 on one
# finished run. Sets CAPS (the caps in the order of NAMES) and OKRUN (1 when the run wrote caps).
NAMES=(postgres horizon app etl scheduler rcache rqueue matrix mas nginx)
check_caps() {
  local tag=$1 ws=$2 out=$3 host_mb=$4 family=$5 pg_need=$6 rc=$7 ncpu=${8:-4} budget sum=0 i
  budget=$(( host_mb * 80 / 100 ))
  sums "$host_mb" "$family" "$pg_need" "$ncpu"
  OKRUN=0; CAPS=()
  if (( SUM_FLOOR > budget )); then
    [[ "$rc" != 0 ]] && ok || breach "$tag: L5 floors ${SUM_FLOOR}m do not fit ${budget}m, yet the run exited 0"
    grep -q "too small for the full install" "$out" && ok || breach "$tag: L5 the stop is not said in plain words"
    grep -q "Nothing was changed" "$out" && breach "$tag: L5 the stop claims nothing was changed, but this run wrote settings" || ok
    grep -q "^MEM_HORIZON=" "$ws/.env" && breach "$tag: L5 caps were written although the floors do not fit" || ok
    return 0
  fi
  [[ "$rc" == 0 ]] && ok || { breach "$tag: get-started exited $rc"; return 0; }
  OKRUN=1
  CAPS=("$(val "$ws" POSTGRES_MEM_LIMIT)" "$(val "$ws" MEM_HORIZON)" "$(val "$ws" MEM_APP)" "$(val "$ws" ETL_MEM_LIMIT)" \
        "$(val "$ws" MEM_SCHEDULER)" "$(val "$ws" MEM_REDIS_CACHE)" "$(val "$ws" MEM_REDIS_QUEUE)" "$(val "$ws" MEM_MATRIX)" \
        "$(val "$ws" MEM_MAS)" "$(val "$ws" MEM_NGINX)")
  local floors=(1024 "$FLOOR_HZ" "$APP_FLOOR" 96 "$FLOOR_SCHED" 128 240 128 128 32)
  local needs=("$pg_need" "$NEED_HZ" "$APP_NEED" 96 "$NEED_SCHED" 256 480 160 128 32)
  if [[ "$family" == cloud ]]; then
    CAPS+=("$(val "$ws" MEM_LIVEKIT)" "$(val "$ws" MEM_EDGE)"); floors+=(256 128); needs+=(256 128)
  fi
  for i in "${!CAPS[@]}"; do sum=$(( sum + CAPS[i] )); done
  (( sum <= budget )) && ok || breach "$tag: L1 caps ${sum}m exceed the budget ${budget}m"
  for i in "${!CAPS[@]}"; do
    (( CAPS[i] >= floors[i] && CAPS[i] > 0 )) && ok || breach "$tag: L3 cap ${CAPS[i]}m of service $i is below its floor ${floors[i]}m"
  done
  local rq_data; rq_data=$(val "$ws" REDIS_QUEUE_MAXMEMORY)
  (( rq_data * 5 <= CAPS[6] * 2 )) && ok || breach "$tag: Redis data ${rq_data}m leaves insufficient persistence headroom in ${CAPS[6]}m"
  if (( SUM_NEED <= budget )); then
    for i in "${!CAPS[@]}"; do (( CAPS[i] >= needs[i] )) && ok || breach "$tag: L2 cap ${CAPS[i]}m of service $i is below its need ${needs[i]}m"; done
    grep -q "larger than the budget" "$out" && breach "$tag: L5 a host whose needs fit was warned" || ok
    REGIME="needs held"
  else
    grep -q "larger than the budget" "$out" && ok || breach "$tag: L5 a host whose needs do not fit was not told"
    grep -q "holds every need" "$out" && ok || breach "$tag: L5 the host that holds every need is not named"
    REGIME="needs short (${SUM_NEED}m)"
  fi
}

echo "== PART A: the families, $(echo $CLOUD $LAN | wc -w | tr -d ' ') sizes x 3 pinned profiles (supervisors=$SUPS, schedule peak=$PEAK, $JOBS at a time) =="
for family in cloud lan; do
  [[ "$family" == cloud ]] && SIZES="$CLOUD" || SIZES="$LAN"
  for profile in $PROFILES; do
    for spec in $SIZES; do
      IFS=: read -r name host_mb ncpu <<<"$spec"
      ws="$(make_ws "A-$family-$profile-$name" "$host_mb" "$ncpu" "$family")"
      printf 'CGA_MEM_PROFILE=%s\nCGA_MEM_PROFILE_PIN=1\n' "$profile" >> "$ws/.env"
      throttle; run "$ws" -- --rederive &
    done
  done
done
wait
printf '%-6s %-7s %-8s %7s | %6s %6s %6s %6s %6s %5s %5s %5s %4s %4s | %5s | %s\n' \
  family size profile budget postgr horizn app etl sched rcach rqueu matrx mas ngnx lanes regime
for family in cloud lan; do
  [[ "$family" == cloud ]] && SIZES="$CLOUD" || SIZES="$LAN"
  for profile in $PROFILES; do
    prev=""
    for spec in $SIZES; do
      IFS=: read -r name host_mb ncpu <<<"$spec"
      ws="$ROOT/A-$family-$profile-$name"; tag="$family/$name/$profile"
      check_caps "$tag" "$ws" "$ws/out.1" "$host_mb" "$family" 1024 "$(cat "$ws/rc.1")" "$ncpu"
      if [[ "$OKRUN" != 1 ]]; then
        printf '%-6s %-7s %-8s %7s | %s\n' "$family" "$name" "$profile" "$(( host_mb * 80 / 100 ))" "stopped: the floors do not fit"
        continue
      fi
      # L4
      if [[ -n "$prev" ]]; then
        read -r -a p <<<"$prev"
        for i in "${!CAPS[@]}"; do (( CAPS[i] >= p[i] )) && ok || breach "$tag: L4 ${NAMES[i]:-service $i} fell from ${p[i]}m to ${CAPS[i]}m as the host grew"; done
      fi
      prev="${CAPS[*]}"
      # L6: the lanes HostCapacity grants (its model, mirrored) when the needs fit
      hz=${CAPS[1]}; conns=$(val "$ws" PG_MAX_CONNECTIONS)
      aw=2
      while (( aw < 512 )); do hz_need_R $(( aw + 1 )) "$MASTER" 400; (( R <= hz )) || break; aw=$(( aw + 1 )); done
      conn_cap=$(( (conns - 30) / 3 )); (( conn_cap < 4 )) && conn_cap=4
      core_lanes=$(( (ncpu * 100 - 50) / 86 ))
      lanes=$aw; (( core_lanes < lanes )) && lanes=$core_lanes; (( conn_cap < lanes )) && lanes=$conn_cap; (( lanes < 2 )) && lanes=2
      if [[ "$REGIME" == "needs held" ]]; then
        lane_mb=256; (( lanes > 2 )) && lane_mb=400
        hz_need_R "$lanes" "$MASTER" "$lane_mb"
        (( R <= hz )) && ok || breach "$tag: L6 ${lanes} lanes need ${R}m, the cap is ${hz}m"
      fi
      printf '%-6s %-7s %-8s %7s | %6s %6s %6s %6s %6s %5s %5s %5s %4s %4s | %5s | %s\n' \
        "$family" "$name" "$profile" "$(( host_mb * 80 / 100 ))" "${CAPS[@]:0:10}" "$lanes" "$REGIME"
    done
  done
done

echo ""
echo "== PART B: the profile from the facts: 6 hosts x map loaded or not x database reachable or not =="
for spec in $MATRIX; do
  IFS=: read -r name host_mb <<<"$spec"
  for loaded in 1 0; do
    for db in up down; do
      ws="$(make_ws "B-$name-$loaded-$db" "$host_mb" 4 lan)"
      facts_file "$ws" "$loaded"
      if [[ "$db" == up ]]; then touch "$ws/db_up"
      elif [[ "$loaded" == 1 ]]; then
        printf 'CGA_MEM_PROFILE=serving\nCGA_MEM_PROFILE_AUTO=serving\nCGA_MEM_PROFILE_PROVISIONAL=0\nCGA_MAP_LOADED=1\nDERIVED_DB_MB=%s\n' "$DB_MB_LOADED" >> "$ws/.env"
      fi
      throttle; run "$ws" -- --rederive &
    done
  done
done

echo "== PART C: the profile over two runs (started with part B) =="
# C1: a provisional profile is detected again on the next run (the boot check, no flag).
c1() {
  local ws="$1"
  run "$ws" -- --rederive
  facts_file "$ws" 1; touch "$ws/db_up"
  run "$ws" -- --boot
}
WS_C1="$(make_ws C1 7900 4 lan)"; throttle; c1 "$WS_C1" &
# C2: an operator changed the profile in .env: it stays, whatever the facts say.
WS_C2="$(make_ws C2 15988 4 lan)"; facts_file "$WS_C2" 1; touch "$WS_C2/db_up"
printf 'CGA_MEM_PROFILE=mapping\nCGA_MEM_PROFILE_AUTO=serving\nCGA_MEM_PROFILE_PROVISIONAL=0\n' >> "$WS_C2/.env"
throttle; run "$WS_C2" -- --rederive &
# C3: an operator sets the profile in the shell: it is kept and written.
WS_C3="$(make_ws C3 15988 4 lan)"; facts_file "$WS_C3" 1; touch "$WS_C3/db_up"
throttle; run "$WS_C3" CGA_MEM_PROFILE=geodata -- --rederive &
# C4: an old box with the deploy pin 'serving' and no CGA_MEM_PROFILE_AUTO: a pin; the facts say geodata work.
WS_C4="$(make_ws C4 15988 4 lan)"; touch "$WS_C4/db_up"
printf 'db=ok\ndb_mb=40\nmap_rows=0\nmap_accepted=0\ngeodata_work=1\nmapping_work=0\nnode_kind=\njoined=0\n' > "$WS_C4/facts"
printf 'CGA_MEM_PROFILE=serving\n' >> "$WS_C4/.env"
throttle; run "$WS_C4" -- --rederive &
# C5: the same box with an automatic profile follows the facts: geodata work leads.
WS_C5="$(make_ws C5 15988 4 lan)"; touch "$WS_C5/db_up"; cp "$WS_C4/facts" "$WS_C5/facts"
printf 'CGA_MEM_PROFILE=serving\nCGA_MEM_PROFILE_AUTO=serving\n' >> "$WS_C5/.env"
throttle; run "$WS_C5" -- --rederive &
# C6: a public box (deploy.sh adds docker-compose.public.yml) with the automatic profile 'serving'
# and geodata work: it stays serving. deploy.sh writes no pin when the value is already serving.
WS_C6="$(make_ws C6 15988 4 cloud)"; touch "$WS_C6/db_up"; cp "$WS_C4/facts" "$WS_C6/facts"
printf 'CGA_MEM_PROFILE=serving\nCGA_MEM_PROFILE_AUTO=serving\n' >> "$WS_C6/.env"
throttle; run "$WS_C6" -- --rederive &
# C7: a light box on a 4 GB board asks for the full install. The floors do not fit, so the run
# stops BEFORE the light install is taken apart: the light keys stay and the light worker is not
# removed.
WS_C7="$(make_ws C7 3790 4 lan)"; touch "$WS_C7/db_up"; facts_file "$WS_C7" 0
printf 'CGA_INSTALL_PROFILE=light\nCOMPOSE_FILE=docker-compose.light.yml\nCGA_MEM_PROFILE=light\nCGA_ENGINE_PUMPS=0\nCGA_NO_PULL=1\n' >> "$WS_C7/.env"
throttle; run "$WS_C7" -- --full &
wait

printf '%-4s %-7s %-5s | %-8s %-4s | %6s %6s %6s | %s\n' size map db profile prov postgr sched horizn result
for spec in $MATRIX; do
  IFS=: read -r name host_mb <<<"$spec"
  for loaded in 1 0; do
    for db in up down; do
      ws="$ROOT/B-$name-$loaded-$db"; tag="B/$name/map=$loaded/db=$db"
      dbmb=0; [[ "$loaded" == 1 ]] && dbmb=$DB_MB_LOADED; [[ "$loaded" == 0 && "$db" == up ]] && dbmb=40
      pg_need=$(pg_need_for "$host_mb" "$dbmb")
      check_caps "$tag" "$ws" "$ws/out.1" "$host_mb" lan "$pg_need" "$(cat "$ws/rc.1")"
      if [[ "$OKRUN" != 1 ]]; then
        printf '%-4s %-7s %-5s | %s\n' "$name" "$loaded" "$db" "stopped: the floors do not fit"
        continue
      fi
      prof="$(grep -E '^CGA_MEM_PROFILE=' "$ws/.env" | tail -1 | cut -d= -f2)"
      prov="$(grep -E '^CGA_MEM_PROFILE_PROVISIONAL=' "$ws/.env" | tail -1 | cut -d= -f2)"
      # L8: a map that is loaded, or no map and no map files, is a serving box.
      [[ "$prof" == serving ]] && ok || breach "$tag: L8 profile is '$prof', want serving"
      want_prov=0; [[ "$db" == down && "$loaded" == 0 ]] && want_prov=1
      [[ "$prov" == "$want_prov" ]] && ok || breach "$tag: L8 provisional is '$prov', want $want_prov"
      if [[ "$want_prov" == 1 ]]; then grep -q "provisional" "$ws/out.1" && ok || breach "$tag: L8 the table does not say provisional"; fi
      grep -q "Memory plan in MB" "$ws/out.1" && ok || breach "$tag: no memory table printed"
      result="ok"
      # L7
      if [[ ( "$name" == 8G || "$name" == VOY ) && "$loaded" == 1 ]]; then
        # L3 again, in words, for the box that failed: the Horizon cap holds the whole idle tree.
        (( CAPS[1] >= FLOOR_HZ )) && ok || breach "$tag: L7 Horizon ${CAPS[1]}m is under its floor ${FLOOR_HZ}m"
        (( CAPS[0] > CAPS[4] )) && ok || breach "$tag: L7 database ${CAPS[0]}m is not larger than the scheduler ${CAPS[4]}m"
        if (( CAPS[0] < pg_need )); then
          grep -E "database .*below its need" "$ws/out.1" >/dev/null && ok || breach "$tag: L7 database ${CAPS[0]}m is under its need ${pg_need}m and the table does not say why"
        else ok; fi
        result="database ${CAPS[0]} > scheduler ${CAPS[4]}, need $pg_need"
      fi
      printf '%-4s %-7s %-5s | %-8s %-4s | %6s %6s %6s | %s\n' "$name" "$loaded" "$db" "$prof" "$prov" "${CAPS[0]}" "${CAPS[4]}" "${CAPS[1]}" "$result"
    done
  done
done

echo ""
echo "== PART C results =="
[[ "$(cat "$WS_C1/rc.1")" == 0 && "$(cat "$WS_C1/rc.2")" == 0 ]] && ok || breach "C1: a run exited non-zero"
grep -q '^CGA_MEM_PROFILE_PROVISIONAL=0' "$WS_C1/.env" && ok || breach "C1: the provisional mark is not cleared on the next run"
grep -q "measured again" "$WS_C1/out.2" && ok || breach "C1: the next run does not say it measured again"
[[ "$(val "$WS_C1" POSTGRES_MEM_LIMIT)" == "$(pg_need_for 7900 "$DB_MB_LOADED")" ]] && ok || breach "C1: the database cap is $(val "$WS_C1" POSTGRES_MEM_LIMIT)m, want its data need $(pg_need_for 7900 "$DB_MB_LOADED")m"
grep -q '^CGA_MAP_LOADED=1' "$WS_C1/.env" && ok || breach "C1: the map fact is not stored"
echo "  C1 provisional then detected: database $(val "$WS_C1" POSTGRES_MEM_LIMIT)m, scheduler $(val "$WS_C1" MEM_SCHEDULER)m"
grep -q '^CGA_MEM_PROFILE=mapping' "$WS_C2/.env" && ok || breach "C2: the operator's profile in .env was overwritten"
grep -q "set by hand" "$WS_C2/out.1" && ok || breach "C2: the table does not say the profile is set by hand"
grep -q '^CGA_MEM_PROFILE=geodata' "$WS_C3/.env" && ok || breach "C3: the profile set in the shell was not kept"
grep -q '^CGA_MEM_PROFILE=serving' "$WS_C4/.env" && ok || breach "C4: the deploy pin 'serving' was overwritten"
grep -q '^CGA_MEM_PROFILE=geodata' "$WS_C5/.env" && ok || breach "C5: an automatic profile did not follow the geodata work"
grep -q '^CGA_MEM_PROFILE=serving' "$WS_C6/.env" && ok || breach "C6: a public box left serving for the geodata work"
grep -q "public address" "$WS_C6/out.1" && ok || breach "C6: the table does not name the public address as the reason"
[[ "$(cat "$WS_C7/rc.1")" != 0 ]] && ok || breach "C7: --full on a box too small for it exited 0"
grep -q "The light install was not changed" "$WS_C7/out.1" && ok || breach "C7: the stop does not say the light install was not changed"
grep -q '^CGA_INSTALL_PROFILE=light' "$WS_C7/.env" && ok || breach "C7: CGA_INSTALL_PROFILE was changed before the stop"
grep -q '^COMPOSE_FILE=docker-compose.light.yml' "$WS_C7/.env" && ok || breach "C7: the light keys were removed before the stop"
grep -q '^CGA_MEM_PROFILE=light' "$WS_C7/.env" && ok || breach "C7: the light memory profile was removed before the stop"
grep -q 'rm -sf worker' "$WS_C7/docker.log" 2>/dev/null && breach "C7: the light worker was removed before the stop" || ok
grep -qE '^(MEM_HORIZON|CGA_MEM_CLOCK_BASE_MB|CGA_MEM_PG_NEED_MB_PER_GB)=' "$WS_C7/.env" && breach "C7: the floor check wrote to .env" || ok
echo "  C6 $(grep -E '^CGA_MEM_PROFILE=' "$WS_C6/.env")  C7 rc=$(cat "$WS_C7/rc.1") $(grep -E '^CGA_INSTALL_PROFILE=' "$WS_C7/.env")"
echo "  C2 $(grep -E '^CGA_MEM_PROFILE=' "$WS_C2/.env")  C3 $(grep -E '^CGA_MEM_PROFILE=' "$WS_C3/.env")  C4 $(grep -E '^CGA_MEM_PROFILE=' "$WS_C4/.env")  C5 $(grep -E '^CGA_MEM_PROFILE=' "$WS_C5/.env")"

echo ""
echo "== PART E: the first start of the USB box: database down, the facts in the environment, with and without the voice =="
# E8 is the measured box of 2026-12-28. PIPER is the start need and the need of a "-high" voice.
E_HOSTS="E4:3790 E6:5700 E8:7987 E16:15988"; PIPER=1024
for spec in $E_HOSTS; do
  IFS=: read -r name host_mb <<<"$spec"
  for sp in 0 1; do
    ws="$(make_ws "$name-$sp" "$host_mb" 4 lan)"
    [[ "$sp" == 1 ]] && printf 'COMPOSE_FILE=docker-compose.yml:docker-compose.speech.yml\nVOICE_PIPER_VOICE=en_US-ljspeech-high\n' >> "$ws/.env"
    throttle; run "$ws" CGA_FIRST_DB_MB=460000 CGA_FIRST_MAP_LOADED=1 -- --rederive &
  done
done
# E-env: a fact in .env wins over the environment. E-db: a running database wins over both.
WS_EE="$(make_ws E-env 15988 4 lan)"; printf 'CGA_MAP_LOADED=0\nDERIVED_DB_MB=40\n' >> "$WS_EE/.env"
throttle; run "$WS_EE" CGA_FIRST_DB_MB=460000 CGA_FIRST_MAP_LOADED=1 -- --rederive &
WS_ED="$(make_ws E-db 15988 4 lan)"; facts_file "$WS_ED" 0; touch "$WS_ED/db_up"
throttle; run "$WS_ED" CGA_FIRST_DB_MB=460000 CGA_FIRST_MAP_LOADED=1 -- --rederive &
WS_EB="$(make_ws E-bad 15988 4 lan)"
throttle; run "$WS_EB" CGA_FIRST_DB_MB='4x' CGA_FIRST_MAP_LOADED=yes -- --rederive &
wait
printf '%-4s %-5s %7s | %6s %6s %6s %5s %5s %5s %5s %5s %4s %4s %5s | %s\n' host voice budget postgr horizn app etl sched rcach rqueu matrx mas ngnx piper buffers/work_mem/cache
for spec in $E_HOSTS; do
  IFS=: read -r name host_mb <<<"$spec"
  for sp in 0 1; do
    ws="$ROOT/$name-$sp"; tag="E/$name/voice=$sp"; budget=$(( host_mb * 80 / 100 )); pg_need=$(pg_need_for "$host_mb" 460000)
    sums "$host_mb" lan "$pg_need" 4
    if (( SUM_FLOOR > budget )); then
      check_caps "$tag" "$ws" "$ws/out.1" "$host_mb" lan "$pg_need" "$(cat "$ws/rc.1")"
      printf '%-4s %-5s %7s | %s\n' "$name" "$sp" "$budget" "stopped: the floors do not fit (the box takes the light install)"; continue
    fi
    pip=0; in_plan=0
    if [[ "$sp" == 1 ]]; then
      pip="$(val "$ws" VOICE_PIPER_MEM)"
      (( SUM_FLOOR + PIPER <= budget )) && in_plan=1
      [[ "$pip" == "$PIPER" ]] && ok || breach "$tag: the voice limit is '$pip', want $PIPER"
      grep -qE '^VOICE_(WHISPER|LIVE)_MEM=' "$ws/.env" && breach "$tag: a limit of speech to text was written, and that part does not run" || ok
      if [[ "$in_plan" == 1 ]]; then grep -q "not in this plan" "$ws/out.1" && breach "$tag: the voice is not in the plan" || ok
      else grep -q "not in this plan" "$ws/out.1" && ok || breach "$tag: the voice is outside the plan and nothing says so"; fi
    fi
    left=$(( budget - SUM_FLOOR - in_plan * PIPER ))
    if [[ "$in_plan" == 0 ]]; then
      check_caps "$tag" "$ws" "$ws/out.1" "$host_mb" lan "$pg_need" "$(cat "$ws/rc.1")"
    else
      [[ "$(cat "$ws/rc.1")" == 0 ]] && ok || breach "$tag: get-started exited $(cat "$ws/rc.1")"
      CAPS=("$(val "$ws" POSTGRES_MEM_LIMIT)" "$(val "$ws" MEM_HORIZON)" "$(val "$ws" MEM_APP)" "$(val "$ws" ETL_MEM_LIMIT)" \
        "$(val "$ws" MEM_SCHEDULER)" "$(val "$ws" MEM_REDIS_CACHE)" "$(val "$ws" MEM_REDIS_QUEUE)" "$(val "$ws" MEM_MATRIX)" "$(val "$ws" MEM_MAS)" "$(val "$ws" MEM_NGINX)")
      floors=(1024 "$FLOOR_HZ" "$APP_FLOOR" 96 "$FLOOR_SCHED" 128 240 128 128 32); total=$pip
      for i in "${!CAPS[@]}"; do
        total=$(( total + CAPS[i] ))
        (( CAPS[i] >= floors[i] )) && ok || breach "$tag: L3 cap ${CAPS[i]}m of ${NAMES[i]} is below its floor ${floors[i]}m"
      done
      (( total <= budget )) && ok || breach "$tag: L1 caps with the voice ${total}m exceed the budget ${budget}m"
    fi
    # The database is first in the order of a serving box: its need, or all that the floors leave.
    want=$pg_need; (( SUM_NEED + in_plan * PIPER > budget && 1024 + left < want )) && want=$(( 1024 + left ))
    (( CAPS[0] >= want )) && ok || breach "$tag: the database gets ${CAPS[0]}m, want at least ${want}m"
    grep -q '^CGA_MAP_LOADED=1' "$ws/.env" && grep -q '^DERIVED_DB_MB=460000' "$ws/.env" && ok || breach "$tag: the facts are not stored in .env"
    grep -q '^CGA_MEM_PROFILE_PROVISIONAL=1' "$ws/.env" && ok || breach "$tag: a plan with no database answer is not provisional"
    (( $(val "$ws" PG_SHARED_BUFFERS) <= 512 )) && ok || breach "$tag: shared_buffers passes its cap"
    printf '%-4s %-5s %7s | %6s %6s %6s %5s %5s %5s %5s %5s %4s %4s %5s | %s\n' "$name" "$sp" "$budget" "${CAPS[@]:0:10}" "$pip" \
      "$(val "$ws" PG_SHARED_BUFFERS)/$(val "$ws" PG_WORK_MEM)/$(val "$ws" PG_EFFECTIVE_CACHE)"
  done
done
grep -q '^DERIVED_DB_MB=40$' "$WS_EE/.env" && ok || breach "E-env: the environment replaced a fact of .env"
grep -q '^DERIVED_DB_MB=40$' "$WS_ED/.env" && grep -q '^CGA_MAP_LOADED=0' "$WS_ED/.env" && ok || breach "E-db: the environment won over the running database"
grep -qE '^(DERIVED_DB_MB|CGA_MAP_LOADED)=' "$WS_EB/.env" && breach "E-bad: a fact that is not a number was stored" || ok

echo ""
echo "== PART D: static checks =="
# D1: the peak of a sample schedule. Entries with a process of their own (->ownProcess()): a every
# minute, b every 5 minutes, c hourly, d at minute 30, e and f at 02:10 (e over two lines), i by
# cron (counted every minute), j twice a day at 01:00 and 13:00, k every 30 minutes. g and l have
# no process of their own (l is a background command of the small lane); h is a comment. 01:00
# holds a b c i k j = 6, the largest minute. The count of all of them is 10.
SAMPLE="$ROOT/console_sample.php"
cat > "$SAMPLE" <<'PHP'
<?php
Schedule::command('a')->everyMinute()->ownProcess();
Schedule::command('b')->everyFiveMinutes()->ownProcess();
Schedule::command('c')->hourly()->withoutOverlapping(5)->ownProcess();
Schedule::command('d')->hourlyAt(30)->ownProcess();
Schedule::command('e')
    ->dailyAt('02:10')->withoutOverlapping(600)->ownProcess();
Schedule::command('f')->dailyAt('02:10')->ownProcess();
Schedule::command('g')->everyMinute()->onOneServer();
Schedule::command('l')->everyMinute()->withoutOverlapping(2)->runInBackground()->onOneServer();
// Schedule::command('h')->everyMinute()->ownProcess();
Schedule::command('i')->cron('* * * * *')->ownProcess();
Schedule::command('j')->twiceDaily(1, 13)->ownProcess();
Schedule::command('k')->everyThirtyMinutes()->ownProcess();
PHP
got="$(cga_sched_peak "$SAMPLE")"
[[ "$got" == 6 ]] && ok || breach "D1: the sample peak is '$got', want 6"
[[ "$(grep -c -- '->ownProcess()' "$SAMPLE")" == 10 ]] && ok || breach "D1: the sample does not hold 10 lines with a process of their own"
[[ "$(cga_sched_need_mb 6 64 64)" == 832 ]] && ok || breach "D1: the clock need of a peak of 6 is not 832"
[[ "$(CGA_CLOCK_BRANCHES=2 cga_sched_need_mb 6 64 64)" == 704 ]] && ok || breach "D1: CGA_CLOCK_BRANCHES=2 does not give a clock need of 704"
[[ "$(cga_sched_floor_mb 6 64 64)" == 576 ]] && ok || breach "D1: the clock floor with six pumps is not 576"
[[ "$(cga_sched_floor_mb 0 64 64)" == 320 ]] && ok || breach "D1: the clock floor with the pumps off is not 320"
[[ "$(cga_sched_floor_mb 1 64 64)" == 320 ]] && ok || breach "D1: the clock floor with one pump is not 320"
# The normal count of the sample: 3 + 3 for each of the 9 own entries (the comment h is not one)
# + 2 others (g, l) = 32.
[[ "$(cga_clock_normal_max "$SAMPLE")" == 32 ]] && ok || breach "D1: the normal process count of the sample is '$(cga_clock_normal_max "$SAMPLE")', want 32"
# 03:07 holds a and i; two more there make 4, under the peak.
printf "Schedule::command('x')->dailyAt('03:07')->ownProcess();\nSchedule::command('y')->dailyAt('3:07')->ownProcess();\n" >> "$SAMPLE"
[[ "$(cga_sched_peak "$SAMPLE")" == 6 ]] && ok || breach "D1: two jobs at 03:07 changed the peak"
printf "Schedule::command('z')->twiceDaily(1, 13)->ownProcess();\n" >> "$SAMPLE"
[[ "$(cga_sched_peak "$SAMPLE")" == 7 ]] && ok || breach "D1: a second job at 01:00 did not raise the peak to 7"
# The real schedule: the six engine pumps start in the same minute, and they are the only entries
# with a process of their own.
[[ "$PEAK" == 6 ]] && ok || breach "D1: the peak of routes/console.php is '$PEAK', want 6 (the engine pumps)"
echo "  sample peak 6 of 10 entries with a process of their own; routes/console.php peak $PEAK, clock need ${NEED_SCHED} MB, floor ${FLOOR_SCHED} MB, normal process count at most $(cga_clock_normal_max "$REPO/routes/console.php")"
# D2: no number in the allocator names a host size.
ALLOC="$(awk '/>>> THE ALLOCATOR/{on=1} on{print} /<<< THE ALLOCATOR/{on=0}' "$REPO/get-started.sh")"
[[ -n "$ALLOC" ]] && ok || breach "D2: the allocator markers are missing"
if printf '%s\n' "$ALLOC" | grep -vE '^[[:space:]]*#' | grep -nE '\$\{?(total_mb|budget_mb|host_mb)\}?"?[[:space:]]+-(lt|le|gt|ge|eq|ne)[[:space:]]+"?[0-9]'; then
  breach "D2: the allocator compares the host size with a fixed number"
else ok; fi
sizes_re="$(for s in $CLOUD $LAN $MATRIX; do IFS=: read -r _ mb _ <<<"$s"; printf '%s|' "$mb"; done)"
sizes_re="${sizes_re%|}|7900|7800|8000|16000|32000|64000"
if printf '%s\n' "$ALLOC" | grep -vE '^[[:space:]]*#' | grep -nwE "($sizes_re)"; then
  breach "D2: the allocator holds a number that names a host size"
else ok; fi
echo "  the allocator holds no host size"

echo ""
if [[ "$FAILS" -eq 0 ]]; then
  echo "THE SIZE FAMILY HOLDS EVERY LAW ($CHECKS checks)"
  exit 0
else
  echo "$FAILS BREACH(ES) of $(( CHECKS + FAILS )) checks"
  exit 1
fi
