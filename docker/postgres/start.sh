#!/bin/sh
# start.sh - the start script of the database container (rubric row W-0671).
#
# It runs before postgres starts. It makes no network call. It measures:
#   - the memory limit of the container (cgroup v2 memory.max or cgroup v1
#     memory.limit_in_bytes), and the host memory from /proc/meminfo;
#   - the cores the container may use (nproc, bounded by a cgroup CPU quota);
#   - the disk type behind the data directory: the mount of $PGDATA in
#     /proc/self/mountinfo names the block device, and /sys/dev/block/<dev>
#     gives its rotational flag (a device mapper or RAID device is read
#     through its member disks). When it cannot tell, the disk counts as
#     spinning, the safe choice.
#
# derive-settings.sh turns the measures into settings. This script writes them
# to a settings file (the record, printed to the container log one line per
# value with its input), then starts postgres through the image's own
# entrypoint with each value as a "-c name=value" argument. The command line is
# the channel the settings used before this script, so an old ALTER SYSTEM
# value in postgresql.auto.conf cannot silently replace a derived value. The
# compose command's own "-c" arguments come after the derived ones and win.
#
# No setting here needs a new data directory. If any step fails, postgres
# starts as before, with its own defaults and the compose arguments.

set -u

HERE=$(cd "$(dirname "$0")" && pwd)
PGDATA=${PGDATA:-/var/lib/postgresql/data}
RECORD=${CGA_PG_SETTINGS_FILE:-/etc/postgresql/cga-host-settings.conf}

say() { echo "cga-pg-settings: $*"; }

# Only a postgres server start is measured and takes the derived arguments.
# Any other command (a shell, pg_dump, a one-off tool) runs unchanged and
# prints nothing extra, so its standard output stays clean.
case "${1:-}" in
  postgres|-*) : ;;
  *) exec docker-entrypoint.sh "$@" ;;
esac

# --- Memory ------------------------------------------------------------------
host_mb=0
if [ -r /proc/meminfo ]; then
  host_mb=$(awk '/^MemTotal:/ {print int($2 / 1024)}' /proc/meminfo 2>/dev/null)
  case "$host_mb" in ''|*[!0-9]*) host_mb=0 ;; esac
fi

limit_mb=0
if [ -r /sys/fs/cgroup/memory.max ]; then
  raw=$(cat /sys/fs/cgroup/memory.max 2>/dev/null)
elif [ -r /sys/fs/cgroup/memory/memory.limit_in_bytes ]; then
  raw=$(cat /sys/fs/cgroup/memory/memory.limit_in_bytes 2>/dev/null)
else
  raw=max
fi
case "$raw" in
  ''|max|*[!0-9]*) limit_mb=0 ;;
  *)
    # cgroup v1 reports "no limit" as a number near 2^63; it reads above the host.
    if [ "${#raw}" -le 15 ]; then limit_mb=$(( raw / 1048576 )); else limit_mb=0; fi ;;
esac
if [ "$host_mb" -gt 0 ] && [ "$limit_mb" -ge "$host_mb" ]; then limit_mb=0; fi

# --- Cores -------------------------------------------------------------------
cores=$(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)
case "$cores" in ''|*[!0-9]*) cores=1 ;; esac
quota=""; period=""
if [ -r /sys/fs/cgroup/cpu.max ]; then
  read -r quota period < /sys/fs/cgroup/cpu.max 2>/dev/null || true
elif [ -r /sys/fs/cgroup/cpu/cpu.cfs_quota_us ]; then
  quota=$(cat /sys/fs/cgroup/cpu/cpu.cfs_quota_us 2>/dev/null)
  period=$(cat /sys/fs/cgroup/cpu/cpu.cfs_period_us 2>/dev/null)
fi
case "${quota:-}${period:-}" in
  ''|*[!0-9]*) : ;;   # "max", -1 or unreadable: no CPU quota
  *)
    if [ "$period" -gt 0 ]; then
      q=$(( (quota + period - 1) / period ))
      [ "$q" -ge 1 ] && [ "$q" -lt "$cores" ] && cores=$q
    fi ;;
esac

# --- Disk type ---------------------------------------------------------------
# The last of several mounts on the same path is the visible one, so a tie
# on length takes the later line.
# Prints 1 (spinning), 0 (solid-state) or ? (unknown) for one sysfs block dir.
# A subshell body keeps the recursion's variables apart.
rotational_of() (
  dir=$1
  if [ -d "$dir/slaves" ] && [ -n "$(ls "$dir/slaves" 2>/dev/null)" ]; then
    seen=0
    for member in "$dir"/slaves/*; do
      r=$(rotational_of "/sys/class/block/${member##*/}")
      case "$r" in
        1) echo 1; exit 0 ;;
        0) [ "$seen" = "?" ] || seen=0 ;;
        *) seen="?" ;;
      esac
    done
    echo "$seen"; exit 0
  fi
  if [ -r "$dir/queue/rotational" ]; then cat "$dir/queue/rotational"; exit 0; fi
  # A partition keeps the flag on its whole disk, one level up.
  if [ -r "$dir/../queue/rotational" ]; then cat "$dir/../queue/rotational"; exit 0; fi
  echo "?"
)

disk=unknown
dev=$(awk -v p="$PGDATA/" '
  { mp = $5; m = (mp == "/") ? "/" : mp "/";
    if (index(p, m) == 1 && length(m) >= best) { best = length(m); dev = $3 } }
  END { print dev }' /proc/self/mountinfo 2>/dev/null)
if [ -n "$dev" ] && [ -d "/sys/dev/block/$dev" ]; then
  case "$(rotational_of "/sys/dev/block/$dev")" in
    1) disk=hdd ;;
    0) disk=ssd ;;
  esac
fi
say "measured: host ${host_mb} MB, container limit ${limit_mb} MB (0 = none), cores ${cores}, data device ${dev:-unknown}, disk ${disk}"

# --- Derive, record, start -------------------------------------------------------
settings=$(sh "$HERE/derive-settings.sh" --host-mb "$host_mb" --limit-mb "$limit_mb" --cores "$cores" --disk "$disk" 2>&1)
if [ $? -ne 0 ] || [ -z "$settings" ]; then
  say "derivation failed, postgres starts with the compose arguments only: $settings"
  exec docker-entrypoint.sh "$@"
fi

mkdir -p "$(dirname "$RECORD")" 2>/dev/null
if printf '%s\n' "$settings" > "$RECORD" 2>/dev/null; then
  chmod 0644 "$RECORD" 2>/dev/null
  say "record written to $RECORD"
else
  say "record not written ($RECORD is not writable); the values below still apply"
fi
printf '%s\n' "$settings" | while IFS= read -r line; do say "$line"; done

# A postgres start: drop the leading "postgres"; it is added back at the exec.
[ "${1:-}" = "postgres" ] && shift

# Put the derived "-c" arguments first and the compose arguments after them.
rest=$#
pairs=$(printf '%s\n' "$settings" | sed -n "s/^\([a-z_]*\) = '\([A-Za-z0-9._]*\)'.*/\1=\2/p")
for kv in $pairs; do
  set -- "$@" -c "$kv"
done
i=0
while [ "$i" -lt "$rest" ]; do
  a=$1; shift; set -- "$@" "$a"; i=$(( i + 1 ))
done
exec docker-entrypoint.sh postgres "$@"
