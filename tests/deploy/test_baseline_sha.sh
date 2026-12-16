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
}

run_load() { # B, extra env...; prints the exit code
  local b=$1; shift
  export STUB_LOG="$b/stub.log"; : > "$STUB_LOG"
  env B="$b" FRESH=1 PG_CONTAINER=test_pg APP_CONTAINER=test_app "$@" bash "$SCRIPT" > "$b/out.txt" 2>&1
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
[ -d "$B5/load" ] && ok "(5) the marks folder is under B" || bad "(5) no load folder under B"

echo
[ "$FAILS" = 0 ] && { echo "ALL PASSED"; exit 0; } || { echo "$FAILS FAILED"; exit 1; }
