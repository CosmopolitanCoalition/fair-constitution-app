#!/bin/sh
# derive-settings.sh - the arithmetic of the database settings (rubric row W-0671).
#
# A pure function: the inputs come as arguments, the settings go to standard
# output. It reads no file and makes no network call, so a test can run it with
# no container. docker/postgres/start.sh measures the host and calls it.
#
#   sh derive-settings.sh --host-mb 7800 --limit-mb 1843 --cores 4 --disk hdd
#
#   --host-mb   memory of the host in MB (0 when unknown)
#   --limit-mb  memory limit of the database container in MB (0 = no limit)
#   --cores     cores the container may use
#   --disk      hdd, ssd or unknown (the disk behind the data directory)
#
# Output: one line per setting, in postgresql.conf form, with the input it was
# derived from as a trailing comment:
#
#   random_page_cost = '4.0'   # disk hdd (spinning)
#
# Every value is a clamped fraction of the measured input. The floors still
# start on a Raspberry Pi with 1 GB. Every value can be pinned by an
# environment variable (the names are in the table at the end); a pinned value
# wins over the derived one. An unknown disk is treated as a spinning disk: a
# spinning-disk plan on a solid-state disk is slower, the other way round it
# reads at random and stalls.

set -u

host_mb=0; limit_mb=0; cores=0; disk=unknown
while [ $# -gt 0 ]; do
  case "$1" in
    --host-mb)  host_mb=${2:-0};  shift 2 ;;
    --limit-mb) limit_mb=${2:-0}; shift 2 ;;
    --cores)    cores=${2:-0};    shift 2 ;;
    --disk)     disk=${2:-unknown}; shift 2 ;;
    *) echo "derive-settings.sh: unknown argument $1" >&2; exit 2 ;;
  esac
done

# A number that is not a whole number counts as unknown (0).
whole() { case "$1" in ''|*[!0-9]*) echo 0 ;; *) echo "$1" ;; esac; }
host_mb=$(whole "$host_mb"); limit_mb=$(whole "$limit_mb"); cores=$(whole "$cores")

clamp() { _v=$1; [ "$_v" -lt "$2" ] && _v=$2; [ "$_v" -gt "$3" ] && _v=$3; echo "$_v"; }

# --- Inputs -----------------------------------------------------------------

mem_note=""
if [ "$host_mb" -le 0 ] && [ "$limit_mb" -le 0 ]; then
  # Nothing measured: size for the smallest supported host.
  host_mb=1024
  mem_note=" (memory unknown, sized for 1 GB)"
fi

# The share of an unlimited host the database plans for. The app, the queue
# and the page cache use the rest.
share=$(whole "${CGA_PG_HOST_SHARE_PCT:-50}")
[ "$share" -ge 10 ] && [ "$share" -le 90 ] || share=50

if [ "$limit_mb" -gt 0 ] && { [ "$host_mb" -le 0 ] || [ "$limit_mb" -lt "$host_mb" ]; }; then
  base=$limit_mb
  cache_pool=$(( limit_mb * 80 / 100 ))
  base_src="container limit ${limit_mb} MB${mem_note}"
  cache_src="80% of container limit ${limit_mb} MB"
else
  base=$(( host_mb * share / 100 ))
  cache_pool=$(( host_mb * 75 / 100 ))
  base_src="${share}% of host ${host_mb} MB, no container limit${mem_note}"
  cache_src="75% of host ${host_mb} MB"
fi

[ "$cores" -gt 0 ] || cores=1

pinned_disk=${PG_DISK_TYPE:-}
case "$pinned_disk" in
  hdd|ssd) disk=$pinned_disk; disk_src="disk $disk (pinned by PG_DISK_TYPE)" ;;
  *)
    case "$disk" in
      ssd) disk_src="disk ssd (solid-state)" ;;
      hdd) disk_src="disk hdd (spinning)" ;;
      *)   disk=hdd; disk_src="disk unknown, treated as spinning" ;;
    esac ;;
esac

# --- Output -----------------------------------------------------------------

# emit NAME ENV_VAR VALUE SOURCE
# A pinned value is used only when it holds plain characters, so a value can
# never break the settings line or add a second setting.
emit() {
  eval "_pin=\${$2:-}"
  if [ -n "$_pin" ]; then
    case "$_pin" in
      *[!A-Za-z0-9._]*) echo "# $1: pinned value in $2 refused (only letters, digits, dot and underscore); derived value used" ;;
      *) printf "%s = '%s'   # pinned by %s\n" "$1" "$_pin" "$2"; return 0 ;;
    esac
  fi
  printf "%s = '%s'   # %s\n" "$1" "$3" "$4"
}

echo "# Database settings derived from this host (docker/postgres/derive-settings.sh, W-0671)."
echo "# Inputs: host ${host_mb} MB, container limit ${limit_mb} MB, cores ${cores}, ${disk_src}."

# Memory. shared_buffers stays at most 512 MB: the rest of the container
# memory funds the large single-geometry inserts (the headroom law in
# get-started.sh). work_mem is per sort, per connection: it stays small.
emit shared_buffers       PG_SHARED_BUFFERS  "$(clamp $(( base / 9 )) 32 512)MB"    "1/9 of ${base_src}, clamp 32..512 MB"
emit effective_cache_size PG_EFFECTIVE_CACHE "$(clamp "$cache_pool" 128 210000)MB"  "${cache_src}, clamp 128..210000 MB"
emit work_mem             PG_WORK_MEM        "$(clamp $(( base / 72 )) 4 64)MB"     "1/72 of ${base_src}, clamp 4..64 MB"
emit maintenance_work_mem PG_MAINTENANCE_MEM "$(clamp $(( base / 9 )) 32 4096)MB"   "1/9 of ${base_src}, clamp 32..4096 MB"
emit wal_buffers          PG_WAL_BUFFERS     "$(clamp $(( base / 72 )) 4 128)MB"    "1/72 of ${base_src}, clamp 4..128 MB"
emit max_connections      PG_MAX_CONNECTIONS "$(clamp $(( base / 23 )) 100 800)"    "1 per 23 MB of ${base_src}, clamp 100..800"

# Disk. A spinning disk pays for every seek: random reads cost about four
# sequential reads and only a few reads can be in flight. A solid-state disk
# reads at random almost as fast as in sequence and takes many reads at once.
# A spinning disk also gets fewer, longer checkpoints (more WAL between them)
# and compressed full-page images, so it writes less.
if [ "$disk" = "ssd" ]; then
  emit random_page_cost            PG_RANDOM_PAGE_COST            "1.1"   "$disk_src"
  emit effective_io_concurrency    PG_EFFECTIVE_IO_CONCURRENCY    "200"   "$disk_src"
  emit maintenance_io_concurrency  PG_MAINTENANCE_IO_CONCURRENCY  "100"   "$disk_src"
  emit checkpoint_timeout          PG_CHECKPOINT_TIMEOUT          "5min"  "$disk_src"
  emit max_wal_size                PG_MAX_WAL      "$(clamp $(( base * 16 / 10 )) 512 65536)MB" "1.6 x ${base_src}, clamp 512..65536 MB, ${disk_src}"
  emit wal_compression             PG_WAL_COMPRESSION             "off"   "$disk_src"
else
  emit random_page_cost            PG_RANDOM_PAGE_COST            "4.0"   "$disk_src"
  emit effective_io_concurrency    PG_EFFECTIVE_IO_CONCURRENCY    "2"     "$disk_src"
  emit maintenance_io_concurrency  PG_MAINTENANCE_IO_CONCURRENCY  "10"    "$disk_src"
  emit checkpoint_timeout          PG_CHECKPOINT_TIMEOUT          "15min" "$disk_src"
  emit max_wal_size                PG_MAX_WAL      "$(clamp $(( base * 2 )) 1024 65536)MB"      "2 x ${base_src}, clamp 1024..65536 MB, ${disk_src}"
  emit wal_compression             PG_WAL_COMPRESSION             "on"    "$disk_src"
fi
emit min_wal_size                  PG_MIN_WAL      "$(clamp $(( base / 5 )) 256 8192)MB"        "1/5 of ${base_src}, clamp 256..8192 MB"
emit checkpoint_completion_target  PG_CHECKPOINT_COMPLETION_TARGET "0.9" "spread each checkpoint over 90% of the interval"

# Cores. Workers = cores; parallel = half; small gathers, because many
# queries run at once and each one should not take every core.
emit max_worker_processes             PG_MAX_WORKER_PROCESSES  "$(clamp "$cores" 8 64)"             "cores ${cores}, clamp 8..64"
emit max_parallel_workers             PG_MAX_PARALLEL_WORKERS  "$(clamp $(( cores / 2 )) 2 32)"     "cores ${cores} / 2, clamp 2..32"
emit max_parallel_workers_per_gather  PG_PARALLEL_PER_GATHER   "$(clamp $(( cores / 6 )) 1 4)"      "cores ${cores} / 6, clamp 1..4"
emit max_parallel_maintenance_workers PG_PARALLEL_MAINTENANCE  "$(clamp $(( cores / 4 )) 1 8)"      "cores ${cores} / 4, clamp 1..8"
emit autovacuum_vacuum_cost_limit     PG_AUTOVACUUM_COST_LIMIT "$(clamp $(( 100 * cores )) 200 2000)" "100 x cores ${cores}, clamp 200..2000"
exit 0
