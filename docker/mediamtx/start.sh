#!/bin/sh
# Starts the stream server and, beside it, the loop that carries each broadcast.
/bin/sh /scripts/carry.sh &
exec /mediamtx /config/mediamtx.yml
