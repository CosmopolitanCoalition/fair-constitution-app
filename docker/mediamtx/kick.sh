#!/bin/sh
# Disconnects the tool that sends to one path of this stream server, for example live/<id>.
auth=$(printf 'relay:%s' "$STREAM_SERVER_SECRET" | base64 | tr -d '\n')
api=http://127.0.0.1:9997/v3/rtmpconns
for c in $(wget -q -T 5 -O - --header "Authorization: Basic $auth" "$api/list" | tr '{' '\n' | grep "$1" | sed -n 's/.*"id":"\([0-9a-f-]*\)".*/\1/p'); do
    wget -q -T 5 -O /dev/null --header "Authorization: Basic $auth" --post-data '' "$api/kick/$c"
done
