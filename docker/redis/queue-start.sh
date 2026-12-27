#!/bin/sh
# The start of the queue store (fc_redis_queue).
#
# A power cut can leave a broken end in the file of the queue: the file system made the file longer, and the
# bytes of the last second never came to the disk. Redis repairs a file that is too short by itself. It does not
# start with a broken end, at no later start either, and then every page of the box answers 500 (power cut on
# the test PC, 2026-12-27). So this start checks the file first and cuts the broken end off. The file as it was
# stays beside it (one copy). A file that cannot be repaired is put aside and the queue starts empty: the box
# works again, and the clocks of the box put their regular work in the queue again.
D="${QUEUE_DATA:-/data}"
A="$D/appendonlydir"
M="$A/appendonly.aof.manifest"

say() { echo "[queue-start] $*"; }
# The list of the queue files must name its files: the repair would cut a broken list down to nothing and call it good.
listed() { grep -aq '^file .* type i' "$M"; }
good() { listed && redis-check-aof "$M" >/dev/null 2>&1; }

if [ -f "$M" ] && ! good; then
  say "the queue file has a broken end (a power cut does this); it is repaired now"
  rm -rf "$D/appendonly.before-repair"
  cp -a "$A" "$D/appendonly.before-repair" 2>/dev/null || say "no room for a copy of the file as it was"
  listed && yes | redis-check-aof --fix "$M" 2>&1 | tail -n 3
  if good; then
    say "repaired"
  else
    rm -rf "$D/appendonly.broken"
    mv "$A" "$D/appendonly.broken" && say "it cannot be repaired: put aside, the queue starts empty"
  fi
fi
[ "${QUEUE_CHECK_ONLY:-}" = 1 ] && exit 0
exec docker-entrypoint.sh redis-server "$@"
