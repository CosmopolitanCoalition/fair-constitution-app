#!/usr/bin/env bash
# Loads a map baseline (the out/ folder of export_baseline.sh) into a second, empty database and checks it.
# The live database is never written: the script refuses a target with the live name.
# One unit of work per table, in foreign-key order. Safe to run again: loaded tables are skipped.
set -uo pipefail
B=${B:-$HOME/statecraft-baseline}; OUT=$B/out; L=$B/load; mkdir -p "$L"
TARGET=${TARGET:-fc_baseline}; LIVE=${LIVE:-fair_constitution}; LOG=$B/load.log
[ "$TARGET" != "$LIVE" ] || { echo "target equals the live database: refused"; exit 2; }
say() { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }
PG() { docker exec -i -e PGOPTIONS="-c statement_timeout=0" fc_postgres psql -U fc_user -d "${2:-$TARGET}" -At -v ON_ERROR_STOP=1 -c "$1"; }
T0=$(date +%s)
[ -f "$OUT/MANIFEST.tsv" ] || { say "FATAL no manifest in $OUT"; exit 2; }

if [ ! -f "$L/migrated" ]; then
  if [ "$(PG "select count(*) from pg_database where datname='$TARGET'" postgres)" = 0 ]; then PG "create database \"$TARGET\"" postgres >/dev/null; say "database $TARGET created"; fi
  say "MIGRATE start: the same schema load a fresh install runs (baseline schema plus every later migration)"
  docker exec fc_app php artisan tinker --execute='config(["database.connections.pgsql.database" => "'"$TARGET"'"]); DB::purge("pgsql"); if (DB::connection()->getDatabaseName() !== "'"$TARGET"'") { echo "ABORT wrong database\n"; return; } $c = Artisan::call("migrate", ["--force" => true]); echo substr(Artisan::output(), -1500), "\nMIGRATE_EXIT=", $c, "\n";' > "$L/migrate.out" 2>&1
  tail -5 "$L/migrate.out" | cut -c1-200 | tee -a "$LOG"
  grep -q "MIGRATE_EXIT=0" "$L/migrate.out" || { say "FATAL migrate failed, see $L/migrate.out"; exit 3; }
  say "MIGRATE end: $(PG "select count(*) from migrations") migrations recorded, $(PG "select count(*) from pg_tables where schemaname='public'") tables, $(( ($(date +%s)-T0)/60 )) min"
  touch "$L/migrated"
fi

# rows already in the kept tables after a plain install (seed rows would collide with the load)
while IFS=$'\t' read -r n t c q; do
  [ -f "$L/$t.loaded" ] && continue
  pre=$(PG "select count(*) from public.\"$t\"" </dev/null); [ "$pre" = 0 ] || say "NOTE $t holds $pre rows before the load"
done < "$OUT/baseline_spec.tsv"

say "LOAD start: $(wc -l < "$OUT/baseline_spec.tsv") tables into $TARGET"
while IFS=$'\t' read -r n t c q <&3; do
  [ -f "$L/$t.loaded" ] && continue
  f="$OUT/${n}_$t.copy.zst"; s0=$(date +%s)
  zstd -dc "$f" | docker exec -i -e PGOPTIONS="-c session_replication_role=replica -c statement_timeout=0 -c synchronous_commit=off" fc_postgres psql -U fc_user -d "$TARGET" -v ON_ERROR_STOP=1 -q -c "COPY public.\"$t\" ($c) FROM STDIN"; rc=$?
  if [ $rc -eq 0 ]; then touch "$L/$t.loaded"; say "[load] $(ls "$L" | grep -c '\.loaded$')/$(wc -l < "$OUT/baseline_spec.tsv") :: $t $(( $(date +%s)-s0 ))s, elapsed $(( ($(date +%s)-T0)/60 )) min"
  else say "FAIL load $t rc=$rc"; fi
done 3< "$OUT/baseline_spec.tsv"

say "CHECK start: row counts against the manifest"
bad=0
while IFS=$'\t' read -r n t rows bytes sha; do
  case "$n" in \#*) continue;; esac
  PG "analyze public.\"$t\"" </dev/null >/dev/null
  got=$(PG "select count(*) from public.\"$t\"" </dev/null)
  [ "$got" = "$rows" ] || { say "COUNT MISMATCH $t manifest=$rows loaded=$got"; bad=$((bad+1)); }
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
[ "$bad" = 0 ] && [ "$orph" = 0 ] && [ "$(ls "$L" | grep -c '\.loaded$')" = "$(wc -l < "$OUT/baseline_spec.tsv")" ] && say "LOAD DONE total $(( ($(date +%s)-T0)/60 )) min" || say "LOAD NOT CLEAN total $(( ($(date +%s)-T0)/60 )) min"
