#!/bin/sh
# The stand-ins of a monitoring test on one box: a real Zabbix 7.0 test server and a stand-in UniFi controller.
#
#   sh standins.sh up           makes the made-up keys and a certificate in ./secret, and starts the containers
#   sh standins.sh fill         fills the test disk of the Zabbix agent past 90 percent
#   sh standins.sh free         empties the test disk
#   sh standins.sh unifi ...    changes the stand-in controller, for example: unifi down "Garden access point"
#   sh standins.sh stop         stops the containers and keeps them
#   sh standins.sh down         removes the containers and the made-up keys
#
# Run it from its own copy of this folder on the box, outside the repository: ./secret is made here.
set -eu
cd "$(dirname "$0")"
case "${1:-}" in
  up)
    umask 077
    mkdir -p secret
    for n in db_pw unifi_key; do [ -s "secret/$n" ] || head -c 24 /dev/urandom | base64 | tr -d '/+=\n' > "secret/$n"; done
    [ -s secret/cert.pem ] || openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj /CN=zp-unifi -keyout secret/cert_key.pem -out secret/cert.pem 2>/dev/null
    # The database and the web server of the test run as other accounts inside their containers. The folder stays closed to other accounts of the box.
    chmod 644 secret/db_pw
    chmod 644 unifi_controller.py
    docker compose up -d ;;
  fill) docker exec zp_agent sh -c 'dd if=/dev/zero of=/testdisk/fill bs=1M count=30 2>/dev/null; df -k /testdisk | tail -1' ;;
  free) docker exec zp_agent sh -c 'rm -f /testdisk/fill; df -k /testdisk | tail -1' ;;
  unifi) shift; docker exec zp_unifi python3 /standin.py ctl "$@" ;;
  stop) docker compose stop ;;
  down) docker compose down -v; rm -rf secret ;;
  *) sed -n '2,14p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
