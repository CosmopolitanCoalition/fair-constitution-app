#!/usr/bin/env bash
#
# test_v9_installer.sh - the installer lane of wave V9 (found on Voyager and Vinculum, 2026-12-16/17).
#
# Runs the REAL get-started.sh, the REAL docker/vite/build-swap.sh and the REAL functions of
# scripts/install/light_lib.sh in temp folders, with every outside program stubbed on PATH
# (docker, git, uname, systemctl, sudo, install, ip, curl, sleep). python3 is the real one: the
# device settings file is written with it. No Docker, no systemd, no network, and no file outside
# the temp folders is touched.
#
#   (1) the web app need     the limit that holds the php-fpm pool, turned around from the rule of
#                            docker/php/entrypoint.sh; the rule is stated here again on its own.
#   (2) the plan numbers     Voyager (7873 MB, 4 cores, a 26 GB database) with the speech services:
#                            the speech limits are parts of the plan, the caps fit the budget, no
#                            cap is under its start need. A speech limit set by hand is kept. A
#                            box whose budget cannot hold the start needs with speech leaves
#                            speech outside and says so. Speech that joins a sized box measures
#                            every value again.
#   (3) the memory control   a fake "docker info" says the kernel holds no memory limit: the
#                            script says so, changes the start settings file only after the
#                            system-change answer, keeps a backup, leaves a file that holds the
#                            words alone, and never restarts the computer.
#   (4) the build swap       a fake build: the old interface stays while the build runs and after
#                            a failed build; the files of the build before stay; older files go.
#   (5) the device settings  the token (not printed), the settings file, the three .env keys.
#   (6) the screen           scripts/install-kiosk-display.sh runs on every run of a box that has
#                            the screen service, also when the sound session already runs.
#   (7) the settings file    a write keeps the mode of .env; the lock file is made where flock is.
#   (8) parts with no limit  the memory control is on and a running part has no memory limit that
#                            the plan gives it (it was made while the control was off): the parts
#                            are made again (--force-recreate), once, and one line says so. Limits
#                            that match, or a control that is off, make nothing again.
#   (9) the plan of the code a value in the ledger that the current code derives differently is
#                            set again on a plain run, and the table marks the row. A value set
#                            by hand stays. A second run changes nothing.
#
# Run from the repo:  bash tests/deploy/test_v9_installer.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
export CGA_APP_WAIT_SECONDS=0 CGA_APP_WAIT_STEP_SECONDS=0 CGA_LOOP_WATCH_SECONDS=0
# shellcheck source=../../scripts/install/light_lib.sh
. "$REPO/scripts/install/light_lib.sh"

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }
assert_file()     { [[ -f "$2" ]] && pass "$1" || fail "$1 (no file $2)"; }
assert_no_file()  { [[ ! -e "$2" ]] && pass "$1" || fail "$1 (file present: $2)"; }
val() { grep -E "^$2=" "$1/.env" | tail -1 | cut -d= -f2 | tr -d 'mMbB'; }
ON_LINUX=0; [[ "$(uname -s)" == "Linux" ]] && ON_LINUX=1

ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT

# make_ws <name>: a code folder with the stubs. The docker stub reads its answers from STUB_*.
make_ws() {
  local ws="$ROOT/$1"
  mkdir -p "$ws/.git" "$ws/config" "$ws/routes" "$ws/bin" "$ws/home" "$ws/units" "$ws/public" \
    "$ws/scripts/install" "$ws/scripts/ops" "$ws/device-control" "$ws/docker/php" "$ws/docker/vite"
  cp "$REPO/get-started.sh" "$ws/"; : > "$ws/docker-compose.yml"
  cp "$REPO/config/horizon.php" "$ws/config/"; cp "$REPO/routes/console.php" "$ws/routes/"
  cp "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/setup_text.env" "$ws/scripts/install/"
  cp "$REPO/device-control/statecraft-device.service" "$ws/device-control/"
  cp "$REPO/docker/php/zz-pool.conf" "$ws/docker/php/"
  cp "$REPO/docker/vite/build-swap.sh" "$ws/docker/vite/"
  : > "$ws/scripts/ops/bundle_supervisor.py"
  printf 'APP_KEY=x\n' > "$ws/.env.example"
  printf 'APP_KEY=x\nDB_PASSWORD=x\nARCHIVE_PATH=/srv/no-archive-here\nNGINX_HOST_PORT=8081\n' > "$ws/.env"
  cat > "$ws/bin/git" <<'STUB'
#!/usr/bin/env bash
case "$1" in rev-parse) echo "${STUB_HEAD:-deadbeef}";; esac
exit 0
STUB
  cat > "$ws/bin/docker" <<'STUB'
#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
case "$*" in
  "info --format {{.MemTotal}}") echo $(( ${STUB_HOST_MB:-7873} * 1048576 )); exit 0;;
  "info --format {{.NCPU}}")     echo "${STUB_NCPU:-4}"; exit 0;;
  "info --format {{.MemoryLimit}}") echo "${STUB_MEMLIMIT:-true}"; exit 0;;
  "info --format {{.MemoryLimit}} {{.SwapLimit}}") echo "${STUB_MEMLIMIT:-true} true"; exit 0;;
  "compose ps -q app") [ -n "${STUB_APP_ID:-}" ] && echo "$STUB_APP_ID"; exit 0;;
  inspect*NetworkSettings*) echo "${STUB_GATEWAY:-} "; exit 0;;
  # The parts of the stack and their memory limits (case 8): the running containers, their
  # HostConfig.Memory, and the plan of "docker compose config".
  "compose ps -q --status running --status restarting") [ -f "$STUB_WS/ids" ] && cat "$STUB_WS/ids"; exit 0;;
  inspect*HostConfig.Memory*) [ -f "$STUB_WS/running" ] && cat "$STUB_WS/running"; exit 0;;
  "compose config") [ -f "$STUB_WS/compose_config" ] && cat "$STUB_WS/compose_config"; exit 0;;
  *psql*api_keys*) [ -f "$STUB_WS/owners" ] && cat "$STUB_WS/owners"; exit 0;;
  *psql*) [ -f "$STUB_WS/facts" ] || exit 1; cat "$STUB_WS/facts"; exit 0;;
  *"ps --services --status running"*) echo app; exit 0;;
esac
exit 0
STUB
  cat > "$ws/bin/id" <<'STUB'
#!/usr/bin/env bash
case "$*" in -u) echo 1000;; -un) echo cga-tester;; -Gn) echo "cga-tester docker";; *) echo "uid=1000(cga-tester)";; esac
STUB
  cat > "$ws/bin/uname" <<'STUB'
#!/usr/bin/env bash
case "${1:-}" in -m) echo x86_64;; *) echo Linux;; esac
STUB
  cat > "$ws/bin/systemctl" <<'STUB'
#!/usr/bin/env bash
echo "systemctl $*" >> "$STUB_LOG"
case "$*" in *pipewire*) [[ "${STUB_DESKTOP:-1}" == "1" ]] && exit 0 || exit 3;; esac
exit 0
STUB
  cat > "$ws/bin/sudo" <<'STUB'
#!/usr/bin/env bash
echo "sudo $*" >> "$STUB_LOG"
[[ "$1" == "-n" ]] && shift
exec "$@"
STUB
  cat > "$ws/bin/install" <<'STUB'
#!/usr/bin/env bash
src="${@: -2:1}"; dest="${@: -1}"
cp "$src" "$STUB_UNITS/$(basename "$dest")"
STUB
  cat > "$ws/bin/ip" <<'STUB'
#!/usr/bin/env bash
echo "1.1.1.1 via 192.168.7.1 dev eth0 src 192.168.7.42 uid 1000"
STUB
  for p in curl sleep xdg-open reboot shutdown; do printf '#!/usr/bin/env bash\necho "%s $*" >> "$STUB_LOG"\nexit 0\n' "$p" > "$ws/bin/$p"; done
  chmod +x "$ws/bin/"*
  echo "$ws"
}
# run <ws> [VAR=val ...] -- <args>: one run; the output in <ws>/out.log, the exit code echoed.
run() {
  local ws="$1"; shift
  local -a envs=()
  while [[ $# -gt 0 && "$1" != "--" ]]; do envs+=("$1"); shift; done
  [[ "${1:-}" == "--" ]] && shift
  : > "$ws/stub.log"
  ( cd "$ws" && env CGA_SYSTEM_CHANGES=yes "${envs[@]}" PATH="$ws/bin:$PATH" HOME="$ws/home" XDG_CONFIG_HOME="$ws/home/.config" \
      STUB_LOG="$ws/stub.log" STUB_WS="$ws" STUB_UNITS="$ws/units" CGA_SYSTEMD_DIR="$ws/units" \
      bash "$ws/get-started.sh" --no-pull --no-boot-unit "$@" > "$ws/out.log" 2>&1 < /dev/null )
  echo $?
}
# A light installer that does nothing: the runs of (3), (5) and (6) reach the host steps fast.
light_stub() { printf '#!/usr/bin/env bash\nexit 0\n' > "$1/scripts/install/light-install.sh"; }

echo "== (1) the web app need follows the php-fpm pool =="
# The rule of docker/php/entrypoint.sh, stated again: the code cache is a quarter of the limit
# (96 to 256 MB), the budget is 80% of the limit less the code cache, one worker is 64 MB.
workers_at() { local l=$1 c=$(( $1 / 4 )); (( c < 96 )) && c=96; (( c > 256 )) && c=256; local b=$(( l * 80 / 100 - c )); (( b < 0 )) && b=0; echo $(( b / 64 )); }
smallest_for() { local w=$1 l=1; while (( $(workers_at "$l") < w )); do l=$(( l + 1 )); done; echo "$l"; }
grep -q 'worker_mb="$(fpm_whole "${CGA_FPM_WORKER_MB:-}" 64)"' "$REPO/docker/php/entrypoint.sh" && pass "the entrypoint plans 64 MB a worker" || fail "the entrypoint no longer plans 64 MB a worker: read THE WEB APP NEED again"
grep -q 'opcache_mb=$(( limit_mb / 4 ))' "$REPO/docker/php/entrypoint.sh" && pass "the entrypoint gives the code cache a quarter of the limit" || fail "the code cache rule of the entrypoint changed"
grep -q 'pct="$(fpm_whole "${CGA_FPM_MEM_PCT:-}" 80)"' "$REPO/docker/php/entrypoint.sh" && pass "the entrypoint plans with 80% of the limit" || fail "the share rule of the entrypoint changed"
assert_eq "the pool file holds 16 workers" "$(cga_fpm_pool_children "$REPO/docker/php/zz-pool.conf")" "16"
for w in 2 4 8 16; do
  assert_eq "the limit that holds $w workers" "$(cga_fpm_limit_mb "$w")" "$(smallest_for "$w")"
done
assert_eq "the pool file starts 4 workers" "$(cga_fpm_pool_start "$REPO/docker/php/zz-pool.conf")" "4"
assert_eq "the start need (the 4 workers the pool starts with)" "$(cga_app_floor_mb 4 "$REPO/docker/php/zz-pool.conf")" "$(smallest_for 4)"
assert_eq "the start need is 465 MB" "$(cga_app_floor_mb 4 "$REPO/docker/php/zz-pool.conf")" "465"
(( $(cga_app_floor_mb 4 "$REPO/docker/php/zz-pool.conf") <= 512 )) && pass "the start need is inside the 512 MB the desk set by hand on Voyager" || fail "the start need passed 512 MB"
assert_eq "the smallest pool of a light box (2 workers)" "$(cga_app_light_need_mb)" "280"
# The need, stated again: the smallest limit at which the entrypoint rule runs the full pool,
# with the worker size the entrypoint reads (CGA_FPM_WORKER_MB, 64). Never below the start need.
# The need and the entrypoint read one worker size, so the pool the need counts is the pool
# that runs at that limit.
need_for() { local w=$1 each=${2:-64} l=1 c; while :; do c=$(( l / 4 )); (( c < 96 )) && c=96; (( c > 256 )) && c=256; (( l * 80 / 100 - c >= w * each )) && break; l=$(( l + 1 )); done; (( l < 465 )) && l=465; echo "$l"; }
NEED4="$(cga_app_need_mb 4 "$REPO/docker/php/zz-pool.conf")"
assert_eq "the need on 4 cores (16 workers of 64 MB)" "$NEED4" "$(need_for 16)"
assert_eq "the need on 4 cores is 1600 MB" "$NEED4" "1600"
assert_eq "at the need the entrypoint rule runs the full pool (16 workers)" "$(workers_at "$NEED4")" "16"
assert_eq "one MB under the need the rule runs fewer workers" "$(workers_at $(( NEED4 - 1 )))" "15"
assert_eq "the need and the entrypoint rule of the script agree" "$(cga_fpm_workers_at "$NEED4")" "16"
assert_eq "the need on 1 core (4 workers) is the start need" "$(cga_app_need_mb 1 "$REPO/docker/php/zz-pool.conf")" "465"
assert_eq "the need on 64 cores stays at the pool (16 workers)" "$(cga_app_need_mb 64 "$REPO/docker/php/zz-pool.conf")" "1600"
assert_eq "CGA_FPM_MAX_CHILDREN sets the pool" "$(CGA_FPM_MAX_CHILDREN=32 cga_app_need_mb 4 "$REPO/docker/php/zz-pool.conf")" "$(need_for 32)"
# One worker size for the plan and for the container: the measured 20 MB gives 582 MB, and the
# entrypoint rule runs the 16 workers at that limit with the same key.
assert_eq "CGA_FPM_WORKER_MB sets the size of a worker (the measured 20 MB: 582 MB)" "$(CGA_FPM_WORKER_MB=20 cga_app_need_mb 4 "$REPO/docker/php/zz-pool.conf")" "582"
assert_eq "with that key the entrypoint rule runs the full pool at 582 MB" "$(CGA_FPM_WORKER_MB=20 cga_fpm_workers_at 582)" "16"
assert_eq "no second worker size is left in the need" "$(CGA_FPM_CHILD_MB=20 cga_app_need_mb 4 "$REPO/docker/php/zz-pool.conf")" "1600"
for f in docker-compose.yml docker-compose.light.yml; do
  grep -q 'CGA_FPM_WORKER_MB: ${CGA_FPM_WORKER_MB:-}' "$REPO/$f" && pass "$f passes CGA_FPM_WORKER_MB to the web app" || fail "$f does not pass CGA_FPM_WORKER_MB to the web app: the plan and the pool can differ"
done
assert_eq "CGA_MEM_APP_NEED_MB sets the need" "$(CGA_MEM_APP_NEED_MB=512 cga_app_need_mb 4)" "512"
assert_eq "CGA_MEM_APP_FLOOR_MB sets the start need" "$(CGA_MEM_APP_FLOOR_MB=300 cga_app_floor_mb 4)" "300"
assert_eq "CGA_FPM_WORKER_MB changes the start need" "$(CGA_FPM_WORKER_MB=40 cga_app_floor_mb 4 "$REPO/docker/php/zz-pool.conf")" "$(( (4 * 40 + 96) * 100 / 80 ))"
assert_eq "the light app need is the start need" "$(cga_light_caps 4096 80 | grep -c '^MEM_APP=')" "1"
light_app="$(cga_light_caps 920 80 | awk -F= '$1=="MEM_APP"{print $2}')"; light_app="${light_app%m}"
light_need="$(cga_light_caps 920 80 | awk -F= '$1=="LIGHT_NEEDS_MB"{print $2}')"
assert_eq "the light needs hold the smallest pool (128 + 280 + 128 + 192 + 48 + 24)" "$light_need" "800"
light_app="$(cga_light_caps 1024 80 | awk -F= '$1=="MEM_APP"{print $2}')"; light_app="${light_app%m}"
(( light_app >= 280 )) && pass "a 1 GB light box gives the web app its smallest pool ($light_app MB)" || fail "a 1 GB light box gives the web app $light_app MB, under 280"

echo "== (2) the plan numbers: Voyager with the speech services =="
SUPS="$(grep -cE "^        'supervisor-[a-z0-9-]+' => \[" "$REPO/config/horizon.php")"
FLOOR_HZ=$(( 64 + 3 * SUPS * 64 ))
voy_env() { printf 'CGA_MEM_PROFILE=serving\nCGA_MEM_PROFILE_PIN=1\nDERIVED_DB_MB=26592\nCGA_MAP_LOADED=1\nCOMPOSE_FILE=docker-compose.yml:docker-compose.voice-assistant.yml\n' >> "$1/.env"; }
# The workspaces, run at one time.
WS_A="$(make_ws voy)";       voy_env "$WS_A"
WS_B="$(make_ws voy-kept)";  voy_env "$WS_B"; printf 'VOICE_WHISPER_MEM=1300m\n' >> "$WS_B/.env"
WS_C="$(make_ws small)";     voy_env "$WS_C"
WS_D="$(make_ws joined)";    voy_env "$WS_D"; sed -i 's/:docker-compose.voice-assistant.yml//' "$WS_D/.env"
WS_E="$(make_ws model)";     voy_env "$WS_E"; printf 'VOICE_WHISPER_MODEL=medium-int8\n' >> "$WS_E/.env"
WS_F="$(make_ws pumps-off)"; voy_env "$WS_F"; printf 'CGA_ENGINE_PUMPS=false\n' >> "$WS_F/.env"
( run "$WS_A" -- --rederive > "$WS_A/rc" ) &
( run "$WS_B" -- --rederive > "$WS_B/rc" ) &
( run "$WS_C" STUB_HOST_MB=5200 -- --rederive > "$WS_C/rc" ) &
( run "$WS_D" -- --rederive > "$WS_D/rc" ) &
( run "$WS_E" STUB_HOST_MB=16000 -- --rederive > "$WS_E/rc" ) &
( run "$WS_F" -- --rederive > "$WS_F/rc" ) &
wait
BUDGET=$(( 7873 * 80 / 100 ))
assert_eq "Voyager: exit 0" "$(cat "$WS_A/rc")" "0"
sed -n '/Memory plan in MB/,$p' "$WS_A/out.log" | sed 's/\x1b\[[0-9;]*m//g' | sed -n '1,22p'
KEYS="POSTGRES_MEM_LIMIT MEM_HORIZON MEM_APP ETL_MEM_LIMIT MEM_SCHEDULER MEM_REDIS_CACHE MEM_REDIS_QUEUE MEM_MATRIX MEM_MAS MEM_NGINX VOICE_WHISPER_MEM VOICE_LIVE_MEM VOICE_PIPER_MEM"
sum=0; for k in $KEYS; do v="$(val "$WS_A" "$k")"; sum=$(( sum + ${v:-0} )); done
(( sum <= BUDGET )) && pass "Voyager: the plan with speech is $sum MB, inside the budget of $BUDGET MB (the box has 7873 MB)" || fail "Voyager: the plan with speech is $sum MB, over the budget of $BUDGET MB"
(( $(val "$WS_A" VOICE_WHISPER_MEM) >= 980 )) && pass "Voyager: speech to text holds its largest measured size ($(val "$WS_A" VOICE_WHISPER_MEM) MB >= 980)" || fail "Voyager: speech to text is under its start need: $(val "$WS_A" VOICE_WHISPER_MEM)"
(( $(val "$WS_A" VOICE_LIVE_MEM) >= 256 )) && pass "Voyager: live speech to text has its start need ($(val "$WS_A" VOICE_LIVE_MEM) MB >= 256)" || fail "Voyager: live speech to text is under its start need"
(( $(val "$WS_A" VOICE_PIPER_MEM) >= 512 )) && pass "Voyager: text to speech has its start need ($(val "$WS_A" VOICE_PIPER_MEM) MB >= 128)" || fail "Voyager: text to speech is under its start need"
(( $(val "$WS_A" MEM_APP) >= 465 )) && pass "Voyager: the web app has its start need ($(val "$WS_A" MEM_APP) MB >= 465, was 128)" || fail "Voyager: the web app is under its start need: $(val "$WS_A" MEM_APP)"
(( $(val "$WS_A" MEM_HORIZON) >= FLOOR_HZ )) && pass "Voyager: the background jobs have their start need ($(val "$WS_A" MEM_HORIZON) MB >= $FLOOR_HZ)" || fail "Voyager: the background jobs are under their start need"
assert_eq "Voyager: the clock gets its start need with six engine pumps (64 + 8 x 64)" "$(val "$WS_A" MEM_SCHEDULER)" "576"
assert_eq "Voyager: the database gets all that is left" "$(val "$WS_A" POSTGRES_MEM_LIMIT)" "1541"
(( $(val "$WS_A" POSTGRES_MEM_LIMIT) > $(val "$WS_A" MEM_SCHEDULER) )) && pass "Voyager: the database ($(val "$WS_A" POSTGRES_MEM_LIMIT) MB) is above the clock ($(val "$WS_A" MEM_SCHEDULER) MB)" || fail "Voyager: the database is not above the clock"
assert_contains "Voyager: the table has the speech to text row" "$WS_A/out.log" "speech to text"
assert_contains "Voyager: the table has the text to speech row" "$WS_A/out.log" "text to speech"
assert_absent   "Voyager: the old line is gone" "$WS_A/out.log" "The speech services are not in this plan"
for k in VOICE_WHISPER_MEM VOICE_LIVE_MEM VOICE_PIPER_MEM MEM_APP; do
  grep -E '^DERIVED_KEYS=' "$WS_A/.env" | grep -q "$k" && pass "Voyager: $k is in the ledger" || fail "Voyager: $k is not in the ledger"
done

# The engine pumps off (CGA_ENGINE_PUMPS=false): the clock has no pump to keep room for, so its
# start need is 64 + 4 x 64 = 320 MB, and the database gets the 256 MB more (1024 + 1157).
assert_eq "pumps off: exit 0" "$(cat "$WS_F/rc")" "0"
assert_eq "pumps off: the clock gets 320 MB" "$(val "$WS_F" MEM_SCHEDULER)" "320"
assert_eq "pumps off: the database gets all that is left" "$(val "$WS_F" POSTGRES_MEM_LIMIT)" "1797"

assert_eq "kept: exit 0" "$(cat "$WS_B/rc")" "0"
assert_contains "kept: the limit set by hand stays in .env" "$WS_B/.env" "VOICE_WHISPER_MEM=1300m"
assert_contains "kept: the table says so" "$WS_B/out.log" "set by hand, kept"
grep -E '^DERIVED_KEYS=' "$WS_B/.env" | grep -q "VOICE_WHISPER_MEM" && fail "kept: the key set by hand joined the ledger" || pass "kept: the key set by hand is not in the ledger"
sum=1300; for k in $KEYS; do [[ "$k" == VOICE_WHISPER_MEM ]] && continue; v="$(val "$WS_B" "$k")"; sum=$(( sum + ${v:-0} )); done
(( sum <= BUDGET )) && pass "kept: the plan with the kept limit is $sum MB, inside the budget of $BUDGET MB" || fail "kept: the plan is $sum MB, over the budget"

# 5200 MB: the budget is 4160 MB. The start needs with no speech fit (4033 MB, with the clock at
# 576 MB: the tick, the six engine pumps and two branches); with speech
# (1364 MB more) they do not. Speech stays outside the plan and the box is sized as before.
assert_eq "small box: exit 0" "$(cat "$WS_C/rc")" "0"
assert_contains "small box: speech stays outside the plan and the line says so" "$WS_C/out.log" "The speech services are not in this plan: what they need to start does not fit in the budget."
assert_absent   "small box: no speech limit is written" "$WS_C/.env" "VOICE_WHISPER_MEM="
grep -q '^MEM_HORIZON=' "$WS_C/.env" && pass "small box: the other limits are written" || fail "small box: the other limits are not written"

# Speech joins a box that was sized without it: a plain check (the boot check) measures all again.
assert_eq "joined: the first run exits 0" "$(cat "$WS_D/rc")" "0"
app_before="$(val "$WS_D" MEM_APP)"
sed -i 's/^COMPOSE_FILE=.*/COMPOSE_FILE=docker-compose.yml:docker-compose.voice-assistant.yml/' "$WS_D/.env"
RC="$(run "$WS_D" -- --boot)"
assert_contains "joined: the script says speech joined the plan" "$WS_D/out.log" "The speech services are now parts of the memory plan. Every memory value is measured again."
grep -q '^VOICE_WHISPER_MEM=' "$WS_D/.env" && pass "joined: the speech limits are written" || fail "joined: no speech limit was written"
sum=0; for k in $KEYS; do v="$(val "$WS_D" "$k")"; sum=$(( sum + ${v:-0} )); done
(( sum <= BUDGET )) && pass "joined: the plan is $sum MB, inside the budget (the web app went from $app_before to $(val "$WS_D" MEM_APP) MB)" || fail "joined: the plan is $sum MB, over the budget of $BUDGET MB"

# A speech model with no measurement keeps the limit of the compose file as both sizes.
assert_eq "other model: exit 0" "$(cat "$WS_E/rc")" "0"
assert_contains "other model: speech to text keeps 2048 MB" "$WS_E/.env" "VOICE_WHISPER_MEM=2048m"
assert_eq "the speech sizes of the measured model" "$(cga_voice_sizes small-int8 | tr '\n' ';')" "whisper VOICE_WHISPER_MEM 980 1024;whisper_live VOICE_LIVE_MEM 256 512;piper VOICE_PIPER_MEM 512 512;"
assert_eq "an override of a speech size" "$(CGA_MEM_PIPER_NEED_MB=768 cga_voice_sizes | awk '$1=="piper"{print $4}')" "768"
# Lane voice-quality: a high voice has the larger text to speech size; the box's own voice follows host memory.
assert_eq "a high voice: text to speech sizes" "$(cga_voice_sizes small-int8 en_US-ljspeech-high | awk '$1=="piper"{print $3" "$4}')" "1024 1024"
assert_eq "a medium voice: text to speech sizes" "$(cga_voice_sizes small-int8 en_US-ljspeech-medium | awk '$1=="piper"{print $3" "$4}')" "512 512"
assert_eq "a 1 GB board keeps the medium voice" "$(cga_piper_voice 906)" "en_US-ljspeech-medium"
assert_eq "a 4 GB board gets the high voice" "$(cga_piper_voice 4096)" "en_US-ljspeech-high"
assert_eq "the memory line of the high voice is set by a key" "$(CGA_PIPER_HIGH_MIN_MB=8192 cga_piper_voice 4096)" "en_US-ljspeech-medium"
assert_eq "an old voice with no right to pass it on is replaced" "$(for v in en_US-lessac-high en_US-lessac-medium en_GB-alan-medium en_US-ljspeech-high en_GB-cori-high ""; do cga_voice_withdrawn "$v" && printf y || printf n; done)" "yyynnn"
assert_eq "a named voice wins" "$(CGA_PIPER_VOICE=en_GB-cori-high cga_piper_voice 512)" "en_GB-cori-high"

echo "== (3) the memory control of the kernel =="
T="$ROOT/ctl"; mkdir -p "$T/bin"
printf '#!/usr/bin/env bash\ncase "$*" in "info --format {{.MemoryLimit}}") echo "${STUB_MEMLIMIT:-}";; esac\nexit 0\n' > "$T/bin/docker"; chmod +x "$T/bin/docker"
assert_eq "docker info says false: off" "$(PATH="$T/bin:$PATH" STUB_MEMLIMIT=false cga_memory_control "$T/none")" "off"
assert_eq "docker info says true: on" "$(PATH="$T/bin:$PATH" STUB_MEMLIMIT=true cga_memory_control "$T/none")" "on"
printf 'cpuset cpu io pids\n' > "$T/controllers"
assert_eq "no answer from docker, the kernel list lacks memory: off" "$(PATH="$T/bin:$PATH" STUB_MEMLIMIT= cga_memory_control "$T/controllers")" "off"
printf 'cpuset cpu io memory pids\n' > "$T/controllers"
assert_eq "no answer from docker, the kernel list holds memory: on" "$(PATH="$T/bin:$PATH" STUB_MEMLIMIT= cga_memory_control "$T/controllers")" "on"
assert_eq "no answer and no list: unknown" "$(PATH="$T/bin:$PATH" STUB_MEMLIMIT= cga_memory_control "$T/none")" "unknown"
PI_LINE='console=serial0,115200 console=tty1 root=PARTUUID=0b779023-02 rootfstype=ext4 fsck.repair=yes rootwait cfg80211.ieee80211_regdom=US'
assert_eq "the words go to the end of the one line" "$(cga_cmdline_with_memory "$PI_LINE")" "$PI_LINE cgroup_enable=memory cgroup_memory=1"
assert_eq "a line that holds both words is the same line" "$(cga_cmdline_with_memory "$PI_LINE cgroup_enable=memory cgroup_memory=1")" "$PI_LINE cgroup_enable=memory cgroup_memory=1"
assert_eq "a line that holds one word gets the other" "$(cga_cmdline_with_memory "$PI_LINE cgroup_memory=1")" "$PI_LINE cgroup_memory=1 cgroup_enable=memory"
cga_cmdline_has_memory "$PI_LINE" && fail "a plain line is read as changed" || pass "a plain line is not read as changed"

WS="$(make_ws memctl)"; light_stub "$WS"
printf '%s\n' "$PI_LINE" > "$WS/cmdline.txt"
RC="$(run "$WS" STUB_MEMLIMIT=false CGA_CMDLINE_FILE="$WS/cmdline.txt" CGA_SYSTEM_CHANGES=no -- --light --no-host-units)"
assert_eq       "answer No: exit 0" "$RC" "0"
assert_contains "answer No: the script says the limits are not in force" "$WS/out.log" "The memory limits of the parts are not in force on this computer."
assert_eq       "answer No: the file is not changed" "$(cat "$WS/cmdline.txt")" "$PI_LINE"
assert_no_file  "answer No: no backup is made" "$WS/cmdline.txt.cga-backup"
assert_contains "answer No: the line says how to fix it later" "$WS/out.log" "The start settings were not changed."
RC="$(run "$WS" STUB_MEMLIMIT=false CGA_CMDLINE_FILE="$WS/cmdline.txt" -- --rederive)"
assert_eq       "--rederive: the file is not changed" "$(cat "$WS/cmdline.txt")" "$PI_LINE"
assert_contains "--rederive: the script says how to fix it" "$WS/out.log" "answer Y to the question about the memory control"
RC="$(run "$WS" STUB_MEMLIMIT=false CGA_CMDLINE_FILE="$WS/cmdline.txt" -- --light --no-host-units)"
assert_eq       "answer Yes: exit 0" "$RC" "0"
assert_eq       "answer Yes: the file is one line with the two words" "$(cat "$WS/cmdline.txt")" "$PI_LINE cgroup_enable=memory cgroup_memory=1"
assert_eq       "answer Yes: the file is still one line" "$(grep -c '' "$WS/cmdline.txt")" "1"
assert_eq       "answer Yes: the backup holds the old line" "$(cat "$WS/cmdline.txt.cga-backup" 2>/dev/null)" "$PI_LINE"
assert_contains "answer Yes: a restart is named" "$WS/out.log" "The memory limits work after a restart of this computer. This script does not restart it."
assert_absent   "answer Yes: the computer is not restarted (reboot)" "$WS/stub.log" "reboot"
assert_absent   "answer Yes: the computer is not restarted (shutdown)" "$WS/stub.log" "shutdown"
RC="$(run "$WS" STUB_MEMLIMIT=false CGA_CMDLINE_FILE="$WS/cmdline.txt" -- --light --no-host-units)"
assert_eq       "again before the restart: the file is the same" "$(cat "$WS/cmdline.txt")" "$PI_LINE cgroup_enable=memory cgroup_memory=1"
assert_eq       "again before the restart: the backup is still the first file" "$(cat "$WS/cmdline.txt.cga-backup")" "$PI_LINE"
assert_contains "again before the restart: the script says a restart is needed" "$WS/out.log" "already hold the change. It works after a restart of this computer."
assert_absent   "again before the restart: no reboot" "$WS/stub.log" "reboot"
RC="$(run "$WS" STUB_MEMLIMIT=true CGA_CMDLINE_FILE="$WS/cmdline.txt" -- --light --no-host-units)"
assert_absent   "the memory control is on: nothing is said" "$WS/out.log" "not in force"

echo "== (4) the interface build: the old interface stays until the new one is complete =="
B="$ROOT/build"; mkdir -p "$B/public/build/assets"
printf '{"old":1}\n' > "$B/public/build/manifest.json"
printf 'old-a\n' > "$B/public/build/assets/app-OLD1.js"
printf 'shared\n' > "$B/public/build/assets/vendor-SAME.js"
# The fake build writes the new files, and looks at the folder the pages read WHILE it runs.
cat > "$B/fake-build.sh" <<'FAKE'
#!/bin/sh
out="$CGA_BUILD_OUT"
[ -n "$out" ] || exit 9
mkdir -p "$out/assets"
[ -s public/build/manifest.json ] && echo present > during.txt || echo absent > during.txt
cat public/build/manifest.json > during-manifest.txt 2>/dev/null
[ "${FAKE_FAIL:-0}" = "1" ] && { echo partial > "$out/assets/half.js"; exit 7; }
printf '{"new":%s}\n' "${FAKE_N:-2}" > "$out/manifest.json"
printf 'new-%s\n' "${FAKE_N:-2}" > "$out/assets/app-NEW${FAKE_N:-2}.js"
printf 'shared\n' > "$out/assets/vendor-SAME.js"
[ "${FAKE_EMPTY:-0}" = "1" ] && : > "$out/manifest.json"
exit 0
FAKE
swap() { ( cd "$B" && env "$@" CGA_BUILD_ROOT="$B" CGA_BUILD_CMD='sh ./fake-build.sh' sh "$REPO/docker/vite/build-swap.sh" > swap.out 2>&1 ); echo $?; }
RC="$(swap FAKE_FAIL=1)"
assert_eq       "a failed build: its exit code comes back" "$RC" "7"
assert_eq       "a failed build: the old manifest is in place" "$(cat "$B/public/build/manifest.json")" '{"old":1}'
assert_file     "a failed build: the old files are in place" "$B/public/build/assets/app-OLD1.js"
assert_no_file  "a failed build: the half build is removed" "$B/public/build-next"
assert_contains "a failed build: the script says the folder is not changed" "$B/swap.out" "public/build is not changed"
RC="$(swap FAKE_EMPTY=1)"
assert_eq       "a build with an empty manifest: exit 1" "$RC" "1"
assert_eq       "a build with an empty manifest: the old manifest is in place" "$(cat "$B/public/build/manifest.json")" '{"old":1}'
sleep 1
RC="$(swap FAKE_N=2)"
assert_eq       "a good build: exit 0" "$RC" "0"
assert_eq       "while the build ran, the pages had a manifest" "$(cat "$B/during.txt")" "present"
assert_eq       "while the build ran, it was the old manifest" "$(cat "$B/during-manifest.txt")" '{"old":1}'
assert_eq       "after the build, the new manifest is in place" "$(cat "$B/public/build/manifest.json")" '{"new":2}'
assert_file     "the new files are in place" "$B/public/build/assets/app-NEW2.js"
assert_file     "the files of the build before stay reachable" "$B/public/build/assets/app-OLD1.js"
assert_no_file  "no second folder is left" "$B/public/build-next"
assert_no_file  "no old folder is left" "$B/public/build-old"
assert_file     "the build is marked with its start" "$B/public/build/.cga-build-start"
sleep 1
RC="$(swap FAKE_N=3)"
assert_eq       "the next build: exit 0" "$RC" "0"
assert_eq       "the next build: its manifest is in place" "$(cat "$B/public/build/manifest.json")" '{"new":3}'
assert_file     "the next build: the files of the build before stay (build 2)" "$B/public/build/assets/app-NEW2.js"
assert_no_file  "the next build: files older than the build before are removed (build 1)" "$B/public/build/assets/app-OLD1.js"
assert_file     "the next build: its own files are in place" "$B/public/build/assets/app-NEW3.js"
# A first build on a box with no interface yet.
rm -rf "$B/public/build"
RC="$(swap FAKE_N=4)"
assert_eq       "a first build: exit 0" "$RC" "0"
assert_eq       "a first build: its manifest is in place" "$(cat "$B/public/build/manifest.json")" '{"new":4}'
# The installers call the swap script, and no build writes straight into public/build.
grep -q 'vite sh docker/vite/build-swap.sh' "$REPO/get-started.sh" && pass "get-started.sh builds through the swap script" || fail "get-started.sh does not call docker/vite/build-swap.sh"
grep -q 'vite sh docker/vite/build-swap.sh' "$REPO/get-started.ps1" && pass "get-started.ps1 builds through the swap script" || fail "get-started.ps1 does not call docker/vite/build-swap.sh"
grep -E 'docker compose run .*vite npm run build' "$REPO/get-started.sh" "$REPO/get-started.ps1" | grep -v '^\s*#' >/dev/null && fail "an installer still builds straight into public/build" || pass "no installer builds straight into public/build"
grep -q -- '--outDir "$NEXT" --emptyOutDir' "$REPO/docker/vite/build-swap.sh" && pass "the real build writes into the second folder" || fail "the real build does not name the second folder"

echo "== (5) the device control settings =="
if ! command -v python3 >/dev/null 2>&1; then
  echo "  SKIP: python3 is not on this computer"
else
  WS="$(make_ws device)"; light_stub "$WS"
  CONF="$WS/home/.config/statecraft-device"
  printf '0b54f0de-1111-4222-8333-444455556666\n' > "$WS/owners"
  RC="$(run "$WS" STUB_APP_ID=abc123 STUB_GATEWAY=172.18.0.1 -- --light)"
  assert_eq       "exit 0" "$RC" "0"
  assert_file     "the token file is made" "$CONF/token"
  TOK="$(cat "$CONF/token" 2>/dev/null)"
  [[ "$TOK" =~ ^[0-9a-f]{96}$ ]] && pass "the token is 48 random bytes as hex" || fail "the token is not 96 hex characters (length ${#TOK})"
  if [[ "$ON_LINUX" == 1 ]]; then
    assert_eq     "the token file has mode 600" "$(stat -c '%a' "$CONF/token")" "600"
    assert_eq     "the settings file has mode 600" "$(stat -c '%a' "$CONF/settings.json")" "600"
    assert_eq     "the settings folder has mode 700" "$(stat -c '%a' "$CONF")" "700"
  else
    echo "  SKIP: file modes are checked on Linux only"
  fi
  [[ -n "$TOK" ]] && assert_absent "the token is not printed" "$WS/out.log" "$TOK"
  assert_eq       "the service listens on the address of the app network" "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["bind"])' "$CONF/settings.json")" "172.18.0.1"
  assert_eq       "the port is 8765" "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["port"])' "$CONF/settings.json")" "8765"
  assert_contains "DEVICE_CONTROL_URL is the address the container reaches" "$WS/.env" "DEVICE_CONTROL_URL=http://172.18.0.1:8765"
  assert_contains "DEVICE_CONTROL_TOKEN is the token of the file" "$WS/.env" "DEVICE_CONTROL_TOKEN=$TOK"
  assert_contains "DEVICE_CONTROL_USER is the one owner of a screen key" "$WS/.env" "DEVICE_CONTROL_USER=0b54f0de-1111-4222-8333-444455556666"
  assert_contains "the app builds its config cache with the new keys" "$WS/stub.log" "artisan config:cache"
  assert_contains "the script says where the service listens" "$WS/out.log" "The device control listens on http://172.18.0.1:8765"
  # A second run changes nothing: the same token, no restart of the service, no new cache build.
  RC="$(run "$WS" STUB_APP_ID=abc123 STUB_GATEWAY=172.18.0.1 -- --light)"
  assert_eq       "second run: the token is kept" "$(cat "$CONF/token")" "$TOK"
  assert_absent   "second run: the service is not restarted" "$WS/stub.log" "restart statecraft-device.service"
  assert_absent   "second run: the config cache is not built again" "$WS/stub.log" "artisan config:cache"
  assert_eq       "second run: one DEVICE_CONTROL_URL line" "$(grep -c '^DEVICE_CONTROL_URL=' "$WS/.env")" "1"
  # The network of the app got a new address: the settings follow, the other keys of the file
  # stay, and the running service starts again.
  python3 -c 'import json,sys; p=sys.argv[1]; s=json.load(open(p)); s["display_key"]="key-7"; s["port"]=8799; json.dump(s,open(p,"w"))' "$CONF/settings.json"
  RC="$(run "$WS" STUB_APP_ID=abc123 STUB_GATEWAY=172.21.0.1 -- --light)"
  assert_eq       "new network: the address follows" "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["bind"])' "$CONF/settings.json")" "172.21.0.1"
  assert_eq       "new network: the display key of the file stays" "$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["display_key"])' "$CONF/settings.json")" "key-7"
  assert_contains "new network: the port of the file is used" "$WS/.env" "DEVICE_CONTROL_URL=http://172.21.0.1:8799"
  assert_contains "new network: the running service starts again" "$WS/stub.log" "systemctl --user restart statecraft-device.service"
  assert_eq       "new network: the token is kept" "$(cat "$CONF/token")" "$TOK"
  # Two people own a screen key: the person is not guessed.
  WS2="$(make_ws device2)"; light_stub "$WS2"
  printf '0b54f0de-1111-4222-8333-444455556666\n1c65a1ef-2222-4333-8444-555566667777\n' > "$WS2/owners"
  RC="$(run "$WS2" STUB_APP_ID=abc123 STUB_GATEWAY=172.18.0.1 -- --light)"
  assert_absent   "two owners: DEVICE_CONTROL_USER is not written" "$WS2/.env" "DEVICE_CONTROL_USER="
  assert_contains "two owners: the script says what is missing" "$WS2/out.log" "The room controls need the person of this screen"
  assert_contains "two owners: the address and the token are written" "$WS2/.env" "DEVICE_CONTROL_URL=http://172.18.0.1:8765"
  # A person named by hand is kept.
  printf 'DEVICE_CONTROL_USER=9999aaaa-0000-4000-8000-000000000001\n' >> "$WS2/.env"
  rm -f "$WS2/owners"; printf '0b54f0de-1111-4222-8333-444455556666\n' > "$WS2/owners"
  RC="$(run "$WS2" STUB_APP_ID=abc123 STUB_GATEWAY=172.18.0.1 -- --light)"
  assert_contains "a person named by hand is kept" "$WS2/.env" "DEVICE_CONTROL_USER=9999aaaa-0000-4000-8000-000000000001"
  # The web app does not run: no address, nothing written, never fatal.
  WS3="$(make_ws device3)"; light_stub "$WS3"
  RC="$(run "$WS3" -- --light)"
  assert_eq       "no app container: exit 0" "$RC" "0"
  assert_absent   "no app container: no address is written" "$WS3/.env" "DEVICE_CONTROL_URL="
  assert_contains "no app container: the script says so" "$WS3/out.log" "could not be read (the web app is not running)"
  # The token and the device settings are not in the code folder.
  grep -rIl -- "$TOK" "$WS" 2>/dev/null | grep -v -e '/home/.config/statecraft-device/token$' -e '/\.env$' >/dev/null && fail "the token is in a file other than its own file and .env" || pass "the token is only in its own file and in .env"
fi

echo "== (6) the screen is set up on every run of a box that has it =="
WS="$(make_ws screen)"; light_stub "$WS"
printf '#!/bin/sh\necho "kiosk ran KIOSK_YES=${KIOSK_YES:-}" >> "$STUB_LOG"\nexit 0\n' > "$WS/scripts/install-kiosk-display.sh"
printf '#!/bin/sh\necho "room-headless ran" >> "$STUB_LOG"\nexit 0\n' > "$WS/scripts/install/room-headless.sh"
# A computer with a desktop of its own and no screen service: the screen is not set up.
RC="$(run "$WS" -- --light)"
assert_eq       "desktop, no screen service: exit 0" "$RC" "0"
assert_absent   "desktop, no screen service: the screen script does not run" "$WS/stub.log" "kiosk ran"
assert_absent   "desktop, no screen service: the room voice script does not run" "$WS/stub.log" "room-headless ran"
assert_contains "desktop, no screen service: the device control is on" "$WS/stub.log" "systemctl --user enable --now statecraft-device.service"
# The box has the screen service and its sound session runs (an update of a room box): before,
# the function ended at the device control and the screen program stayed on the old code.
: > "$WS/units/statecraft-kiosk.service"
RC="$(run "$WS" -- --light)"
assert_eq       "screen service present: exit 0" "$RC" "0"
assert_contains "screen service present: the screen script runs with KIOSK_YES=1" "$WS/stub.log" "kiosk ran KIOSK_YES=1"
assert_contains "screen service present: the device control is on too" "$WS/stub.log" "systemctl --user enable --now statecraft-device.service"
RC="$(run "$WS" -- --light)"
assert_contains "screen service present: the screen script runs again on the next run" "$WS/stub.log" "kiosk ran KIOSK_YES=1"
RC="$(run "$WS" CGA_ROOM_SCREEN=no -- --light)"
assert_absent   "CGA_ROOM_SCREEN=no: the screen script does not run" "$WS/stub.log" "kiosk ran"
# The order on a box with no desktop and no terminal: the room voice, then the screen.
if ( : < /dev/tty ) 2>/dev/null; then
  echo "  SKIP: this run has a terminal, so the no-terminal order cannot be tested"
else
  WS="$(make_ws screen2)"; light_stub "$WS"
  printf '#!/bin/sh\necho "kiosk ran KIOSK_YES=${KIOSK_YES:-}" >> "$STUB_LOG"\nexit 0\n' > "$WS/scripts/install-kiosk-display.sh"
  printf '#!/bin/sh\necho "room-headless ran" >> "$STUB_LOG"\nexit 0\n' > "$WS/scripts/install/room-headless.sh"
  RC="$(run "$WS" STUB_DESKTOP=0 -- --light)"
  assert_eq       "no desktop: exit 0" "$RC" "0"
  room_at="$(grep -n 'room-headless ran' "$WS/stub.log" | head -1 | cut -d: -f1)"
  kiosk_at="$(grep -n 'kiosk ran KIOSK_YES=1' "$WS/stub.log" | head -1 | cut -d: -f1)"
  [[ -n "$room_at" && -n "$kiosk_at" && "$room_at" -lt "$kiosk_at" ]] && pass "no desktop: the screen script runs after the room voice block" || fail "no desktop: the order is wrong (room at '$room_at', screen at '$kiosk_at')"
fi
grep -q 'env KIOSK_YES=1 KIOSK_RELOAD="${INTERFACE_NEW:-0}" sh "$APP_DIR/scripts/install-kiosk-display.sh"' "$REPO/get-started.sh" && pass "the call is: KIOSK_YES=1 sh scripts/install-kiosk-display.sh" || fail "the call of the screen script changed"

echo "== (7) the settings file stays the same file, and a key of the other writer stays =="
# What this case tests: the installer writes INTO the .env that is there (a mount of the one
# file, as in docker-compose.light.yml, keeps reading it), and a key that the app wrote before
# the run is still there. It does NOT run a second writer at the same time. The app
# (App\Support\EnvFile) and get-started.ps1 do not take .env.lock yet, so a write of the app
# in the same moment as a write of the installer can still be lost.
WS="$(make_ws envfile)"
chmod 660 "$WS/.env" 2>/dev/null || true
printf 'APP_SIDE_KEY=written-by-the-app\n' >> "$WS/.env"
# A second name of the same file stands for the mount of the one file. A rename of a new file
# over .env would leave this name on the old text.
HARD=0; ln "$WS/.env" "$WS/env.mount" 2>/dev/null && HARD=1
RC="$(run "$WS" -- --rederive)"
if [[ "$HARD" == 1 ]]; then
  cmp -s "$WS/.env" "$WS/env.mount" && pass "a mount of the one file reads the new text (.env is the same file after the run)" || fail ".env was put in place by a rename: a mount of the one file keeps the old text"
  grep -q '^MEM_APP=' "$WS/env.mount" && pass "the mount holds a key this run wrote" || fail "the mount does not hold the keys this run wrote"
else
  echo "  SKIP: no hard link on this file system; the same-file check did not run"
fi
assert_eq       "exit 0" "$RC" "0"
assert_contains "a key of the other writer stays" "$WS/.env" "APP_SIDE_KEY=written-by-the-app"
assert_no_file  "no half-written file is left" "$WS/.env.tmp"
if [[ "$ON_LINUX" == 1 ]]; then
  assert_eq     "the mode of .env stays 660" "$(stat -c '%a' "$WS/.env")" "660"
  if command -v flock >/dev/null 2>&1; then assert_file "the lock file is made" "$WS/.env.lock"; fi
else
  echo "  SKIP: the mode of .env and the lock are checked on Linux only"
fi
grep -q 'env_lock' "$REPO/get-started.sh" && grep -q 'env_put .env.tmp' "$REPO/get-started.sh" && pass "every rewrite of .env goes through the lock and env_put" || fail "a rewrite of .env does not go through the lock"
sed -n '/^env_put() {/,/^}/p' "$REPO/get-started.sh" | grep -q 'chown --reference' && fail "env_put still puts a new file in place of .env when the owner can be copied" || pass "env_put writes into the file that is there"
grep -E 'mv \.env\.tmp \.env' "$REPO/get-started.sh" >/dev/null && fail "a rewrite of .env still replaces the file with a plain mv" || pass "no plain mv over .env is left"

echo "== (8) parts made while the memory control was off are made again with their limits =="
# The output of "docker compose config", in the form Compose prints (bytes, quoted), with a part
# that has no limit in the plan (etl, 0) and a volume block whose keys must not be read.
COMPOSE_CONFIG='name: fair-constitution-app
services:
  app:
    environment:
      MEM_APP: "1g"
    mem_limit: "1073741824"
  etl:
    mem_limit: "0"
  nginx:
    mem_limit: 256m
  postgres:
    image: postgis/postgis
    mem_limit: "2818572288"
  whisper-live:
    mem_limit: "536870912"
volumes:
  postgres_data:
    mem_limit: "1"'
assert_eq "the plan of each part is read from the compose config" "$(printf '%s\n' "$COMPOSE_CONFIG" | cga_compose_mem_plan | tr '\n' ';')" "app 1073741824;nginx 268435456;postgres 2818572288;whisper-live 536870912;"
PLAN="$(printf '%s\n' "$COMPOSE_CONFIG" | cga_compose_mem_plan)"
assert_eq "the parts with no limit that the plan limits" "$(cga_unlimited_parts "$PLAN" "$(printf 'app 0\netl 0\nnginx 0\npostgres 2818572288\nwhisper-live 0\n')")" "app nginx whisper-live"
assert_eq "limits that are in force: no part" "$(cga_unlimited_parts "$PLAN" "$(printf 'app 1073741824\netl 0\nnginx 268435456\n')")" ""
assert_eq "a part the plan does not limit: no part" "$(cga_unlimited_parts "$PLAN" "$(printf 'etl 0\nmail 0\n')")" ""
# limits_ws <name>: a sized Voyager box whose running parts are written to <ws>/running.
limits_ws() {
  local ws; ws="$(make_ws "$1")"; voy_env "$ws"
  printf '%s\n' "$COMPOSE_CONFIG" > "$ws/compose_config"
  printf 'id1\nid2\nid3\nid4\n' > "$ws/ids"
  run "$ws" -- --rederive > /dev/null
  echo "$ws"
}
recreates() { grep -c -- '--force-recreate' "$1/stub.log" || true; }
# Vinculum after the restart: the control is on and every part was made while it was off.
WS="$(limits_ws memctl-on)"
printf 'app 0\netl 0\nnginx 0\npostgres 0\n' > "$WS/running"
RC="$(run "$WS" STUB_MEMLIMIT=true -- --boot)"
assert_eq       "control on, no limits: exit 0" "$RC" "0"
assert_contains "control on, no limits: the parts the plan limits are made again" "$WS/stub.log" "docker compose up -d --no-deps --force-recreate app nginx postgres"
assert_eq       "control on, no limits: made again once" "$(recreates "$WS")" "1"
assert_contains "control on, no limits: one line says so" "$WS/out.log" "The memory control is on. These parts were made while it was off and have no memory limit. They are made again with their limits now: app nginx postgres"
assert_absent   "control on, no limits: a part with no limit in the plan is not made again" "$WS/stub.log" "force-recreate app nginx postgres etl"
# The next boot: the parts hold their limits. Nothing is made again.
printf 'app 1073741824\netl 0\nnginx 268435456\npostgres 2818572288\n' > "$WS/running"
RC="$(run "$WS" STUB_MEMLIMIT=true -- --boot)"
assert_eq       "limits in force: exit 0" "$RC" "0"
assert_eq       "limits in force: nothing is made again" "$(recreates "$WS")" "0"
assert_absent   "limits in force: no line" "$WS/out.log" "These parts were made while it was off"
# The control is still off: a limit cannot be in force, so nothing is made again.
printf 'app 0\netl 0\nnginx 0\npostgres 0\n' > "$WS/running"
RC="$(run "$WS" STUB_MEMLIMIT=false CGA_CMDLINE_FILE="$WS/no-cmdline.txt" -- --boot)"
assert_eq       "control off: nothing is made again" "$(recreates "$WS")" "0"
# The plain run of a light box makes the parts again after the light installer.
WS="$(make_ws memctl-light)"; light_stub "$WS"
printf '%s\n' "$COMPOSE_CONFIG" > "$WS/compose_config"; printf 'id1\nid2\n' > "$WS/ids"; printf 'app 0\nnginx 0\n' > "$WS/running"
RC="$(run "$WS" STUB_MEMLIMIT=true -- --light --no-host-units)"
assert_eq       "light run: exit 0" "$RC" "0"
assert_contains "light run: the parts are made again" "$WS/stub.log" "docker compose up -d --no-deps --force-recreate app nginx"
printf 'app 1073741824\nnginx 268435456\n' > "$WS/running"
RC="$(run "$WS" STUB_MEMLIMIT=true -- --light --no-host-units)"
assert_eq       "light run, limits in force: nothing is made again" "$(recreates "$WS")" "0"
# The full run calls the check after the start of the app, and the boot check before its end.
grep -q '^recreate_unlimited_parts$' "$REPO/get-started.sh" && pass "the full run checks the limits after the start" || fail "the full run does not call recreate_unlimited_parts"

echo "== (9) a plan that changed in the code is applied on a plain run =="
WS="$(make_ws plan)"; voy_env "$WS"
RC="$(run "$WS" -- --rederive)"
assert_eq "sized: exit 0" "$RC" "0"
PIPER_NOW="$(grep -E '^VOICE_PIPER_MEM=' "$WS/.env" | cut -d= -f2)"
# The old code: text to speech needed 256 MB. The ledger names the key, so the script set it.
sed -i 's/^VOICE_PIPER_MEM=.*/VOICE_PIPER_MEM=256m/' "$WS/.env"
# A value set by hand: changed and taken out of the ledger.
sed -i 's/^MEM_NGINX=.*/MEM_NGINX=40m/; s/^\(DERIVED_KEYS=.*\)\bMEM_NGINX,/\1/' "$WS/.env"
grep -E '^DERIVED_KEYS=' "$WS/.env" | grep -q 'MEM_NGINX' && fail "the hand value is still in the ledger (test set-up)" || pass "the hand value is out of the ledger"
RC="$(run "$WS" -- --boot)"
assert_eq       "plain run: exit 0" "$RC" "0"
assert_contains "plain run: the value follows the code" "$WS/.env" "VOICE_PIPER_MEM=$PIPER_NOW"
assert_contains "plain run: one line names the change of the plan" "$WS/out.log" "The memory plan in the code changed. Each value this script set before is set again."
assert_contains "plain run: the value is named" "$WS/out.log" "Changed VOICE_PIPER_MEM from 256m to $PIPER_NOW."
assert_contains "plain run: the table marks the row" "$WS/out.log" "changed, was 256m"
sed 's/\x1b\[[0-9;]*m//g' "$WS/out.log" | grep -E '^ +text to speech .*changed, was 256m' >/dev/null && pass "plain run: the mark is on the text to speech row" || fail "plain run: the mark is not on the text to speech row"
assert_contains "plain run: the value set by hand stays" "$WS/.env" "MEM_NGINX=40m"
assert_absent   "plain run: the value set by hand is not named as changed" "$WS/out.log" "Changed MEM_NGINX"
assert_contains "plain run: the boot check makes the running parts again" "$WS/out.log" "The memory plan changed: recreating the running services with the new sizes"
cp "$WS/.env" "$WS/env.before"
RC="$(run "$WS" -- --boot)"
assert_eq       "second run: exit 0" "$RC" "0"
assert_absent   "second run: no change line" "$WS/out.log" "The memory plan in the code changed."
assert_contains "second run: nothing to do" "$WS/out.log" "Host unchanged: nothing to re-derive."
assert_eq       "second run: the memory values are the same" "$(grep -E '^(MEM_|VOICE_|POSTGRES_MEM_LIMIT|PG_)' "$WS/.env")" "$(grep -E '^(MEM_|VOICE_|POSTGRES_MEM_LIMIT|PG_)' "$WS/env.before")"
# The full plain run takes the same path: configure_host_memory writes every ledger value that differs.
sed -n '/^  write_derived() {/,/^  }/p' "$REPO/get-started.sh" | grep -q 'REDERIVE:-0}" = "1" ] && in_ledger' && fail "write_derived still rewrites a ledger value only under --rederive" || pass "write_derived rewrites a ledger value on every run"

echo ""
if [[ "$FAILS" -eq 0 ]]; then
  echo "ALL V9 INSTALLER CASES PASSED"
  exit 0
else
  echo "$FAILS ASSERTION(S) FAILED"
  exit 1
fi
