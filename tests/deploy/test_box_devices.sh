#!/usr/bin/env bash
#
# test_box_devices.sh - USB drives, Bluetooth and the headset buttons of a display box (W-0741, W-0730).
#
# Runs the REAL scripts/install/box-devices.sh and scripts/install-kiosk-display.sh in temp folders. Every
# system command is a stub on PATH. No package, no service, no drive and no radio of this computer is used.
#
#   (1) the files      --stage writes the udev rule, the polkit rule, the headset service and the sound
#                      rule; a drive is read only and no program opens it by itself.
#   (2) the polkit rule  read as a program: the account of the display may open, stop and eject a
#                      removable drive; another account and a disk of the box itself get no right.
#   (3) a box          the absent programs are installed; the radio and the service are on; the account
#                      is in the group bluetooth; the headset service starts; a second run changes nothing.
#   (4) no network     a failed package install is said, the rest is still set up, the exit code is 1.
#   (5) settings       USB_READ_ONLY=no and INSTALL_PACKAGES=no.
#   (6) remove         every file goes; the programs stay.
#   (7) the screen     the install of the screen runs it, goes on when it fails, and removes it.
#
# Run from the repo:  bash tests/deploy/test_box_devices.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
SCRIPT="$REPO/scripts/install/box-devices.sh"
FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }

UDEV=etc/udev/rules.d/61-statecraft-usb.rules
POLKIT=etc/polkit-1/rules.d/50-statecraft-drives.rules
UNIT=etc/systemd/user/statecraft-headset.service
LINK=etc/systemd/user/default.target.wants/statecraft-headset.service

echo "(1) the files"
W=$(mktemp -d)
sh "$SCRIPT" --user anna --stage "$W/s" > "$W/out" 2>&1; assert_eq "the staged run ends with 0" "$?" 0
assert_contains "a USB drive opens read only and starts no program" "$W/s/$UDEV" 'ENV{UDISKS_MOUNT_OPTIONS_DEFAULTS}="ro,nosuid,nodev,noexec"'
assert_contains "no desktop opens the drive by itself" "$W/s/$UDEV" 'ENV{UDISKS_AUTO}="0"'
assert_contains "only USB block devices" "$W/s/$UDEV" 'SUBSYSTEM=="block", ENV{ID_BUS}=="usb"'
assert_contains "the headset service runs mpris-proxy" "$W/s/$UNIT" "ExecStart=/usr/bin/mpris-proxy"
assert_contains "for the account of the display only" "$W/s/$UNIT" "ConditionUser=anna"
[[ -e "$W/s/$LINK" ]] && pass "it starts with the session" || fail "the headset service is not linked"
assert_contains "a speaker works with nobody signed in at the box" "$W/s/home/anna/.config/wireplumber/wireplumber.conf.d/52-statecraft-bluetooth.conf" "monitor.bluez.seat-monitoring = disabled"
sh "$SCRIPT" --user 'anna;reboot' --stage "$W/x" > "$W/bad" 2>&1; assert_eq "a name that is no account name is refused" "$?" 2
[[ ! -e "$W/x" ]] && pass "and writes nothing" || fail "a refused run wrote files"

echo "(2) the polkit rule"
if command -v node >/dev/null 2>&1; then
  node -e '
    const src = require("fs").readFileSync(0, "utf8"); let rule;
    new Function("polkit", src)({ addRule: (f) => { rule = f; }, Result: { YES: "yes", NOT_HANDLED: "-" } });
    const ask = (user, id) => rule({ id: "org.freedesktop.udisks2." + id }, { user });
    for (const [u, i] of [["anna","filesystem-mount"],["anna","filesystem-mount-other-seat"],["anna","power-off-drive"],["anna","eject-media"],
      ["anna","filesystem-mount-system"],["anna","power-off-drive-system"],["anna","modify-device"],["anna","filesystem-unmount-others"],["ben","filesystem-mount"]]) console.log(u, i, ask(u, i));
  ' < "$W/s/$POLKIT" > "$W/polkit"
  for ok in "anna filesystem-mount yes" "anna filesystem-mount-other-seat yes" "anna power-off-drive yes" "anna eject-media yes" \
    "anna filesystem-mount-system -" "anna power-off-drive-system -" "anna modify-device -" "anna filesystem-unmount-others -" "ben filesystem-mount -"; do
    grep -Fxq -- "$ok" "$W/polkit" && pass "$ok" || fail "polkit: want '$ok'"
  done
else echo "  SKIP: no node on this computer"; fi

# make_box: a box with no program. apt-get installs by making the programs in the bin folder.
make_box() {
  local w; w=$(mktemp -d); mkdir -p "$w/bin" "$w/fs/home/anna" "$w/run/1000"; : > "$w/log"; echo "anna audio" > "$w/groups"
  cat > "$w/stub" <<'STUB'
#!/usr/bin/env bash
name=$(basename "$0"); echo "$name $*" >> "$BOX/log"
case "$name" in
  id) case "$*" in -u) echo 0 ;; "-u anna") echo 1000 ;; "-nG anna") cat "$BOX/groups" ;; esac ;;
  getent) case "$*" in "passwd anna") echo "anna:x:1000:1000::/home/anna:/bin/sh" ;; "group bluetooth") echo "bluetooth:x:112:" ;; *) exit 2 ;; esac ;;
  usermod) echo "anna audio bluetooth" > "$BOX/groups" ;;
  runuser) while [[ "$1" != -- ]]; do shift; done; shift; exec "$@" ;;
  apt-get) [[ "$*" != *install* ]] || { [[ ! -e "$BOX/no-network" ]] || exit 100
      for p in udisksctl bluetoothctl mpris-proxy pkaction rfkill ntfs-3g; do cp "$BOX/stub" "$BOX/bin/$p"; done
      mkdir -p "$BOX/fs/usr/lib/x/spa-0.2/bluez5"; : > "$BOX/fs/usr/lib/x/spa-0.2/bluez5/libspa-bluez5.so"; } ;;
esac
exit 0
STUB
  for p in id getent usermod runuser apt-get systemctl udevadm chown; do cp "$w/stub" "$w/bin/$p"; done
  chmod +x "$w/stub" "$w/bin/"*; echo "$w"
}
# The PATH holds the stubs and the plain tools only, so a program of this computer does not count.
run_box() { local w="$1"; shift; env BOX="$w" PATH="$w/bin:/usr/bin:/bin" BOXDEV_FS_ROOT="$w/fs" BOXDEV_RUN_DIR="$w/run" sh "$SCRIPT" --user anna "$@" > "$w/out" 2>&1; }

echo "(3) a box"
B=$(make_box); run_box "$B"; assert_eq "the run ends with 0" "$?" 0
for p in udisks2 bluez polkitd rfkill ntfs-3g libspa-0.2-bluetooth; do
  grep -E "^apt-get .* install .* $p( |\$)" "$B/log" >/dev/null && pass "installs $p" || { command -v "${p/bluez/bluetoothctl}" >/dev/null 2>&1 && pass "$p is on this computer" || fail "$p is not installed"; }
done
assert_contains "the rules are read again" "$B/log" "udevadm control --reload-rules"
assert_contains "the radio is on" "$B/log" "rfkill unblock bluetooth"
assert_contains "the Bluetooth service runs" "$B/log" "systemctl enable --now bluetooth.service"
assert_contains "the account is in the group bluetooth" "$B/log" "usermod -aG bluetooth anna"
grep -E '^runuser -u anna -- sh ' "$B/log" >/dev/null && [[ -s "$B/fs/home/anna/.config/wireplumber/wireplumber.conf.d/52-statecraft-bluetooth.conf" ]] \
  && pass "the account writes the file in its own home, not root" || fail "root writes in the home of the account"
assert_absent "root gives no file of the home away" "$B/log" "chown"
assert_contains "the headset buttons start" "$B/log" "systemctl --user restart statecraft-headset.service"
: > "$B/log"; run_box "$B"; assert_eq "a second run ends with 0" "$?" 0
for no in "apt-get" "udevadm" "usermod" "restart"; do assert_absent "the second run has no $no" "$B/log" "$no"; done
rm -rf "$B/run/1000"; run_box "$B"; assert_eq "with no session of the account it ends with 0" "$?" 0
assert_contains "and says when the buttons start" "$B/out" "start with the next start of the screen"

echo "(4) no network"
B=$(make_box); : > "$B/no-network"; run_box "$B"; assert_eq "the exit code is 1" "$?" 1
assert_contains "the programs are named" "$B/out" "sudo apt-get install udisks2"
assert_contains "the rules are still written" "$B/fs/$POLKIT" 'subject.user === "anna"'

echo "(5) settings"
B=$(make_box); mkdir -p "$B/fs/etc/statecraft-kiosk"; printf 'USB_READ_ONLY=no\nINSTALL_PACKAGES=no\n' > "$B/fs/etc/statecraft-kiosk/kiosk.conf"; run_box "$B"
assert_contains "USB_READ_ONLY=no: other programs open a drive for writing" "$B/fs/$UDEV" 'DEFAULTS}="nosuid,nodev,noexec"'
assert_absent "INSTALL_PACKAGES=no installs nothing" "$B/log" "apt-get"
assert_contains "and names what is absent" "$B/out" "these programs are absent:"

echo "(6) remove"
run_box "$B" --remove; assert_eq "the remove ends with 0" "$?" 0
assert_eq "no file stays" "$(find "$B/fs/etc/udev" "$B/fs/etc/polkit-1" "$B/fs/etc/systemd" "$B/fs/home" ! -type d | wc -l | tr -d ' ')" 0

echo "(7) the screen"
A=$(mktemp -d); mkdir -p "$A/app/scripts/install" "$A/app/kiosk"
cp "$REPO/scripts/install-kiosk-display.sh" "$REPO/scripts/kiosk-display.conf.example" "$A/app/scripts/"
cp "$REPO/scripts/install/"{setup_txt.sh,setup_text.env,box-devices.sh} "$A/app/scripts/install/"
cp "$REPO/kiosk/"{screen-wait.sh,browser-policy.sh,pointer-corner.py} "$A/app/kiosk/"
kiosk() { env KIOSK_YES=1 KIOSK_USER=anna sh "$A/app/scripts/install-kiosk-display.sh" --stage "$A/s" "$@" > "$A/out" 2>&1; }
kiosk; assert_eq "the staged install of the screen ends with 0" "$?" 0
assert_contains "the account of the screen gets the drives" "$A/s/$POLKIT" 'subject.user === "anna"'
assert_contains "and the headset buttons" "$A/s/$UNIT" "ConditionUser=anna"
kiosk --remove; [[ ! -e "$A/s/$POLKIT" && ! -e "$A/s/$UDEV" && ! -e "$A/s/$UNIT" ]] && pass "the remove of the screen takes the rules off" || fail "a rule stays after the remove"
printf '#!/bin/sh\nexit 1\n' > "$A/app/scripts/install/box-devices.sh"
kiosk; assert_eq "a failure there does not stop the screen" "$?" 0
[[ -f "$A/s/etc/systemd/system/statecraft-kiosk.service" ]] && pass "the screen service is written" || fail "the screen service is absent"

echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL PASS"; else echo "$FAILS FAILED"; exit 1; fi
