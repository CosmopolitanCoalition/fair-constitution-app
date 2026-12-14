#!/usr/bin/env sh
#
# test_pg_host_settings.sh - the database settings follow the host (rubric row W-0671).
#
# Runs docker/postgres/derive-settings.sh as a pure function: inputs as
# arguments, settings on standard output. No container, no database, no network.
#
#   sh tests/deploy/test_pg_host_settings.sh     (exit 1 on any failed check)
#
# Checks:
#   D1 a spinning disk gets spinning values (random_page_cost 4.0, few reads in flight,
#      longer checkpoints, compressed WAL); a solid-state disk gets solid-state values.
#   D2 an unknown disk is treated as spinning.
#   M1 1 GB, 8 GB and 64 GB hosts give every memory value inside its clamp.
#   M2 a container limit below the host is the base; no limit means a share of the host.
#   M3 nothing measured: sized for 1 GB, still inside the floors.
#   O1 a pinned value wins; a pinned disk type wins.
#   O2 a pinned value with other characters is refused and the derived value is used.
#   C1 the core settings follow the cores, inside their clamps.
#   P1 the start script puts the derived values ahead of the compose arguments, and runs
#      any other command unchanged (a stub entrypoint records the arguments).
#
set -u

HERE=$(cd "$(dirname "$0")" && pwd)
REPO=$(cd "$HERE/../.." && pwd)
DERIVE="$REPO/docker/postgres/derive-settings.sh"
START="$REPO/docker/postgres/start.sh"
[ -f "$DERIVE" ] || { echo "FATAL: $DERIVE not found" >&2; exit 2; }

# Hermetic: a PG_* or CGA_PG_* value exported by the calling shell (an
# installed box, or a PHP process that loaded .env) would act as a pin.
for v in $(env | sed -n 's/^\(PG_[A-Za-z0-9_]*\)=.*/\1/p; s/^\(CGA_PG_[A-Za-z0-9_]*\)=.*/\1/p'); do
  unset "$v"
done

FAILS=0
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
ok() { echo "  ok: $1"; }

# derive ARGS... : the settings as "name=value" lines. A pin is exported in
# the calling subshell, because an assignment in front of a function call is
# not passed to its child processes by every POSIX shell.
derive() {
  sh "$DERIVE" "$@" | sed -n "s/^\([a-z_]*\) = '\([^']*\)'.*/\1=\2/p"
}
val() { printf '%s\n' "$1" | sed -n "s/^$2=//p"; }
num() { printf '%s\n' "$1" | sed 's/[^0-9].*$//'; }

expect() { # label actual wanted
  if [ "$2" = "$3" ]; then ok "$1 = $2"; else fail "$1: got '$2', want '$3'"; fi
}
within() { # label value lo hi
  if [ -n "$2" ] && [ "$2" -ge "$3" ] && [ "$2" -le "$4" ]; then ok "$1 $2 in $3..$4"; else fail "$1: '$2' not in $3..$4"; fi
}

echo "== D1 spinning and solid-state disks =="
H=$(derive --host-mb 8192 --limit-mb 0 --cores 4 --disk hdd)
S=$(derive --host-mb 8192 --limit-mb 0 --cores 4 --disk ssd)
expect "hdd random_page_cost" "$(val "$H" random_page_cost)" "4.0"
expect "hdd effective_io_concurrency" "$(val "$H" effective_io_concurrency)" "2"
expect "hdd checkpoint_timeout" "$(val "$H" checkpoint_timeout)" "15min"
expect "hdd wal_compression" "$(val "$H" wal_compression)" "on"
expect "ssd random_page_cost" "$(val "$S" random_page_cost)" "1.1"
expect "ssd effective_io_concurrency" "$(val "$S" effective_io_concurrency)" "200"
expect "ssd checkpoint_timeout" "$(val "$S" checkpoint_timeout)" "5min"
expect "ssd wal_compression" "$(val "$S" wal_compression)" "off"
hw=$(num "$(val "$H" max_wal_size)"); sw=$(num "$(val "$S" max_wal_size)")
if [ "$hw" -gt "$sw" ]; then ok "hdd max_wal_size $hw > ssd $sw"; else fail "hdd max_wal_size $hw not above ssd $sw"; fi
expect "memory does not depend on the disk" "$(val "$H" shared_buffers)" "$(val "$S" shared_buffers)"

echo "== D2 unknown disk =="
U=$(derive --host-mb 8192 --limit-mb 0 --cores 4 --disk unknown)
expect "unknown random_page_cost" "$(val "$U" random_page_cost)" "4.0"
expect "unknown effective_io_concurrency" "$(val "$U" effective_io_concurrency)" "2"
U2=$(derive --host-mb 8192 --cores 4)
expect "no --disk random_page_cost" "$(val "$U2" random_page_cost)" "4.0"
U3=$(derive --host-mb 8192 --cores 4 --disk nvme-or-garbage)
expect "unrecognised disk random_page_cost" "$(val "$U3" random_page_cost)" "4.0"

echo "== M1 1 GB, 8 GB and 64 GB hosts =="
for host in 1024 8192 65536; do
  for limit in 0 $((host * 40 / 100)); do
    for disk in hdd ssd; do
      R=$(derive --host-mb "$host" --limit-mb "$limit" --cores 4 --disk "$disk")
      tag="host $host limit $limit $disk"
      within "$tag shared_buffers"       "$(num "$(val "$R" shared_buffers)")"       32 512
      within "$tag effective_cache_size" "$(num "$(val "$R" effective_cache_size)")" 128 210000
      within "$tag work_mem"             "$(num "$(val "$R" work_mem)")"             4 64
      within "$tag maintenance_work_mem" "$(num "$(val "$R" maintenance_work_mem)")" 32 4096
      within "$tag wal_buffers"          "$(num "$(val "$R" wal_buffers)")"          4 128
      within "$tag max_connections"      "$(num "$(val "$R" max_connections)")"      100 800
      within "$tag max_wal_size"         "$(num "$(val "$R" max_wal_size)")"         512 65536
      within "$tag min_wal_size"         "$(num "$(val "$R" min_wal_size)")"         256 8192
      mx=$(num "$(val "$R" max_wal_size)"); mn=$(num "$(val "$R" min_wal_size)")
      if [ "$mn" -lt "$mx" ]; then ok "$tag min_wal_size below max_wal_size"; else fail "$tag min_wal_size $mn not below max_wal_size $mx"; fi
      sb=$(num "$(val "$R" shared_buffers)"); base=$host; [ "$limit" -gt 0 ] && base=$limit
      if [ $((sb * 4)) -le "$base" ]; then ok "$tag shared_buffers at most a quarter of $base"; else fail "$tag shared_buffers $sb above a quarter of $base"; fi
    done
  done
done
P=$(derive --host-mb 1024 --limit-mb 0 --cores 4 --disk hdd)
expect "1 GB host shared_buffers" "$(val "$P" shared_buffers)" "56MB"
B=$(derive --host-mb 65536 --limit-mb 0 --cores 4 --disk hdd)
expect "64 GB host shared_buffers (headroom ceiling)" "$(val "$B" shared_buffers)" "512MB"

echo "== M2 container limit or host share =="
L=$(derive --host-mb 7800 --limit-mb 1843 --cores 4 --disk hdd)
expect "limit 1843 shared_buffers" "$(val "$L" shared_buffers)" "204MB"
expect "limit 1843 effective_cache_size" "$(val "$L" effective_cache_size)" "1474MB"
N=$(derive --host-mb 8192 --limit-mb 0 --cores 4 --disk hdd)
expect "no limit, 8 GB shared_buffers (half of host / 9)" "$(val "$N" shared_buffers)" "455MB"
expect "no limit, 8 GB effective_cache_size (75% of host)" "$(val "$N" effective_cache_size)" "6144MB"
G=$(derive --host-mb 4096 --limit-mb 9999 --cores 4 --disk hdd)
expect "limit above host ignored" "$(val "$G" shared_buffers)" "227MB"

echo "== M3 nothing measured =="
Z=$(derive --cores 0)
expect "unknown memory sized for 1 GB" "$(val "$Z" shared_buffers)" "56MB"
expect "unknown cores counted as 1" "$(val "$Z" autovacuum_vacuum_cost_limit)" "200"

echo "== O1 pinned values win =="
O=$(export PG_SHARED_BUFFERS=300MB PG_RANDOM_PAGE_COST=2.5; derive --host-mb 8192 --cores 4 --disk hdd)
expect "pinned shared_buffers" "$(val "$O" shared_buffers)" "300MB"
expect "pinned random_page_cost" "$(val "$O" random_page_cost)" "2.5"
expect "unpinned value still derived" "$(val "$O" work_mem)" "56MB"
OD=$(export PG_DISK_TYPE=ssd; derive --host-mb 8192 --cores 4 --disk hdd)
expect "pinned disk type ssd" "$(val "$OD" random_page_cost)" "1.1"
OE=$(export PG_MAX_CONNECTIONS=; derive --host-mb 8192 --cores 4 --disk hdd)
expect "an empty pin is no pin" "$(val "$OE" max_connections)" "178"

echo "== O2 a pinned value with other characters is refused =="
X=$(export PG_WORK_MEM="8MB' shared_buffers='9GB"; derive --host-mb 8192 --cores 4 --disk hdd)
expect "refused pin falls back to derived work_mem" "$(val "$X" work_mem)" "56MB"
expect "refused pin adds no setting" "$(printf '%s\n' "$X" | grep -c '^shared_buffers=')" "1"
if sh "$DERIVE" --host-mb 8192 --cores 4 --disk hdd 2>/dev/null | grep -q "^# .*refused"; then
  fail "a refusal note appears without a bad pin"
else
  ok "no refusal note without a bad pin"
fi
if PG_WORK_MEM='x y' sh "$DERIVE" --host-mb 8192 --cores 4 --disk hdd | grep -q "^# work_mem: pinned value in PG_WORK_MEM refused"; then
  ok "refusal is recorded in the output"
else
  fail "refusal not recorded in the output"
fi

echo "== C1 cores =="
for c in 1 4 16 128; do
  R=$(derive --host-mb 8192 --cores "$c" --disk hdd)
  within "cores $c max_worker_processes" "$(val "$R" max_worker_processes)" 8 64
  within "cores $c max_parallel_workers" "$(val "$R" max_parallel_workers)" 2 32
  within "cores $c per_gather" "$(val "$R" max_parallel_workers_per_gather)" 1 4
  within "cores $c parallel_maintenance" "$(val "$R" max_parallel_maintenance_workers)" 1 8
  within "cores $c autovacuum cost" "$(val "$R" autovacuum_vacuum_cost_limit)" 200 2000
  w=$(val "$R" max_worker_processes); p=$(val "$R" max_parallel_workers)
  if [ "$p" -le "$w" ]; then ok "cores $c parallel workers within worker processes"; else fail "cores $c parallel $p above workers $w"; fi
done
R=$(derive --host-mb 8192 --cores 16 --disk hdd)
expect "16 cores max_worker_processes" "$(val "$R" max_worker_processes)" "16"
expect "16 cores max_parallel_workers" "$(val "$R" max_parallel_workers)" "8"

echo "== P1 start script argument order =="
TMP=$(mktemp -d 2>/dev/null || echo "${TMPDIR:-/tmp}/pgset.$$")
mkdir -p "$TMP/bin"
cat > "$TMP/bin/docker-entrypoint.sh" <<'EOF'
#!/bin/sh
for a in "$@"; do printf '%s\n' "$a"; done > "$ARGS_OUT"
EOF
chmod +x "$TMP/bin/docker-entrypoint.sh"
ARGS_OUT="$TMP/args" PATH="$TMP/bin:$PATH" CGA_PG_SETTINGS_FILE="$TMP/record.conf" PG_RANDOM_PAGE_COST=3.0 \
  sh "$START" postgres -c statement_timeout=0 >/dev/null 2>&1
if [ -f "$TMP/args" ]; then
  expect "first argument" "$(sed -n 1p "$TMP/args")" "postgres"
  expect "compose argument last" "$(tail -n 1 "$TMP/args")" "statement_timeout=0"
  expect "derived pinned value passed" "$(grep -c '^random_page_cost=3.0$' "$TMP/args")" "1"
  expect "derived shared_buffers passed" "$(grep -c '^shared_buffers=' "$TMP/args")" "1"
  if [ -s "$TMP/record.conf" ]; then ok "record file written"; else fail "record file missing"; fi
else
  fail "start script did not call the entrypoint"
fi
rm -f "$TMP/args"
ARGS_OUT="$TMP/args" PATH="$TMP/bin:$PATH" CGA_PG_SETTINGS_FILE="$TMP/record.conf" \
  sh "$START" bash -c "true" >/dev/null 2>&1
expect "other command runs unchanged" "$(tr '\n' ' ' < "$TMP/args")" "bash -c true "
rm -rf "$TMP"

echo ""
if [ "$FAILS" -eq 0 ]; then
  echo "ALL DATABASE HOST SETTINGS CHECKS PASSED"
  exit 0
fi
echo "$FAILS CHECK(S) FAILED"
exit 1
