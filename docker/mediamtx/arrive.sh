#!/bin/sh
# Work row W-1119: a stream for a call arrives at this server. The server starts this script when the stream begins and
# ends it when the stream stops. The script tells the app every four seconds. The app answers "go", or "stop" when the
# stream was taken out of the call: then the tool that sends it is disconnected. No answer changes nothing.
APP="${STREAM_SERVER_APP:-http://nginx}"
id="${MTX_PATH#in/}"
while true; do
    say=$(wget -q -T 15 -O - --header "X-Broadcast-Secret: ${STREAM_SERVER_SECRET}" --post-data "id=$id" "$APP/internal/broadcast/arrival" 2>/dev/null)
    if [ "$say" = "stop" ]; then
        /bin/sh "${0%/*}/kick.sh" "in/$id"
        exit 0
    fi
    sleep 4
done
