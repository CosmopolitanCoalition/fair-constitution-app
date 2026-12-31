#!/usr/bin/env bash
# ready-start.sh - the first start of a box that was made from the finished Statecraft system.
#
# statecraft-ready.service runs it once, as root, on a PC started from its own disk. The system,
# the container images, the code and the database with the map are on the disk already: the
# installer of the stick copied them. This script only makes what belongs to this one box, and
# starts Statecraft. Nothing is installed, unpacked, loaded or checked. No network is needed.
#
#   1 database  the database gets the password of this box (a random one, made here). Its size and
#               the fact that the map is in it are read here too, for the memory plan of step 2
#   2 start     get-started.sh makes the keys of this box, sizes the parts for the memory of
#               this PC and starts them (the light install on a PC with little memory). On the full
#               install the voice of the box starts with the other parts
#   3 voice     the voice of the box, when step 2 did not start it
#
# The screen of the box shows its starting page until Statecraft answers. A run that did not
# finish runs again at the next start of the box. The log: /var/lib/statecraft-ready/start.log
set -uo pipefail

ROOT="${READY_ROOT:-}"
P="$ROOT/opt/statecraft-ready"
STATE="$ROOT/var/lib/statecraft-ready"
mkdir -p "$STATE"
LOG="$STATE/start.log"
# Seconds since the box started. The clock of a Raspberry Pi is wrong until it has the time from the network, and
# then it jumps: a count made with the clock said 12525 minutes (2026-12-30).
up() { local s; read -r s _ < /proc/uptime; echo "${s%%.*}"; }
T0=$(up)
say() { printf '%s %s\n' "$(date '+%F %T')" "$*" >> "$LOG"; }
stop() { say "STOPPED: $1. The box runs this again at its next start."; exit 1; }
[ ! -f "$STATE/done" ] || exit 0

ACCOUNT=statecraft; APP_DIR=/srv/statecraft/fair-constitution-app; VOICE=""; LANGUAGE=""; MAP_DATA=""
for conf in ready.conf box.conf; do
  [ -f "$P/$conf" ] || continue
  while IFS='=' read -r key value; do
    value="$(printf '%s' "$value" | tr -d '\r')"
    case "$key" in
      ACCOUNT)  [[ $value =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] && ACCOUNT="$value" ;;
      APP_DIR)  [[ $value =~ ^/[A-Za-z0-9._/-]{1,200}$ && $value != *..* ]] && APP_DIR="$value" ;;
      VOICE)    [[ $value =~ ^[A-Za-z0-9_.-]{1,80}$ ]] && VOICE="$value" ;;
      LANGUAGE) [[ $value =~ ^[A-Za-z-]{2,12}$ ]] && LANGUAGE="$value" ;;
      MAP_DATA) [[ $value =~ ^(hold|leave_out)$ ]] && MAP_DATA="$value" ;;
    esac
  done < "$P/$conf"
done
APP="$ROOT$APP_DIR"
PROJECT="$(basename "$APP_DIR")"
SUDOERS="$ROOT/etc/sudoers.d/statecraft-ready"
trap 'rm -f "$SUDOERS"' EXIT
as_account() { ( cd "$APP" && runuser -u "$ACCOUNT" -- "$@" ); }
image_of() { awk -F'\t' -v p="$1" '$2 ~ p { print $2; exit }' "$P/images.list"; }

i=0
until docker info >/dev/null 2>&1; do
  i=$((i + 1)); [ "$i" -lt 120 ] || stop "Docker did not start"
  sleep 1
done

# 1. The database of the finished system has a password that no file keeps. It gets the password
#    of this box. The value stays in a file only root reads until get-started.sh has it in .env.
PW_FILE="$STATE/db.pw"
FACTS="$STATE/db.facts"
fact() { sed -n "s/^$1=\([0-9][0-9]*\)\$/\1/p" "$FACTS" 2>/dev/null | tail -n 1; }
if [ ! -f "$STATE/db.done" ]; then
  say "[1/3] The database gets the password of this box"
  if [ ! -s "$PW_FILE" ]; then ( umask 077; od -An -N24 -tx1 /dev/urandom | tr -d ' \n' > "$PW_FILE" ); fi
  pg="$(image_of '^(postgis|imresamu)/postgis:')"
  [ -n "$pg" ] || stop "the list of images names no database image"
  docker rm -f statecraft-ready-db >/dev/null 2>&1 || true
  docker run -d --name statecraft-ready-db --network none --shm-size 256m -v "${PROJECT}_postgres_data:/var/lib/postgresql/data" "$pg" >> "$LOG" 2>&1 \
    || stop "the database did not start"
  i=0
  until docker exec statecraft-ready-db pg_isready -q -U fc_user -d fair_constitution 2>/dev/null; do
    i=$((i + 1)); [ "$i" -lt 300 ] || { docker logs --tail 20 statecraft-ready-db >> "$LOG" 2>&1; stop "the database did not get ready"; }
    sleep 1
  done
  printf "alter role fc_user password '%s';\n" "$(cat "$PW_FILE")" | docker exec -i statecraft-ready-db psql -U fc_user -d postgres -q -v ON_ERROR_STOP=1 -f - >> "$LOG" 2>&1 \
    || stop "the password of the database could not be set"
  # The facts of the memory plan. get-started.sh runs while no database runs, so it cannot read them.
  # Each query is small. A fact that cannot be read is left out, and the start goes on.
  docker exec statecraft-ready-db psql -X -q -t -A -U fc_user -d fair_constitution -c "SET statement_timeout = '60s'" \
    -c "SELECT 'db_mb=' || (pg_database_size(current_database()) / 1048576)" \
    -c "SELECT 'map_loaded=' || (EXISTS (SELECT 1 FROM jurisdictions))::int" 2>> "$LOG" | tr -d '\r' > "$FACTS" || true
  docker stop -t 300 statecraft-ready-db >> "$LOG" 2>&1 || stop "the database did not stop"
  docker rm statecraft-ready-db >/dev/null 2>&1 || true
  : > "$STATE/db.done"
fi

# 2. The keys of this box, the sizes of its parts, and the start.
if [ ! -f "$STATE/start.done" ]; then
  KIND=full
  if [ -f "$STATE/kind" ]; then
    KIND="$(cat "$STATE/kind")"
  elif [ -f "$P/light_lib.sh" ]; then
    KIND="$(cd "$APP" && bash -c '. "$1"; cga_install_mode "$(cga_host_mb)" 80' _ "$P/light_lib.sh" 2>/dev/null)"
  fi
  [ "$KIND" = light ] || KIND=full
  # The parts of the full install need 5100 MB only to start (ready-server.py has the same number). A PC
  # below it, also a disk that moved to a smaller PC, gets the light install, so the box always starts.
  if [ "$KIND" = full ] && [ -f "$P/light_lib.sh" ]; then
    HOST_MB="$(bash -c '. "$1"; cga_host_mb' _ "$P/light_lib.sh" 2>/dev/null)"
    if [ "${HOST_MB:-0}" -gt 0 ] && [ "$HOST_MB" -lt 5100 ]; then say "This PC has $HOST_MB MB of memory: the light install is used."; KIND=light; fi
  fi
  printf '%s\n' "$KIND" > "$STATE/kind"
  # A small box that was made with no map in it (the Pi card on a Pi 3) does not fetch the map by itself: it uses the
  # map of a linked box. A box of the full size gets the map in the background after its first start.
  if [ "$KIND" = light ] && [ -z "$MAP_DATA" ] && [ "$(fact map_loaded)" = 0 ]; then MAP_DATA=leave_out; fi
  say "[2/3] Starting Statecraft ($KIND install) ($(( $(up) - T0 )) s)"
  mkdir -p "$(dirname "$SUDOERS")"
  printf '%s ALL=(ALL) NOPASSWD:ALL\n' "$ACCOUNT" > "$SUDOERS"; chmod 440 "$SUDOERS"
  # The settings go in the environment of the run, never on a command line: the password is one of them.
  (
    cd "$APP" || exit 1
    export CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no
    if [ "$KIND" = light ]; then export CGA_LOCAL_APP=1; fi
    if [ -n "$LANGUAGE" ]; then export CGA_SETUP_LANG="$LANGUAGE"; fi
    if [ -n "$MAP_DATA" ]; then export CGA_MAP_DATA="$MAP_DATA"; fi
    if [ -s "$PW_FILE" ]; then CGA_FIRST_DB_PASSWORD="$(cat "$PW_FILE")"; export CGA_FIRST_DB_PASSWORD; fi
    CGA_FIRST_DB_MB="$(fact db_mb)"; CGA_FIRST_MAP_LOADED="$(fact map_loaded)"; export CGA_FIRST_DB_MB CGA_FIRST_MAP_LOADED
    if [ "$KIND" = full ] && [ -n "$VOICE" ]; then export CGA_BOX_SPEECH="$VOICE"; fi
    runuser -u "$ACCOUNT" -- bash get-started.sh --no-pull "--$KIND"
  ) >> "$LOG" 2>&1 || stop "Statecraft did not start. The lines of get-started.sh are above"
  rm -f "$SUDOERS"
  # The password is in .env now. The file of the first step is not needed again.
  if grep -q '^DB_PASSWORD=.' "$APP/.env" 2>/dev/null; then rm -f "$PW_FILE"; fi
  : > "$STATE/start.done"
fi

# 3. The voice of the box. Its files are in their volume already. Step 2 starts it with the other parts;
#    here it starts only when it does not run yet.
env_put() { # KEY VALUE: one line of .env, written in place, so its owner and its mode stay
  local t; t="$(mktemp)" || return 1
  awk -v k="$1" -v v="$2" 'index($0, k "=") == 1 { if (!d) print k "=" v; d = 1; next } { print } END { if (!d) print k "=" v }' "$APP/.env" > "$t" \
    && cat "$t" > "$APP/.env"; local r=$?; rm -f "$t"; return $r
}
if [ "$(cat "$STATE/kind" 2>/dev/null)" = full ] && [ -n "$VOICE" ] && [ ! -f "$STATE/voice.done" ]; then
  say "[3/3] The voice of the box ($(( $(up) - T0 )) s)"
  if [ -n "$(as_account docker compose ps -q --status running piper 2>/dev/null)" ]; then
    say "The voice of the box runs already."
  else
    list="$(sed -n 's/^COMPOSE_FILE=//p' "$APP/.env" | tail -n 1 | tr -d "\"' \r")"; [ -n "$list" ] || list=docker-compose.yml
    case ":$list:" in *:docker-compose.speech.yml:*|*:docker-compose.voice-assistant.yml:*) ;; *) env_put COMPOSE_FILE "$list:docker-compose.speech.yml" ;; esac
    # A limit that the memory plan of step 2 wrote stays.
    if env_put VOICE_PIPER_VOICE "$VOICE" && { grep -q '^VOICE_PIPER_MEM=.' "$APP/.env" || env_put VOICE_PIPER_MEM 1024m; } && as_account docker compose up -d --no-deps piper >> "$LOG" 2>&1; then :
    else say "The voice of the box is not on. The lines above say why."; fi
  fi
  : > "$STATE/voice.done"
fi

: > "$STATE/done"
systemctl disable statecraft-ready.service >> "$LOG" 2>&1 || true
say "This box is ready. The screen shows Statecraft. ($(( $(up) - T0 )) s)"
exit 0
