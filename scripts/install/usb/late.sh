#!/bin/sh
# late.sh - the last step of the Debian installer on the Statecraft stick (W-0813).
#
# Runs inside the Debian installer (busybox sh), with the new system at /target and the stick at
# /cdrom. It copies the Statecraft files of the stick to the disk and arms the first start of the
# box (statecraft-firstboot.service). Nothing is installed here: firstboot.sh does that on the
# first start of the new system.
#   LATE_CDROM, LATE_TARGET   other folders, for the tests
set -eu
cdrom="${LATE_CDROM:-/cdrom}"
target="${LATE_TARGET:-/target}"
src="$cdrom/statecraft"
dest="$target/opt/statecraft-usb"

[ -f "$src/firstboot.sh" ] || { echo "late.sh: no Statecraft files at $src" >&2; exit 1; }
mkdir -p "$dest" "$target/etc/systemd/system"
# The files are some 20 GB, so the copy takes minutes. The screen of the installer shows how much is
# copied: "Statecraft: 3400 / 20400 MB". The line needs no translation.
show=""
if [ -n "${DEBIAN_HAS_FRONTEND:-}" ] && [ -r "${LATE_CONFMODULE:-/usr/share/debconf/confmodule}" ]; then
  printf 'Template: statecraft/copy\nType: text\nDescription: Statecraft: ${DONE} / ${TOTAL} MB\n' > /tmp/statecraft.templates
  if debconf-loadtemplate statecraft /tmp/statecraft.templates; then . "${LATE_CONFMODULE:-/usr/share/debconf/confmodule}"; show=1; fi
fi
# The numbers come from df: the installer has no du, and that stopped the copy (virtual PC, 2026-12-26). A number
# that cannot be read is 0. It never stops the copy.
used_mb() { _u="$(df -k "$1" 2>/dev/null | awk 'NR > 1 { u = $(NF - 3) } END { print int(u / 1024) }')" || _u=0; echo "${_u:-0}"; }
total="$(used_mb "$src")"; before="$(used_mb "$dest")"
cp -a "$src/." "$dest/" &
copy=$!
while [ -n "$show" ] && kill -0 "$copy" 2>/dev/null; do
  db_subst statecraft/copy DONE "$(( $(used_mb "$dest") - before ))" || true
  db_subst statecraft/copy TOTAL "$total" || true
  db_progress INFO statecraft/copy || true
  sleep "${LATE_STEP:-3}"
done
wait "$copy" || { echo "late.sh: the files of the stick could not be copied" >&2; exit 1; }
cp "$src/statecraft-firstboot.service" "$target/etc/systemd/system/statecraft-firstboot.service"
chmod 644 "$target/etc/systemd/system/statecraft-firstboot.service"
# The answer file sets up no network, so the installer may leave its own host name.
asked="${LATE_NAME_FILE:-/tmp/statecraft-hostname}"
name="$(sed -n 's/^\([a-z0-9-]*\)$/\1/p' "$asked" 2>/dev/null | head -n 1)"
[ -n "$name" ] || name="$(sed -n 's/^HOSTNAME=\([a-z0-9-]*\)$/\1/p' "$src/usb.conf" 2>/dev/null | head -n 1)"
if [ -n "$name" ] && [ -d "$target/etc" ]; then
  echo "$name" > "$target/etc/hostname"
  printf '127.0.0.1\tlocalhost\n127.0.1.1\t%s\n' "$name" > "$target/etc/hosts"
fi
# What the person answered goes to box.conf, which the first start reads after usb.conf: the account they
# made (the first person account of the new system) and their language, when the stick has its words.
box="$dest/box.conf"
: > "$box"
account="$(awk -F: '$3 == 1000 { print $1; exit }' "$target/etc/passwd" 2>/dev/null || true)"
[ -z "$account" ] || echo "ACCOUNT=$account" >> "$box"
loc="$(sed -n 's/^LANG="\{0,1\}\([A-Za-z_]*\).*/\1/p' "$target/etc/default/locale" "$target/etc/locale.conf" 2>/dev/null | head -n 1)"
case "$loc" in
  zh_TW*|zh_HK*) lang=zh-Hant ;;
  zh*) lang=zh-Hans ;;
  tl*) lang=fil ;;
  *) lang="${loc%%_*}" ;;
esac
if [ -n "$lang" ] && [ -f "$src/setup_text.$lang.env" ]; then echo "CGA_SETUP_LANG=$lang" >> "$box"; fi
# The boot menu of the stick looks for this file: a stick that stays in the PC after the install starts
# the installed system, and does not install a second time.
mkdir -p "$target/boot"
echo "Statecraft was installed on this disk from the stick." > "$target/boot/statecraft-box"
in-target systemctl enable statecraft-firstboot.service
