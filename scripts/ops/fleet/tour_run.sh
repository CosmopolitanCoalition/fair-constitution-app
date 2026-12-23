#!/usr/bin/env bash
# tour_run.sh - the desk plays the grand tour on the screen of a box, in parts (work row W-1024).
#
# tour_screen.mjs plays and records. This file does what stands around it: the lock of the display,
# the desk driver port, the tunnel, the start of the display again, and the way back. The way back
# runs after every part, also when a part fails: the settings file of the display is put back as it
# was, the display starts on its normal page, no port stays open, the lock is gone.
#
#   TOUR_BOX="ssh <options> <box>" TOUR_OUT=<folder> bash scripts/ops/fleet/tour_run.sh parts [<from>]
#   TOUR_BOX=... TOUR_OUT=... bash scripts/ops/fleet/tour_run.sh list <stop> [<stop> ...]
#   TOUR_BOX=... bash scripts/ops/fleet/tour_run.sh up | down
#
#   parts   the whole tour from <from> (first-start). The display is given back for TOUR_REST seconds
#           after every TOUR_BATCH guides. The run goes on where the part before it ended.
#   list    only these guides, one after another, in one part
#   up      take the display and open the tunnel, for work by hand. down gives it back.
#
# Settings: TOUR_PORT the local end of the tunnel (9247), TOUR_BATCH (20), TOUR_REST (900),
# TOUR_STALL (330), TOUR_OWNER the name in the lock (tours), TOUR_SOUND quiet or speakers (quiet:
# the voice plays into a silent output of the box, so a night run wakes no person).
# A file named `stop` in TOUR_OUT ends the run after the part that plays (list: after the guide that plays).
set -u
here=$(cd "$(dirname "$0")" && pwd)
: "${TOUR_BOX:?the ssh command of the box, for example: ssh -o BatchMode=yes box.example.org}"
port=${TOUR_PORT:-9247}; batch=${TOUR_BATCH:-20}; rest=${TOUR_REST:-900}; stall=${TOUR_STALL:-330}
owner=${TOUR_OWNER:-tours}; sound=${TOUR_SOUND:-quiet}; out=${TOUR_OUT:-.}
tunnel=""

# shellcheck disable=SC2086
on_box() { timeout "${1}" $TOUR_BOX "bash -s -- $owner $sound" < "$2"; }

box_up=$(mktemp); box_down=$(mktemp)
cat > "$box_up" <<'BOX'
lock=~/.desk-lock-display; conf=~/.config/statecraft-kiosk
mkdir "$lock" 2>/dev/null || { echo "held by $(cat "$lock/owner" 2>/dev/null)"; exit 9; }
echo "$1" > "$lock/owner"
export XDG_RUNTIME_DIR=/run/user/$(id -u); SWAYSOCK=$(ls "$XDG_RUNTIME_DIR"/sway-ipc.*.sock | head -1); export SWAYSOCK
[ ! -e "$conf/kiosk.conf" ] || cp -p "$conf/kiosk.conf" "$lock/kiosk.conf"
printf '\nKIOSK_DRIVE_PORT=9222\n' >> "$conf/kiosk.conf"
sink=""
if [ "$2" = quiet ]; then
  pw-cli create-node adapter '{ factory.name=support.null-audio-sink node.name=tourquiet node.description=tourquiet media.class=Audio/Sink object.linger=true audio.position=[FL,FR] }' >/dev/null
  sink="env PULSE_SINK=tourquiet"
fi
swaymsg "workspace 1; exec $sink sh ~/statecraft-voice/app/kiosk/kiosk.sh statecraft" >/dev/null
n=0; while [ $n -lt 30 ]; do ss -ltn | grep -q '127.0.0.1:9222' && { echo up; exit 0; }; sleep 2; n=$((n + 1)); done
echo "the desk driver port did not open"; exit 1
BOX
cat > "$box_down" <<'BOX'
lock=~/.desk-lock-display; conf=~/.config/statecraft-kiosk
[ "$(cat "$lock/owner" 2>/dev/null)" = "$1" ] || { echo "the lock is not ours"; exit 9; }
export XDG_RUNTIME_DIR=/run/user/$(id -u); SWAYSOCK=$(ls "$XDG_RUNTIME_DIR"/sway-ipc.*.sock | head -1); export SWAYSOCK
if [ -e "$lock/kiosk.conf" ]; then cp -p "$lock/kiosk.conf" "$conf/kiosk.conf"; else rm -f "$conf/kiosk.conf"; fi
swaymsg "workspace 1; exec sh ~/statecraft-voice/app/kiosk/kiosk.sh statecraft" >/dev/null
sleep 20
for i in $(pw-dump | python3 -c "import json,sys;print(*[o['id'] for o in json.load(sys.stdin) if (o.get('info') or {}).get('props',{}).get('node.name')=='tourquiet'])"); do pw-cli destroy "$i"; done
left=$(ss -ltn | grep -c '127.0.0.1:9222')
rm -r "$lock"
echo "down, ports left open: $left"
[ "$left" = 0 ]
BOX

up() {
  local said code
  said=$(on_box 120 "$box_up"); code=$?
  echo "$said"
  [ $code -eq 0 ] || { [ $code -eq 9 ] || on_box 90 "$box_down"; return $code; }
  # The local port can be open for other work of the desk. Then this tunnel ends at once, and the next port is tried:
  # a run never goes over the tunnel of another run, because both would steer one page.
  local tries=0
  while [ $tries -lt 10 ]; do
    # shellcheck disable=SC2086
    $TOUR_BOX -N -o ExitOnForwardFailure=yes -L "127.0.0.1:$port:127.0.0.1:9222" >/dev/null 2>&1 &
    tunnel=$!
    sleep 12
    ! kill -0 "$tunnel" 2>/dev/null || { echo "$tunnel" > "$out/tunnel.pid"; echo "tunnel on $port"; return 0; }
    port=$((port + 1)); tries=$((tries + 1))
  done
  tunnel=""; echo "no free local port for the tunnel"
  on_box 90 "$box_down"
  return 1
}
down() {
  # `down` by hand is another call than `up`: the number of the tunnel is in the folder.
  [ -n "$tunnel" ] || tunnel=$(cat "$out/tunnel.pid" 2>/dev/null)
  [ -z "$tunnel" ] || kill "$tunnel" 2>/dev/null
  tunnel=""; rm -f "$out/tunnel.pid"
  on_box 90 "$box_down"
}
take() { # the display can be with another lane: ask again every 2 minutes
  local code
  while :; do
    up; code=$?
    [ $code -eq 9 ] || return $code
    sleep 120
  done
}
play() { node "$here/tour_screen.mjs" --port "$port" --stall "$stall" --out "$out/tour.jsonl" "$@"; }
lines() { if [ -e "$out/tour.jsonl" ]; then wc -l < "$out/tour.jsonl"; else echo 0; fi; }
finish() { rm -f "$box_up" "$box_down"; }
trap finish EXIT
held=""
trap '[ -z "$held" ] || down; exit 130' INT TERM

case "${1:-}" in
  up) up ;;
  down) down ;;
  list)
    shift; take || exit 1; held=1
    for stop in "$@"; do [ ! -e "$out/stop" ] || break; play --from "$stop" --only | head -n 1; done
    down ;;
  parts)
    from=${2:-first-start}; tries=0
    while [ -n "$from" ]; do
      take || exit 1
      held=1; before=$from; was=$(lines)
      last=$(play --from "$from" --guides "$batch" --minutes 600 | tee -a "$out/tour.log" | tail -n 1)
      n=$(($(lines) - was)); next=$(printf '%s' "$last" | sed -n 's/.*"next":"\([^"]*\)".*/\1/p')
      case "$last" in
        *'"ended":true'*) from="" ;;
        *) # A run that broke off names no next guide: the same guide starts again, three times at most.
          if [ -n "$next" ] && [ "$next" != "$from" ]; then from=$next; tries=0; else tries=$((tries + 1)); fi ;;
      esac
      down; held=""
      [ $tries -lt 3 ] || { echo "no way on from $from"; exit 1; }
      [ ! -e "$out/stop" ] || { echo "stopped, next $from"; exit 0; }
      [ -z "$from" ] || { echo "$(date +%T) $n guides from $before, next $from, the display is free for $rest s"; sleep "$rest"; }
    done
    echo "the tour is over" ;;
  *) sed -n '2,24p' "$0"; exit 2 ;;
esac
