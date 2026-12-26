#!/bin/sh
# ask-name.sh - one question of the Statecraft stick: the name of this PC (W-0813).
#
# Runs inside the Debian installer (busybox sh), started by the answer file just before the disk
# question. The installer sets up no network, so it leaves out its own question for the name. Here the
# same question is asked with the words of Debian, in the language of the person. An empty or wrong
# name is asked again; the name is kept in /tmp/statecraft-hostname for late.sh.
# A PC with no network card gets that question from the installer itself, earlier. Then the answer is
# taken and the person is not asked again.
# It also arms boot-disk.sh, which runs after the base system is on the disk.
# And it takes the stick out of the list of disks. The installer shows every disk, also the one it
# started from, and a stick was the first and chosen line of that list (read in a virtual PC, 2026-12-26).
set -e
. /usr/share/debconf/confmodule

hook=/usr/lib/post-base-installer.d/95statecraft-boot-disk
mkdir -p "${hook%/*}"
printf '#!/bin/sh\nsh /cdrom/statecraft/boot-disk.sh || true\n' > "$hook"
chmod +x "$hook"

# The disk of the stick: /cdrom is the whole disk (a raw copy) or one partition of it (a file copy).
stick="$(sed -n 's#^/dev/\([a-z0-9]*\) /cdrom .*#\1#p' "${CGA_MOUNTS:-/proc/mounts}" | head -n 1)"
if [ -n "$stick" ] && [ -e "${CGA_SYS_BLOCK:-/sys/class/block}/$stick/partition" ]; then
  stick="$(readlink -f "${CGA_SYS_BLOCK:-/sys/class/block}/$stick/..")"; stick="${stick##*/}"
fi
list="${CGA_PARTMAN_LIST:-/lib/partman/init.d/30parted}"
case "$stick" in
  ''|*[!a-z0-9]*) ;;
  *) if [ -f "$list" ] && ! grep -q '# the Statecraft stick' "$list"; then
       sed -i "s/^\([[:space:]]*\)device=\$1\$/&\n\1[ \"\$device\" != \"\/dev\/$stick\" ] || continue # the Statecraft stick/" "$list" || true
     fi ;;
esac

name="$(sed -n 's/^HOSTNAME=\([a-z0-9-]*\)$/\1/p' /cdrom/statecraft/usb.conf | head -n 1)"
name="${name:-statecraft}"
# The installer writes the name that a person typed to /etc/hostname at once. Its own mark for an answered
# question stays off there (read in a virtual PC, 2026-12-26), so the file is the sign.
if [ -s "${CGA_HOSTNAME_FILE:-/etc/hostname}" ]; then
  answer="$(head -n 1 "${CGA_HOSTNAME_FILE:-/etc/hostname}" | tr 'A-Z' 'a-z')"
  case "$answer" in
    ''|localhost|-*|*-|*[!a-z0-9-]*) ;;
    *) if [ "${#answer}" -le 63 ]; then printf '%s\n' "$answer" > /tmp/statecraft-hostname; exit 0; fi ;;
  esac
fi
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
