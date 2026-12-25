#!/usr/bin/env bash
#
# test_box_firewall_rules.sh - W-1112: the rules of scripts/ops/box_firewall.py on a real kernel.
#
# One container of its own holds four small networks (network namespaces), so nothing on the host changes:
#
#   home     192.168.1.20    a computer at home
#   outside  203.0.113.20    a computer on the internet
#   box      192.168.1.10    this box, with 203.0.113.10 on the same wire
#   inner    172.18.0.2      a container behind br-inner; port 8080 of the box is sent on to it, the way
#                            Docker does it (before the normal firewall of the host sees the packet)
#
#   (1) before      every port answers from everywhere
#   (2) watch       the same, and the tried ports are noted with where they were tried from
#   (3) closed      each port answers from its reach only: the page (container) at home, the secure page
#                   from everywhere, remote sign-in at home, the database and an unlisted port nowhere;
#                   a container is not reached past the box; the box itself and its container reach out
#   (4) a connection that was open before to a closed port ends
#   (5) removed     every port answers again: no other rule of the box was changed
#
# Needs docker and the images python:3.12-slim (any with python3 and apt). It installs nftables and
# iproute2 inside the container. Run from the repo:  bash tests/deploy/test_box_firewall_rules.sh
set -uo pipefail
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"

if [ "${1:-}" != "inside" ]; then
  command -v docker >/dev/null 2>&1 || { echo "SKIP: docker is not here"; exit 0; }
  # A copy on standard input, not a mount: the path of a checkout on Windows needs no translation then.
  tar -C "$REPO" -cf - scripts/ops/box_firewall.py tests/deploy/test_box_firewall_rules.sh | MSYS_NO_PATHCONV=1 docker run --rm -i \
    --cap-add NET_ADMIN --cap-add SYS_ADMIN --security-opt apparmor=unconfined --security-opt seccomp=unconfined \
    python:3.12-slim sh -c 'mkdir /r && tar -x -C /r && apt-get update -qq >/dev/null; apt-get install -y -qq nftables iproute2 >/dev/null 2>&1; bash /r/tests/deploy/test_box_firewall_rules.sh inside'
  exit $?
fi

for tool in ip nft; do
  command -v $tool >/dev/null 2>&1 || { echo "NOT RUN: $tool could not be installed in the container, so nothing was proved. Try again." >&2; exit 2; }
done

FAILS=0
is() { if [ "$2" = "$3" ]; then echo "  PASS: $1"; else echo "  FAIL: $1 (want $3, got $2)" >&2; FAILS=$((FAILS + 1)); fi; }
on() { local ns="$1"; shift; ip netns exec "$ns" "$@"; }

mount -t tmpfs none /run && mkdir -p /run/netns
for ns in home outside box inner wire; do ip netns add $ns; ip -n $ns link set lo up; done
ip -n wire link add br0 type bridge; ip -n wire link set br0 up
for ns in home outside box; do
  ip link add w-$ns netns wire type veth peer name eth0 netns $ns
  ip -n wire link set w-$ns master br0; ip -n wire link set w-$ns up; ip -n $ns link set eth0 up
done
ip -n home addr add 192.168.1.20/24 dev eth0; ip -n home route add default via 192.168.1.10
ip -n outside addr add 203.0.113.20/24 dev eth0; ip -n outside route add default via 203.0.113.10
ip -n box addr add 192.168.1.10/24 dev eth0; ip -n box addr add 203.0.113.10/24 dev eth0
ip -n box route add default via 203.0.113.20
ip -n box link add br-inner type bridge; ip -n box addr add 172.18.0.1/16 dev br-inner; ip -n box link set br-inner up
ip link add v-inner netns box type veth peer name eth0 netns inner
ip -n box link set v-inner master br-inner; ip -n box link set v-inner up
ip -n inner link set eth0 up; ip -n inner addr add 172.18.0.2/16 dev eth0; ip -n inner route add default via 172.18.0.1
on box sh -c 'echo 1 > /proc/sys/net/ipv4/ip_forward' 2>/dev/null || { mount -o remount,rw /proc/sys 2>/dev/null; on box sh -c 'echo 1 > /proc/sys/net/ipv4/ip_forward'; }
on box nft -f - <<'NFT'
table ip dockerlike {
  chain in { type nat hook prerouting priority dstnat; fib daddr type local tcp dport 8080 dnat to 172.18.0.2:80; }
  chain out { type nat hook postrouting priority srcnat; ip saddr 172.18.0.0/16 oifname != "br-inner" masquerade; }
}
NFT

cat > /tmp/serve.py <<'PY'
import socket, sys, threading, time
def hold(c):
    try:
        c.sendall(b"hello")
        while True:
            d = c.recv(64)
            if not d: return
            c.sendall(d)
    except OSError: pass
for p in sys.argv[1:]:
    s = socket.socket(); s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); s.bind(("0.0.0.0", int(p))); s.listen(16)
    threading.Thread(target=lambda s=s: [threading.Thread(target=hold, args=(s.accept()[0],), daemon=True).start() for _ in iter(int, 1)], daemon=True).start()
time.sleep(600)
PY
cat > /tmp/ask.py <<'PY'
import socket, sys
s = socket.socket(); s.settimeout(1.2)
try:
    s.connect((sys.argv[1], int(sys.argv[2]))); print("yes" if s.recv(5) == b"hello" else "no")
except OSError: print("no")
PY
on box python3 /tmp/serve.py 22 443 5432 9999 & on inner python3 /tmp/serve.py 80 & on outside python3 /tmp/serve.py 7000 &
sleep 1.5
ask() { on "$1" python3 /tmp/ask.py "$2" "$3"; }

cat > /tmp/load.py <<'PY'
import importlib.util, subprocess, sys
spec = importlib.util.spec_from_file_location("bf", "/r/scripts/ops/box_firewall.py"); bf = importlib.util.module_from_spec(spec); spec.loader.exec_module(bf)
net = bf.networks()
if sys.argv[1] == "tried":
    rows = bf.listeners(net); print(" ".join(sorted(f"{t['port']}:{t['from']}" for t in bf.tried(rows)))); sys.exit()
plan = bf.checked_plan({"mode": sys.argv[1], "revision": "r1", "kept": None, "allow": [
    {"proto": "tcp", "port": 8080, "reach": "mesh"}, {"proto": "tcp", "port": 443, "reach": "internet"},
    {"proto": "tcp", "port": 22, "reach": "home"}, {"proto": "tcp", "port": 5432, "reach": "box"}]})
r = subprocess.run(["nft", "-f", "-"], input=bf.rules(plan, net), text=True, capture_output=True); print(r.stderr, end=""); sys.exit(r.returncode)
PY

everywhere() {
  for p in 22 443 5432 8080 9999; do is "$1: port $p answers at home" "$(ask home 192.168.1.10 $p)" yes; is "$1: port $p answers from outside" "$(ask outside 203.0.113.10 $p)" yes; done
}
echo "== (1) before =="; everywhere before
echo "== (2) watch =="
on box python3 /tmp/load.py watch; is "nft takes the watch rules" $? 0
everywhere watch
is "the ports that were tried" "$(on box python3 /tmp/load.py tried)" "22:outside 5432:home 5432:outside 9999:home 9999:outside"

echo "== (4) a connection from before =="
cat > /tmp/stay.py <<'PY'
import os, socket, time
s = socket.create_connection(("192.168.1.10", 9999), 3); s.recv(5); s.settimeout(2)
open("/tmp/open", "w").close()
for _ in range(1200):
    if os.path.exists("/tmp/closed"): break
    time.sleep(.05)
try: s.sendall(b"still"); print("yes" if s.recv(5) else "no")
except OSError: print("no")
PY
on home python3 /tmp/stay.py > /tmp/stay.out & STAY=$!
for _ in $(seq 100); do [ -e /tmp/open ] && break; sleep .1; done
echo "== (3) closed =="
on box python3 /tmp/load.py closed; is "nft takes the closed rules" $? 0
touch /tmp/closed; wait $STAY; is "a connection to a closed port ends" "$(cat /tmp/stay.out)" no
is "the page (a container) answers at home"            "$(ask home 192.168.1.10 8080)" yes
is "the page does not answer from outside"             "$(ask outside 203.0.113.10 8080)" no
is "the secure page answers at home"                   "$(ask home 192.168.1.10 443)" yes
is "the secure page answers from outside"              "$(ask outside 203.0.113.10 443)" yes
is "remote sign-in answers at home"                    "$(ask home 192.168.1.10 22)" yes
is "remote sign-in does not answer from outside"       "$(ask outside 203.0.113.10 22)" no
for p in 5432 9999; do is "port $p does not answer at home" "$(ask home 192.168.1.10 $p)" no; is "port $p does not answer from outside" "$(ask outside 203.0.113.10 $p)" no; done
is "a container is not reached past the box"           "$(ask home 172.18.0.2 80)" no
is "the box reaches out"                               "$(ask box 203.0.113.20 7000)" yes
is "a container reaches out"                           "$(ask inner 203.0.113.20 7000)" yes
is "a container reaches the box"                       "$(ask inner 172.18.0.1 5432)" yes
is "the box reaches itself"                            "$(ask box 127.0.0.1 5432)" yes
echo "== (5) removed =="
on box nft delete table inet statecraft; everywhere removed

for j in $(jobs -p); do kill "$j" 2>/dev/null; done
[ "$FAILS" = 0 ] && { echo "ALL FIREWALL RULE CASES PASSED"; exit 0; }
echo "$FAILS ASSERTION(S) FAILED"; exit 1
