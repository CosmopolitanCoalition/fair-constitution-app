#!/bin/sh
# Lane home-shares (W-0729): runs the Samba server with the settings the node writes.
#
# /config holds three files the node makes (php artisan folders:generate):
#   smb.conf    the server settings and the shares
#   smbpasswd   one line per sign-in with the NT hash of its share password
#   users       "name number" per line
# Every 15 seconds this script compares them with what runs. It makes one account per sign-in
# (no shell, no home folder), removes the accounts of sign-ins that are gone, and reloads the
# server. When a sign-in is removed the server restarts, so an open connection of that person ends.
set -eu

CONFIG=/config
GROUP_ID="${FOLDERS_GROUP_ID:-33}"
STATE=/run/folders
mkdir -p "$STATE" /var/lib/samba/private /var/log/samba

# The group the node and the server share, with the number the node's files use.
if ! getent group nodefiles >/dev/null 2>&1; then
    existing="$(getent group "$GROUP_ID" | cut -d: -f1 || true)"
    if [ -n "$existing" ]; then
        delgroup "$existing" >/dev/null 2>&1 || true
    fi
    addgroup -g "$GROUP_ID" nodefiles
fi

# When Docker made the shares folder (it did not exist on the box yet), root owns it and the node
# cannot make folders in it. The shared group gets write on it, so the node can.
if [ -d /shares ] && [ "$(stat -c %u /shares)" = "0" ]; then
    chgrp nodefiles /shares && chmod 2770 /shares || true
fi

sync_users() {
    : > "$STATE/want"
    if [ -f "$CONFIG/users" ]; then
        while read -r name uid; do
            # Only names and numbers of the form the node makes are used.
            case "$name" in
                ''|*[!a-z0-9-]*) continue ;;
            esac
            case "$uid" in
                ''|*[!0-9]*) continue ;;
            esac
            if id "$name" >/dev/null 2>&1; then
                # An account of the image with this name and another number is never used or removed.
                if [ "$(id -u "$name")" != "$uid" ]; then
                    echo "Skipped $name: an account of the image has that name."
                    continue
                fi
            elif ! adduser -D -H -h /nonexistent -s /sbin/nologin -u "$uid" -G nodefiles "$name"; then
                echo "Could not make the account $name."
                continue
            fi
            echo "$name" >> "$STATE/want"
        done < "$CONFIG/users"
    fi
    removed=0
    if [ -f "$STATE/have" ]; then
        while read -r name; do
            if ! grep -qx "$name" "$STATE/want"; then
                deluser "$name" >/dev/null 2>&1 || true
                removed=1
            fi
        done < "$STATE/have"
    fi
    cp "$STATE/want" "$STATE/have"
    return $removed
}

start_server() {
    smbd --foreground --no-process-group --debug-stdout &
    echo $! > "$STATE/pid"
}

stamp() {
    cat "$CONFIG/smb.conf" "$CONFIG/smbpasswd" "$CONFIG/users" 2>/dev/null | md5sum | cut -d' ' -f1
}

until [ -f "$CONFIG/smb.conf" ]; do
    echo "Waiting for the node to write the share settings."
    sleep 15
done

sync_users || true
cp "$CONFIG/smb.conf" /etc/samba/smb.conf
last="$(stamp)"
start_server

while true; do
    sleep 15
    now="$(stamp)"
    if ! kill -0 "$(cat "$STATE/pid")" 2>/dev/null; then
        start_server
    fi
    if [ "$now" = "$last" ]; then
        continue
    fi
    cp "$CONFIG/smb.conf" /etc/samba/smb.conf
    if sync_users; then
        smbcontrol smbd reload-config || true
    else
        kill "$(cat "$STATE/pid")" 2>/dev/null || true
        sleep 2
        start_server
    fi
    last="$now"
done
