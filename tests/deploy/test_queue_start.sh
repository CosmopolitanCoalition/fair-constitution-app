#!/bin/sh
# The queue store repairs its file after a power cut (docker/redis/queue-start.sh). Needs Docker and the image
# redis:7.4-alpine; without them the test says so and ends well. Run: sh tests/deploy/test_queue_start.sh
export MSYS_NO_PATHCONV=1
IMG=redis:7.4-alpine
docker image inspect "$IMG" >/dev/null 2>&1 || { echo "SKIP: no Docker or no $IMG here"; exit 0; }
HERE=$(cd "$(dirname "$0")/../.." && (pwd -W 2>/dev/null || pwd))
C="queue-start-test-$$"
cleanup() { docker rm -f "$C" >/dev/null 2>&1; docker volume rm "$C" >/dev/null 2>&1; }
trap cleanup EXIT INT TERM
FAIL=0
ok() { echo "ok   $1"; }
bad() { echo "FAIL $1"; FAIL=1; }
start() { # start [old]
  docker rm -f "$C" >/dev/null 2>&1
  if [ "$1" = old ]; then set -- redis-server; else set -- sh /q.sh; fi
  docker run -d --name "$C" --security-opt no-new-privileges:true -v "$C:/data" -v "$HERE/docker/redis/queue-start.sh:/q.sh:ro" "$IMG" "$@" --appendonly yes >/dev/null
  i=0; while [ $i -lt 20 ]; do [ "$(docker exec "$C" redis-cli ping 2>/dev/null)" = PONG ] && return 0; sleep 0.5; i=$((i + 1)); [ "$(docker inspect -f '{{.State.Running}}' "$C")" = true ] || return 1; done
  return 1
}
in_data() { docker run --rm -v "$C:/data" "$IMG" sh -c "$1"; }
cli() { docker exec "$C" redis-cli "$@" | tr -d '\r'; }

start && ok "a new box starts" || bad "a new box starts"
i=0; while [ $i -lt 40 ]; do echo "RPUSH jobs job-$i"; i=$((i + 1)); done | docker exec -i "$C" redis-cli >/dev/null
sleep 1.5; docker kill "$C" >/dev/null
start && [ "$(cli llen jobs)" = 40 ] && ok "a good file starts with every job" || bad "a good file starts with every job"
in_data 'ls /data' | grep -q before-repair && bad "a good file is left alone" || ok "a good file is left alone"
docker kill "$C" >/dev/null
in_data 'head -c 9000 /dev/zero >> /data/appendonlydir/appendonly.aof.1.incr.aof'
start old && bad "without the repair Redis refuses the file (the fault this test is for)" || ok "without the repair Redis refuses the file (the fault this test is for)"
start && [ "$(cli llen jobs)" = 40 ] && ok "a broken end is cut off, every job is there" || bad "a broken end is cut off, every job is there"
cli rpush jobs after >/dev/null; sleep 1.5; docker kill "$C" >/dev/null
start && [ "$(cli llen jobs)" = 41 ] && ok "it takes new jobs and starts again" || bad "it takes new jobs and starts again"
[ "$(docker exec "$C" stat -c %U /data/appendonlydir/appendonly.aof.manifest)" = redis ] && ok "the file still belongs to the program" || bad "the file still belongs to the program"
docker kill "$C" >/dev/null
in_data 'head -c 300 /dev/zero > /data/appendonlydir/appendonly.aof.manifest'
start && [ "$(cli llen jobs)" = 0 ] && ok "a file that cannot be repaired is put aside, the box starts" || bad "a file that cannot be repaired is put aside, the box starts"
in_data 'ls /data' | grep -q appendonly.broken && ok "the broken file is kept" || bad "the broken file is kept"
[ "$FAIL" = 0 ] && echo "ALL PASSED"; exit "$FAIL"
