#!/usr/bin/env bash
# Loads a map baseline (the out/ folder of export_baseline.sh) into a second, empty database and checks it.
# The live database is never written: the script refuses a target with the live name.
# Tables in foreign-key order, each in small parts. Safe to run again: it goes on behind the last part.
set -uo pipefail
# The folder and the container names come from the environment; the defaults are the values of 2026-12-15.
# CGA_BASELINE_DIR is the folder of the app (W-0794): out/ holds the files, load/ the marks.
B=${B:-${CGA_BASELINE_DIR:-$HOME/statecraft-baseline}}; OUT=${OUT:-$B/out}; L=${L:-$B/load}
PG_CONTAINER=${PG_CONTAINER:-fc_postgres}; APP_CONTAINER=${APP_CONTAINER:-fc_app}
# The baseline folder of the app belongs to the web account of the app container, and this program runs
# as the account of the box. A first install stopped here with "Permission denied" and no log (virtual
# PC, 2026-12-22). The app container gives the folder and the marks to this account; the group stays
# the web account, so the app still writes there. Only a folder under storage/app of this code.
if ! mkdir -p "$L" 2>/dev/null || [ ! -w "$B" ] || [ ! -w "$L" ] || { [ -e "$B/load.log" ] && [ ! -w "$B/load.log" ]; }; then
  CODE=$(cd "$(dirname "$0")/../.." && pwd)
  case "$B" in
    *..*) ;;
    "$CODE"/storage/app/*) docker exec -u 0 "$APP_CONTAINER" sh -c 'mkdir -p "$1/load" && chown "$2:www-data" "$1" && chown -R "$2:www-data" "$1/load" && chmod 2775 "$1" "$1/load" && { [ ! -e "$1/load.log" ] || chown "$2:www-data" "$1/load.log"; }' _ "/var/www/html/${B#"$CODE"/}" "$(id -u)" ;;
  esac
  [ -w "$B" ] && [ -d "$L" ] && [ -w "$L" ] || { echo "FATAL the account $(id -un) cannot write in $B" >&2; exit 6; }
fi
# CHECK_ONLY=1: check every file against the manifest, then stop. Nothing is loaded.
CHECK_ONLY=${CHECK_ONLY:-0}
TARGET=${TARGET:-fc_baseline}; LIVE=${LIVE:-fair_constitution}; LOG=$B/load.log
# FRESH=1: a new box with no data of its own loads the baseline into its own database
# (four-box plan W-0794). The load still refuses a database whose kept tables hold rows.
FRESH=${FRESH:-0}
[ "$FRESH" = 1 ] && TARGET=$LIVE
[ "$TARGET" != "$LIVE" ] || [ "$FRESH" = 1 ] || { echo "target equals the live database: refused"; exit 2; }
say() { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }
PG() { docker exec -i -e PGOPTIONS="-c statement_timeout=0" "$PG_CONTAINER" psql -U fc_user -d "${2:-$TARGET}" -At -v ON_ERROR_STOP=1 -c "$1"; }
T0=$(date +%s)
# With no write access to the marks and the log, a stopped load could not go on and a finished one could not say so.
{ [ -d "$L" ] && [ -w "$L" ] && : >> "$LOG"; } 2>/dev/null || { echo "FATAL this account ($(id -un)) cannot write in $L or $LOG. Nothing was loaded."; exit 2; }
[ -f "$OUT/MANIFEST.tsv" ] || { say "FATAL no manifest in $OUT"; exit 2; }

# The spec and the manifest name the tables and columns the load writes. Every line is checked
# before any command uses it: plain names only. A fresh load into the live database (the files
# can come from a linked node) also needs the spec of this repository, line for line (W-0794).
REF_SPEC=${REF_SPEC:-$(cd "$(dirname "$0")" && pwd)/baseline_spec.tsv}
[ -f "$OUT/baseline_spec.tsv" ] || { say "FATAL no spec in $OUT"; exit 2; }
idre='[a-z_][a-z0-9_]{0,62}'; tre="^${idre}\$"; colre="^\"${idre}\"(, \"${idre}\")*\$"
while IFS=$'\t' read -r n t c q <&3; do
  [[ $n =~ ^[0-9]{1,4}$ && $t =~ $tre && $c =~ $colre ]] || { say "FATAL spec line refused: $(printf '%s %s' "$n" "$t" | tr -cd 'a-z0-9_ ' | cut -c1-80)"; exit 2; }
done 3< "$OUT/baseline_spec.tsv"
while IFS=$'\t' read -r n t rows bytes sha <&3; do
  case "$n" in \#*|"") continue;; esac
  [[ $n =~ ^[0-9]{1,4}$ && $t =~ $tre && $rows =~ ^[0-9]+$ && $bytes =~ ^[0-9]+$ && $sha =~ ^[0-9a-f]{64}$ ]] || { say "FATAL manifest line refused: $(printf '%s %s' "$n" "$t" | tr -cd 'a-z0-9_ ' | cut -c1-80)"; exit 2; }
done 3< "$OUT/MANIFEST.tsv"
if [ "$FRESH" = 1 ]; then
  [ -f "$REF_SPEC" ] && cmp -s <(cut -f1-3 "$OUT/baseline_spec.tsv" | tr -d '\r') <(cut -f1-3 "$REF_SPEC" | tr -d '\r') \
    || { say "FATAL the spec differs from $REF_SPEC: fresh load refused"; exit 2; }
fi

# Every file of a table that is not loaded yet is checked against the sha256 of the manifest
# before anything is loaded (W-0794). A missing or changed file refuses the load and is named.
say "CHECKSUMS start: every file not loaded yet, against the manifest"
while IFS=$'\t' read -r n t rows bytes sha <&3; do
  case "$n" in \#*|"") continue;; esac
  [ -f "$L/$t.loaded" ] && continue
  f="$OUT/${n}_$t.copy.zst"
  [ -f "$f" ] || { say "FATAL file missing: ${n}_$t.copy.zst"; exit 5; }
  got=$(sha256sum "$f" | cut -d' ' -f1)
  [ "$got" = "$sha" ] || { say "FATAL sha256 mismatch: ${n}_$t.copy.zst (manifest $sha, file $got)"; exit 5; }
done 3< "$OUT/MANIFEST.tsv"
say "CHECKSUMS ok"
[ "$CHECK_ONLY" = 1 ] && exit 0

# The mark of the schema step goes to the disk at once (W-0794). A power cut that lost it after the
# first table was loaded made the next fresh run stop with "fresh load refused", because that table
# then held its rows. A row count kept before the first COPY of a table (.before, written to the disk
# before the rows go) shows that this load passed the schema step already: the mark is put back.
mark_migrated() { touch "$L/migrated"; sync "$L/migrated" "$L" 2>/dev/null || true; }
if [ ! -f "$L/migrated" ] && ls "$L"/*.before >/dev/null 2>&1; then
  mark_migrated
  say "NOTE the mark of the schema step was lost in a stop. A row count kept before the first table shows the load began: the mark is put back"
fi
if [ "$FRESH" = 1 ] && [ ! -f "$L/migrated" ]; then
  # A fresh install has already loaded the schema. A kept table that holds more than the
  # few rows a plain install writes means this box has data of its own: refuse.
  for t in jurisdictions legislatures legislature_districts users; do
    n=$(PG "select count(*) from public.\"$t\"" </dev/null)
    [ "$n" -le 5 ] || { say "FATAL fresh load refused: $t holds $n rows in $TARGET"; exit 2; }
  done
  say "FRESH load into $TARGET: $(PG "select count(*) from migrations" </dev/null) migrations recorded"
  mark_migrated
fi
if [ ! -f "$L/migrated" ]; then
  if [ "$(PG "select count(*) from pg_database where datname='$TARGET'" postgres)" = 0 ]; then PG "create database \"$TARGET\"" postgres >/dev/null; say "database $TARGET created"; fi
  say "MIGRATE start: the same schema load a fresh install runs (baseline schema plus every later migration)"
  docker exec "$APP_CONTAINER" php artisan tinker --execute='config(["database.connections.pgsql.database" => "'"$TARGET"'"]); DB::purge("pgsql"); if (DB::connection()->getDatabaseName() !== "'"$TARGET"'") { echo "ABORT wrong database\n"; return; } $c = Artisan::call("migrate", ["--force" => true]); echo substr(Artisan::output(), -1500), "\nMIGRATE_EXIT=", $c, "\n";' > "$L/migrate.out" 2>&1
  tail -5 "$L/migrate.out" | cut -c1-200 | tee -a "$LOG"
  grep -q "MIGRATE_EXIT=0" "$L/migrate.out" || { say "FATAL migrate failed, see $L/migrate.out"; exit 3; }
  say "MIGRATE end: $(PG "select count(*) from migrations") migrations recorded, $(PG "select count(*) from pg_tables where schemaname='public'") tables, $(( ($(date +%s)-T0)/60 )) min"
  mark_migrated
fi

# rows already in the kept tables after a plain install (seed rows would collide with the load)
while IFS=$'\t' read -r n t c q; do
  [ -f "$L/$t.loaded" ] && continue
  pre=$(PG "select count(*) from public.\"$t\"" </dev/null); [ "$pre" = 0 ] || say "NOTE $t holds $pre rows before the load"
done < "$OUT/baseline_spec.tsv"

# Load posture (measured 2026-12-16 on a spinning disk: under an 800 MB container cap the load
# waited on index page reads and fell to 3 MB/s). For the time of the load the database
# container takes 75% of the memory that is free now, and the journal checkpoints are spaced
# out. The writes stay safe against a power cut: the page protection of the journal stays on and each
# table is on the disk before its mark (2026-12-22). Both are put back at the end, and at the start of
# the next run if this one is stopped.
# A fresh load also holds the automatic table cleaning (autovacuum): measured 2026-12-22 on a
# spinning disk, three cleaning workers read the new tables beside the index build, and an index
# of 67 seconds was not ready after 6 minutes. The check step at the end analyzes every table.
POSTURE=$L/posture
restore_posture() {
  [ -f "$POSTURE" ] || return 0
  PG "alter system reset max_wal_size" postgres >/dev/null 2>&1; PG "alter system reset checkpoint_timeout" postgres >/dev/null 2>&1
  PG "alter system reset full_page_writes" postgres >/dev/null 2>&1
  PG "alter system reset autovacuum" postgres >/dev/null 2>&1; PG "select pg_reload_conf()" postgres >/dev/null 2>&1
  old=$(cat "$POSTURE"); [ "${old:-0}" -gt 0 ] 2>/dev/null && docker update --memory "$old" --memory-swap "$old" "$PG_CONTAINER" >/dev/null 2>&1
  rm -f "$POSTURE"; say "POSTURE restored: database memory cap $(( ${old:-0} / 1048576 )) MB, journal settings reset"
}
restore_posture
cur=$(docker inspect -f '{{.HostConfig.Memory}}' "$PG_CONTAINER" 2>/dev/null || echo 0)
avail=$(awk '/^MemAvailable:/{print int($2/1024)}' /proc/meminfo 2>/dev/null || echo 0)
# A fresh box serves its first person during the load: half of the free memory stays for the screen and the app.
want=$(( avail * $([ "$FRESH" = 1 ] && echo 50 || echo 75) / 100 ))
if [ "${cur:-0}" -gt 0 ] && [ "$want" -gt $(( cur / 1048576 )) ]; then
  echo "$cur" > "$POSTURE"
  docker update --memory "${want}m" --memory-swap "${want}m" "$PG_CONTAINER" >/dev/null && say "POSTURE: database memory cap $(( cur / 1048576 )) MB -> ${want} MB for the load"
else
  echo 0 > "$POSTURE"
fi
PG "alter system set max_wal_size='16GB'" postgres >/dev/null; PG "alter system set checkpoint_timeout='30min'" postgres >/dev/null
[ "$FRESH" = 1 ] && PG "alter system set autovacuum=off" postgres >/dev/null
PG "select pg_reload_conf()" postgres >/dev/null
trap restore_posture EXIT

# A person uses the box while the base loads. The rows of one COPY stay unseen until its end, and a question to
# the table then read through all of them: a page needed 245 seconds (virtual PC on a spinning disk, 2026-12-27).
# So a table goes in as small parts, each part one transaction with its own count in baseline_load.progress. A cut
# costs one part, and the next run goes on behind the last one. The indexes of a table are built directly after
# its rows, and the two that nearly every page needs (KEEP) stay during the load.
CHUNK_MB=${CHUNK_MB:-64}
KEEP="'jurisdictions_parent_id_index','jurisdictions_adm_level_index'"
plain() { echo "from pg_indexes i where schemaname='public' and tablename='$1' and indexname not in ($KEEP) and not exists (select 1 from pg_constraint c where c.conindid = (quote_ident(i.schemaname)||'.'||quote_ident(i.indexname))::regclass)"; }
PG "create schema if not exists baseline_load; create table if not exists baseline_load.progress (tbl text primary key, rows_done bigint not null default 0)" </dev/null >/dev/null

# Rows first, indexes after (measured 2026-12-15: index upkeep during the load took about
# 11 hours on a spinning disk). The plain indexes of each table are saved to a file, dropped,
# and built again after the rows are in. Indexes that back a key or a unique rule stay.
# A stop in the middle is safe: the saved file is the list of indexes still to build.
while IFS=$'\t' read -r n t c q <&3; do
  [ -f "$L/$t.loaded" ] || [ -f "$L/$t.indexes.sql" ] && continue
  PG "select indexdef || ';' $(plain "$t")" </dev/null > "$L/$t.indexes.tmp" && mv "$L/$t.indexes.tmp" "$L/$t.indexes.sql"
  sync "$L/$t.indexes.sql" "$L" 2>/dev/null   # on the disk before the indexes go, or a power cut loses the list
done 3< "$OUT/baseline_spec.tsv"

# The memory for an index build is a quarter of the database container's own limit, read from the container.
MWM=$(docker exec "$PG_CONTAINER" sh -c 'c=$(cat /sys/fs/cgroup/memory.max 2>/dev/null); case "$c" in ""|max) c=$(awk "/MemTotal/{print \$2*1024}" /proc/meminfo);; esac; echo $((c/4/1048576))' </dev/null)
[ "${MWM:-0}" -ge 64 ] 2>/dev/null || MWM=64
tot=$(cat "$L"/*.indexes.sql 2>/dev/null | grep -c . || true); k=0

# The saved indexes of one table, one statement per unit of work, with progress.
build_indexes() {
  local t=$1 ok=1 stmt s0
  [ -f "$L/$t.loaded" ] || return 0
  [ -f "$L/$t.indexed" ] && { k=$((k + $(grep -c . "$L/$t.indexes.sql" 2>/dev/null || true))); return 0; }
  while IFS= read -r stmt <&4; do
    [ -n "$stmt" ] || continue
    k=$((k+1)); s0=$(date +%s)
    stmt_safe=$(printf '%s' "$stmt" | sed 's/^CREATE UNIQUE INDEX /CREATE UNIQUE INDEX IF NOT EXISTS /; s/^CREATE INDEX /CREATE INDEX IF NOT EXISTS /')
    if printf 'set maintenance_work_mem = %s;\n%s\n' "'${MWM}MB'" "$stmt_safe" | docker exec -i -e PGOPTIONS="-c statement_timeout=0" "$PG_CONTAINER" psql -U fc_user -d "$TARGET" -v ON_ERROR_STOP=1 -q; then
      say "[index] $k/$tot :: $t $(( $(date +%s)-s0 ))s, elapsed $(( ($(date +%s)-T0)/60 )) min"
    else ok=0; say "FAIL index on $t: $(printf '%s' "$stmt" | cut -c1-120)"; fi
  done 4< "$L/$t.indexes.sql"
  [ $ok = 1 ] && touch "$L/$t.indexed"
}
done_rows() { PG "select coalesce((select rows_done from baseline_load.progress where tbl='$1'), 0)" </dev/null; }

say "LOAD start: $(wc -l < "$OUT/baseline_spec.tsv") tables into $TARGET, $tot indexes to build, memory per build ${MWM} MB"
while IFS=$'\t' read -r n t c q <&3; do
  [ -f "$L/$t.loaded" ] && { build_indexes "$t"; continue; }
  f="$OUT/${n}_$t.copy.zst"; s0=$(date +%s)
  PG "select 'drop index if exists public.' || quote_ident(indexname) || ';' $(plain "$t")" </dev/null > "$L/$t.drop.sql"
  [ -s "$L/$t.drop.sql" ] && docker exec -i "$PG_CONTAINER" psql -U fc_user -d "$TARGET" -v ON_ERROR_STOP=1 -q < "$L/$t.drop.sql"
  IFS=$'\t' read -r want stored < <(awk -F'\t' -v OFS='\t' -v t="$t" '$2 == t { print $3, $4; exit }' "$OUT/MANIFEST.tsv")
  at=$(done_rows "$t"); at=${at:-0}
  # The row count before the first try is kept. A box whose load began before the parts of 2026-12-27 holds no
  # count of parts: a table with the kept count plus the rows of the manifest was loaded, and only its mark was
  # lost with the power.
  if [ "$at" = 0 ]; then
    # The few places a small box took from a linked box (BorrowedPlaces) have the ids of this file. They make room for it.
    [ "$t" != jurisdictions ] || PG "begin; set local session_replication_role = replica; delete from jurisdictions where source = 'linked_box'; commit" </dev/null >/dev/null
    now=$(PG "select count(*) from public.\"$t\"" </dev/null)
    if [ -s "$L/$t.before" ]; then
      if [ "${want:-0}" -gt 0 ] && [ "${now:-0}" -ge $(( $(cat "$L/$t.before") + want )) ]; then
        touch "$L/$t.loaded"; say "[load] $t holds its $want rows from the run before the stop"; build_indexes "$t"; continue
      fi
    else
      echo "${now:-0}" > "$L/$t.before"; sync "$L/$t.before" "$L" 2>/dev/null
    fi
    PG "insert into baseline_load.progress (tbl) values ('$t') on conflict do nothing" </dev/null >/dev/null
  else say "[load] $t goes on after its first $at rows"; fi
  # One line of the file is one row. The rows of a part follow from the stored size of the table.
  part=$(( ${want:-0} * CHUNK_MB * 1048576 / (${stored:-0} + 1) )); [ "$part" -ge 500 ] || part=500; [ "$part" -le 200000 ] || part=200000
  rc=0
  # After the first part the database learns what the rows look like, so a question takes a kept index.
  if [ "$at" -lt "${want:-0}" ]; then
    export PG_CONTAINER TARGET
    CGA_STEP="update baseline_load.progress set rows_done = least(rows_done + $part, $want) where tbl = '$t'" CGA_COPY="COPY public.\"$t\" ($c) FROM STDIN" CGA_LEARN="analyze public.\"$t\"" SHELL=/bin/sh \
      split -l "$part" --filter='docker exec -i -e PGOPTIONS="-c session_replication_role=replica -c statement_timeout=0" "$PG_CONTAINER" psql -U fc_user -d "$TARGET" -v ON_ERROR_STOP=1 -q -1 -c "$CGA_STEP" -c "$CGA_COPY" || exit 1
        [ "$FILE" != xaa ] || docker exec "$PG_CONTAINER" psql -U fc_user -d "$TARGET" -q -c "$CGA_LEARN" < /dev/null || true' - \
      < <(zstd -dc "$f" | tail -n +$((at + 1))); rc=$?
    at=$(done_rows "$t"); [ "${at:-0}" -ge "$want" ] || rc=1
  fi
  if [ $rc -eq 0 ]; then touch "$L/$t.loaded"; say "[load] $(ls "$L" | grep -c '\.loaded$')/$(wc -l < "$OUT/baseline_spec.tsv") :: $t $(( $(date +%s)-s0 ))s, elapsed $(( ($(date +%s)-T0)/60 )) min"; build_indexes "$t"
  else say "FAIL load $t rc=$rc after ${at:-0} of ${want:-0} rows"; fi
done 3< "$OUT/baseline_spec.tsv"

say "CHECK start: row counts against the manifest"
bad=0; : > "$L/counts.tsv"
while IFS=$'\t' read -r n t rows bytes sha; do
  case "$n" in \#*) continue;; esac
  PG "analyze public.\"$t\"" </dev/null >/dev/null
  got=$(PG "select count(*) from public.\"$t\"" </dev/null)
  # People use a fresh box while the base loads (2026-12-26), so a table can hold rows of their own
  # on top of the rows of the manifest. One COPY brings all its rows or none: fewer is the fault.
  [ "$got" = "$rows" ] || { [ "$FRESH" = 1 ] && [ "$got" -gt "$rows" ]; } || { say "COUNT MISMATCH $t manifest=$rows loaded=$got"; bad=$((bad+1)); }
  echo "$t	$rows	$got" >> "$L/counts.tsv"
done < "$OUT/MANIFEST.tsv"
say "CHECK counts: $bad tables differ"

say "CHECK links: every foreign key of a loaded table must point at a loaded row or be empty"
kept=$(cut -f2 "$OUT/baseline_spec.tsv" | sed "s/.*/'&'/" | paste -sd,)
PG "select conrelid::regclass, (select attname from pg_attribute where attrelid=conrelid and attnum=conkey[1]), confrelid::regclass, (select attname from pg_attribute where attrelid=confrelid and attnum=confkey[1]) from pg_constraint where contype='f' and array_length(conkey,1)=1 and conrelid::regclass::text in ($kept)" | tr '|' '\t' > "$L/fks.tsv"
orph=0
while IFS=$'\t' read -r ct cc pt pc <&3; do
  o=$(PG "select count(*) from $ct c where c.\"$cc\" is not null and not exists (select 1 from $pt p where p.\"$pc\" = c.\"$cc\")" </dev/null)
  [ "$o" = 0 ] || { say "ORPHANS $ct.$cc -> $pt: $o rows"; orph=$((orph+1)); }
done 3< "$L/fks.tsv"
say "CHECK links: $(wc -l < "$L/fks.tsv") keys checked, $orph with orphan rows"

say "FACTS: size $(PG "select pg_size_pretty(pg_database_size('$TARGET'))"); users $(PG "select count(*) from users"); jurisdictions $(PG "select count(*) from jurisdictions"); legislatures $(PG "select count(*) from legislatures"), all forming: $(PG "select count(*) filter (where status<>'forming') from legislatures") not forming; active maps $(PG "select count(*) from legislature_district_maps where status='active'"); districts $(PG "select count(*) from legislature_districts"); seats in districts $(PG "select coalesce(sum(seats),0) from legislature_districts"); executives $(PG "select count(*) from executives"); judiciaries $(PG "select count(*) from judiciaries"); audit entries $(PG "select count(*) from audit_log")"
if [ "$bad" = 0 ] && [ "$orph" = 0 ] && [ "$(ls "$L" | grep -c '\.loaded$')" = "$(wc -l < "$OUT/baseline_spec.tsv")" ]; then
  PG "drop schema if exists baseline_load cascade" </dev/null >/dev/null
  say "LOAD DONE total $(( ($(date +%s)-T0)/60 )) min"; exit 0
fi
say "LOAD NOT CLEAN total $(( ($(date +%s)-T0)/60 )) min"; exit 4
