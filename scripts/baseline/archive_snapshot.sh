#!/usr/bin/env bash
# Full archive of a node onto a drive of another box, over SSH. Bounded items, each committed, safe to run again.
# Phases: db (one item per table, one shared database snapshot), files (one item per folder or volume), verify.
# Two lanes per phase: one takes the largest item first, one the smallest first.
set -uo pipefail
W=$HOME/statecraft-snapshot; mkdir -p "$W"/{claim,done,sha,tmp}
DEST=${DEST:?set DEST to the folder on the archive host}
KEY=${ARCHIVE_KEY:?set ARCHIVE_KEY to the SSH key file}
TARGET_HOST=${ARCHIVE_HOST:?set ARCHIVE_HOST to user@host of the archive box}
SSHO=(-i "$KEY" -o IdentitiesOnly=yes -o BatchMode=yes -o ServerAliveInterval=15 -o ServerAliveCountMax=8)
V() { ssh "${SSHO[@]}" "$TARGET_HOST" "$@"; }
# Streams derive from the host: one spinning disk gives one read stream (two streams make the head seek and cut the rate to a few MB/s, measured 2026-12-15). Else half the cores, 2 to 4.
ROT=$(cat /sys/block/$(lsblk -no PKNAME "$(findmnt -no SOURCE /)" 2>/dev/null | head -1)/queue/rotational 2>/dev/null || echo 0)
LANES=${LANES:-$([ "$ROT" = 1 ] && echo 1 || echo $(( $(nproc)/2 < 2 ? 2 : ($(nproc)/2 > 4 ? 4 : $(nproc)/2) )))}
DB=fair_constitution
PG() { docker exec -i fc_postgres psql -U fc_user -d "${2:-$DB}" -At -c "$1"; }
LOG=$W/progress.log
T0F=$W/t0; [ -f "$T0F" ] || date +%s > "$T0F"; T0=$(cat "$T0F")
say() { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }
waitnet() { until V true </dev/null 2>/dev/null; do say "WAIT archive host unreachable, retry in 60 s"; sleep 60; done; }

# item lists: "<bytes>\t<kind>\t<name>\t<arg>"
roster_db() {
  PG "select coalesce(pg_relation_size(c.oid)+coalesce(pg_relation_size(c.reltoastrelid),0),0), 'table', n.nspname||'.'||c.relname, '' from pg_class c join pg_namespace n on n.oid=c.relnamespace where c.relkind='r' and n.nspname not in ('pg_catalog','information_schema') and not exists (select 1 from pg_depend d where d.objid=c.oid and d.deptype='e') order by 1 desc" | tr '|' '\t'
}
roster_files() {
  for p in /srv/wos/archive /srv/wos/media /srv/wos/app /srv/wos/geodata /etc "$HOME"; do
    [ -e "$p" ] && printf '%s\tdir\t%s\t%s\n' "$(sudo -n du -sb --exclude="$W" "$p" 2>/dev/null | cut -f1)" "$(echo "$p" | tr '/' '_' | sed 's/^_//')" "$p"
  done
  for v in etl_geodata matrix_data caddy_data caddy_config redis_queue_data voice_piper voice_whisper; do
    m=$(docker volume inspect "fair-constitution-app_$v" -f '{{.Mountpoint}}' 2>/dev/null) || continue
    printf '%s\tdir\t%s\t%s\n' "$(sudo -n du -sb "$m" | cut -f1)" "volume_$v" "$m"
  done
}

send() { # stdin -> remote file, sha recorded; prints remote size
  local rel=$1 key=$2
  tee >(sha256sum | cut -d' ' -f1 > "$W/sha/$key") | V "mkdir -p \"$DEST/$(dirname "$rel")\" && cat > \"$DEST/$rel.part\" && mv \"$DEST/$rel.part\" \"$DEST/$rel\" && stat -c %s \"$DEST/$rel\""
}
do_item() {
  local bytes=$1 kind=$2 name=$3 arg=$4 key out rc s0
  key=$(echo "$kind.$name" | tr '/ ' '__'); s0=$(date +%s)
  if [ "$kind" = table ]; then
    out=$(docker exec fc_postgres pg_dump -U fc_user -d "$DB" --snapshot="$(cat "$W/snapshot_id")" --data-only -Fc -Z zstd:3 -t "$name" | send "db/$name.dump" "$key"); rc=$?
  else
    out=$(sudo -n tar -C / --warning=no-file-changed --exclude="${W#/}" --exclude='*/node_modules' --exclude='home/*/.cache' -cf - "${arg#/}" | zstd -1 -T2 -q | send "files/$name.tar.zst" "$key"); rc=$?
    [ $rc -le 1 ] && [ -n "$out" ] && rc=0
  fi
  if [ $rc -eq 0 ] && [[ "$out" =~ ^[0-9]+$ ]]; then
    printf '%s\t%s\t%s\t%s\t%s\t%s\n' "$kind" "$name" "$bytes" "$out" "$(( $(date +%s)-s0 ))" "$(cat "$W/sha/$key")" > "$W/done/$key"
    summary "$kind $name src=$((bytes/1000000))MB out=$((out/1000000))MB $(( $(date +%s)-s0 ))s"
  else
    say "FAIL $kind $name rc=$rc out=$out"; rmdir "$W/claim/$key" 2>/dev/null
  fi
}
summary() {
  local tot done el eta
  tot=$(awk '{s+=$1} END{printf "%.0f", s}' "$W/roster.$PHASE")
  done=$(cat "$W"/done/* 2>/dev/null | awk -F'\t' -v k="$( [ "$PHASE" = db ] && echo table || echo dir )" '$1==k{s+=$3} END{printf "%.0f", s+0}')
  el=$(( $(date +%s)-PT0 )); eta='?'
  [ "$done" -gt 0 ] 2>/dev/null && eta=$(( el*(tot-done)/done/60 ))
  say "[$PHASE] $(ls "$W/done" | grep -c "^$( [ "$PHASE" = db ] && echo table || echo dir )\.")/$(wc -l < "$W/roster.$PHASE") items, $((done/1000000000))/$((tot/1000000000)) GB read, phase elapsed $((el/60)) min, ETA $eta min :: $1"
}
zipit() { paste -d "\n" "$1" <(tac "$1"); }  # one stream that still takes both ends: largest, smallest, next largest, ...
lane() { # $1 = big | small | zip
  local order; [ "$1" = big ] && order=cat || order=tac
  [ "$1" = zip ] && order=zipit
  while IFS=$'\t' read -r bytes kind name arg; do
    key=$(echo "$kind.$name" | tr '/ ' '__')
    [ -f "$W/done/$key" ] && continue
    mkdir "$W/claim/$key" 2>/dev/null || continue
    waitnet; do_item "$bytes" "$kind" "$name" "$arg"
  done < <($order "$W/roster.$PHASE")
}
run_phase() {
  PHASE=$1; PT0=$(date +%s); rm -rf "$W/claim"; mkdir -p "$W/claim"
  say "PHASE $PHASE start: $(wc -l < "$W/roster.$PHASE") items, $(awk '{s+=$1} END{printf "%.0f", s/1e9}' "$W/roster.$PHASE") GB to read, $LANES lanes"
  local pids=()
  if [ "$LANES" -eq 1 ]; then lane zip & pids+=($!); else for i in $(seq 1 "$LANES"); do if [ $((i%2)) -eq 1 ]; then lane big & else lane small & fi; pids+=($!); done; fi
  wait "${pids[@]}"
  local left; left=$(while IFS=$'\t' read -r b k n a; do [ -f "$W/done/$(echo "$k.$n" | tr '/ ' '__')" ] || echo "$n"; done < "$W/roster.$PHASE" | wc -l)
  say "PHASE $PHASE end: $left items not done"; [ "$left" -eq 0 ]
}

say "START dest=$DEST lanes=$LANES"; waitnet; V "mkdir -p $DEST/db $DEST/files $DEST/meta"

# --- small things first: roles, schema, sequences, the chat databases, facts
if [ ! -f "$W/done/meta" ]; then
  docker exec fc_postgres pg_dumpall -U fc_user --globals-only | zstd -q | send meta/globals.sql.zst meta.globals >/dev/null
  docker exec fc_postgres pg_dump -U fc_user -d "$DB" --section=pre-data | zstd -q | send meta/schema_pre_data.sql.zst meta.pre >/dev/null
  docker exec fc_postgres pg_dump -U fc_user -d "$DB" --section=post-data | zstd -q | send meta/schema_post_data.sql.zst meta.post >/dev/null
  PG "select format('select setval(%L, %s, true);', schemaname||'.'||sequencename, last_value) from pg_sequences where last_value is not null" | send meta/sequences.sql meta.seq >/dev/null
  for d in matrix matrix_auth; do docker exec fc_postgres pg_dump -U fc_user -d "$d" -Fc -Z zstd:3 | send "db_other/$d.dump" "meta.$d" >/dev/null; done
  { echo "made $(date -u +%FT%TZ) on $(hostname)"; echo "code $(git -C /srv/wos/app rev-parse HEAD)"; PG "select version()"; PG "select datname||' '||pg_size_pretty(pg_database_size(datname)) from pg_database where not datistemplate"; df -h /; } | send meta/FACTS.txt meta.facts >/dev/null
  touch "$W/done/meta"; say "meta done: roles, schema, sequences, chat databases, facts"
fi

# --- one database snapshot, held open for the whole db phase
if ls "$W/done" | grep -q '^phase_db$'; then say "db phase already complete"; else
  setsid bash -c '( echo "SET statement_timeout=0; SET idle_in_transaction_session_timeout=0; BEGIN ISOLATION LEVEL REPEATABLE READ, READ ONLY; SELECT pg_export_snapshot();"; sleep 600000 ) | docker exec -i fc_postgres psql -U fc_user -d fair_constitution -At' > "$W/hold.out" 2>&1 &
  HOLD=$!; for i in $(seq 1 30); do grep -qE '^[0-9A-F]+-[0-9A-F]+-[0-9]+$' "$W/hold.out" && break; sleep 1; done
  grep -E '^[0-9A-F]+-[0-9A-F]+-[0-9]+$' "$W/hold.out" | tail -1 > "$W/snapshot_id"
  [ -s "$W/snapshot_id" ] || { say "FATAL no snapshot id: $(cat "$W/hold.out")"; exit 2; }
  echo "$(date -u +%FT%TZ) $(cat "$W/snapshot_id")" >> "$W/snapshots_used"; say "snapshot $(cat "$W/snapshot_id")"
  roster_db > "$W/roster.db"
  run_phase db && touch "$W/done/phase_db"
  kill -- -$HOLD 2>/dev/null
fi

# --- files
if [ -f "$W/done/phase_files" ]; then say "files phase already complete"; else
  [ -s "$W/roster.files" ] || roster_files | sort -rn > "$W/roster.files"
  run_phase files && touch "$W/done/phase_files"
fi

# --- verify: every item present on the drive with the recorded size and checksum
if [ -f "$W/done/phase_db" ] && [ -f "$W/done/phase_files" ]; then
  say "VERIFY start (the archive host reads every file back and compares the checksum)"
  cat "$W"/done/table.* "$W"/done/dir.* | awk -F'\t' '{f=($1=="table")?"db/"$2".dump":"files/"$2".tar.zst"; print $6"  "f}' > "$W/SHA256SUMS"
  cat "$W/SHA256SUMS" | V "cat > $DEST/SHA256SUMS"
  { echo "# item kind, name, source bytes, stored bytes, seconds, sha256"; cat "$W"/done/table.* "$W"/done/dir.*; echo "# snapshots used"; cat "$W/snapshots_used"; } | V "cat > $DEST/MANIFEST.tsv"
  bad=$(V "cd $DEST && sha256sum -c --quiet SHA256SUMS 2>&1 | tail -20; ls db | wc -l; du -sh . | cut -f1")
  say "VERIFY result (empty lines above the counts mean every checksum matched): $bad"
  say "DONE tables=$(ls "$W/done" | grep -c '^table\.') of $(wc -l < "$W/roster.db"), file items=$(ls "$W/done" | grep -c '^dir\.') of $(wc -l < "$W/roster.files"), total elapsed $(( ($(date +%s)-T0)/60 )) min"
else
  say "NOT COMPLETE: run the script again to take the items that failed"
fi
