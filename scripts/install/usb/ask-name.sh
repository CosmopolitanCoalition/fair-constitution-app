#!/bin/sh
# ask-name.sh - one question of the Statecraft stick: the name of this PC (W-0813).
#
# Runs inside the Debian installer (busybox sh), started by the answer file just before the disk
# question. The installer sets up no network, so it leaves out its own question for the name. Here the
# same question is asked with the words of Debian, in the language of the person. An empty or wrong
# name is asked again; the name is kept in /tmp/statecraft-hostname for late.sh.
# It also arms boot-disk.sh, which runs after the base system is on the disk.
set -e
. /usr/share/debconf/confmodule

hook=/usr/lib/post-base-installer.d/95statecraft-boot-disk
mkdir -p "${hook%/*}"
printf '#!/bin/sh\nsh /cdrom/statecraft/boot-disk.sh || true\n' > "$hook"
chmod +x "$hook"

name="$(sed -n 's/^HOSTNAME=\([a-z0-9-]*\)$/\1/p' /cdrom/statecraft/usb.conf | head -n 1)"
name="${name:-statecraft}"
tries=0
while [ "$tries" -lt 20 ]; do
  tries=$((tries + 1))
  db_set netcfg/get_hostname "$name" || break
  db_fset netcfg/get_hostname seen false || break
  db_input critical netcfg/get_hostname || true
  db_go || true
  db_get netcfg/get_hostname || break
  answer="$(printf '%s' "$RET" | tr 'A-Z' 'a-z')"
  case "$answer" in
    ''|-*|*-|*[!a-z0-9-]*) continue ;;
  esac
  [ "${#answer}" -le 63 ] || continue
  name="$answer"
  break
done
printf '%s\n' "$name" > /tmp/statecraft-hostname
exit 0
