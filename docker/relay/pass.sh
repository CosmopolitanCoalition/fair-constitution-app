#!/bin/sh
# The stream passer of the relay (W-0499, W-0506). It runs HAProxy and loads the settings file again
# when the app wrote a new one: a new ceiling, or the begin or end of the hours of a relay offer.
# A file that does not read well is not loaded. The old settings stay in force then.
FILE="${PASS_FILE:-/usr/local/etc/haproxy/haproxy.cfg}"
EVERY="${PASS_CHECK_SECONDS:-10}"

haproxy -W -db -f "$FILE" &
MAIN=$!
trap 'kill -USR1 "$MAIN" 2>/dev/null; wait "$MAIN"; exit 0' TERM INT USR1

last=$(cksum < "$FILE")
while kill -0 "$MAIN" 2>/dev/null; do
    sleep "$EVERY" &
    wait $!
    now=$(cksum < "$FILE" 2>/dev/null) || continue
    if [ "$now" != "$last" ]; then
        if haproxy -c -q -f "$FILE"; then
            last=$now
            kill -USR2 "$MAIN"
            echo "The relay settings changed. The new settings are loaded."
        else
            echo "The new relay settings do not read well. The old settings stay in force."
            last=$now
        fi
    fi
done
wait "$MAIN"
