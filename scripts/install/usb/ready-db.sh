#!/usr/bin/env bash
# ready-db.sh - makes the database of the finished Statecraft system: the schema and the map base,
# loaded, with every index built. build-ready.sh starts it in a container that has the Docker
# socket of the box that builds. The result is a Docker volume with a database that was shut down
# cleanly. The stick carries it, and the installer copies it to the disk of a PC, so a PC never
# loads the map.
#
#   /work/code                         the code (scripts/baseline, docker/postgres/init.sql)
#   /work/payload/statecraft/baseline  the map base: out/ holds the files of export_baseline.sh
#
# The database gets a random password here. No file keeps it. The first start of a box gives the
# database the password of that box (ready-start.sh).
#
# Settings (environment): READY_WORK_VOLUME (the volume that is /work), READY_DB_VOLUME,
# READY_PG_IMAGE, READY_APP_IMAGE (an app image that holds the code and its libraries).
set -uo pipefail
WORKVOL="${READY_WORK_VOLUME:-ready_work}"
VOL="${READY_DB_VOLUME:-ready_pgdata}"
PGIMG="${READY_PG_IMAGE:-postgis/postgis:17-3.5}"
APPIMG="${READY_APP_IMAGE:?READY_APP_IMAGE is not set}"
CODE="${READY_CODE:-/work/code}"
B="${READY_BASELINE_WORK:-/work/payload/statecraft/baseline}"
NET=ready_net
PGC=ready_pg
say() { printf '%s %s\n' "$(date '+%T')" "$*"; }
die() { printf 'ready-db: %s\n' "$*" >&2; exit 1; }
mkdir -p /work/marks
# READY_DB_MAP=no makes the database of a box that holds no map: the schema only. It has its own volume.
MAP="${READY_DB_MAP:-yes}"; MARK=db; [ "$MAP" != no ] || MARK=db-nomap
[ ! -f "/work/marks/$MARK" ] || { say "The database is already made. Nothing to do."; exit 0; }
[ "$MAP" = no ] || [ -f "$B/out/MANIFEST.tsv" ] || die "no map base in $B/out"

export DEBIAN_FRONTEND=noninteractive
if ! command -v docker >/dev/null 2>&1 || ! command -v zstd >/dev/null 2>&1; then
  apt-get update -qq && apt-get install -y -qq --no-install-recommends docker-cli zstd ca-certificates >/dev/null || die "the programs could not be installed"
fi

POSTGRES_PASSWORD="$(od -An -N24 -tx1 /dev/urandom | tr -d ' \n')"; export POSTGRES_PASSWORD
docker network inspect "$NET" >/dev/null 2>&1 || docker network create "$NET" >/dev/null || die "the build network could not be made"
docker volume inspect "$VOL" >/dev/null 2>&1 || docker volume create "$VOL" >/dev/null
mkdir -p /work/pginit && cp "$CODE/docker/postgres/init.sql" /work/pginit/init.sql
docker rm -f "$PGC" >/dev/null 2>&1 || true
say "[db 1/4] Starting the database"
# The database gets half the memory of the box that builds, as a limit. The loader sizes its index
# builds from that limit.
half_mb="${READY_DB_MB:-$(awk '/^MemTotal:/ { print int($2 / 2048) }' /proc/meminfo)}"; [ "${half_mb:-0}" -ge 1024 ] || half_mb=1024
docker run -d --name "$PGC" --network "$NET" --shm-size 1g --memory "${half_mb}m" --memory-swap "${half_mb}m" \
  -e POSTGRES_DB=fair_constitution -e POSTGRES_USER=fc_user -e POSTGRES_PASSWORD -e POSTGRES_INITDB_ARGS="--encoding=UTF8 --locale=C" \
  -v "$VOL:/var/lib/postgresql/data" \
  --mount "type=volume,src=$WORKVOL,dst=/docker-entrypoint-initdb.d,volume-subpath=pginit,readonly" \
  "$PGIMG" postgres -c statement_timeout=0 -c idle_in_transaction_session_timeout=0 >/dev/null || die "the database container did not start"
i=0
until docker logs "$PGC" 2>&1 | grep -Eq 'PostgreSQL init process complete|Skipping initialization' \
      && docker exec "$PGC" pg_isready -q -U fc_user -d fair_constitution; do
  i=$((i + 1)); [ "$i" -lt 180 ] || { docker logs --tail 30 "$PGC" >&2; die "the database did not get ready"; }
  sleep 2
done
sleep 3
# A volume from a run that stopped has the password of that run. It gets the one of this run.
printf "alter role fc_user password '%s';\n" "$POSTGRES_PASSWORD" | docker exec -i "$PGC" psql -U fc_user -d postgres -q -v ON_ERROR_STOP=1 -f - || die "the password of the run could not be set"

say "[db 2/4] Loading the schema"
APP_KEY="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"; export APP_KEY
DB_PASSWORD="$POSTGRES_PASSWORD"; export DB_PASSWORD
docker run --rm --network "$NET" --entrypoint php -e APP_ENV=production -e APP_KEY -e DB_CONNECTION=pgsql -e "DB_HOST=$PGC" -e DB_PORT=5432 \
  -e DB_DATABASE=fair_constitution -e DB_USERNAME=fc_user -e DB_PASSWORD -e CACHE_STORE=array -e SESSION_DRIVER=array -e QUEUE_CONNECTION=sync \
  "$APPIMG" artisan migrate --force || die "the schema could not be loaded"

if [ "$MAP" != no ]; then
say "[db 3/4] Loading the map base (the long step)"
B="$B" FRESH=1 PG_CONTAINER="$PGC" APP_CONTAINER=none REF_SPEC="$CODE/scripts/baseline/baseline_spec.tsv" \
  bash "$CODE/scripts/baseline/load_baseline.sh" || die "the map base did not load clean. The lines are in $B/load.log"
fi

say "[db 4/4] Closing the database"
# Every row is marked as final here, once. Else each box does this work itself in its first days, on its own disk.
docker exec "$PGC" psql -U fc_user -d fair_constitution -q -c 'vacuum (freeze, analyze)' || die "the database could not be cleaned"
docker exec "$PGC" psql -U fc_user -d fair_constitution -q -c 'checkpoint' || true
docker stop -t 600 "$PGC" >/dev/null || die "the database did not stop"
docker logs --tail 5 "$PGC" 2>&1 | grep -q 'database system is shut down' || die "the database was not shut down cleanly"
docker rm "$PGC" >/dev/null
docker network rm "$NET" >/dev/null 2>&1 || true
: > "/work/marks/$MARK"
say "The database is made: volume $VOL"
