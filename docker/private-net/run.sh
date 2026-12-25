#!/bin/sh
# The client of the private network (W-1112). It runs the Tailscale client against the meeting point of the
# linked boxes, never against the servers of the Tailscale company.
#
# The app writes in the folder /net:
#   server     the https address of the meeting point to use, or an empty line: be on no network
#   front      the service of this box that answers the name of the meeting point, when it runs on this box
#   name       the name of this box on the network
#   exit       "on": this box offers itself as the way out to the internet. The rules of the meeting point say who may use it.
#   join.key   a key that works once. It is deleted right after its use and is never printed.
# This script writes peers.json there: which key stands behind each address on the network. The app checks it
# before it sends a message. It holds public keys only.
# It also writes state.json there: {"at", "state", "server", "address"}.
#   off  no network is chosen    waiting  it needs a key    joining  it is on its way    on  it is on the network
NET="${NET_DIR:-/net}"
EVERY="${NET_CHECK_SECONDS:-10}"
SOCKET="${NET_SOCKET:-/tmp/private-net.sock}"
STATE="$NET/state"
ts() { tailscale --socket="$SOCKET" "$@"; }
line() { head -n 1 "$NET/$1" 2>/dev/null | tr -d '\r\n'; }

mkdir -p "$STATE" && chmod 700 "$STATE"
# The private network ends in this container: no right on the network of the box is needed. Port 1055
# carries the messages of the app out. Only the services of this box reach it.
# The client hands what arrives from the private network to 127.0.0.1. So port 1055 must not answer there: a
# meeting point that sets wrong rules would else reach every service of this box through it.
SELF="${NET_SELF:-$(hostname -i 2>/dev/null | tr ' ' '\n' | grep -E '^[0-9]+(\.[0-9]+){3}$' | grep -vE '^(127|0)\.' | head -n 1)}"
[ -n "$SELF" ] || { echo "private-net: this container has no address in the box network yet. It starts again."; sleep 5; exit 1; }
tailscaled --tun=userspace-networking --statedir="$STATE" --state="$STATE/client.state" --socket="$SOCKET" \
    --socks5-server="$SELF:1055" --no-logs-no-support >/dev/null 2>&1 &
MAIN=$!
trap 'kill "$MAIN" 2>/dev/null; wait "$MAIN"; exit 0' TERM INT

say() {
    # The file is put in place in one step, so the app never reads half of it.
    printf '{"at":%s,"state":"%s","server":"%s","address":"%s"}\n' "$(date +%s)" "$1" "$want" "$2" > "$NET/.state.json" \
        && chmod 644 "$NET/.state.json" && mv "$NET/.state.json" "$NET/state.json"
}

leave() {
    ts logout >/dev/null 2>&1
    rm -f "$STATE/used"
}

# On the box of the meeting point its name leads inside the box, not around the router.
own_front() {
    front=$(line front)
    host=${want#https://}
    [ -n "$front" ] && [ -n "$host" ] || return 0
    address=$(getent hosts "$front" | awk '{print $1; exit}')
    [ -n "$address" ] || return 0
    HOSTS="${NET_HOSTS:-/etc/hosts}"
    grep -qxF "$address $host" "$HOSTS" 2>/dev/null && return 0
    kept=$(grep -vF " $host" "$HOSTS" 2>/dev/null)
    printf '%s\n%s %s\n' "$kept" "$address" "$host" > "$HOSTS"
}

while kill -0 "$MAIN" 2>/dev/null; do
    want=$(line server)
    # Only "https://" and a plain name is taken.
    case "$want" in https://?*) ;; *) want="" ;; esac
    case "${want#https://}" in *[!A-Za-z0-9.-]*) want="" ;; esac
    used=$(cat "$STATE/used" 2>/dev/null)
    if [ -z "$want" ]; then
        [ -n "$used" ] && leave
        rm -f "$NET/join.key"
        say off ""
    else
        own_front
        # Another meeting point: the old network is left first.
        [ -n "$used" ] && [ "$used" != "$want" ] && leave && used=""
        out=false
        [ "$(line exit)" = on ] && out=true
        if [ -s "$NET/join.key" ]; then
            say joining ""
            if ts up --login-server="$want" --auth-key="file:$NET/join.key" --hostname="$(line name)" \
                --accept-dns=false --accept-routes=false --advertise-exit-node="$out" --force-reauth --timeout=60s >/dev/null 2>&1; then
                printf '%s\n' "$want" > "$STATE/used"
                printf '%s\n' "$out" > "$STATE/exit"
                used=$want
                echo "private-net: this box is on the private network."
            else
                echo "private-net: the key did not work. A new one is asked for."
            fi
            rm -f "$NET/join.key"
        fi
        backend=$(ts status --json --peers=false 2>/dev/null | sed -n 's/^ *"BackendState": *"\([A-Za-z]*\)".*/\1/p' | head -n 1)
        address=$(ts ip -4 2>/dev/null | head -n 1 | tr -cd '0-9.')
        if [ -z "$used" ] || [ "$backend" = "NeedsLogin" ]; then
            say waiting ""
        elif [ "$backend" = "Running" ] && [ -n "$address" ]; then
            ts status --json > "$NET/.peers.json" 2>/dev/null && chmod 644 "$NET/.peers.json" && mv "$NET/.peers.json" "$NET/peers.json"
            say on "$address"
            # The owner changed the way out to the internet.
            [ "$(cat "$STATE/exit" 2>/dev/null || echo false)" = "$out" ] \
                || { ts set --advertise-exit-node="$out" >/dev/null 2>&1 && printf '%s\n' "$out" > "$STATE/exit"; }
        else
            say joining ""
        fi
    fi
    sleep "$EVERY" &
    wait $!
done
wait "$MAIN"
