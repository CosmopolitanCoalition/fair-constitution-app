#!/bin/sh
# Asks the app which broadcasts to carry, every two seconds. Each broadcast is one ffmpeg process:
# it reads the browser's stream from a pipe (or another tool's stream from this server), encodes it
# once, and sends it to every chosen place. A broadcast that leaves the list is stopped.
APP="${STREAM_SERVER_APP:-http://nginx}"
PIPES="${STREAM_SERVER_PIPES:-/pipes}"
RUN=/tmp/carry
mkdir -p "$RUN" "$PIPES"

carry() { # id source width height kbit outputs
    id="$1"; src="$2"; w="$3"; h="$4"; kb="$5"; out="$6"
    if [ "$src" = "push" ]; then
        in="-rtsp_transport tcp -i rtsp://relay:${STREAM_SERVER_SECRET}@127.0.0.1:8554/live/$id"
    else
        fifo="$PIPES/$id.fifo"
        [ -p "$fifo" ] || { rm -f "$fifo"; mkfifo -m 666 "$fifo"; }
        exec 3<>"$fifo"   # held open, so the reader never sees an end between pieces
        in="-fflags +genpts -i $fifo"
    fi
    # shellcheck disable=SC2086
    exec ffmpeg -hide_banner -loglevel warning $in \
        -map 0:v:0 -map 0:a:0? \
        -vf "scale=$w:$h:force_original_aspect_ratio=decrease,pad=$w:$h:(ow-iw)/2:(oh-ih)/2,format=yuv420p" \
        -c:v libx264 -preset veryfast -tune zerolatency -r 30 -g 60 -keyint_min 60 -sc_threshold 0 \
        -b:v "${kb}k" -maxrate "${kb}k" -bufsize "$((kb * 2))k" \
        -c:a aac -b:a 160k -ar 48000 -ac 2 -flags +global_header \
        -f tee "$out"
}

while true; do
    running=""
    for f in "$RUN"/*.pid; do
        [ -f "$f" ] || continue
        id=$(basename "$f" .pid)
        if kill -0 "$(cat "$f")" 2>/dev/null; then running="$running,$id"; else rm -f "$f"; fi
    done
    jobs=$(wget -q -T 5 -O - --header "X-Broadcast-Secret: ${STREAM_SERVER_SECRET}" "$APP/internal/broadcast/jobs?running=${running#,}") || { sleep 2; continue; }
    wanted=""
    tab=$(printf '\t')
    echo "$jobs" | while IFS="$tab" read -r id src w h kb out; do
        [ -n "$id" ] || continue
        echo "$id" >> "$RUN/wanted.new"
        if [ ! -f "$RUN/$id.pid" ]; then
            ( carry "$id" "$src" "$w" "$h" "$kb" "$out" ) >> "$RUN/$id.log" 2>&1 &
            echo $! > "$RUN/$id.pid"
        fi
    done
    touch "$RUN/wanted.new"
    for f in "$RUN"/*.pid; do
        [ -f "$f" ] || continue
        id=$(basename "$f" .pid)
        if ! grep -qx "$id" "$RUN/wanted.new"; then
            kill "$(cat "$f")" 2>/dev/null
            rm -f "$f" "$RUN/$id.log" "$PIPES/$id.fifo"
        fi
    done
    rm -f "$RUN/wanted.new"
    sleep 2
done
