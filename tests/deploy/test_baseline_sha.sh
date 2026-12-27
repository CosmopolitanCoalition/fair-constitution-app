#!/usr/bin/env bash
#
# test_baseline_sha.sh - load_baseline.sh checks every file against the sha256 of the manifest
# before it loads anything (W-0794, lane mapserve).
#
# Runs the REAL scripts/baseline/load_baseline.sh in a temp folder. docker and zstd are stubs on
# PATH that log each call and print 0. No Docker, no database and no file outside the temp folder
# is touched.
#
#   (1) unchanged files   CHECK_ONLY=1 passes the check, exit 0, and docker is never called
#   (2) a changed file    the load is refused with exit 5, the file is named, nothing is loaded
#   (3) a missing file    the load is refused with exit 5, the file is named
#   (4) a loaded table    a file of a table already marked .loaded is not checked again
#   (5) the folders       B, OUT, PG_CONTAINER and APP_CONTAINER come from the environment
#   (6) a hostile spec    a table or column list that is not a plain name refuses the load
#                         (exit 2) before docker is called
#   (7) a hostile manifest a table name that is not a plain name refuses the load (exit 2)
#   (10) a power cut      a table whose rows were saved and whose mark was lost gets its mark back
#   (11) the schema mark  load/migrated is put on the disk when it is written; a cut that lost it after the
#                         first table does not stop the next fresh run; a box with its own rows is refused
#   (9) the folder        a folder of the web account is given to this account by the app container,
#                         and only a folder under storage/app of this code
#   (8) a foreign spec    a fresh load refuses a spec that differs from the repository's
#   (9) no write access   a marks folder the account cannot write in refuses the load (exit 2)
#
# Run from the repo:  bash tests/deploy/test_baseline_sha.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
SCRIPT="$REPO/scripts/baseline/load_baseline.sh"
[[ -f "$SCRIPT" ]] || { echo "FATAL: load_baseline.sh not found at $SCRIPT" >&2; exit 2; }

FAILS=0
ok() { echo "ok   $*"; }
bad() { echo "FAIL $*"; FAILS=$((FAILS + 1)); }

T=$(mktemp -d 2>/dev/null || mktemp -d -t mps)
trap 'rm -rf "$T"' EXIT
mkdir -p "$T/bin"
cat > "$T/bin/docker" <<'EOF'
#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
cat > /dev/null 2>&1 || true
echo 0
EOF
cat > "$T/bin/zstd" <<'EOF'
#!/usr/bin/env bash
echo "zstd $*" >> "$STUB_LOG"
seq 1 "${STUB_ROWS:-1}"
EOF
chmod +x "$T/bin/docker" "$T/bin/zstd"
export PATH="$T/bin:$PATH"

sha() { sha256sum "$1" | cut -d' ' -f1; }

# A small fake baseline: two tables, two files, a manifest with header lines.
make_baseline() {
  local b=$1
  rm -rf "$b"; mkdir -p "$b/out"
  printf 'rows of one\n' > "$b/out/01_jurisdictions.copy.zst"
  printf 'rows of two\n' > "$b/out/02_legislatures.copy.zst"
  printf '01\tjurisdictions\t"id"\tSELECT 1\n02\tlegislatures\t"id"\tSELECT 1\n' > "$b/out/baseline_spec.tsv"
  {
    echo "# map baseline, made 2026-12-15T00:00:00Z, source code 0123456789abcdef0123456789abcdef01234567, snapshot 00000003-0000001B-1"
    echo "# order, table, rows, stored bytes, sha256"
    printf '01\tjurisdictions\t1\t%s\t%s\n' "$(wc -c < "$b/out/01_jurisdictions.copy.zst" | tr -d ' ')" "$(sha "$b/out/01_jurisdictions.copy.zst")"
    printf '02\tlegislatures\t1\t%s\t%s\n' "$(wc -c < "$b/out/02_legislatures.copy.zst" | tr -d ' ')" "$(sha "$b/out/02_legislatures.copy.zst")"
  } > "$b/out/MANIFEST.tsv"
  cp "$b/out/baseline_spec.tsv" "$b/ref_spec.tsv"
}

run_load() { # B, extra env...; prints the exit code
  local b=$1; shift
  export STUB_LOG="$b/stub.log"; : > "$STUB_LOG"
  env B="$b" FRESH=1 REF_SPEC="$b/ref_spec.tsv" PG_CONTAINER=test_pg APP_CONTAINER=test_app "$@" bash "$SCRIPT" > "$b/out.txt" 2>&1
  echo $?
}

# (1) unchanged files pass; CHECK_ONLY stops before any docker call.
B1="$T/one"; make_baseline "$B1"
rc=$(run_load "$B1" CHECK_ONLY=1)
[ "$rc" = 0 ] && ok "(1) unchanged files pass the check" || bad "(1) exit $rc, want 0: $(cat "$B1/out.txt")"
grep -q "CHECKSUMS ok" "$B1/load.log" && ok "(1) the log says the checksums are ok" || bad "(1) no 'CHECKSUMS ok' line"
[ ! -s "$B1/stub.log" ] && ok "(1) docker was never called" || bad "(1) docker was called: $(cat "$B1/stub.log")"

# (2) a changed file is refused and named; nothing is loaded.
B2="$T/two"; make_baseline "$B2"
printf 'rows of TWO\n' > "$B2/out/02_legislatures.copy.zst"
rc=$(run_load "$B2")
[ "$rc" = 5 ] && ok "(2) a changed file refuses the load (exit 5)" || bad "(2) exit $rc, want 5: $(cat "$B2/out.txt")"
grep -q "sha256 mismatch: 02_legislatures.copy.zst" "$B2/load.log" && ok "(2) the changed file is named" || bad "(2) the file is not named: $(cat "$B2/load.log")"
if grep -q "COPY\|zstd" "$B2/stub.log"; then bad "(2) something was loaded: $(cat "$B2/stub.log")"; else ok "(2) nothing was loaded"; fi
ls "$B2/load"/*.loaded >/dev/null 2>&1 && bad "(2) a table was marked loaded" || ok "(2) no table is marked loaded"

# (3) a missing file is refused and named.
B3="$T/three"; make_baseline "$B3"
rm -f "$B3/out/01_jurisdictions.copy.zst"
rc=$(run_load "$B3")
[ "$rc" = 5 ] && ok "(3) a missing file refuses the load (exit 5)" || bad "(3) exit $rc, want 5"
grep -q "file missing: 01_jurisdictions.copy.zst" "$B3/load.log" && ok "(3) the missing file is named" || bad "(3) the file is not named"

# (4) a table already loaded is not checked again (a resumed load).
B4="$T/four"; make_baseline "$B4"
mkdir -p "$B4/load"; touch "$B4/load/legislatures.loaded"
printf 'changed after the load\n' > "$B4/out/02_legislatures.copy.zst"
rc=$(run_load "$B4" CHECK_ONLY=1)
[ "$rc" = 0 ] && ok "(4) a loaded table is not checked again" || bad "(4) exit $rc, want 0: $(cat "$B4/load.log")"

# (5) the container names reach the docker calls (run past the check with the stubs).
B5="$T/five"; make_baseline "$B5"
rc=$(run_load "$B5")
grep -q "test_pg" "$B5/stub.log" && ok "(5) PG_CONTAINER reaches docker" || bad "(5) PG_CONTAINER not used: $(head -3 "$B5/stub.log")"
grep -q "fc_postgres" "$B5/stub.log" && bad "(5) the fixed name fc_postgres was used" || ok "(5) the fixed name is not used"
off=$(grep -n "alter system set autovacuum=off" "$B5/stub.log" | head -1 | cut -d: -f1); back=$(grep -n "alter system reset autovacuum" "$B5/stub.log" | tail -1 | cut -d: -f1)
[ -n "$off" ] && [ "${back:-0}" -gt "$off" ] && ok "(5) table cleaning is held for the load and put back after it" || bad "(5) autovacuum off at line ${off:-none}, back at ${back:-none}"
[ -d "$B5/load" ] && ok "(5) the marks folder is under B" || bad "(5) no load folder under B"

# (6) a spec line that is not plain names is refused before any docker call.
B6="$T/six"; make_baseline "$B6"
printf '01\tusers\t"id") FROM PROGRAM \x27touch /tmp/x\x27; --\tSELECT 1\n02\tlegislatures\t"id"\tSELECT 1\n' > "$B6/out/baseline_spec.tsv"
cp "$B6/out/baseline_spec.tsv" "$B6/ref_spec.tsv"
rc=$(run_load "$B6")
[ "$rc" = 2 ] && ok "(6) a column list with SQL refuses the load (exit 2)" || bad "(6) exit $rc, want 2: $(cat "$B6/out.txt")"
[ ! -s "$B6/stub.log" ] && ok "(6) docker was never called" || bad "(6) docker was called: $(cat "$B6/stub.log")"
B6b="$T/sixb"; make_baseline "$B6b"
printf '01\tjurisdictions"; drop table x; --\t"id"\tSELECT 1\n' > "$B6b/out/baseline_spec.tsv"
cp "$B6b/out/baseline_spec.tsv" "$B6b/ref_spec.tsv"
rc=$(run_load "$B6b")
[ "$rc" = 2 ] && ok "(6) a table name with SQL refuses the load (exit 2)" || bad "(6) exit $rc, want 2"
[ ! -s "$B6b/stub.log" ] && ok "(6) docker was never called for the table name" || bad "(6) docker was called: $(cat "$B6b/stub.log")"

# (7) a manifest line with a table name that is not a plain name is refused.
B7="$T/seven"; make_baseline "$B7"
printf '03\t../../x\t1\t1\t%s\n' "$(printf '0%.0s' $(seq 64))" >> "$B7/out/MANIFEST.tsv"
rc=$(run_load "$B7" CHECK_ONLY=1)
[ "$rc" = 2 ] && ok "(7) a hostile manifest line refuses the load (exit 2)" || bad "(7) exit $rc, want 2: $(cat "$B7/out.txt")"

# (8) a fresh load refuses a spec that differs from the repository's spec.
B8="$T/eight"; make_baseline "$B8"
printf '01\tjurisdictions\t"id"\tSELECT 1\n02\tusers\t"id"\tSELECT 1\n' > "$B8/out/baseline_spec.tsv"
rc=$(run_load "$B8")
[ "$rc" = 2 ] && ok "(8) a spec that differs from the repository's refuses a fresh load (exit 2)" || bad "(8) exit $rc, want 2: $(cat "$B8/out.txt")"
[ ! -s "$B8/stub.log" ] && ok "(8) docker was never called" || bad "(8) docker was called: $(cat "$B8/stub.log")"
B8b="$T/eightb"; make_baseline "$B8b"
rc=$(B="$B8b" STUB_LOG="$B8b/stub.log" FRESH=1 PG_CONTAINER=test_pg APP_CONTAINER=test_app CHECK_ONLY=1 bash "$SCRIPT" > "$B8b/out.txt" 2>&1; echo $?)
[ "$rc" = 2 ] && ok "(8) by default the spec is compared with scripts/baseline/baseline_spec.tsv" || bad "(8) default reference: exit $rc, want 2"

# (9) a marks folder this account cannot write in refuses the load, says so and loads nothing.
# Root writes everywhere, and Git Bash on Windows does not hold the mode: there the case is skipped.
B9="$T/nine"; make_baseline "$B9"; mkdir -p "$B9/load"; chmod 555 "$B9/load"
if ( : > "$B9/load/probe" ) 2>/dev/null; then echo "skip (9) this account can write in a folder of mode 555"; else
  rc=$(run_load "$B9")
  { [ "$rc" = 2 ] || [ "$rc" = 6 ]; } && ok "(9) a folder with no write access refuses the load (exit 2 or 6)" || bad "(9) exit $rc, want 2 or 6: $(cat "$B9/out.txt")"
  grep -q "cannot write in $B9" "$B9/out.txt" && ok "(9) the folder is named" || bad "(9) the folder is not named: $(cat "$B9/out.txt")"
  [ ! -s "$B9/stub.log" ] && ok "(9) docker was never called" || bad "(9) docker was called: $(cat "$B9/stub.log")"
fi
chmod 755 "$B9/load"

# (9b) the folder belongs to the web account of the app: the app container gives it to this account
C="$T/code"; mkdir -p "$C/scripts/baseline" "$C/storage/app" "$T/bin9"
cp "$SCRIPT" "$REPO/scripts/baseline/baseline_spec.tsv" "$C/scripts/baseline/"
make_baseline "$C/storage/app/baseline"; : > "$C/storage/app/baseline/load"
cat > "$T/bin9/docker" <<'EOF'
#!/usr/bin/env bash
echo "docker $*" >> "$STUB_LOG"
[ "${STUB_REFUSE:-0}" = 1 ] || { rm -f "$STUB_DIR/load"; mkdir -p "$STUB_DIR/load"; }
EOF
chmod +x "$T/bin9/docker"; export STUB_LOG="$T/log9"; : > "$STUB_LOG"
own() { PATH="$T/bin9:$PATH" STUB_DIR="$C/storage/app/baseline" B="$1" CHECK_ONLY=1 env "${@:2}" bash "$C/scripts/baseline/load_baseline.sh" > "$T/out9" 2>&1; }
own "$C/storage/app/baseline" STUB_REFUSE=1; [ $? = 6 ] && grep -q "FATAL the account" "$T/out9" && ok "a folder this account cannot write stops the load and says so" || bad "a folder that cannot be written is not reported"
own "$C/storage/app/baseline" STUB_REFUSE=0; [ $? = 0 ] && ok "the load goes on when the app container gave the folder" || bad "the load does not go on: $(tail -2 "$T/out9")"
grep -q "docker exec -u 0 fc_app sh -c .*" "$STUB_LOG" && grep -q "_ /var/www/html/storage/app/baseline $(id -u)" "$STUB_LOG" && ok "the app container is asked for the baseline folder only" || bad "the app container is not asked for the folder"
make_baseline "$T/other"; : > "$T/other/load"; : > "$STUB_LOG"
own "$T/other"; [ $? = 6 ] && [ ! -s "$STUB_LOG" ] && ok "a folder outside storage/app is never given away" || bad "a folder outside storage/app was asked for"

# (10) a power cut after the rows of a table were saved and before its mark: the next run sees the rows
# and goes on. The stub database keeps one row count for each table and refuses rows it holds already.
C="$T/cut"; make_baseline "$C"; mkdir -p "$C/load" "$T/bin10" "$T/db"; touch "$C/load/migrated"
cat > "$T/bin10/docker" <<'EOF'
#!/usr/bin/env bash
q="${*: -1}"; echo "docker $*" >> "$STUB_LOG"
t=$(printf '%s' "$q" | sed -n 's/.*public\."\([a-z_]*\)".*/\1/p')
case "$q" in
  "COPY "*) n=$(wc -l); case "$*" in *" -1 "*"update baseline_load.progress"*) ;; *) exit 1 ;; esac
    if [ -s "$STUB_DB/$t" ] && [ ! -s "$STUB_DB/$t.done" ]; then exit 1; fi
    [ "$t.$(cat "$STUB_DB/$t.done" 2>/dev/null)" != "${STUB_CUT:-none}" ] || exit 1
    echo $(( $(cat "$STUB_DB/$t" 2>/dev/null || echo 0) + n )) > "$STUB_DB/$t"; echo $(( $(cat "$STUB_DB/$t.done" 2>/dev/null || echo 0) + n )) > "$STUB_DB/$t.done" ;;
  *"rows_done from baseline_load.progress"*) cat "$STUB_DB/$(printf '%s' "$q" | sed "s/.*tbl='\([a-z_]*\)'.*/\1/").done" 2>/dev/null || echo 0 ;;
  "select count(*) from public."*) cat "$STUB_DB/$t" 2>/dev/null || echo 0 ;;
  *conrelid*|*indexdef*|*indexname*) ;;
  *) echo 0 ;;
esac
EOF
chmod +x "$T/bin10/docker"; export STUB_LOG="$T/log10" STUB_DB="$T/db"; : > "$STUB_LOG"
STUB_ROWS=$(awk -F'\t' '$2 == "jurisdictions" { print $3 }' "$C/out/MANIFEST.tsv"); export STUB_ROWS
awk -F'\t' -v OFS='\t' -v n="$STUB_ROWS" '$2 == "legislatures" { $3 = n } { print }' "$C/out/MANIFEST.tsv" > "$T/m" && mv "$T/m" "$C/out/MANIFEST.tsv"
cutrun() { PATH="$T/bin10:$PATH" B="$C" bash "$SCRIPT" > "$T/out10" 2>&1; }
echo 0 > "$C/load/jurisdictions.before"; echo "$STUB_ROWS" > "$STUB_DB/jurisdictions"
cutrun; rc=$?
[ "$rc" = 0 ] && ok "(10) the load goes on to its end after the cut" || bad "(10) exit $rc, want 0: $(tail -4 "$T/out10")"
grep -q "jurisdictions holds its $STUB_ROWS rows from the run before the stop" "$T/out10" && [ -f "$C/load/jurisdictions.loaded" ] && ok "(10) a table with all its rows gets its mark back" || bad "(10) the mark is not put back"
[ "$(grep -c 'COPY public' "$STUB_LOG")" = 1 ] && ok "(10) only the table that was not loaded is loaded" || bad "(10) $(grep -c 'COPY public' "$STUB_LOG") tables were loaded, want 1"
cutrun; [ "$(wc -l < "$C/load/counts.tsv" | tr -d ' ')" = 2 ] && ok "(10) a second run lists each row count once" || bad "(10) the list of row counts grows"
grep -qE "synchronous_commit=off|full_page_writes=off" "$SCRIPT" && bad "(10) the load switches off a protection against a power cut" || ok "(10) the load keeps the protections against a power cut"

# (11) the mark of the schema step (load/migrated). It goes to the disk when it is written, before any
# row is loaded. A power cut that lost it after the first table was loaded does not stop the next fresh
# run: the row count kept before the first COPY puts it back. A box with rows of its own and no kept
# count is still refused.
printf '#!/usr/bin/env bash\necho "sync $*" >> "$STUB_LOG"\n' > "$T/bin10/sync"
chmod +x "$T/bin10/sync"
fresh_case() { # NAME: a fresh baseline whose tables hold 50 rows each in the manifest
  D="$T/$1"; make_baseline "$D"; mkdir -p "$D/load"; rm -rf "$T/db"; mkdir -p "$T/db"
  awk -F'\t' -v OFS='\t' '$2 == "jurisdictions" || $2 == "legislatures" { $3 = 50 } { print }' "$D/out/MANIFEST.tsv" > "$T/m" && mv "$T/m" "$D/out/MANIFEST.tsv"
  export STUB_ROWS=50; : > "$STUB_LOG"
}
freshrun() { PATH="$T/bin10:$PATH" B="$D" FRESH=1 REF_SPEC="$D/ref_spec.tsv" bash "$SCRIPT" > "$T/out11" 2>&1; }
fresh_case eleven_a
freshrun; rc=$?
[ "$rc" = 0 ] && ok "(11) a fresh load on an empty database ends with 0" || bad "(11) exit $rc, want 0: $(tail -4 "$T/out11")"
mark_at=$(grep -n -F "sync $D/load/migrated $D/load" "$STUB_LOG" | head -1 | cut -d: -f1)
copy_at=$(grep -n 'COPY public' "$STUB_LOG" | head -1 | cut -d: -f1)
[ -n "$mark_at" ] && [ -n "$copy_at" ] && [ "$mark_at" -lt "$copy_at" ] && ok "(11) the mark of the schema step is put on the disk before the first table is loaded" || bad "(11) no sync of load/migrated before the first COPY (sync line '$mark_at', first COPY line '$copy_at')"
fresh_case eleven_b
echo 0 > "$D/load/jurisdictions.before"; echo 50 > "$T/db/jurisdictions"
freshrun; rc=$?
[ "$rc" = 0 ] && ok "(11) the mark was lost after the first table was loaded: the fresh load goes on to its end" || bad "(11) exit $rc, want 0: $(tail -4 "$T/out11")"
grep -q "fresh load refused" "$T/out11" && bad "(11) the load was refused after the cut" || ok "(11) the load is not refused after the cut"
grep -q "the mark is put back" "$T/out11" && [ -f "$D/load/migrated" ] && ok "(11) the mark of the schema step is put back and said" || bad "(11) the mark of the schema step is not put back"
grep -q -F "sync $D/load/migrated $D/load" "$STUB_LOG" && ok "(11) the mark that is put back goes to the disk too" || bad "(11) the mark that is put back is not synced"
[ "$(grep -c 'COPY public' "$STUB_LOG")" = 1 ] && [ -f "$D/load/jurisdictions.loaded" ] && ok "(11) the table that was loaded before the cut is not loaded again" || bad "(11) $(grep -c 'COPY public' "$STUB_LOG") tables were loaded, want 1"
grep -q "MIGRATE start" "$T/out11" && bad "(11) the schema step ran again" || ok "(11) the schema step does not run again"
fresh_case eleven_c
echo 50 > "$T/db/jurisdictions"
freshrun; rc=$?
[ "$rc" = 2 ] && grep -q "fresh load refused: jurisdictions holds 50 rows" "$T/out11" && ok "(11) a box with rows of its own and no kept count is still refused (exit 2)" || bad "(11) exit $rc, want 2: $(tail -3 "$T/out11")"
[ "$(grep -c 'COPY public' "$STUB_LOG")" = 0 ] && [ ! -f "$D/load/migrated" ] && ok "(11) nothing is loaded and no mark is written" || bad "(11) rows were loaded into a box with its own data"

# (12) a person sets up the box while the base loads: the rows they make stay on top of the rows of the
# manifest and are no fault. Rows that are missing still are.
fresh_case twelve
freshrun; echo 52 > "$T/db/legislatures"
freshrun; rc=$?
[ "$rc" = 0 ] && ok "(12) rows a person made during the load are no fault" || bad "(12) exit $rc, want 0: $(tail -4 "$T/out11")"
echo 49 > "$T/db/legislatures"
freshrun; rc=$?
[ "$rc" = 4 ] && grep -q "COUNT MISMATCH legislatures manifest=50 loaded=49" "$T/out11" && ok "(12) a missing row still stops the load (exit 4)" || bad "(12) exit $rc, want 4: $(tail -4 "$T/out11")"

# (13) a table goes in as parts, each part one transaction with its count. A stop costs one part, and the next
# run goes on behind the last one. The two indexes nearly every page needs stay during the load.
fresh_case thirteen; export STUB_ROWS=1200
awk -F'\t' -v OFS='\t' '$2 == "jurisdictions" || $2 == "legislatures" { $3 = 1200; $4 = 999999999999 } { print }' "$D/out/MANIFEST.tsv" > "$T/m" && mv "$T/m" "$D/out/MANIFEST.tsv"
STUB_CUT=legislatures.500 freshrun; rc=$?
[ "$rc" = 4 ] && [ "$(cat "$T/db/legislatures")" = 500 ] && [ ! -f "$D/load/legislatures.loaded" ] && grep -q "FAIL load legislatures rc=1 after 500 of 1200 rows" "$T/out11" && ok "(13) a stop keeps the parts before it and gives no mark" || bad "(13) exit $rc, $(cat "$T/db/legislatures") rows: $(tail -4 "$T/out11")"
: > "$STUB_LOG"; freshrun; rc=$?
[ "$rc" = 0 ] && [ "$(cat "$T/db/legislatures")" = 1200 ] && [ "$(grep -c 'COPY public' "$STUB_LOG")" = 2 ] && ok "(13) the next run loads only the two parts that are left" || bad "(13) exit $rc, $(cat "$T/db/legislatures") rows, $(grep -c 'COPY public' "$STUB_LOG") parts"
grep -q "drop index.*not in ('jurisdictions_parent_id_index','jurisdictions_adm_level_index')" "$STUB_LOG" && ok "(13) the two indexes the pages need are not dropped" || bad "(13) the kept indexes are not left out"

echo
[ "$FAILS" = 0 ] && { echo "ALL PASSED"; exit 0; } || { echo "$FAILS FAILED"; exit 1; }
