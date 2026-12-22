#!/usr/bin/env bash
# Map baseline export. Reads baseline_spec.tsv (order, table, columns, SELECT). One unit of work per table,
# each a sequential filtered copy from one shared database snapshot. Safe to run again: finished tables are skipped
# while the snapshot holder of this run lives; a new run starts a new snapshot and exports every table again.
set -uo pipefail
# The folder and the container names come from the environment; the defaults are the values of 2026-12-15.
# CGA_BASELINE_DIR is the folder the app serves (W-0794): its out/ sub-folder is the served folder.
B=${B:-${CGA_BASELINE_DIR:-$HOME/statecraft-baseline}}; OUT=${OUT:-$B/out}; mkdir -p "$OUT" "$B/claim" "$B/done"
PG_CONTAINER=${PG_CONTAINER:-fc_postgres}; SRC_REPO=${SRC_REPO:-/srv/wos/app}
SPEC=$B/baseline_spec.tsv; LOG=$B/export.log; SRC=${SRC:-fair_constitution}; ROT=$(cat /sys/block/$(lsblk -no PKNAME "$(findmnt -no SOURCE /)" 2>/dev/null | head -1)/queue/rotational 2>/dev/null || echo 0)
LANES=${LANES:-$([ "$ROT" = 1 ] && echo 1 || echo 2)}  # one spinning disk gives one read stream
# A full export reads each table from start to end. SMALL=1 is for the narrow spec of gen_sample_spec.py:
# the database may use its indexes, so a country is read in seconds and no whole table is read.
PLAN="-c statement_timeout=0 -c enable_nestloop=off -c enable_mergejoin=off -c enable_indexscan=off -c enable_indexonlyscan=off -c enable_bitmapscan=off -c work_mem=256MB"
[ "${SMALL:-0}" = 1 ] && PLAN="-c statement_timeout=0 -c work_mem=32MB"
say() { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }
T0=$(date +%s)
rm -rf "$B/claim" "$B/done" "$OUT"; mkdir -p "$OUT" "$B/claim" "$B/done"
setsid bash -c '( echo "SET statement_timeout=0; SET idle_in_transaction_session_timeout=0; BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY; SELECT pg_export_snapshot();"; sleep 200000 ) | docker exec -i '"$PG_CONTAINER"' psql -U fc_user -d '"$SRC"' -At' > "$B/hold.out" 2>&1 &
HOLD=$!; for i in $(seq 1 30); do grep -qE '^[0-9A-F]+-[0-9A-F]+-[0-9]+$' "$B/hold.out" && break; sleep 1; done
SNAP=$(grep -E '^[0-9A-F]+-[0-9A-F]+-[0-9]+$' "$B/hold.out" | tail -1); [ -n "$SNAP" ] || { say "FATAL no snapshot"; exit 2; }
say "EXPORT start: $(wc -l < "$SPEC") tables, snapshot $SNAP, $LANES lanes"
one() {
  local n=$1 t=$2 q=$4 s0 rows bytes rc
  s0=$(date +%s)
  docker exec -e PGOPTIONS="$PLAN" "$PG_CONTAINER" psql -U fc_user -d "$SRC" -v ON_ERROR_STOP=1 -q -c "BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY; SET TRANSACTION SNAPSHOT '$SNAP'; COPY ($q) TO STDOUT; COMMIT;" \
    | tee >(wc -l > "$B/done/$t.rows") | zstd -3 -T2 -q > "$OUT/${n}_$t.copy.zst.part"; rc=$?
  if [ $rc -eq 0 ]; then
    mv "$OUT/${n}_$t.copy.zst.part" "$OUT/${n}_$t.copy.zst"; sleep 1
    rows=$(cat "$B/done/$t.rows"); bytes=$(stat -c %s "$OUT/${n}_$t.copy.zst")
    printf '%s\t%s\t%s\t%s\t%s\n' "$n" "$t" "$rows" "$bytes" "$(sha256sum "$OUT/${n}_$t.copy.zst" | cut -d' ' -f1)" > "$B/done/$t.ok"
    say "[export] $(ls "$B/done" | grep -c '\.ok$')/$(wc -l < "$SPEC") tables :: $t rows=$rows stored=$((bytes/1000000))MB $(( $(date +%s)-s0 ))s, elapsed $(( ($(date +%s)-T0)/60 )) min"
  else say "FAIL $t rc=$rc"; fi
}
zipit() { paste -d "\n" "$1" <(tac "$1"); }
lane() { local ord; [ "$1" = a ] && ord=cat || ord=tac; [ "$1" = zip ] && ord=zipit
  while IFS=$'\t' read -r n t c q <&3; do mkdir "$B/claim/$t" 2>/dev/null || continue; one "$n" "$t" "$c" "$q"; done 3< <($ord "$B/size_order.tsv"); }
# cost order: largest source table first for lane a, smallest first for lane b
while IFS=$'\t' read -r n t c q; do
  printf '%s\t%s\t%s\t%s\t%s\n' "$(docker exec "$PG_CONTAINER" psql -U fc_user -d "$SRC" -Atc "select pg_relation_size('public.\"$t\"')" </dev/null)" "$n" "$t" "$c" "$q"
done < "$SPEC" | sort -rn | cut -f2- > "$B/size_order.tsv"
pids=(); if [ "$LANES" -eq 1 ]; then lane zip & pids+=($!); else for i in $(seq 1 "$LANES"); do if [ $((i%2)) -eq 1 ]; then lane a & else lane b & fi; pids+=($!); done; fi; wait "${pids[@]}"
kill -- -$HOLD 2>/dev/null
ok=$(ls "$B/done" | grep -c '\.ok$')
{ echo "# map baseline, made $(date -u +%FT%TZ), source code $(git -C "$SRC_REPO" rev-parse HEAD), snapshot $SNAP"; echo "# order, table, rows, stored bytes, sha256"; cat "$B"/done/*.ok | sort; } > "$OUT/MANIFEST.tsv"
cp "$SPEC" "$OUT/baseline_spec.tsv"
say "EXPORT end: $ok of $(wc -l < "$SPEC") tables, $(du -sh "$OUT" | cut -f1) stored, total $(( ($(date +%s)-T0)/60 )) min"
[ "$ok" -eq "$(wc -l < "$SPEC")" ] && say "EXPORT DONE" || say "EXPORT NOT COMPLETE"
