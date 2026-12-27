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
#   cga_disk_source     the disk that holds a folder, or the folder it will be made in (reads only)
#   cga_disk_is_sd      is a block device an SD card
#   cga_sd_write_options  the settings that lower writes on an SD card, as KEY=VALUE lines
#   cga_sha256_expected the checksum a SHA256SUMS file lists for one file name
#   cga_arch            the image architecture of this machine (arm64 or amd64)
#   cga_host_mb         the memory of this host in MB (reads only)
#   cga_lan_ip          the address of this host on its home network (reads only)
#   cga_app_need_mb     the memory the web app holds with its full worker pool
#   cga_app_floor_mb    the least memory the web app starts its smallest pool with
#   cga_voice_sizes     the start need and the full need of the three speech services
#   cga_memory_control  is the memory control of the kernel on (reads only)
#   cga_cmdline_with_memory  a kernel command line with the memory control switched on
#   cga_compose_mem_plan  the memory limit of each service, from "docker compose config"
#   cga_unlimited_parts   the running services with no memory limit that the plan limits

# clamp value low high
cga_clamp() {
  local v=$1
  [ "$v" -lt "$2" ] && v=$2
  [ "$v" -gt "$3" ] && v=$3
  printf '%s' "$v"
}

# cga_full_need_mb <host_mb> <horizon_supervisors> <clock_own_processes>
# The needs of the full service set, the same NEED column as THE ALLOCATOR in
# get-started.sh (postgres 1024, Horizon from its supervisors, etl 96,
# redis cache 256, redis queue 480, matrix 160, the clock from its processes
# (cga_sched_need_mb), login service 128, nginx 32). The web app counts with its
# START need (cga_app_floor_mb, on 4 cores): php-fpm sizes its pool from its limit, so a
# limit under the full need gives fewer workers and not a kill.
# tests/deploy/test_sizing_family.sh states the same needs independently.
cga_full_need_mb() {
  local host_mb=$1 sups=$2 bg=$3 hz_master need_horizon need_scheduler
  hz_master=$(cga_clamp $(( host_mb * 16 / 1024 )) 64 256)
  need_horizon=$(( hz_master + (sups + 2 * sups - 1) * 64 + 2 * (256 - 64) ))
  need_scheduler=$(cga_sched_need_mb "$bg" 64 64)
  printf '%s' $(( 1024 + need_horizon + $(cga_app_floor_mb 4) + 96 + 256 + 480 + 160 + need_scheduler + 128 + 32 ))
}

# -- THE WEB APP NEED (php-fpm) -----------------------------------------------
# docker/php/entrypoint.sh sizes the php-fpm pool from the memory limit of the container at each
# start:
#   code cache  a quarter of the limit, 96 to 256 MB (CGA_FPM_OPCACHE_MB)
#   budget      CGA_FPM_MEM_PCT percent of the limit (80), less the code cache
#   workers     budget / CGA_FPM_WORKER_MB (64), at least 2, at most 4 for each core
# The functions below turn that rule around: they give the limit that holds a number of workers.
#   need   the limit at which the entrypoint RUNS the full pool: pm.max_children of
#          docker/php/zz-pool.conf (16), never above 4 for each core (the ceiling of the
#          entrypoint; CGA_FPM_MAX_CHILDREN sets the count). The need and the entrypoint read
#          ONE worker size, CGA_FPM_WORKER_MB (64), so the pool the need counts is the pool
#          that runs at that limit. Never below the floor.
#   floor  the limit that holds the workers the pool starts with: pm.start_servers of
#          docker/php/zz-pool.conf (4), never above the full pool. Voyager 2026-12-16: under
#          load the 128 MB limit did not hold, and the desk set 512 MB by hand. 512 MB holds
#          4 workers by this rule.
#   light  the light install counts the smallest pool the entrypoint starts (2 workers).
# With the defaults on 4 cores: the need of 16 workers is 1600 MB (16 x 64 MB and a code cache
# of 256 MB in 80% of the limit), the floor is 465 MB (4 x 64 MB and a code cache of 116 MB),
# and the light install counts 280 MB ((2 x 64 + 96) / 0.80). A limit between the floor and the
# need gives fewer workers and not a kill (5 workers at 582 MB, 6 at 740 MB). The need before
# was a fixed 128 MB: at that limit the entrypoint planned 96 MB of code cache and 2 workers of
# 64 MB, 224 MB in a 128 MB container.
# The size of one worker, read on Vinculum 2026-12-17 (PHP 8.4, arm64, a bench box with light
# page load, 5 workers, /proc/<pid>/status): 20 MB of its own memory (RssAnon 19.6 MB), and
# 61 MB in all with the 27 MB of the code cache and the 14 MB of program files that every
# worker shares. So the 64 MB of the entrypoint counts the shared part in each worker: it is a
# careful figure. The 20 MB is not measured under the load of many people, and one heavy page
# can take more, so the default stays 64. A box that sets CGA_FPM_WORKER_MB in .env (20 for the
# measured size) moves the pool of the container and the need of the plan together: the need of
# 16 workers of 20 MB is 582 MB. CGA_MEM_APP_NEED_MB and CGA_MEM_APP_FLOOR_MB set the two
# results directly.

# cga_fpm_pool_children [pool file]: pm.max_children of the pool file. 16 when it cannot be read.
cga_fpm_pool_children() {
  local n=""
  [ -r "${1:-docker/php/zz-pool.conf}" ] && n=$(awk -F= '/^[ \t]*pm\.max_children[ \t]*=/ { gsub(/[^0-9]/, "", $2); print $2; exit }' "${1:-docker/php/zz-pool.conf}" 2>/dev/null)
  case "$n" in ''|*[!0-9]*|0) n=16 ;; esac
  printf '%s' "$n"
}
# cga_fpm_pool_start [pool file]: pm.start_servers of the pool file. 4 when it cannot be read.
cga_fpm_pool_start() {
  local n=""
  [ -r "${1:-docker/php/zz-pool.conf}" ] && n=$(awk -F= '/^[ \t]*pm\.start_servers[ \t]*=/ { gsub(/[^0-9]/, "", $2); print $2; exit }' "${1:-docker/php/zz-pool.conf}" 2>/dev/null)
  case "$n" in ''|*[!0-9]*|0) n=4 ;; esac
  printf '%s' "$n"
}
# cga_fpm_whole VALUE DEFAULT: VALUE when it is a whole number above zero, else DEFAULT.
cga_fpm_whole() {
  case "${1:-}" in ''|*[!0-9]*|0) printf '%s' "$2" ;; *) printf '%s' "$1" ;; esac
}
# cga_fpm_workers_at <limit_mb>: the workers the entrypoint rule funds at a limit (no minimum,
# no core ceiling). Reads CGA_FPM_WORKER_MB, CGA_FPM_MEM_PCT and CGA_FPM_OPCACHE_MB.
# _cga_fpm_at puts the answer in _CGA_R (no program start, no subshell).
_cga_fpm_at() {
  local limit=$1 worker="${CGA_FPM_WORKER_MB:-}" pct="${CGA_FPM_MEM_PCT:-}" set="${CGA_FPM_OPCACHE_MB:-}" opcache b
  case "$worker" in ''|*[!0-9]*|0) worker=64 ;; esac
  case "$pct" in ''|*[!0-9]*|0) pct=80 ;; esac
  [ "$pct" -gt 95 ] && pct=95
  opcache=$(( limit / 4 ))
  [ "$opcache" -lt 96 ] && opcache=96
  [ "$opcache" -gt 256 ] && opcache=256
  case "$set" in ''|*[!0-9]*|0) ;; *) opcache=$set ;; esac
  b=$(( limit * pct / 100 - opcache ))
  if [ "$b" -lt 0 ]; then _CGA_R=0; else _CGA_R=$(( b / worker )); fi
}
cga_fpm_workers_at() { _cga_fpm_at "$1"; printf '%s' "$_CGA_R"; }
# cga_fpm_limit_mb <workers>: the smallest limit at which the entrypoint rule funds that many.
cga_fpm_limit_mb() {
  local want=$1 worker="${CGA_FPM_WORKER_MB:-}" pct="${CGA_FPM_MEM_PCT:-}" l step
  case "$worker" in ''|*[!0-9]*|0) worker=64 ;; esac
  case "$pct" in ''|*[!0-9]*|0) pct=80 ;; esac
  [ "$pct" -gt 95 ] && pct=95
  # A start below the answer: the workers and the smallest code cache, with no share held back.
  l=$(( want * worker + 96 ))
  # Up: each step adds what the workers still lack, so the loop ends in a few turns on any size.
  while :; do
    _cga_fpm_at "$l"
    [ "$_CGA_R" -ge "$want" ] && break
    step=$(( (want - _CGA_R) * worker * 100 / pct ))
    [ "$step" -lt 1 ] && step=1
    l=$(( l + step ))
  done
  # Down to the first limit that holds them (a step up can pass it by the code cache).
  while [ "$l" -gt 1 ]; do
    _cga_fpm_at $(( l - 1 ))
    [ "$_CGA_R" -ge "$want" ] || break
    l=$(( l - 1 ))
  done
  printf '%s' "$l"
}
# cga_app_workers <cores> [pool file]: the full pool of this box.
cga_app_workers() {
  local cores=${1:-4} n top
  case "$cores" in ''|*[!0-9]*|0) cores=4 ;; esac
  n=$(cga_fpm_pool_children "${2:-docker/php/zz-pool.conf}")
  top=$(( cores * 4 )); [ "$top" -lt 4 ] && top=4
  [ "$n" -gt "$top" ] && n=$top
  n=$(cga_fpm_whole "${CGA_FPM_MAX_CHILDREN:-}" "$n")
  [ "$n" -lt 2 ] && n=2
  printf '%s' "$n"
}
# cga_app_need_mb <cores> [pool file]
cga_app_need_mb() {
  local set need floor
  set=$(cga_fpm_whole "${CGA_MEM_APP_NEED_MB:-}" "")
  if [ -n "$set" ]; then printf '%s' "$set"; return 0; fi
  need=$(cga_fpm_limit_mb "$(cga_app_workers "${1:-4}" "${2:-docker/php/zz-pool.conf}")")
  floor=$(cga_app_floor_mb "${1:-4}" "${2:-docker/php/zz-pool.conf}")
  [ "$need" -lt "$floor" ] && need=$floor
  printf '%s' "$need"
}
# cga_app_floor_mb [cores] [pool file]
cga_app_floor_mb() {
  local set n all
  set=$(cga_fpm_whole "${CGA_MEM_APP_FLOOR_MB:-}" "")
  if [ -n "$set" ]; then printf '%s' "$set"; return 0; fi
  n=$(cga_fpm_pool_start "${2:-docker/php/zz-pool.conf}")
  all=$(cga_app_workers "${1:-4}" "${2:-docker/php/zz-pool.conf}")
  [ "$n" -gt "$all" ] && n=$all
  [ "$n" -lt 2 ] && n=2
  cga_fpm_limit_mb "$n"
}
# cga_app_light_need_mb: the web app of a light install, the smallest pool (2 workers).
cga_app_light_need_mb() { cga_fpm_limit_mb 2; }

# -- THE SPEECH SERVICES (docker-compose.voice-assistant.yml) ------------------
# cga_voice_sizes [whisper model]: one line for each speech service,
#   <service> <.env key> <start need MB> <full need MB>
# The measurements behind the numbers:
#   whisper       speech to text. Model small-int8 on Voyager 2026-12-16 (amd64): 582 MB at rest,
#                 980 MB at its largest. The swap bound of the service is its memory limit
#                 (docker-compose.voice-assistant.yml), so a limit under the largest size ends
#                 a long piece of speech with a kill. The start need is the largest size (980),
#                 the full need 1024. The memory follows the model, and no other model is
#                 measured: another model keeps the limit of the compose file (2048 MB) for
#                 both sizes.
#   whisper_live  the words shown while a person talks. Read on Vinculum 2026-12-17 (arm64,
#                 at rest): 192 MB. Start need 256. Its largest size is not measured, so the
#                 full need is the limit it has run under (512 MB).
#   piper         text to speech. Read on Vinculum 2026-12-17 (at rest, a voice of medium quality):
#                 50 MB. On Voyager 2026-12-17 at a 128 MB limit it held 108 MB, kept 138 MB in swap,
#                 hit the limit 3069 times, and one answer took 23.7 s to speak (0.3 to 0.8 s at
#                 221 MB). At 256 MB a 38-word answer stopped the service (the kernel ended it); at 512 MB the same
#                 answer held 487 MB at its peak and took 0.8 s. Start need 512. Its largest size is not measured, so the full need is
#                 the limit it has run under (512 MB).
#                 A "-high" voice (lane voice-quality) has a model file of 114 to 121 MB in place of 63 MB
#                 (wyoming_piper/voices.json). Its memory is NOT measured yet: the start need and the full
#                 need are 1024 MB, twice the medium limit, until a box measures it.
# CGA_MEM_WHISPER_FLOOR_MB, CGA_MEM_WHISPER_NEED_MB, CGA_MEM_WHISPER_LIVE_FLOOR_MB,
# CGA_MEM_WHISPER_LIVE_NEED_MB, CGA_MEM_PIPER_FLOOR_MB and CGA_MEM_PIPER_NEED_MB set a size.
# The second argument is the Piper voice (VOICE_PIPER_VOICE); empty is the compose default, a medium voice.
cga_voice_sizes() {
  local model="${1:-small-int8}" voice="${2:-}" wf wn pf=512 pn=512 f n
  case "$voice" in *-high) pf=1024; pn=1024 ;; esac
  case "$model" in
    small-int8|'') wf=980; wn=1024 ;;
    *) wf=2048; wn=2048 ;;
  esac
  f=$(cga_fpm_whole "${CGA_MEM_WHISPER_FLOOR_MB:-}" "$wf"); n=$(cga_fpm_whole "${CGA_MEM_WHISPER_NEED_MB:-}" "$wn")
  [ "$n" -lt "$f" ] && n=$f
  printf 'whisper VOICE_WHISPER_MEM %s %s\n' "$f" "$n"
  f=$(cga_fpm_whole "${CGA_MEM_WHISPER_LIVE_FLOOR_MB:-}" 256); n=$(cga_fpm_whole "${CGA_MEM_WHISPER_LIVE_NEED_MB:-}" 512)
  [ "$n" -lt "$f" ] && n=$f
  printf 'whisper_live VOICE_LIVE_MEM %s %s\n' "$f" "$n"
  f=$(cga_fpm_whole "${CGA_MEM_PIPER_FLOOR_MB:-}" "$pf"); n=$(cga_fpm_whole "${CGA_MEM_PIPER_NEED_MB:-}" "$pn")
  [ "$n" -lt "$f" ] && n=$f
  printf 'piper VOICE_PIPER_MEM %s %s\n' "$f" "$n"
}

# cga_piper_voice <host MB>: the box's own voice for a new install (lane voice-quality).
#   A host with at least CGA_PIPER_HIGH_MIN_MB of memory (default 4096: a Pi 5 with 4 GB and up, not a
#   Pi 3B+ or a 2 GB board) gets en_US-ljspeech-high, a clearer voice; a smaller host keeps
#   en_US-ljspeech-medium. CGA_PIPER_VOICE names the voice and wins. The names are in wyoming_piper/voices.json.
#   Both are public domain and may be given away: see voice_licences.tsv beside this file.
cga_piper_voice() {
  local mb="${1:-0}" min
  if [ -n "${CGA_PIPER_VOICE:-}" ]; then printf '%s' "$CGA_PIPER_VOICE"; return 0; fi
  min=$(cga_fpm_whole "${CGA_PIPER_HIGH_MIN_MB:-}" 4096)
  case "$mb" in ''|*[!0-9]*) mb=0 ;; esac
  if [ "$mb" -ge "$min" ]; then printf 'en_US-ljspeech-high'; else printf 'en_US-ljspeech-medium'; fi
}

# cga_voice_withdrawn <voice>: true for an English voice this installer chose before 2026-12-27. Its terms do
# not let everybody pass it on (voice_licences.tsv), so get-started.sh puts the present voice in its place.
cga_voice_withdrawn() { case "${1:-}" in en_US-lessac-*|en_GB-alan-*) return 0 ;; esac; return 1; }

# cga_voice_licensed <voice> [list]: true when the voice has a row, with a licence, in voice_licences.tsv.
cga_voice_licensed() {
  [ -n "${1:-}" ] && [ -f "${2:-}" ] || return 1
  tr -d '\r' < "$2" | awk -F'\t' -v v="$1" '$1 == v && $2 != "" && $3 != "" { ok = 1 } END { exit !ok }'
}

# -- THE MEMORY CONTROL OF THE KERNEL ------------------------------------------
# Raspberry Pi OS starts its kernel with cgroup_disable=memory. Docker then prints "No memory
# limit support" and no memory limit of .env is in force (read on Vinculum 2026-12-17: a
# Raspberry Pi 5, /sys/fs/cgroup/cgroup.controllers held "cpuset cpu io pids").
#
# cga_memory_control [controllers file]: prints on, off or unknown. Docker is asked first
# (docker info, MemoryLimit). When Docker gives no answer, the list of the kernel is read
# (/sys/fs/cgroup/cgroup.controllers lacks the word memory). CGA_MEMORY_CONTROL sets the answer.
cga_memory_control() {
  local d f="${1:-/sys/fs/cgroup/cgroup.controllers}"
  case "${CGA_MEMORY_CONTROL:-}" in on|off) printf '%s' "$CGA_MEMORY_CONTROL"; return 0 ;; esac
  d=$(docker info --format '{{.MemoryLimit}}' 2>/dev/null | tr -d '\r[:space:]') || true
  case "$d" in true) printf 'on'; return 0 ;; false) printf 'off'; return 0 ;; esac
  if [ -r "$f" ]; then
    case " $(tr '\n' ' ' < "$f") " in *" memory "*) printf 'on' ;; *) printf 'off' ;; esac
    return 0
  fi
  printf 'unknown'
}
# cga_cmdline_has_memory <text>: exit 0 when a kernel command line holds both words.
cga_cmdline_has_memory() {
  case " $1 " in *" cgroup_enable=memory "*) ;; *) return 1 ;; esac
  case " $1 " in *" cgroup_memory=1 "*) ;; *) return 1 ;; esac
  return 0
}
# cga_cmdline_with_memory <text>: the same one line with the words that are missing at its end.
# The file is one line: line ends inside the text are removed.
cga_cmdline_with_memory() {
  local line
  line=$(printf '%s' "$1" | tr -d '\r' | tr '\n' ' ' | sed 's/[[:space:]]*$//')
  case " $line " in *" cgroup_enable=memory "*) ;; *) line="$line cgroup_enable=memory" ;; esac
  case " $line " in *" cgroup_memory=1 "*) ;; *) line="$line cgroup_memory=1" ;; esac
  printf '%s' "${line# }"
}
# cga_cmdline_file: the file the Raspberry Pi firmware reads the kernel command line from.
# CGA_CMDLINE_FILE sets it. Prints nothing when this box has no such file.
cga_cmdline_file() {
  local f
  if [ -n "${CGA_CMDLINE_FILE:-}" ]; then printf '%s' "$CGA_CMDLINE_FILE"; return 0; fi
  for f in /boot/firmware/cmdline.txt /boot/cmdline.txt; do
    if [ -f "$f" ]; then printf '%s' "$f"; return 0; fi
  done
  return 0
}
# cga_compose_mem_plan: reads the output of "docker compose config" on stdin and prints one line
# "<service> <bytes>" for each service whose memory limit (mem_limit) is above 0. The value can be
# bytes (the form Compose prints) or a number with b, k, m or g at its end.
cga_compose_mem_plan() {
  tr -d '\r' | awk '
    function bytes(v,   n, u) {
      gsub(/["'"'"' ]/, "", v); v = tolower(v); sub(/b$/, "", v)
      u = substr(v, length(v), 1)
      if (u ~ /[kmg]/) { n = substr(v, 1, length(v) - 1) } else { n = v; u = "" }
      if (n !~ /^[0-9]+$/) return 0
      if (u == "k") return n * 1024
      if (u == "m") return n * 1048576
      if (u == "g") return n * 1073741824
      return n + 0
    }
    /^[^ \t#]/ { in_svc = ($0 ~ /^services:[ \t]*$/); svc = ""; next }
    in_svc && /^  [A-Za-z0-9_.-]+:[ \t]*$/ { svc = $1; sub(/:$/, "", svc); next }
    in_svc && svc != "" && /^    mem_limit:/ { v = $0; sub(/^    mem_limit:[ \t]*/, "", v); b = bytes(v); if (b > 0) printf "%s %.0f\n", svc, b }
  '
}
# cga_unlimited_parts <plan> <running>: the services that run with no memory limit while the plan
# gives them one, on one line, separated by spaces. <plan> holds "<service> <bytes>" lines
# (cga_compose_mem_plan). <running> holds "<service> <HostConfig.Memory>" lines of the running
# containers of the stack (docker inspect). A container with a limit above 0 is in order.
cga_unlimited_parts() {
  local svc mem out=""
  while read -r svc mem; do
    [ -n "$svc" ] || continue
    [ "${mem:-0}" = "0" ] || continue
    printf '%s\n' "$1" | awk -v s="$svc" '$1 == s && $2 > 0 { f = 1 } END { exit !f }' || continue
    case " $out " in *" $svc "*) ;; *) out="${out:+$out }$svc" ;; esac
  done <<CGA_RUNNING_EOF
$(printf '%s\n' "$2" | tr -d '\r')
CGA_RUNNING_EOF
  printf '%s' "$out"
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

# cga_sched_floor_mb <own_processes_switched_on> [base_mb] [mb_per_process]
# THE CLOCK FLOOR, the least the clock can start and work with (Voyager 2026-12-17): the tick,
# every entry with a process of its own that is switched on, and two branches (the count the
# tick always allows): base + (own processes switched on + 2) x one process, never below
# base + 4 x one process. The tick derives its process count from its limit (ClockTickCommand,
# THE ROOM) and keeps room for every pump that is switched on. Measured on Voyager (7873 MB,
# six pumps on): at a 444 MB limit each tick took 2.0 seconds with 0 errors. At 320 MB (room
# for 4 processes while 6 pumps start) the ticks took 25 to 54 seconds, entries were "not
# started", memory.events "max" rose to 8577 and the container held 129 MB in swap.
# Six pumps on: 576 MB. Pumps off (CGA_ENGINE_PUMPS=false, 0 switched on): 320 MB.
cga_sched_floor_mb() {
  local on="${1:-0}" base="${2:-${CGA_MEM_CLOCK_BASE_MB:-64}}" per="${3:-${CGA_MEM_CLOCK_MB_PER_PROCESS:-64}}" floor
  [ "$on" -ge 0 ] 2>/dev/null || on=0
  floor=$(( base + (on + 2) * per ))
  [ "$floor" -lt $(( base + 4 * per )) ] && floor=$(( base + 4 * per ))
  printf '%s' "$floor"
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
#   app        280   200    2048     php-fpm; the entrypoint sizes its workers from this cap. The need is
#                                    the smallest pool it starts (cga_app_light_need_mb)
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
  local needs=(128 "$(cga_app_light_need_mb)" 128 192 48 24)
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

# cga_disk_source <folder>
# The mount source of the disk that holds the folder, such as /dev/mmcblk0p2. A folder that is not
# made yet is read through its nearest parent that exists: on a blank Raspberry Pi the Docker data
# folder is absent until Docker starts, and findmnt gives no answer for an absent path (Discovery,
# 2026-12-22: the SD card was not seen). Prints nothing when it cannot be read.
cga_disk_source() {
  local d="$1"
  case "$d" in /*) ;; *) return 0 ;; esac
  command -v findmnt >/dev/null 2>&1 || return 0
  while [ ! -e "$d" ] && [ "$d" != "/" ]; do
    d="${d%/*}"; [ -n "$d" ] || d="/"
  done
  findmnt -n -o SOURCE --target "$d" 2>/dev/null | head -n 1
  return 0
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
# the internet), else the first address of the host that is not one of Docker, else the address of en0 on macOS.
# CGA_LAN_IP overrides. Prints nothing when no address can be read. It opens no connection.
cga_lan_ip() {
  local ip="${CGA_LAN_IP:-}"
  [ -n "$ip" ] || ip="$( (ip -4 -o route get 1.1.1.1 2>/dev/null | sed -n 's/.* src \([0-9.]*\).*/\1/p') || true)"
  # With no network only the bridges of Docker have an address. That is no address for another device.
  [ -n "$ip" ] || ip="$( (ip -4 -o addr show scope global 2>/dev/null | awk '$2 !~ /^(docker|br-|veth)/ { sub("/.*", "", $4); print $4; exit }') || true)"
  if [ -z "$ip" ] && ! command -v ip >/dev/null 2>&1; then ip="$( (hostname -I 2>/dev/null | awk '{print $1}') || true)"; fi
  [ -n "$ip" ] || ip="$( (ipconfig getifaddr en0 2>/dev/null) || true)"
  case "$ip" in ''|*[!0-9.]*) return 0 ;; esac
  printf '%s' "$ip"
}
