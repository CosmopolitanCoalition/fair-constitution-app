#!/usr/bin/env bash
# test_memory_record.sh - the memory record of a small box (W-0806), scripts/ops/memory_record.sh.
# The loop runs for a moment on a made /proc. The report reads made records. No service is started.
# Run from the repo:  bash tests/deploy/test_memory_record.sh
set -uo pipefail
tool="$(cd "$(dirname "$0")/../.." && pwd)/scripts/ops/memory_record.sh"
t=$(mktemp -d); trap 'rm -rf "$t"' EXIT
fails=0
ok() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: wanted [$2], got [$3]"; fails=$((fails + 1)); fi; }

# day FILE LINES [EDIT]: a record with a line each 600 s; EDIT is awk code that may change a line.
day() {
  awk -v n="$2" 'BEGIN { OFS = "\t"; for (i = 0; i < n; i++) {
    $0 = ""; $1 = "2026-01-01T00:00:00+0000"; $2 = 5000 + i * 600; $3 = 370; $4 = 110; $5 = "60.0"; $6 = "80.0"
    $7 = 420; $8 = 111; $9 = 20; $10 = 222; $11 = 0; '"${3:-}"'; print } }' > "$1"
}
last() { sh "$tool" report "$1" | tail -n 1; }

day "$t/a" 145;                                     ok "a full day under the limit" "PASS" "$(last "$t/a")"
day "$t/b" 3;                                       ok "three lines" "RUNNING: 0.3 of 24 hours" "$(last "$t/b")"
sh "$tool" report "$t/b" >/dev/null;                ok "the exit code while it runs" 3 $?
day "$t/c" 145 'if (i == 70) { $5 = 9; $6 = 8 }';   ok "both shares at the limit" "FAIL: 1 lines at the limit" "$(last "$t/c")"
day "$t/d" 145 'if (i == 70) $5 = 9';               ok "low memory with free swap is not the limit" "PASS" "$(last "$t/d")"
day "$t/e" 145 'if (i > 70) $11 = 1';               ok "a program stopped by the system" "FAIL: the system stopped a program for memory" "$(last "$t/e")"
day "$t/f" 145 'if (i == 9) $8 = 0; if (i == 20) $10 = 0'; ok "a part was off" "FAIL: the screen was off; the voice loop was off" "$(last "$t/f")"
day "$t/g" 145 'if (i > 70) $2 -= 40000';           ok "a new start of the box" "FAIL: the box started again" "$(last "$t/g")"
day "$t/h" 145 'if (i > 70) $2 += 3000';            ok "a gap" "FAIL: 1 gaps" "$(last "$t/h")"
: > "$t/i";                                         ok "an empty file" "FAIL: the file has no line" "$(last "$t/i")"
sh "$tool" start "$t/a" >/dev/null 2>&1;            ok "a record is never written over" 2 $?

# The loop on a made /proc: the shares are counted as earlyoom counts them.
mkdir "$t/proc" "$t/bin"
printf 'MemTotal: 925696 kB\nMemAvailable: 307200 kB\nAnonPages: 102400 kB\nSwapTotal: 204800 kB\nSwapFree: 153600 kB\n' > "$t/proc/meminfo"
echo '5000.10 1.0' > "$t/proc/uptime"; echo 'oom_kill 0' > "$t/proc/vmstat"
mkdir "$t/proc/11" "$t/proc/12" "$t/proc/13"   # 13 does not show its share
printf 'RssFile: 90000 kB\nRssAnon: 20480 kB\n' > "$t/proc/13/status"
echo 'Pss: 102400 kB' > "$t/proc/11/smaps_rollup"; echo 'Pss: 51200 kB' > "$t/proc/12/smaps_rollup"
printf '#!/bin/sh\ncase "$2" in chromium) echo 12; echo 11; echo 13 ;; esac\n' > "$t/bin/pgrep"; chmod +x "$t/bin/pgrep"
PATH="$t/bin:$PATH" MEMORY_RECORD_PROC="$t/proc" MEMORY_RECORD_EVERY=600 MEMORY_RECORD_SAMPLE=1 timeout 4 sh "$tool" loop "$t/live"
ok "one line at the start" 1 "$(wc -l < "$t/live" | tr -d ' ')"
ok "the values of the line" "5000 300 50 75.0 75.0 170 11 0 0 0" "$(cut -f2- "$t/live" | tr '\t' ' ')"

[ "$fails" = 0 ] && echo "All checks passed." || { echo "$fails checks failed."; exit 1; }
