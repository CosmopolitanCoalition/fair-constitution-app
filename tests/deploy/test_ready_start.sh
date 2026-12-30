#!/usr/bin/env bash
#
# test_ready_start.sh: the first start of a box made from the USB stick. Runs the REAL
# scripts/install/usb/ready-start.sh in a temp folder (READY_ROOT) with docker, runuser and systemctl
# replaced by stubs on PATH, and with a small get-started.sh that records what it got.
# No Docker, no network and no service of this computer is touched. It asserts:
#   (1) step 1 keeps the size of the database and the map fact; step 2 gets both and the voice name;
#       a voice that runs after step 2 is not started again in step 3
#   (2) step 2 did not start the voice: step 3 starts it, one time
#   (3) step 2 put the voice in the list and wrote its limit: step 3 keeps that limit
#   (4) the facts cannot be read: the start goes on, and step 2 gets empty facts
#   (5) the light install: no voice name, no step 3
#   (5b) full was chosen on a PC with too little memory: the light install starts
#   (6) a box with no voice files: no voice name, no step 3
#   (7) a start that stopped in step 2 goes on at the next start with the kept facts
#   (8) an error of the voice in step 3 does not stop the box
#   The step lines keep the form that ready-status.py reads.
#
# Run from the repository:  bash tests/deploy/test_ready_start.sh
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$(cd "$HERE/../.." && pwd)/scripts/install/usb/ready-start.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: ready-start.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
eq() { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (expected '$3', got '$2')"; }
has()    { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
hasnot() { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present: $3)" || pass "$1"; }

ROOT="$(mktemp -d)"
trap 'rm -rf "$ROOT"' EXIT
VOICE_NAME=en_US-ljspeech-high

# make_box <name> [voice]: the tree of a box before its first start, and the stubs.
make_box() {
  local d="$ROOT/$1" voice="${2-$VOICE_NAME}" app
  app="$d/root/srv/statecraft/fair-constitution-app"
  mkdir -p "$d/bin" "$d/root/opt/statecraft-ready" "$app"
  { printf 'ACCOUNT=statecraft\nAPP_DIR=/srv/statecraft/fair-constitution-app\nLIGHT_VERSION=\n'
    [[ -z "$voice" ]] || printf 'VOICE=%s\n' "$voice"; } > "$d/root/opt/statecraft-ready/ready.conf"
  printf 'postgis.tar.zst\tpostgis/postgis:17-3.5\tboth\n' > "$d/root/opt/statecraft-ready/images.list"
  # get-started.sh: records its settings, writes .env, and starts the voice when the case says so.
  cat > "$app/get-started.sh" <<'GS'
printf 'args=%s\ndb_mb=%s\nmap=%s\nspeech=%s\n' "$*" "${CGA_FIRST_DB_MB-unset}" "${CGA_FIRST_MAP_LOADED-unset}" "${CGA_BOX_SPEECH-unset}" > "$STUB/got"
[ "${STUB_START_FAILS:-0}" = 1 ] && exit 1
printf 'DB_PASSWORD=%s\n' "$CGA_FIRST_DB_PASSWORD" > .env
if [ "${STUB_VOICE_LISTED:-0}" = 1 ]; then printf 'COMPOSE_FILE=docker-compose.yml:docker-compose.speech.yml\nVOICE_PIPER_MEM=777m\n' >> .env; fi
if [ "${STUB_VOICE_STARTS:-0}" = 1 ]; then : > "$STUB/piper"; fi
echo "[5/5] Starting the app"
GS
  cat > "$d/bin/docker" <<'DOCKER'
#!/usr/bin/env bash
echo "$*" >> "$STUB/docker.log"
case "$*" in
  *pg_database_size*) [ "${STUB_NO_FACTS:-0}" = 1 ] && exit 1; printf 'db_mb=30000\r\nmap_loaded=1\r\n' ;;
  "exec -i "*) cat > /dev/null ;;
  "compose ps -q --status running piper") [ -f "$STUB/piper" ] && echo 0123abcd ;;
  "compose up -d --no-deps piper") [ "${STUB_PIPER_BROKEN:-0}" = 1 ] && exit 1; : > "$STUB/piper" ;;
esac
exit 0
DOCKER
  printf '#!/usr/bin/env bash\n[ "$1" = -u ] && shift 2\n[ "$1" = -- ] && shift\nexec "$@"\n' > "$d/bin/runuser"
  printf '#!/usr/bin/env bash\necho "$*" >> "$STUB/systemctl.log"\n' > "$d/bin/systemctl"
  chmod +x "$d/bin/"*
  : > "$d/docker.log"
  echo "$d"
}
# start_box <dir> [VAR=val ...]: one switch-on. Prints the exit code.
start_box() {
  local d="$1"; shift
  env -u CGA_FIRST_DB_MB -u CGA_FIRST_MAP_LOADED -u CGA_BOX_SPEECH "$@" STUB="$d" READY_ROOT="$d/root" PATH="$d/bin:$PATH" bash "$SCRIPT" > "$d/out" 2>&1 < /dev/null
  echo $?
}
ups() { grep -c 'compose up -d --no-deps piper' "$1/docker.log"; }
state() { echo "$1/root/var/lib/statecraft-ready"; }
envf() { echo "$1/root/srv/statecraft/fair-constitution-app/.env"; }

echo "== (1) step 2 starts the voice =="
D="$(make_box one)"
eq "exit 0" "$(start_box "$D" STUB_VOICE_LISTED=1 STUB_VOICE_STARTS=1)" 0
has "step 1 keeps the size" "$(state "$D")/db.facts" "db_mb=30000"
has "step 1 keeps the map fact" "$(state "$D")/db.facts" "map_loaded=1"
eq "step 2 gets the size" "$(sed -n 's/^db_mb=//p' "$D/got")" 30000
eq "step 2 gets the map fact" "$(sed -n 's/^map=//p' "$D/got")" 1
eq "step 2 gets the voice" "$(sed -n 's/^speech=//p' "$D/got")" "$VOICE_NAME"
eq "step 2 is the full install" "$(sed -n 's/^args=//p' "$D/got")" "--no-pull --full"
eq "step 3 does not start the voice again" "$(ups "$D")" 0
has "the log says so" "$(state "$D")/start.log" "The voice of the box runs already."
for n in 1 2 3; do grep -Eq "^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9:]{8} \[$n/3\] " "$(state "$D")/start.log" && pass "the line of step $n has its form" || fail "the line of step $n has its form"; done
line_of() { grep -n -- "$1" "$D/docker.log" | head -n 1 | cut -d: -f1; }
(( $(line_of pg_database_size) < $(line_of 'stop -t 300') )) && pass "the facts are read before the database stops" || fail "the facts are read before the database stops"
[[ -f "$(state "$D")/done" ]] && pass "the first start is done" || fail "the first start is done"
[[ ! -f "$(state "$D")/db.pw" ]] && pass "the password file is gone" || fail "the password file is gone"

echo "== (2) step 2 did not start the voice =="
D="$(make_box two)"
eq "exit 0" "$(start_box "$D")" 0
eq "step 3 starts the voice one time" "$(ups "$D")" 1
has "the speech file is in the list" "$(envf "$D")" "COMPOSE_FILE=docker-compose.yml:docker-compose.speech.yml"
has "the voice is named" "$(envf "$D")" "VOICE_PIPER_VOICE=$VOICE_NAME"
has "the voice has a limit" "$(envf "$D")" "VOICE_PIPER_MEM=1024m"

echo "== (3) step 2 planned the voice and it does not run =="
D="$(make_box three)"
eq "exit 0" "$(start_box "$D" STUB_VOICE_LISTED=1)" 0
eq "step 3 starts the voice one time" "$(ups "$D")" 1
has "the limit of the plan stays" "$(envf "$D")" "VOICE_PIPER_MEM=777m"
eq "the speech file is in the list one time" "$(grep -o 'speech.yml' "$(envf "$D")" | wc -l | tr -d ' ')" 1

echo "== (4) the facts cannot be read =="
D="$(make_box four)"
eq "exit 0" "$(start_box "$D" STUB_NO_FACTS=1)" 0
eq "step 2 gets no size" "$(sed -n 's/^db_mb=//p' "$D/got")" ""
eq "step 2 gets no map fact" "$(sed -n 's/^map=//p' "$D/got")" ""

echo "== (5) the light install =="
D="$(make_box five)"; mkdir -p "$(state "$D")"; echo light > "$(state "$D")/kind"
eq "exit 0" "$(start_box "$D")" 0
eq "step 2 gets no voice" "$(sed -n 's/^speech=//p' "$D/got")" unset
eq "no voice starts" "$(ups "$D")" 0

echo "== (5b) the full install on a PC that is too small for it =="
for mb in 4381 5099 5100; do
  D="$(make_box "small$mb")"; mkdir -p "$(state "$D")"; echo full > "$(state "$D")/kind"
  sed -i 's/^LIGHT_VERSION=$/LIGHT_VERSION=usb-0123abcd/' "$D/root/opt/statecraft-ready/ready.conf"
  cp "$(dirname "$SCRIPT")/../light_lib.sh" "$D/root/opt/statecraft-ready/light_lib.sh"
  eq "exit 0" "$(start_box "$D" CGA_HOST_MB=$mb)" 0
  want=light; [[ $mb -lt 5100 ]] || want=full
  has "$mb MB starts the $want install" "$D/got" "--$want"
  eq "the box keeps the kind $want" "$(cat "$(state "$D")/kind")" "$want"
done

echo "== (6) no voice files =="
D="$(make_box six "")"
eq "exit 0" "$(start_box "$D")" 0
eq "step 2 gets no voice" "$(sed -n 's/^speech=//p' "$D/got")" unset
eq "no voice starts" "$(ups "$D")" 0

echo "== (7) step 2 stops, and the box starts again =="
D="$(make_box seven)"
eq "the first start stops" "$(start_box "$D" STUB_START_FAILS=1)" 1
: > "$D/docker.log"
eq "the second start ends well" "$(start_box "$D" STUB_VOICE_LISTED=1 STUB_VOICE_STARTS=1)" 0
hasnot "step 1 does not run again" "$D/docker.log" "statecraft-ready-db"
eq "step 2 gets the kept size" "$(sed -n 's/^db_mb=//p' "$D/got")" 30000

echo "== (8) the voice has an error in step 3 =="
D="$(make_box eight)"
eq "exit 0" "$(start_box "$D" STUB_PIPER_BROKEN=1)" 0
has "the log says so" "$(state "$D")/start.log" "The voice of the box is not on."
[[ -f "$(state "$D")/done" ]] && pass "the first start is done" || fail "the first start is done"

echo ""
if [[ "$FAILS" -eq 0 ]]; then echo "ALL FIRST START CASES PASSED"; exit 0; else echo "$FAILS ASSERTION(S) FAILED"; exit 1; fi
