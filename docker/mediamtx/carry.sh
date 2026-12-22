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
    if [ "$src" != "browser" ]; then
        in="-rtsp_transport tcp -i rtsp://relay:${STREAM_SERVER_SECRET}@127.0.0.1:8554/live/$id"
    else
        fifo="$PIPES/$id.fifo"
        [ -p "$fifo" ] || { rm -f "$fifo"; mkfifo -m 666 "$fifo"; }
        exec 3<>"$fifo"   # held open, so the reader never sees an end between pieces
        in="-fflags +genpts -i $fifo"
    fi
    if [ "$kb" = "0" ]; then # a stream repeated for another box: it is encoded already, so it is copied to every place
        # shellcheck disable=SC2086
        exec ffmpeg -hide_banner -loglevel warning $in -map 0:v:0 -map 0:a:0? -c copy -f tee "$out"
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

# A sender whose broadcast ended is disconnected, so a permission that was withdrawn stops the stream that comes in too.
cut_off() { # id
    auth=$(printf 'relay:%s' "$STREAM_SERVER_SECRET" | base64 | tr -d '\n')
    api=http://127.0.0.1:9997/v3/rtmpconns
    for c in $(wget -q -T 5 -O - --header "Authorization: Basic $auth" "$api/list" | tr '{' '\n' | grep "live/$1" | sed -n 's/.*"id":"\([0-9a-f-]*\)".*/\1/p'); do
        wget -q -T 5 -O /dev/null --header "Authorization: Basic $auth" --post-data '' "$api/kick/$c"
    done
}

pkill ffmpeg 2>/dev/null   # nothing from an earlier run of this loop keeps sending
: > "$RUN/started"
tab=$(printf '\t')

while true; do
    # A broadcast is carried while a process with its id in the command line lives. ffmpeg starts a
    # second process of its own, so a saved process number would point at the wrong one. The id is
    # matched in the input only: another broadcast may name this one as a place it sends to.
    running=""
    while read -r id; do
        [ -n "$id" ] && pgrep -f -- "-i [^ ]*$id" >/dev/null && running="$running,$id"
    done < "$RUN/started"
    jobs=$(wget -q -T 5 -O - --header "X-Broadcast-Secret: ${STREAM_SERVER_SECRET}" "$APP/internal/broadcast/jobs?running=${running#,}") || { sleep 2; continue; }
    : > "$RUN/wanted"
    echo "$jobs" | while IFS="$tab" read -r id src w h kb out; do
        [ -n "$id" ] || continue
        echo "$id" >> "$RUN/wanted"
        if ! pgrep -f -- "-i [^ ]*$id" >/dev/null; then
            grep -qx "$id" "$RUN/started" || echo "$id" >> "$RUN/started"
            ( carry "$id" "$src" "$w" "$h" "$kb" "$out" ) >> "$RUN/$id.log" 2>&1 &
        fi
    done
    while read -r id; do
        [ -n "$id" ] || continue
        if grep -qx "$id" "$RUN/wanted"; then echo "$id"; else
            pkill -f -- "-i [^ ]*$id" 2>/dev/null
            ( cut_off "$id" ) >/dev/null 2>&1 &
            # An encoder that waits on an empty pipe does not act on the first signal.
            ( sleep 2; pkill -9 -f -- "-i [^ ]*$id" 2>/dev/null ) &
            rm -f "$RUN/$id.log" "$PIPES/$id.fifo"
        fi
    done < "$RUN/started" > "$RUN/started.next"
    mv "$RUN/started.next" "$RUN/started"
    sleep 2
done
