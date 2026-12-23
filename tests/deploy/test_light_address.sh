#!/usr/bin/env bash
# W-0813: a light box takes the address it has now on the home network. No Docker, no network: stubs only.
set -uo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"; T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT; bad=0
eq() { if [ "$2" = "$3" ]; then echo "  PASS: $1"; else echo "  FAIL: $1 (got '$2', want '$3')"; bad=$((bad + 1)); fi; }
mkdir -p "$T/bin"
printf '#!/bin/sh\necho "$*" >> "%s/log"\nexit $(cat "%s/rc")\n' "$T" "$T" > "$T/bin/docker"
cat > "$T/bin/ip" <<'X'
#!/bin/sh
case "$*" in *"route get"*) [ -z "$STUB_ROUTE" ] || echo "1.1.1.1 via 10.0.0.1 dev e src $STUB_ROUTE uid 0" ;;
  *addr*) echo "3: docker0 inet 172.17.0.1/16 scope global docker0"; [ -z "$STUB_LINK" ] || echo "2: enp1 inet $STUB_LINK/24 scope global enp1" ;; esac
X
chmod +x "$T/bin/"*
go() { echo "${RC:-0}" > "$T/rc"; : > "$T/log"; PATH="$T/bin:$PATH" CGA_APP_DIR="$T" STUB_ROUTE="${1:-}" STUB_LINK="${2:-}" bash "$REPO/scripts/install/light_address.sh"; }
new() { printf 'A=1\nCGA_INSTALL_PROFILE=%s\nNGINX_HOST_PORT=8080\nCGA_LAN_URL=http://172.17.0.1:8080\nZ=2\n' "$1" > "$T/.env"; }
url() { grep -c . "$T/.env" | tr '\n' ' '; grep '^CGA_LAN_URL=' "$T/.env"; }
new light; go > /dev/null; eq "with no network nothing changes, and the bridge of Docker is no address" "$(url)" "5 CGA_LAN_URL=http://172.17.0.1:8080"; eq "and the app is not asked" "$(cat "$T/log")" ""
new light; go 192.168.7.9 > "$T/out"; eq "the new address is kept" "$(url)" "5 CGA_LAN_URL=http://192.168.7.9:8080"
eq "the app stores it for its pages" "$(grep -c -- '-e CGA_LAN_URL=http://192.168.7.9:8080 app php artisan config:cache' "$T/log")" "1"
go 192.168.7.9 > /dev/null; eq "the same address asks nothing" "$(cat "$T/log")" ""
go "" 192.168.7.20 > /dev/null; eq "a home network with no internet gives its address too" "$(url)" "5 CGA_LAN_URL=http://192.168.7.20:8080"
RC=1 go 192.168.7.30 > "$T/out"; eq "an app that still starts leaves the old address for the next look" "$(url) $(grep -c waits "$T/out")" "5 CGA_LAN_URL=http://192.168.7.20:8080 1"
# The account of the runner cannot give a file to www-data: the file, its owner and its rights stay.
printf '#!/bin/sh\nexit 1\n' > "$T/bin/chown"; chmod +x "$T/bin/chown"
new light; chmod 660 "$T/.env"; before="$(stat -c '%i %a' "$T/.env")"; go 192.168.7.40 > /dev/null
eq "with no right to give the file away the address is new" "$(url)" "5 CGA_LAN_URL=http://192.168.7.40:8080"
eq "and the settings file is the same file, open to the app" "$(stat -c '%i %a' "$T/.env") $(ls "$T/.env.address" 2>/dev/null)" "$before "
rm "$T/bin/chown"
new full; go 192.168.7.9 > /dev/null; eq "a full install keeps its own boot check" "$(url)" "5 CGA_LAN_URL=http://172.17.0.1:8080"
[ "$bad" = 0 ] && echo "ALL PASS" || { echo "$bad FAILED"; exit 1; }
