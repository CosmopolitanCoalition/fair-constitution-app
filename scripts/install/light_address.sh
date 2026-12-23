#!/usr/bin/env bash
# light_address.sh (W-0813) - gives a light box the address it has now on the home network.
#
# The installer writes CGA_LAN_URL once. A box installed from a stick has no network then, and a router
# can give a new address later, so phones were shown an address that leads nowhere. A full install has
# its boot check for this. The program runner (scripts/ops/bundle_supervisor.py) calls this at its
# start and every ten minutes. It does nothing on a full install, with no network, or with the
# same address. The app gets the value for the settings cache first; .env changes only after that.
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "${CGA_APP_DIR:-$HERE/../..}" || exit 1
# shellcheck source=light_lib.sh
. "$HERE/light_lib.sh"
[ -f .env ] || exit 0
get() { grep -E "^[[:space:]]*$1=" .env | tail -n 1 | cut -d= -f2- | sed 's/#.*//' | tr -d '"[:space:]'; }
[ "$(get CGA_INSTALL_PROFILE)" = light ] || exit 0
ip="$(cga_lan_ip)"
[ -n "$ip" ] || exit 0
port="$(get NGINX_HOST_PORT)"; port="${port##*:}"
want="http://$ip:${port:-8080}"
[ "$(get CGA_LAN_URL)" != "$want" ] || exit 0
docker compose --env-file .env exec -T -e CGA_LAN_URL="$want" app php artisan config:cache >/dev/null 2>&1 || { echo "the app does not answer yet; the new address waits"; exit 1; }
docker compose --env-file .env exec -T app sync bootstrap/cache/config.php bootstrap/cache >/dev/null 2>&1 || true
umask 077
awk -v v="$want" '/^[[:space:]]*CGA_LAN_URL=/ { if (!d) print "CGA_LAN_URL=" v; d = 1; next } { print } END { if (!d) print "CGA_LAN_URL=" v }' .env > .env.address \
  || { rm -f .env.address; exit 1; }
sync .env.address 2>/dev/null
# This runs as the account that installed the box. That account cannot give a file to www-data, and a new
# file without that group closes the settings to the app. The text then goes into the file that is there.
if { chown --reference=.env .env.address && chmod --reference=.env .env.address; } 2>/dev/null; then mv .env.address .env || exit 1
else cat .env.address > .env || exit 1; sync .env 2>/dev/null; rm -f .env.address; fi
echo "the home network address is new: $want"
