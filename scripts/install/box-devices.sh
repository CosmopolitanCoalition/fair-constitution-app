#!/bin/sh
# USB drives, Bluetooth and the headset buttons of a display box (W-0741, W-0730). Debian and Raspberry Pi OS.
#
#   sudo sh scripts/install/box-devices.sh --user ACCOUNT               set up, or set up again after a change
#   sudo sh scripts/install/box-devices.sh --user ACCOUNT --remove      take the files off the box
#   sh scripts/install/box-devices.sh --user ACCOUNT --stage DIR        write the files under DIR and change nothing else
#
# ACCOUNT is the account the screen and the device service run as. scripts/install-kiosk-display.sh and
# scripts/install/room-headless.sh run this script, so a person does not need to.
#
# What it sets up:
#   programs   udisks2, bluez, polkitd, rfkill, ntfs-3g and the Bluetooth part of PipeWire
#   drives     a udev rule: no desktop opens a USB drive by itself, and a drive opens read only. A
#              polkit rule: this account, and no other, may open and stop a removable drive with no
#              password. The rule does not cover a disk of the box itself (udisks calls it a system disk).
#              No program on a drive starts (noexec): the device service opens each drive that way.
#   Bluetooth  the radio is on, the account is in the group bluetooth, and a speaker works also when
#              no person is signed in at the box.
#   headset    statecraft-headset.service of the account runs mpris-proxy (a program of bluez). It
#              gives the play and pause buttons of a headset to the player on the screen.
#
# Settings:
#   USB_READ_ONLY=no in /etc/statecraft-kiosk/kiosk.conf   the drives of other programs open for writing.
#                      The display itself still opens a drive read only until the owner asks for writing.
#   INSTALL_PACKAGES=no in the same file                    install no program; name what is absent.
#
# It is safe to run again: a file is written only when its text changes. No key and no password is
# read or written. It never stops the install that runs it: what it cannot do is a line "Could not do",
# and the exit code is 1.
#   BOXDEV_FS_ROOT   every path under this folder, with the system commands still run (for the tests)
set -u

SETUP_TXT_DIR="$(cd "$(dirname "$0")" && pwd)"; SETUP_TXT_ENV="$SETUP_TXT_DIR/../../.env"
# shellcheck source=scripts/install/setup_txt.sh
. "$SETUP_TXT_DIR/setup_txt.sh"
say() { printf '%s\n' "$*"; }
fail() { printf 'box-devices: %s\n' "$*" >&2; exit 2; }
NOT_DONE=""
not_done() { NOT_DONE="$NOT_DONE
  - $*"; }

UDEV_RULE=/etc/udev/rules.d/61-statecraft-usb.rules
POLKIT_RULE=/etc/polkit-1/rules.d/50-statecraft-drives.rules
HEADSET_UNIT=/etc/systemd/user/statecraft-headset.service
HEADSET_LINK=/etc/systemd/user/default.target.wants/statecraft-headset.service
SOUND_CONF=.config/wireplumber/wireplumber.conf.d/52-statecraft-bluetooth.conf
KIOSK_CONF=/etc/statecraft-kiosk/kiosk.conf

mode=install; stage=""; account=""
while [ $# -gt 0 ]; do
  case "$1" in
    --user) [ $# -ge 2 ] || fail "$(txt S0_1_boxdev_user_needs_name "--user needs the name of an account")"; account="$2"; shift ;;
    --stage) [ $# -ge 2 ] || fail "$(txt S0_1_boxdev_stage_needs_folder "--stage needs a folder")"; stage="$2"; shift ;;
    --remove) mode=remove ;;
    -h|--help) sed -n '2,36p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) fail "$(txt S0_1_boxdev_unknown_option "unknown option {NAME}" '{NAME}' "$1")" ;;
  esac
  shift
done
printf '%s' "$account" | grep -Eq '^[a-z_][a-z0-9_-]{0,30}$' || fail "$(txt S0_1_boxdev_name_account "name the account of the screen: --user ACCOUNT")"
root="${stage%/}"; [ -n "$stage" ] || root="${BOXDEV_FS_ROOT:-}"; root="${root%/}"
[ -n "$stage" ] || [ "$(id -u)" = 0 ] || fail "$(txt S0_1_boxdev_run_as_root "run this script as root (sudo), or use --stage DIR to only write the files")"
if [ -n "$stage" ]; then home="/home/$account"
else
  home=$(getent passwd "$account" | cut -d: -f6)
  [ -n "$home" ] || fail "$(txt S0_1_boxdev_no_account "there is no account {USER} on this box" '{USER}' "$account")"
fi

CHANGED=" "
# put_file PATH < text: writes the file only when its text differs, and lists it in CHANGED.
put_file() {
  _new="$root$1.statecraft-new"
  if ! mkdir -p "$(dirname "$root$1")" 2>/dev/null || ! cat > "$_new" 2>/dev/null; then
    not_done "$(txt S0_1_boxdev_file_not_written "{FILE} could not be written." '{FILE}' "$1")"; return 1
  fi
  if [ -f "$root$1" ] && cmp -s "$_new" "$root$1"; then rm -f "$_new"
  else mv -f "$_new" "$root$1"; CHANGED="$CHANGED$1 "; fi
  chmod 644 "$root$1"
}
# put_home_file PATH < text: the same for a file in the home of the account. The account can put a link
# at any place in its home, so root writes nothing there: the account itself writes the file.
put_home_file() {
  # shellcheck disable=SC2016
  set -- "$1" sh -c 'umask 022; mkdir -p "$(dirname "$1")" && cat > "$1.statecraft-new" || exit 1
    if [ -f "$1" ] && cmp -s "$1.statecraft-new" "$1"; then rm -f "$1.statecraft-new"; else mv -f "$1.statecraft-new" "$1" && echo changed; fi' sh "$root$1"
  _path="$1"; shift
  if [ -n "$stage" ]; then _said=$("$@" 2>/dev/null); else _said=$(cd / && runuser -u "$account" -- "$@" 2>/dev/null); fi \
    || { not_done "$(txt S0_1_boxdev_file_not_written "{FILE} could not be written." '{FILE}' "$_path")"; return 1; }
  [ "$_said" != changed ] || CHANGED="$CHANGED$_path "
}
changed() { case "$CHANGED" in *" $1 "*) return 0 ;; *) return 1 ;; esac; }
# as_user COMMAND...: a command in the session of the account. No session (nobody signed in) = 1.
as_user() {
  _uid=$(id -u "$account" 2>/dev/null) || return 1
  [ -d "${BOXDEV_RUN_DIR:-/run/user}/$_uid" ] || return 1
  runuser -u "$account" -- env HOME="$home" XDG_RUNTIME_DIR="/run/user/$_uid" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$_uid/bus" "$@"
}
reload_rules() {
  command -v udevadm >/dev/null 2>&1 || return 0
  udevadm control --reload-rules >/dev/null 2>&1 && udevadm trigger --action=change --subsystem-match=block --property-match=ID_BUS=usb >/dev/null 2>&1 || true
}

if [ "$mode" = remove ]; then
  if [ -z "$stage" ]; then as_user systemctl --user stop statecraft-headset.service >/dev/null 2>&1 || true; fi
  rm -f "$root$UDEV_RULE" "$root$POLKIT_RULE" "$root$HEADSET_LINK" "$root$HEADSET_UNIT"
  if [ -n "$stage" ]; then rm -f "$root$home/$SOUND_CONF"; else runuser -u "$account" -- rm -f "$root$home/$SOUND_CONF" >/dev/null 2>&1 || true; fi
  [ -n "$stage" ] || reload_rules
  say "$(txt S0_1_boxdev_removed "The rules for USB drives, Bluetooth and headset buttons are removed. The programs are kept.")"
  exit 0
fi

setting() { sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$root$KIOSK_CONF" 2>/dev/null | tail -n 1 | tr -d "\r\"' "; }
say "$(txt S0_1_boxdev_start "USB drives, Bluetooth and headset buttons for the account {USER}" '{USER}' "$account")"

# 1. Programs. The screen works without them, so a failed install is reported and the rest goes on.
if [ -z "$stage" ]; then
  # A Debian account has no sbin folder on its path. The programs of the box are looked up there too.
  PATH="$PATH:/usr/sbin:/sbin"
  need=""
  command -v udisksctl >/dev/null 2>&1 || need="$need udisks2"
  { command -v bluetoothctl >/dev/null 2>&1 && command -v mpris-proxy >/dev/null 2>&1; } || need="$need bluez"
  command -v pkaction >/dev/null 2>&1 || need="$need polkitd"
  command -v rfkill >/dev/null 2>&1 || need="$need rfkill"
  command -v ntfs-3g >/dev/null 2>&1 || need="$need ntfs-3g"
  plugin=""
  for f in "$root"/usr/lib/*/spa-0.2/bluez5/libspa-bluez5.so "$root"/usr/lib/spa-0.2/bluez5/libspa-bluez5.so "$root"/usr/lib64/spa-0.2/bluez5/libspa-bluez5.so; do
    if [ -e "$f" ]; then plugin="$f"; fi
  done
  [ -n "$plugin" ] || need="$need libspa-0.2-bluetooth"
  # The radio of a Raspberry Pi starts with the package pi-bluetooth of Raspberry Pi OS.
  if grep -aq 'Raspberry Pi' "$root/proc/device-tree/model" 2>/dev/null && ! dpkg -s pi-bluetooth >/dev/null 2>&1 \
    && apt-cache show pi-bluetooth >/dev/null 2>&1; then need="$need pi-bluetooth"; fi
  need="${need# }"
  if [ -n "$need" ]; then
    if [ "${BOXDEV_INSTALL_PACKAGES:-$(setting INSTALL_PACKAGES)}" != no ] && command -v apt-get >/dev/null 2>&1; then
      say "$(txt S0_1_boxdev_installing "Installing: {PACKAGES}" '{PACKAGES}' "$need")"
      wait_s="${BOXDEV_APT_LOCK_SECONDS:-300}"
      # shellcheck disable=SC2086
      apt_in() { DEBIAN_FRONTEND=noninteractive apt-get -o "DPkg::Lock::Timeout=$wait_s" install -y --no-install-recommends $need; }
      apt_in >/dev/null 2>&1 || { apt-get update >/dev/null 2>&1 && apt_in >/dev/null 2>&1; } \
        || not_done "$(txt S0_1_boxdev_not_installed "these programs could not be installed: {PACKAGES}. Check the network of the box, then run: sudo apt-get install {PACKAGES}" '{PACKAGES}' "$need")"
    else
      not_done "$(txt S0_1_boxdev_absent "these programs are absent: {PACKAGES}. Install them with the package program of this box." '{PACKAGES}' "$need")"
    fi
  fi
fi

# 2. Drives. A file on a foreign drive is not trusted.
if [ "$(setting USB_READ_ONLY)" = no ]; then usb_options="nosuid,nodev,noexec"; else usb_options="ro,nosuid,nodev,noexec"; fi
put_file "$UDEV_RULE" <<RULE
# Written by scripts/install/box-devices.sh. A USB drive on a display box: no program opens it by
# itself (UDISKS_AUTO=0), and it opens with these options: $usb_options
ACTION!="remove", SUBSYSTEM=="block", ENV{ID_BUS}=="usb", ENV{UDISKS_AUTO}="0", ENV{UDISKS_MOUNT_OPTIONS_DEFAULTS}="$usb_options"
RULE
put_file "$POLKIT_RULE" <<RULE
// Written by scripts/install/box-devices.sh. The account of the display opens, stops and ejects a
// removable drive with no password, also when no person is signed in at the box. A disk of the box
// itself has other action names (they end in -system), so this rule does not reach it.
polkit.addRule(function (action, subject) {
    var allowed = [
        "org.freedesktop.udisks2.filesystem-mount",
        "org.freedesktop.udisks2.filesystem-mount-other-seat",
        "org.freedesktop.udisks2.power-off-drive",
        "org.freedesktop.udisks2.power-off-drive-other-seat",
        "org.freedesktop.udisks2.eject-media",
        "org.freedesktop.udisks2.eject-media-other-seat"
    ];
    if (subject.user === "$account" && allowed.indexOf(action.id) !== -1) {
        return polkit.Result.YES;
    }
    return polkit.Result.NOT_HANDLED;
});
RULE

# 3. The headset buttons, and the sound of a Bluetooth speaker.
put_file "$HEADSET_UNIT" <<UNIT
# Written by scripts/install/box-devices.sh. The play and pause buttons of a Bluetooth headset reach
# the player on the screen: BlueZ gives them to mpris-proxy, and the browser listens there.
[Unit]
Description=Statecraft headset buttons
ConditionUser=$account
Conflicts=mpris-proxy.service
After=dbus.socket
Wants=dbus.socket

[Service]
ExecStart=/usr/bin/mpris-proxy
Restart=on-failure
RestartSec=10

[Install]
WantedBy=default.target
UNIT
put_home_file "$home/$SOUND_CONF" <<'CONF'
# Written by scripts/install/box-devices.sh. A Bluetooth speaker works also when no person is signed
# in at the box, and it does not go to sleep between two sounds.
wireplumber.profiles = {
  main = {
    monitor.bluez.seat-monitoring = disabled
  }
}
monitor.bluez.rules = [
  {
    matches = [ { node.name = "~bluez_output.*" } ]
    actions = { update-props = { session.suspend-timeout-seconds = 0 } }
  }
]
CONF
if [ ! -e "$root$HEADSET_LINK" ]; then
  mkdir -p "$root$(dirname "$HEADSET_LINK")" && ln -sf ../statecraft-headset.service "$root$HEADSET_LINK" \
    || not_done "$(txt S0_1_boxdev_file_not_written "{FILE} could not be written." '{FILE}' "$HEADSET_LINK")"
fi

if [ -n "$stage" ]; then
  say "$(txt S0_1_boxdev_staged "Staged under {STAGE}. Nothing else on this computer was changed." '{STAGE}' "$stage")"
  [ -z "$NOT_DONE" ] || exit 1
  exit 0
fi

# 4. The box takes the new files.
if changed "$UDEV_RULE"; then reload_rules; fi
if changed "$POLKIT_RULE"; then systemctl try-restart polkit.service >/dev/null 2>&1 || true; fi
if getent group bluetooth >/dev/null 2>&1; then
  case " $(id -nG "$account" 2>/dev/null) " in *" bluetooth "*) ;; *)
    if usermod -aG bluetooth "$account"; then say "$(txt S0_1_boxdev_group "The account {USER} is in the group bluetooth. That works from the next start of the box." '{USER}' "$account")"
    else not_done "$(txt S0_1_boxdev_no_group "the account {USER} could not be put in the group bluetooth. Run: sudo usermod -aG bluetooth {USER}" '{USER}' "$account")"; fi ;;
  esac
fi
if command -v rfkill >/dev/null 2>&1; then rfkill unblock bluetooth >/dev/null 2>&1 || true; fi
if command -v bluetoothctl >/dev/null 2>&1; then
  systemctl enable --now bluetooth.service >/dev/null 2>&1 \
    || not_done "$(txt S0_1_boxdev_no_bluetooth "the Bluetooth service did not start. Look at: sudo systemctl status bluetooth")"
fi
if changed "$home/$SOUND_CONF"; then as_user systemctl --user try-restart wireplumber.service >/dev/null 2>&1 || true; fi
if changed "$HEADSET_UNIT"; then verb=restart; else verb=start; fi
if as_user systemctl --user daemon-reload >/dev/null 2>&1; then
  as_user systemctl --user "$verb" statecraft-headset.service >/dev/null 2>&1 \
    || not_done "$(txt S0_1_boxdev_no_headset "the headset buttons did not start. Look at, as {USER}: systemctl --user status statecraft-headset" '{USER}' "$account")"
else
  say "$(txt S0_1_boxdev_headset_later "The account {USER} has no session now. The headset buttons start with the next start of the screen." '{USER}' "$account")"
fi
if [ -n "$NOT_DONE" ]; then
  say "$(txt S0_1_room_could_not_do "Could not do:{STEPS}" '{STEPS}' "$NOT_DONE")"
  exit 1
fi
say "$(txt S0_1_boxdev_done "USB drives, Bluetooth and headset buttons are set up.")"
