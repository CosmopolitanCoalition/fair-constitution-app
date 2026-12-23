#!/usr/bin/env bash
# W-0513: the trial of the four ways to copy a whole database, on a throwaway Postgres.
#
# One container is started, filled with a small made-up chat database, and removed at the end with
# its data. No database of this box is read, written or changed. For each way the trial makes a full
# copy, adds rows, makes the next copy, restores into a server of its own, and compares the row
# counts. The table at the end holds the times, the sizes and the result of the restore.
#
#   A pgBackRest             a store of full and changed-part copies plus the write log
#   B Postgres incremental   pg_basebackup --incremental and pg_combinebackup
#   C live standby           a second server that follows the first one
#   D dump                   pg_dump with compression, whole each time
#
# Usage: scripts/ops/backup_trial.sh [--messages N] [--image IMAGE]
# The image must be a Debian image of Postgres 17 (the database image of this box is one).
set -euo pipefail

MESSAGES=60000
IMAGE="${POSTGIS_IMAGE:-}"
while [ $# -gt 0 ]; do
  case "$1" in
    --messages) MESSAGES="$2"; shift 2 ;;
    --image) IMAGE="$2"; shift 2 ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
done
case "$MESSAGES" in ''|*[!0-9]*) echo "--messages takes a number" >&2; exit 2 ;; esac
if [ -z "$IMAGE" ]; then
  case "$(uname -m)" in
    aarch64|arm64) IMAGE=imresamu/postgis:17-3.5 ;;
    *) IMAGE=postgis/postgis:17-3.5 ;;
  esac
fi

NAME="cga-backup-trial-$$"
cleanup() { docker rm -f -v "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT INT TERM

echo "trial: starting a throwaway Postgres from $IMAGE"
docker run -d --name "$NAME" --memory 1g --entrypoint sleep "$IMAGE" 7200 >/dev/null
echo "trial: getting pgBackRest inside the throwaway container"
if ! docker exec -u root "$NAME" sh -c 'command -v pgbackrest >/dev/null || (apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq pgbackrest) >/tmp/apt.log 2>&1'; then
  echo "trial: pgBackRest could not be installed, way A is left out"
fi
docker exec -u root "$NAME" sh -c 'mkdir -p /t && chown postgres:postgres /t'

docker exec -i -u postgres -e MESSAGES="$MESSAGES" "$NAME" bash -s <<'INNER'
set -euo pipefail
export PATH="$(ls -d /usr/lib/postgresql/17/bin):$PATH" LC_ALL=C PGHOST=/t PGPORT=6001 PGUSER=postgres
cd /t
now() { date +%s.%N; }
took() { awk -v a="$1" -v b="$2" 'BEGIN { printf "%.1f", b - a }'; }
size() { du -sb "$1" | awk '{ printf "%.1f", $1 / 1048576 }'; }
ROWS=()
row() { ROWS+=("$(printf '%-24s %9s %9s %9s %9s %9s  %s' "$@")"); }

cat > pgbackrest.conf <<CONF
[global]
repo1-path=/t/repo
repo1-retention-full=2
compress-type=zst
log-path=/t/log
lock-path=/t/lock
spool-path=/t/spool
start-fast=y
[trial]
pg1-path=/t/main
pg1-port=6001
pg1-socket-path=/t
CONF
export PGBACKREST_CONFIG=/t/pgbackrest.conf
HAVE_BR=0; command -v pgbackrest >/dev/null && HAVE_BR=1

initdb -D main -A trust --locale=C -E UTF8 >/dev/null
cat >> main/postgresql.conf <<CONF
unix_socket_directories = '/t'
listen_addresses = ''
port = 6001
wal_level = replica
summarize_wal = on
max_wal_senders = 6
CONF
if [ "$HAVE_BR" = 1 ]; then printf "archive_mode = on\narchive_command = 'pgbackrest --config=/t/pgbackrest.conf --stanza=trial archive-push %%p'\n" >> main/postgresql.conf; fi
pg_ctl -D main -l main.log -w start >/dev/null
createdb matrix
psql -q -v ON_ERROR_STOP=1 matrix >/dev/null <<SQL
CREATE TABLE rooms (room_id text PRIMARY KEY, creator text);
CREATE TABLE events (stream_ordering bigint PRIMARY KEY, event_id text UNIQUE, room_id text REFERENCES rooms, sender text, origin_server_ts bigint);
CREATE TABLE event_json (event_id text PRIMARY KEY, json text);
CREATE INDEX events_room ON events (room_id, stream_ordering);
CREATE FUNCTION fill(a bigint, b bigint) RETURNS void LANGUAGE sql AS \$\$
  INSERT INTO events SELECT n, 'e' || md5(n::text), '!r' || n % 200, '@made-up-' || n % 40, 1700000000000 + n FROM generate_series(a, b) n;
  INSERT INTO event_json SELECT 'e' || md5(n::text), json_build_object('type', 'm.room.message', 'body', 'made-up message ' || md5((n * 7)::text) || ' ' || md5((n * 11)::text),
    'hashes', md5((n * 13)::text), 'signatures', md5((n * 17)::text) || md5((n * 19)::text), 'depth', n) FROM generate_series(a, b) n;
\$\$;
INSERT INTO rooms SELECT '!r' || n, '@made-up-' || n % 40 FROM generate_series(0, 199) n;
SELECT fill(1, $MESSAGES);
VACUUM ANALYZE;
SQL
psql -Atqc "SELECT 'trial: chat database of ' || pg_size_pretty(pg_database_size('matrix')) || ', whole server ' || pg_size_pretty((SELECT sum(pg_database_size(oid)) FROM pg_database))" matrix
NEXT=$MESSAGES
grow() { local from=$((NEXT + 1)); NEXT=$((NEXT + MESSAGES / 50)); psql -Atqc "SELECT fill($from, $NEXT)" matrix >/dev/null; }
counts() { psql -Atq -p "$1" "${2:-matrix}" -c "SELECT (SELECT count(*) FROM rooms) || '/' || (SELECT count(*) FROM events) || '/' || (SELECT count(*) FROM event_json)"; }
# Starts a restored folder as a server of its own, waits until it answers, and compares the counts.
prove() { # folder port want
  chmod 700 "$1"
  pg_ctl -D "$1" -l "$1.log" -w -t 300 -o "-p $2 -c archive_mode=off -c summarize_wal=off" start >/dev/null
  until [ "$(psql -Atq -p "$2" -c 'SELECT pg_is_in_recovery()' postgres)" = f ]; do sleep 0.2; done
  local got; got=$(counts "$2")
  pg_ctl -D "$1" -m immediate stop >/dev/null
  if [ "$got" = "$3" ]; then echo "same counts ($got)"; else echo "DIFFERENT: $got, wanted $3"; fi
}

if [ "$HAVE_BR" = 1 ]; then
  pgbackrest --stanza=trial --log-level-console=error stanza-create
  a=$(now); pgbackrest --stanza=trial --log-level-console=error --type=full backup; b=$(now); full=$(size repo)
  grow
  c=$(now); pgbackrest --stanza=trial --log-level-console=error --type=incr backup; d=$(now); both=$(size repo)
  want=$(counts 6001)
  mkdir -m 700 br; e=$(now); pgbackrest --stanza=trial --log-level-console=error --pg1-path=/t/br restore; f=$(now)
  row "A pgBackRest" "$(took "$a" "$b")" "$full" "$(took "$c" "$d")" "$(awk -v x="$both" -v y="$full" 'BEGIN { printf "%.1f", x - y }')" "$(took "$e" "$f")" "$(prove br 6002 "$want")"
  rm -rf br
fi

a=$(now); pg_basebackup -D full -c fast -X stream; b=$(now)
grow
c=$(now); pg_basebackup -D incr -c fast -X stream --incremental=full/backup_manifest; d=$(now)
want=$(counts 6001)
e=$(now); pg_combinebackup full incr -o joined; f=$(now)
row "B Postgres incremental" "$(took "$a" "$b")" "$(size full)" "$(took "$c" "$d")" "$(size incr)" "$(took "$e" "$f")" "$(prove joined 6003 "$want")"
rm -rf full incr joined

a=$(now); pg_basebackup -D standby -c fast -X stream -R -C -S trial_standby; b=$(now); s=$(size standby)
pg_ctl -D standby -l standby.log -w -o "-p 6004 -c archive_mode=off -c summarize_wal=off" start >/dev/null
c=$(now); grow; want=$(counts 6001)
until [ "$(counts 6004)" = "$want" ]; do sleep 0.1; done; d=$(now)
e=$(now); pg_ctl -D standby -w promote >/dev/null; f=$(now)
got=$(counts 6004); [ "$got" = "$want" ] && res="same counts ($got)" || res="DIFFERENT: $got, wanted $want"
pg_ctl -D standby -m immediate stop >/dev/null; psql -Atqc "SELECT pg_drop_replication_slot('trial_standby')" postgres >/dev/null
row "C live standby" "$(took "$a" "$b")" "$s" "$(took "$c" "$d")" "-" "$(took "$e" "$f")" "$res"
rm -rf standby

a=$(now); pg_dump -Fd -Z zstd:3 -j 2 -f dump1 matrix; b=$(now)
grow
c=$(now); pg_dump -Fd -Z zstd:3 -j 2 -f dump2 matrix; d=$(now)
want=$(counts 6001); createdb back
e=$(now); pg_restore -j 2 -d back dump2; f=$(now)
got=$(counts 6001 back); [ "$got" = "$want" ] && res="same counts ($got)" || res="DIFFERENT: $got, wanted $want"
row "D dump" "$(took "$a" "$b")" "$(size dump1)" "$(took "$c" "$d")" "$(size dump2)" "$(took "$e" "$f")" "$res"
pg_ctl -D main -m immediate stop >/dev/null

echo
printf '%-24s %9s %9s %9s %9s %9s  %s\n' "way" "first s" "first MB" "next s" "next MB" "back s" "rows after the restore"
printf '%s\n' "${ROWS[@]}"
if printf '%s\n' "${ROWS[@]}" | grep -q DIFFERENT; then exit 1; fi
INNER
