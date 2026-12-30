#!/bin/sh
# boot-picture.sh ROOT pc|pi - the seal of Statecraft from the first second of a start, in the system tree ROOT.
#
# Order of 2026-12-30: a box always shows a picture and never lines of text. ready-root.sh runs this in its container.
#   the start program of a PC   shows menu.png as its background
#   the kernel of a Pi          shows logo.tga from its start files (fullscreen_logo)
#   plymouth                    shows the seal until the Statecraft screen opens, and leaves its last picture there
set -eu
R="$1"; board="$2"; here="$(cd "$(dirname "$0")" && pwd)/picture"
T="$R/usr/share/plymouth/themes/statecraft"
mkdir -p "$T" "$R/etc/plymouth"
install -m 644 "$here/seal.png" "$T/seal.png"
for f in statecraft.plymouth statecraft.script; do tr -d '\r' < "$here/$f" > "$T/$f"; done
# The theme counts from the first moment, with no wait for a slow graphics part, and every screen gets it.
printf '[Daemon]\nTheme=statecraft\nShowDelay=0\nDeviceTimeout=8\n' > "$R/etc/plymouth/plymouthd.conf"
# The last picture stays until the Statecraft screen draws its first one.
mkdir -p "$R/etc/systemd/system/plymouth-quit.service.d"
printf '[Service]\nExecStart=\nExecStart=-/usr/bin/plymouth quit --retain-splash\n' > "$R/etc/systemd/system/plymouth-quit.service.d/10-statecraft.conf"
# No sign-in line on the screen of the box. The other text screens (Ctrl+Alt+F2) keep theirs.
ln -sf /dev/null "$R/etc/systemd/system/getty@tty1.service"
words="quiet splash loglevel=0 systemd.show_status=false rd.udev.log_level=0 vt.global_cursor_default=0 plymouth.ignore-serial-consoles"
if [ "$board" = pc ]; then
  install -m 644 "$here/menu.png" "$R/boot/grub/statecraft.png"
  sed -i -e "s/^GRUB_CMDLINE_LINUX_DEFAULT=.*/GRUB_CMDLINE_LINUX_DEFAULT=\"$words\"/" -e '/^GRUB_BACKGROUND=/d' "$R/etc/default/grub"
  echo 'GRUB_BACKGROUND=/boot/grub/statecraft.png' >> "$R/etc/default/grub"
  sed -i 's/^quiet_boot="0"/quiet_boot="1"/' "$R/etc/grub.d/10_linux"
  # The start program of the stick (ready-pack.sh) uses the same words.
  mkdir -p "$R/opt/statecraft-ready"; echo "$words" > "$R/opt/statecraft-ready/boot.words"
else
  c="$R/boot/firmware/cmdline.txt"; line="$(tr -d '\r\n' < "$c")"
  # The text lines of the start go to a text screen that nobody sees.
  line="$(printf '%s' "$line" | sed 's/console=tty1/console=tty3/')"
  for w in $words fullscreen_logo=1 fullscreen_logo_name=logo.tga; do case " $line " in *" $w "*) ;; *) line="$line $w" ;; esac; done
  printf '%s\n' "$line" > "$c"
  g="$R/boot/firmware/config.txt"; grep -q '^disable_splash=1' "$g" || printf '\n[all]\n# Statecraft: the seal in place of the colours of the start program.\ndisable_splash=1\n' >> "$g"
fi
