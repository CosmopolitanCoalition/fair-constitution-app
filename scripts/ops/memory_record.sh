#!/bin/sh
# The memory record of a small box (W-0806): a line each 10 minutes for one day, with the screen and the
# voice loop on. Run on the box, as the account of the screen and the voice loop. No administrator access.
#
#   sh scripts/ops/memory_record.sh start  FILE     start the record as a background user service
#   sh scripts/ops/memory_record.sh report FILE     read the record: PASS, FAIL or RUNNING
#   sh scripts/ops/memory_record.sh stop            stop the record. The file stays.
#
# The limit is the one the box acts on: earlyoom stops a program when the available memory AND the free swap
# are both at 10 percent or less. earlyoom counts the available memory as a share of the memory that programs
# can use (available + anonymous pages), so this script does the same.
# Memory is read each 30 seconds. A line holds the values now and the lowest shares since the line before.
# The columns, with a tab between them:
#   time  uptime_s  available_mb  swap_used_mb  low_available_pct  low_swap_free_pct
#   screen_mb  screen_pid  voice_mb  voice_pid  oom_kills
# screen_mb and voice_mb are the shares of the programs in real memory (PSS, or the program's
# own pages when the system does not show its share). A pid 0 means "not running".
# The file holds numbers and times only.
#
# Settings: MEMORY_RECORD_EVERY (seconds between lines, 600), MEMORY_RECORD_SAMPLE (30),
#   MEMORY_RECORD_HOURS (24), MEMORY_RECORD_LIMIT (percent, 10), MEMORY_RECORD_SCREEN (chromium),
#   MEMORY_RECORD_VOICE (statecraft_voice), MEMORY_RECORD_PROC (/proc).
# Exit code: 0 PASS or done, 1 FAIL, 2 a wrong call, 3 RUNNING (the day is not over).
set -u
every="${MEMORY_RECORD_EVERY:-600}"; sample="${MEMORY_RECORD_SAMPLE:-30}"
hours="${MEMORY_RECORD_HOURS:-24}"; limit="${MEMORY_RECORD_LIMIT:-10}"
screen="${MEMORY_RECORD_SCREEN:-chromium}"; voice="${MEMORY_RECORD_VOICE:-statecraft_voice}"
proc="${MEMORY_RECORD_PROC:-/proc}"
unit=statecraft-memory-record
for n in "$every" "$sample" "$hours" "$limit"; do
  case "$n" in ''|*[!0-9]*|0) echo "memory_record: a setting is not a whole number above 0: $n" >&2; exit 2 ;; esac
done
cmd="${1:-}"; file="${2:-}"
case "$cmd" in
  stop) ;;
  start|loop|report) [ -n "$file" ] || { echo "memory_record: name the file." >&2; exit 2; } ;;
  *) sed -n '2,8p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac

# "available_mb swap_used_mb available_pct swap_free_pct". A box with no swap has 0 percent free swap.
memory_now() {
  awk '{ v[$1] = $2 } END {
    a = v["MemAvailable:"]; t = v["SwapTotal:"]; f = v["SwapFree:"]; u = a + v["AnonPages:"]
    printf "%d %d %.1f %.1f\n", a / 1024, (t - f) / 1024, u ? 100 * a / u : 0, t ? 100 * f / t : 0 }' "$proc/meminfo"
}
# The oldest program of this name and the real memory of all of them: "mb pid".
programs() {
  _p=$(pgrep -f "$1" | grep -vx "$$" | sort -n)
  [ -n "$_p" ] || { echo "0 0"; return; }
  # The main program of the browser and its helpers do not show their share. Their own pages (RssAnon) count then.
  _kb=$(for _i in $_p; do
      cat "$proc/$_i/smaps_rollup" 2>/dev/null | grep '^Pss:' || grep '^RssAnon:' "$proc/$_i/status" 2>/dev/null
    done | awk '{ s += $2 } END { print int(s / 1024) }')
  echo "$_kb $(echo "$_p" | head -n 1)"
}

if [ "$cmd" = stop ]; then systemctl --user stop "$unit.service"; exit; fi

if [ "$cmd" = start ]; then
  [ ! -e "$file" ] || { echo "memory_record: $file is there already. Give a new name." >&2; exit 2; }
  dir=$(cd "$(dirname "$file")" && pwd) || exit 2
  self="$(cd "$(dirname "$0")" && pwd)/$(basename "$0")"
  systemd-run --user --quiet --collect --unit="$unit" --nice=10 \
    -E MEMORY_RECORD_EVERY="$every" -E MEMORY_RECORD_SAMPLE="$sample" -E MEMORY_RECORD_HOURS="$hours" \
    -E MEMORY_RECORD_SCREEN="$screen" -E MEMORY_RECORD_VOICE="$voice" \
    /bin/sh "$self" loop "$dir/$(basename "$file")" || exit 1
  echo "The record runs as the user service $unit.service. File: $dir/$(basename "$file")"
  exit 0
fi

if [ "$cmd" = loop ]; then
  start=$(date +%s); end=$((start + hours * 3600)); next=$start; low_a=100; low_s=100
  while :; do
    set -- $(memory_now)
    low_a=$(awk -v a="$low_a" -v b="$3" 'BEGIN { print (b < a) ? b : a }')
    low_s=$(awk -v a="$low_s" -v b="$4" 'BEGIN { print (b < a) ? b : a }')
    now=$(date +%s)
    if [ "$now" -ge "$next" ]; then
      printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$(date '+%Y-%m-%dT%H:%M:%S%z')" \
        "$(cut -d. -f1 "$proc/uptime")" "$1" "$2" "$low_a" "$low_s" $(programs "$screen") $(programs "$voice") \
        "$(awk '$1 == "oom_kill" { print $2 }' "$proc/vmstat")" >> "$file" || exit 1
      low_a=100; low_s=100; next=$((next + every))
      [ "$now" -lt "$end" ] || exit 0
    fi
    sleep "$sample"
  done
fi

[ -r "$file" ] || { echo "memory_record: cannot read $file" >&2; exit 2; }
awk -F '\t' -v limit="$limit" -v every="$every" -v hours="$hours" '
  NF == 11 {
    n++
    if (n == 1) { up0 = $2; oom0 = $11; first = $1; min_a = $3; low_a = $5; low_s = $6 }
    else {
      if ($2 < up) boots++
      else if ($2 - up > 2 * every) gaps++
      if ($8 != sp) sr++
      if ($10 != vp) vr++
    }
    up = $2; last = $1; sp = $8; vp = $10
    if ($3 < min_a) min_a = $3
    if ($5 < low_a) low_a = $5
    if ($6 < low_s) low_s = $6
    if ($4 > max_s) max_s = $4
    if ($5 <= limit && $6 <= limit) over++
    if ($8 == 0) soff++
    if ($10 == 0) voff++
    if ($11 != oom0) oom = 1
  }
  END {
    if (!n) { print "FAIL: the file has no line"; exit 1 }
    span = up - up0
    printf "%d lines from %s to %s.\n", n, first, last
    printf "Lowest available memory: %d MB on a line, %.1f percent between lines. Most swap used: %d MB. Lowest free swap: %.1f percent.\n", min_a, low_a, max_s, low_s
    printf "Screen: %d starts again, %d lines off. Voice loop: %d starts again, %d lines off.\n", sr, soff, vr, voff
    if (over) bad = bad " " over " lines at the limit;"
    if (oom) bad = bad " the system stopped a program for memory;"
    if (soff) bad = bad " the screen was off;"
    if (voff) bad = bad " the voice loop was off;"
    if (boots) bad = bad " the box started again;"
    if (gaps) bad = bad " " gaps " gaps;"
    if (bad != "") { sub(/;$/, "", bad); print "FAIL:" bad; exit 1 }
    if (span < hours * 3600 - every) { printf "RUNNING: %.1f of %d hours\n", span / 3600, hours; exit 3 }
    print "PASS"
  }' "$file"
