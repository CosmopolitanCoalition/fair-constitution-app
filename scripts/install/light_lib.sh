# shellcheck shell=bash
# Light install (light-install lane, W-0722): pure functions, sourced by
# scripts/install/light-install.sh, by get-started.sh and by the tests.
#
# Nothing here starts a container, writes a file or opens a network
# connection. Each function reads its arguments and prints its answer.
#
#   cga_full_need_mb    the memory the FULL service set holds at rest
#   cga_light_bound_mb  the host size below which the light install is chosen
#   cga_install_mode    light or full, for a host size
#   cga_light_caps      the container caps of the light set, as KEY=VALUE lines
#   cga_disk_is_sd      is a block device an SD card
#   cga_sd_write_options  the settings that lower writes on an SD card, as KEY=VALUE lines
#   cga_sha256_expected the checksum a SHA256SUMS file lists for one file name
#   cga_arch            the image architecture of this machine (arm64 or amd64)
#   cga_host_mb         the memory of this host in MB (reads only)
#   cga_lan_ip          the address of this host on its home network (reads only)

# clamp value low high
cga_clamp() {
  local v=$1
  [ "$v" -lt "$2" ] && v=$2
  [ "$v" -gt "$3" ] && v=$3
  printf '%s' "$v"
}

# cga_full_need_mb <host_mb> <horizon_supervisors> <clock_own_processes>
# The needs of the full service set, the same NEED column as THE ALLOCATOR in
# get-started.sh (postgres 1024, Horizon from its supervisors, app 128, etl 96,
# redis cache 256, redis queue 480, matrix 160, the clock from its processes
# (cga_sched_need_mb), login service 128, nginx 32). tests/deploy/test_sizing_family.sh
# states the same needs independently.
cga_full_need_mb() {
  local host_mb=$1 sups=$2 bg=$3 hz_master need_horizon need_scheduler
  hz_master=$(cga_clamp $(( host_mb * 16 / 1024 )) 64 256)
  need_horizon=$(( hz_master + (sups + 2 * sups - 1) * 64 + 2 * (256 - 64) ))
  need_scheduler=$(cga_sched_need_mb "$bg" 64 64)
  printf '%s' $(( 1024 + need_horizon + 128 + 96 + 256 + 480 + 160 + need_scheduler + 128 + 32 ))
}

# cga_light_bound_mb <host_mb> <budget_pct> <horizon_supervisors> <scheduler_background_commands>
# The smallest host whose budget holds the needs of the full set. A host below
# it cannot run the community part without the kernel killing services, so the
# light install is the right one there.
cga_light_bound_mb() {
  local need
  need=$(cga_full_need_mb "$1" "$3" "$4")
  printf '%s' $(( need * 100 / $2 ))
}

# cga_install_mode <host_mb> [budget_pct] [horizon_supervisors] [scheduler_background_commands]
# Prints "light" or "full". CGA_INSTALL_MODE=light|full in the environment
# overrides the choice. The counts default to the ones read from the code
# folder in the current directory.
cga_install_mode() {
  local host_mb=$1 pct=${2:-80} sups=${3:-} bg=${4:-} bound
  case "${CGA_INSTALL_MODE:-}" in
    light|full) printf '%s' "$CGA_INSTALL_MODE"; return 0 ;;
  esac
  [ -n "$sups" ] || sups=$(cga_count_supervisors)
  [ -n "$bg" ] || bg=$(cga_count_background)
  bound=$(cga_light_bound_mb "$host_mb" "$pct" "$sups" "$bg")
  if [ "$host_mb" -lt "$bound" ]; then printf 'light'; else printf 'full'; fi
}

# The counts the full set's needs are made of, read from the code (the same
# patterns get-started.sh uses). A missing file falls back to the counts of
# the code when this file was written.
cga_count_supervisors() {
  local n
  n=$(grep -cE "^        'supervisor-[a-z0-9-]+' => \[" config/horizon.php 2>/dev/null || echo 6)
  [ "$n" -ge 1 ] 2>/dev/null || n=6
  printf '%s' "$n"
}
# The clock need is set by the entries that keep a PHP process of their own (->ownProcess(),
# the engine pumps) and start in the SAME minute. cga_count_background prints that peak, read
# from routes/console.php by cga_sched_peak. A file that cannot be read gives the count of the
# code when this file was written (the six engine pumps).
cga_count_background() {
  local n
  n=$(cga_sched_peak routes/console.php 2>/dev/null || true)
  [ "${n:-0}" -ge 1 ] 2>/dev/null || n=6
  printf '%s' "$n"
}

# cga_sched_peak [schedule file]
# THE PEAK OF THE SCHEDULE: the largest number of ->ownProcess() entries that start in the same
# minute of a day. Only these entries start a PHP process of their own. Every other entry runs
# in a branch of the one tick process (clock:tick), whatever its runInBackground() says. The
# method:
#   1. Comment lines (//, /*, *) are dropped. The rest is cut into statements at each ';'.
#   2. A statement that holds ->ownProcess() is one process of its own. Its frequency
#      gives the minutes of the day (0 to 1439) in which it starts:
#        everyMinute, everySecond, every...Seconds    every minute
#        everyTwoMinutes ... everyThirtyMinutes       every N minutes from minute 0 of the hour
#        hourlyAt(N)                                  minute N of every hour
#        hourly, every...Hours                        minute 0 of every hour
#        a time 'H:MM' (dailyAt, at, weeklyOn, ...)   that minute of every day
#        twiceDaily(H1, H2)                           minute 0 of hours H1 and H2
#        daily, weekly, monthly, ...                  00:00
#        anything else (cron, a new helper)           every minute, so the need is never too low
#      A day-of-week or a condition (when, skip) is not read: every command is counted as if it
#      runs that day, so the peak is the largest the schedule can reach.
#   3. The peak is the largest count of any minute.
# Prints the peak (0 when the file holds no entry with a process of its own). Exit 1 when the file cannot be
# read. tests/deploy/test_sizing_family.sh checks the method on a sample file.
cga_sched_peak() {
  local file="${1:-routes/console.php}"
  [ -r "$file" ] || return 1
  awk '
    { line = $0
      if (line ~ /^[ \t]*(\/\/|\/\*|\*)/) next
      buf = buf " " line }
    function add_every(n,   m) { for (m = 0; m < 1440; m += n) cnt[m]++ }
    function add_hourly(n,   h) { for (h = 0; h < 24; h++) cnt[h * 60 + n]++ }
    END {
      nst = split(buf, st, ";")
      for (i = 1; i <= nst; i++) {
        s = st[i]
        if (index(s, "->ownProcess()") == 0) continue
        if (s ~ /->every(Minute|Second)\(/ || s ~ /->every[A-Za-z]*Seconds\(/) { add_every(1); continue }
        if (match(s, /->every(Two|Three|Four|Five|Ten|Fifteen|Thirty)Minutes\(/)) {
          w = substr(s, RSTART + 7, RLENGTH - 7 - 8)
          n = (w == "Two") ? 2 : (w == "Three") ? 3 : (w == "Four") ? 4 : (w == "Five") ? 5 : (w == "Ten") ? 10 : (w == "Fifteen") ? 15 : 30
          add_every(n); continue
        }
        if (match(s, /->hourlyAt\([0-9]+\)/)) {
          n = substr(s, RSTART + 11, RLENGTH - 12) + 0
          if (n >= 0 && n < 60) { add_hourly(n); continue }
        }
        if (s ~ /->hourly\(/ || s ~ /->every[A-Za-z]*Hours\(/) { add_hourly(0); continue }
        if (match(s, /[0-9]?[0-9]:[0-5][0-9]/)) {
          t = substr(s, RSTART, RLENGTH); split(t, hm, ":")
          m = (hm[1] + 0) * 60 + (hm[2] + 0)
          if (m >= 0 && m < 1440) { cnt[m]++; continue }
        }
        if (match(s, /->twiceDaily\([0-9]+ *, *[0-9]+/)) {
          t = substr(s, RSTART + 13, RLENGTH - 13); split(t, hh, ",")
          cnt[(hh[1] + 0) % 24 * 60]++
          if ((hh[2] + 0) % 24 != (hh[1] + 0) % 24) cnt[(hh[2] + 0) % 24 * 60]++
          continue
        }
        if (s ~ /->twiceDaily\(/) { cnt[60]++; cnt[780]++; continue }
        if (s ~ /->(daily|weekly|monthly|quarterly|yearly|weekdays|weekends|sundays|mondays|tuesdays|wednesdays|thursdays|fridays|saturdays|lastDayOfMonth)/) { cnt[0]++; continue }
        add_every(1)
      }
      peak = 0
      for (m in cnt) if (cnt[m] > peak) peak = cnt[m]
      print peak
    }' "$file"
}

# cga_sched_need_mb <peak> [base_mb] [mb_per_process]
# The clock need, from its real process count. The clock holds these PHP processes at its
# busiest moment in normal work:
#   1  the clock itself (clock:work), always there
#   1  the tick of the minute (clock:tick)
#   4  branches of the tick (CGA_CLOCK_BRANCHES): the entry the tick waits for, the one entry
#      that lives for most of the minute (timers:fire), and two entries that live longer than
#      their minute. The schedule holds entries that run for minutes (the nightly copies
#      backup:matrix at 02:10 and backup:files at 02:40, the hourly backup:people, backup:deliver
#      and replication:run), and two of them can live at one time. The 4 is a reading of the
#      schedule and not a measurement of a loaded box.
#   +  one for each entry with a process of its own in the peak minute (<peak>, the engine pumps)
# No entry gets a second copy while its first copy lives, and no second tick starts while the
# first lives, so the count does not grow with time. The tick holds the count inside the
# memory limit by itself: it starts a branch only while the limit has room for one more process
# of this size and for every engine pump that is switched on (ClockTickCommand, THE ROOM). So a
# limit below this need gives a slower small lane and not a kill for memory.
# The size of one process: measured on Voyager 2026-12-16, PHP 8.4 with Laravel started holds
# 56 MB with the command-line code cache off (the default), or 28 MB private and 38 MB shared
# with it on. 64 MB is that with room to work, the same figure the queue uses. The base is the
# program pages the processes share (26 MB measured) and the kernel memory of the group (10 MB
# measured), with room. CGA_MEM_CLOCK_BASE_MB and CGA_MEM_CLOCK_MB_PER_PROCESS set the two sizes.
cga_sched_need_mb() {
  local base="${2:-${CGA_MEM_CLOCK_BASE_MB:-64}}" per="${3:-${CGA_MEM_CLOCK_MB_PER_PROCESS:-64}}"
  local branches="${CGA_CLOCK_BRANCHES:-4}"
  [ "$branches" -ge 1 ] 2>/dev/null || branches=4
  printf '%s' $(( base + ($1 + 2 + branches) * per ))
}

# cga_sched_floor_mb [base_mb] [mb_per_process]
# The least the clock can start and work with: the clock itself, the tick, one branch and one
# process of its own (4 processes).
cga_sched_floor_mb() {
  local base="${1:-${CGA_MEM_CLOCK_BASE_MB:-64}}" per="${2:-${CGA_MEM_CLOCK_MB_PER_PROCESS:-64}}"
  printf '%s' $(( base + 4 * per ))
}

# cga_clock_normal_max [schedule file]
# The largest number of processes the clock container holds when its guards work: the small
# init, the clock and the tick (3), three for each entry with a process of its own (its shell,
# its PHP process and the PHP process that marks its end), and one branch for each other entry.
# A count above this means runs or copies stack: the guards do not work on that box.
cga_clock_normal_max() {
  local file="${1:-routes/console.php}" all own
  [ -r "$file" ] || return 1
  all=$(grep -cE '^Schedule::' "$file" 2>/dev/null || true)
  own=$(grep -vE '^[[:space:]]*(//|/\*|\*)' "$file" 2>/dev/null | grep -c -- '->ownProcess()' || true)
  printf '%s' $(( 3 + 3 * ${own:-0} + (${all:-0} - ${own:-0}) ))
}

# cga_light_caps <host_mb> [budget_pct]
# The caps of the six light services, one closed budget (the same rule as
# THE ALLOCATOR): every service has a NEED (what it holds to work at all on a
# small board) and a WANT (its share of the budget). When the wants fit, each
# service gets its want. When only the needs fit, each gets its need plus the
# same fraction of the rest. When the needs do not fit, each gets its need
# scaled down to the budget, and LIGHT_BELOW_MINIMUM names the smallest host.
#
#   service    need  share  ceiling  notes
#   postgres   128   300    4096     the database; its settings read POSTGRES_MEM_LIMIT
#   app        192   200    2048     php-fpm; the entrypoint sizes its workers from this cap
#   worker     128   150     512     one queue worker for the personal and household jobs
#   scheduler  192   250    1024     the clock; its background commands share this cap
#   redis       48    60     256     cache and queue in one small instance
#   nginx       24    40      64     the web server
#
# The needs are first estimates for a 1 GB board. They are not measured on a
# board yet (see the light-install notes in the summary of W-0722).
cga_light_caps() {
  local host_mb=$1 pct=${2:-80} budget sum_need=0 sum_want=0 i cap
  local names=(POSTGRES_MEM_LIMIT MEM_APP MEM_WORKER MEM_SCHEDULER MEM_REDIS_CACHE MEM_NGINX)
  local needs=(128 192 128 192 48 24)
  local shares=(300 200 150 250 60 40)
  local ceilings=(4096 2048 512 1024 256 64)
  local wants=()
  budget=$(( host_mb * pct / 100 ))
  for i in 0 1 2 3 4 5; do
    wants[i]=$(( budget * shares[i] / 1000 ))
    [ "${wants[i]}" -gt "${ceilings[i]}" ] && wants[i]=${ceilings[i]}
    [ "${wants[i]}" -lt "${needs[i]}" ] && wants[i]=${needs[i]}
    sum_need=$(( sum_need + needs[i] ))
    sum_want=$(( sum_want + wants[i] ))
  done
  for i in 0 1 2 3 4 5; do
    if [ "$sum_want" -le "$budget" ]; then
      cap=${wants[i]}
    elif [ "$sum_need" -le "$budget" ]; then
      cap=$(( needs[i] + (wants[i] - needs[i]) * (budget - sum_need) / (sum_want - sum_need) ))
    else
      cap=$(( needs[i] * budget / sum_need ))
      [ "$cap" -lt 8 ] && cap=8
    fi
    printf '%s=%sm\n' "${names[i]}" "$cap"
    # Redis stops taking cache entries at 85% of its cap, before the kernel stops it.
    if [ "$i" = "4" ]; then printf 'REDIS_CACHE_MAXMEMORY=%smb\n' $(( cap * 85 / 100 )); fi
  done
  printf 'LIGHT_BUDGET_MB=%s\n' "$budget"
  printf 'LIGHT_NEEDS_MB=%s\n' "$sum_need"
  if [ "$sum_need" -gt "$budget" ]; then
    printf 'LIGHT_BELOW_MINIMUM=%s\n' $(( sum_need * 100 / pct + 1 ))
  fi
}

# cga_disk_is_sd <block device or mount source>
# An SD card shows as /dev/mmcblkN (with a partition suffix pN). Exit 0 when it is one.
cga_disk_is_sd() {
  case "$1" in
    /dev/mmcblk[0-9]*) return 0 ;;
    *) return 1 ;;
  esac
}

# cga_sd_write_options <on_sd: 1|0>
# The settings that lower writes to the disk. On an SD card each write wears
# the card, so the database waits longer between checkpoints, compresses its
# write-ahead log, and commits without waiting for the disk (a power cut can
# lose the last second of changes; it never damages the database). The logs
# keep warnings only. On another disk the defaults stay.
cga_sd_write_options() {
  if [ "$1" = "1" ]; then
    printf 'PG_SYNC_COMMIT=off\n'
    printf 'PG_CHECKPOINT_TIMEOUT=30min\n'
    printf 'PG_WAL_COMPRESSION=on\n'
    printf 'PG_WAL_WRITER_DELAY=1000ms\n'
    printf 'REDIS_SAVE_SECONDS=900\n'
    printf 'LOG_LEVEL=warning\n'
  else
    printf 'PG_SYNC_COMMIT=on\n'
    printf 'PG_CHECKPOINT_TIMEOUT=5min\n'
    printf 'PG_WAL_COMPRESSION=on\n'
    printf 'PG_WAL_WRITER_DELAY=200ms\n'
    printf 'REDIS_SAVE_SECONDS=300\n'
  fi
}

# cga_sha256_expected <sums_file> <file_name>
# The checksum the list gives for one file. Lines read "<64 hex>  <name>" or
# "<64 hex> *<name>". Prints nothing when the name is not listed.
cga_sha256_expected() {
  awk -v n="$2" '{ f=$2; sub(/^\*/, "", f); if (f == n && $1 ~ /^[0-9a-fA-F]+$/ && length($1) == 64) { print tolower($1); exit } }' "$1" 2>/dev/null
}

# cga_sha256_of <file>: the checksum of a file, with whichever tool the host has.
cga_sha256_of() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | awk '{print tolower($1)}'
  else
    shasum -a 256 "$1" | awk '{print tolower($1)}'
  fi
}

# cga_verify_file <file> <sums_file> <name>
# Exit 0 only when the list names the file and its checksum matches.
cga_verify_file() {
  local want have
  want=$(cga_sha256_expected "$2" "$3")
  [ -n "$want" ] || return 2
  have=$(cga_sha256_of "$1")
  [ "$want" = "$have" ]
}

# cga_arch [uname -m]: arm64 or amd64, or the raw name when neither.
cga_arch() {
  case "${1:-$(uname -m)}" in
    aarch64|arm64) printf 'arm64' ;;
    x86_64|amd64) printf 'amd64' ;;
    *) printf '%s' "${1:-$(uname -m)}" ;;
  esac
}

# cga_host_mb: the memory Docker sees (on Docker Desktop that is the VM), else
# the machine's own. CGA_HOST_MB overrides. Prints 0 when nothing can be read.
cga_host_mb() {
  local mb="${CGA_HOST_MB:-}"
  if [ -z "$mb" ]; then
    mb=$(( $(docker info --format '{{.MemTotal}}' 2>/dev/null || echo 0) / 1048576 ))
    if [ "$mb" -le 0 ] && [ -r /proc/meminfo ]; then mb=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo); fi
    if [ "${mb:-0}" -le 0 ] && command -v sysctl >/dev/null 2>&1; then mb=$(( $(sysctl -n hw.memsize 2>/dev/null || echo 0) / 1048576 )); fi
  fi
  printf '%s' "${mb:-0}"
}

# cga_lan_ip: the IPv4 address this host uses on its network (the source address of the route to
# the internet), else the first address of the host, else the address of en0 on macOS.
# CGA_LAN_IP overrides. Prints nothing when no address can be read. It opens no connection.
cga_lan_ip() {
  local ip="${CGA_LAN_IP:-}"
  [ -n "$ip" ] || ip="$( (ip -4 -o route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p') || true)"
  [ -n "$ip" ] || ip="$( (hostname -I 2>/dev/null | awk '{print $1}') || true)"
  [ -n "$ip" ] || ip="$( (ipconfig getifaddr en0 2>/dev/null) || true)"
  case "$ip" in ''|*[!0-9.]*) return 0 ;; esac
  printf '%s' "$ip"
}
