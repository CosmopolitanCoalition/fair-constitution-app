#!/bin/sh
# The start script of the TLS service. It starts nginx and then reads /certs/conf/stamp on a timer.
# When the app wrote a new list of names or a renewed certificate, the stamp changes and nginx
# loads the new files. A list that nginx refuses is not loaded: the old one stays in use.
STAMP=/certs/conf/stamp
EVERY="${TLS_RELOAD_SECONDS:-30}"

# A list that nginx refuses at the start: wait for a good one. No port is served meanwhile.
until nginx -t >/dev/null 2>&1; do
    echo "tlsproxy: the list of names is refused. Waiting for a new list."
    sleep "$EVERY"
done
seen="$(cat "$STAMP" 2>/dev/null)"
nginx -g 'daemon off;' &
pid=$!
trap 'kill -TERM "$pid" 2>/dev/null; exit 0' TERM INT

while kill -0 "$pid" 2>/dev/null; do
    sleep "$EVERY" &
    wait $!
    now="$(cat "$STAMP" 2>/dev/null)"
    if [ "$now" != "$seen" ]; then
        if nginx -t >/dev/null 2>&1; then
            nginx -s reload && echo "tlsproxy: the new list of names is loaded."
            seen="$now"
        else
            echo "tlsproxy: the new list of names is refused. The old list stays in use."
        fi
    fi
done
