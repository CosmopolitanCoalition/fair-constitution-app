#!/bin/sh
# W-1112: the client script of the private network (docker/private-net/run.sh) with a stand-in for the
# programs tailscale and tailscaled. No network, no docker, no real key.
# Run: sh tests/deploy/test_private_net.sh
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
WS=$(mktemp -d); MAIN=""
trap '[ -n "$MAIN" ] && kill "$MAIN" 2>/dev/null; rm -rf "$WS"' EXIT
mkdir -p "$WS/bin" "$WS/net"
KEY=sample-join-key-for-tests
fails=0
ok() { if [ "$1" = 0 ]; then echo "ok   $2"; else echo "FAIL $2"; fails=$((fails + 1)); fi; }

cat > "$WS/bin/tailscaled" <<'STUB'
#!/bin/sh
echo "tailscaled $*" >> "$WS/calls"
trap 'exit 0' TERM INT
while :; do sleep 1 & wait $!; done
STUB
cat > "$WS/bin/tailscale" <<'STUB'
#!/bin/sh
echo "tailscale $*" >> "$WS/calls"
shift
case "$1" in
    up) for a in "$@"; do case "$a" in --auth-key=file:*) cat "${a#--auth-key=file:}" > "$WS/got";; esac; done
        [ -f "$WS/refuse" ] && exit 1; echo Running > "$WS/backend" ;;
    logout) echo NeedsLogin > "$WS/backend" ;;
    status) printf '{\n  "BackendState": "%s",\n}\n' "$(cat "$WS/backend" 2>/dev/null || echo NeedsLogin)" ;;
    ip) [ "$(cat "$WS/backend" 2>/dev/null)" = Running ] && echo 100.64.0.7 ;;
esac
exit 0
STUB
chmod +x "$WS/bin/tailscaled" "$WS/bin/tailscale"

# Waits up to 20 seconds until the state file holds the text.
until_state() { i=0; while [ $i -lt 40 ]; do grep -q "\"state\":\"$1\"" "$WS/net/state.json" 2>/dev/null && return 0; i=$((i + 1)); sleep 0.5; done; return 1; }

printf '\n' > "$WS/net/server"; echo n-sample > "$WS/net/name"; : > "$WS/net/front"
WS="$WS" PATH="$WS/bin:$PATH" NET_DIR="$WS/net" NET_CHECK_SECONDS=1 NET_SOCKET="$WS/sock" NET_HOSTS="$WS/hosts" NET_SELF=172.20.0.9 sh "$ROOT/docker/private-net/run.sh" > "$WS/out" 2>&1 &
MAIN=$!
until_state off; ok $? "with no network chosen it is off"

echo 'https://bad.example.org/$(id)' > "$WS/net/server"; sleep 2
grep -q '"state":"off"' "$WS/net/state.json"; ok $? "an address that is not a plain name is not used"

echo https://net.oak.example.org > "$WS/net/server"
until_state waiting; ok $? "with a network and no key it waits"
touch "$WS/refuse"; echo "$KEY" > "$WS/net/join.key"; sleep 3
[ ! -e "$WS/net/join.key" ]; ok $? "a key that did not work is deleted"
until_state waiting; ok $? "and it waits for a new one"
rm "$WS/refuse"; echo "$KEY" > "$WS/net/join.key"
until_state on; ok $? "with a good key it is on the network"
grep -q '"address":"100.64.0.7"' "$WS/net/state.json"; ok $? "it says its address"
grep -q '"BackendState": "Running"' "$WS/net/peers.json"; ok $? "it says what it sees on the network, before it says that it is on"
[ ! -e "$WS/net/join.key" ]; ok $? "the key is deleted after its use"
[ "$(cat "$WS/got")" = "$KEY" ]; ok $? "the program read the key from the file"
! grep -q "$KEY" "$WS/out" "$WS/calls" "$WS/net/state.json"; ok $? "the key is in no output and on no command line"
grep -q -- '--login-server=https://net.oak.example.org' "$WS/calls"; ok $? "it signs in at the meeting point of the boxes"
! grep -q 'tailscale.com' "$WS/calls"; ok $? "it uses no address of the Tailscale company"

# What arrives from the private network is handed to 127.0.0.1, so the way out must not answer there.
grep -q -- '--socks5-server=172.20.0.9:1055' "$WS/calls"; ok $? "the way out answers in the box network only, never on every address"
grep -q -- 'up .*--advertise-exit-node=false' "$WS/calls" && ! grep -q -- 'advertise-exit-node=true' "$WS/calls"; ok $? "it is no way out to the internet without the choice of the owner"
! grep -q 'tailscale .* set ' "$WS/calls"; ok $? "nothing is set again while the choice stays"
echo on > "$WS/net/exit"; sleep 3
[ "$(grep -c -- 'set --advertise-exit-node=true' "$WS/calls")" = 1 ]; ok $? "switched on: it says so once"
echo > "$WS/net/exit"; sleep 3
[ "$(grep -c -- 'set --advertise-exit-node=false' "$WS/calls")" = 1 ]; ok $? "switched off: it takes that back once"

echo https://net.pine.example.org > "$WS/net/server"
until_state waiting; ok $? "another meeting point: it leaves the first one and waits for a key"
grep -q 'logout' "$WS/calls"; ok $? "it signed out of the first one"
kill "$MAIN"; wait "$MAIN" 2>/dev/null; MAIN=""
[ $fails = 0 ] && echo "All passed." || { echo "$fails failed."; exit 1; }
