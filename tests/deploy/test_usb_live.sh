#!/usr/bin/env bash
#
# test_usb_live.sh - live mode of the Statecraft stick (W-0814).
#
# Runs the REAL files build-live.sh, build-usb.sh, live-start.sh and statecraft-live.service of
# scripts/install/usb in temp folders. Every outside program is a stub on PATH that logs its call
# (docker, xorriso, swapoff, swapon, runuser, chown). No system is started, no disk is read or
# written, and no file outside the temp folders is touched.
#
#   (1) the live system   build-live.sh makes the system and its program store (the images and the
#                         code in one read-only file) in two container calls and writes a
#                         checksum list; a second run does nothing; a changed stick makes it again; --dry-run changes nothing; a
#                         container that fails gives exit 7 and leaves no live system
#   (2) the image         with the live files in the work folder, build-usb.sh adds /live to the
#                         image and a second boot line; the boot line keeps no state, uses no swap
#                         area and mounts no disk; the line that changes nothing is the one that
#                         starts by itself; a changed live file is refused (7); with no live files
#                         the menu has the install line only, as before
#   (3) the start         live-start.sh refuses a system that is not live (2), a mounted disk (7),
#                         a swap area that stays on (7), too little memory (6) and a changed file
#                         (5), each before Docker starts; a good run opens the store read-only, puts
#                         the lists of Docker in memory with a link to each layer on the stick,
#                         starts the light install and the screen, and every file it writes is
#                         under the memory folders; the stick is unchanged; it mounts the store and
#                         memory only, never a disk
#   (4) the service       runs only in a live system
#
# Run from the repo:  bash tests/deploy/test_usb_live.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
USB="$REPO/scripts/install/usb"

FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
assert_contains() { grep -Fq -- "$3" "$2" 2>/dev/null && pass "$1" || fail "$1 (missing: $3)"; }
assert_absent()   { grep -Fq -- "$3" "$2" 2>/dev/null && fail "$1 (present but should be absent: $3)" || pass "$1"; }
assert_eq()       { [[ "$2" == "$3" ]] && pass "$1" || fail "$1 (want '$3' got '$2')"; }
assert_file()     { [[ -f "$2" ]] && pass "$1" || fail "$1 (no file $2)"; }
assert_no_path()  { [[ ! -e "$2" ]] && pass "$1" || fail "$1 (present: $2)"; }
sha() { sha256sum "$1" | cut -d' ' -f1; }
tree_sum() { ( cd "$1" && find . -type f | LC_ALL=C sort | while IFS= read -r f; do sha256sum "$f"; done | sha256sum | cut -d' ' -f1 ); }

T="$(mktemp -d 2>/dev/null || mktemp -d -t live)"
trap 'rm -rf "$T"' EXIT
REAL_PATH="$PATH"
stub() {
  mkdir -p "$1"
  { printf '#!/usr/bin/env bash\necho "%s $*" >> "$STUB_LOG"\n' "$2"; printf '%s\n' "$3"; } > "$1/$2"
  chmod +x "$1/$2"
}

# -- (1) the live system ------------------------------------------------------------------------
echo "(1) the live system"
L="$T/live"; export STUB_LOG="$L/log"; mkdir -p "$L"; : > "$L/log"
stub "$L/bin" docker 'out=""; for a in "$@"; do case "$a" in *:/out) out="${a%:/out}";; esac; done
[ -n "${STUB_DOCKER_FAIL:-}" ] && exit 1
case "$*" in *live-store.sh*) printf store > "$out/store.squashfs"; exit 0;; esac
printf kernel > "$out/vmlinuz"; printf initrd > "$out/initrd.img"; printf system > "$out/filesystem.squashfs"; exit 0'
live() { PATH="$L/bin:$REAL_PATH" CGA_USB_STAGE="$L/stage" "$@" bash "$USB/build-live.sh" ${LIVE_ARGS:-} > "$L/out.txt" 2>&1; }
LIVE_ARGS=--dry-run live env; rc=$?
assert_eq "the dry run ends well" "$rc" "0"
assert_no_path "the dry run writes nothing" "$L/stage"
assert_absent "the dry run starts no container" "$L/log" "docker run"
live env; rc=$?
assert_eq "stick files with no light image are refused (exit 2)" "$rc" "2"
mkdir -p "$L/stage/statecraft/images" "$L/stage/statecraft/code"; echo code > "$L/stage/statecraft/code/statecraft-code.tar.gz"
printf '01-a.tar\tfc_app:local\tfull\n02-b.tar\tstatecraft-app:usb-1\tlight\n' > "$L/stage/statecraft/images/images.list"
live env STUB_DOCKER_FAIL=1; rc=$?
assert_eq "a container that fails gives exit 7" "$rc" "7"
assert_no_path "no live system is left after a failure" "$L/stage/live/filesystem.squashfs"
: > "$L/log"
live env CGA_USB_ACCOUNT=box; rc=$?
assert_eq "a good run ends well" "$rc" "0"
for f in vmlinuz initrd.img filesystem.squashfs store.squashfs LIVE.sha256; do assert_file "the live system holds $f" "$L/stage/live/$f"; done
( cd "$L/stage/live" && sha256sum -c --quiet LIVE.sha256 ) >/dev/null 2>&1 && pass "the checksum list of the live system holds" || fail "the checksum list of the live system does not hold"
assert_eq "two container calls make the system and its store" "$(grep -c '^docker run ' "$L/log")" "2"
assert_contains "the store is made from the files of the stick, read only" "$L/log" "$L/stage/statecraft:/payload:ro"
assert_contains "the container gets the account name" "$L/log" "LIVE_ACCOUNT=box"
assert_contains "the container runs the script that makes the system" "$L/log" "sh /usb/live-root.sh"
assert_no_path "the work files are removed" "$L/stage/live/work"
: > "$L/log"
live env; rc=$?
assert_eq "a second run ends well and starts no container" "$rc|$(grep -c . "$L/log")" "0|0"
echo other > "$L/stage/statecraft/code/statecraft-code.tar.gz"
live env
assert_eq "a changed stick makes the live system again" "$(grep -c '^docker run ' "$L/log")" "2"
R="$USB/live-root.sh"
assert_contains "the system holds live-boot" "$R" "live-boot"
assert_contains "the system holds the programs of packages.list" "$R" "/usb/packages.list"
assert_contains "the start script is in the system" "$R" "/opt/statecraft-live/live-start.sh"
assert_contains "the start service is switched on" "$R" "systemctl enable statecraft-live.service"
assert_contains "Docker waits for the start script" "$R" "systemctl disable docker.service docker.socket"
assert_contains "the kernel is the one of the processor type" "$R" 'linux-image-${arch}'
assert_absent "no password is set in the system" "$R" "chpasswd"
assert_absent "no key is put in the system" "$R" "ssh-"

# -- (2) the image ------------------------------------------------------------------------------
echo "(2) the image"
B="$T/build"; export STUB_LOG="$B/log"; mkdir -p "$B/src/scripts/install" "$B/src/scripts/baseline" "$B/src/public/build" "$B/src/vendor" "$B/base"; : > "$B/log"
cp -R "$USB" "$B/src/scripts/install/usb"
cp "$REPO/scripts/baseline/load_baseline.sh" "$B/src/scripts/baseline/"
cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/voice_licences.tsv" "$B/src/scripts/install/"
mkdir -p "$B/src/scripts/release" && cp "$REPO/scripts/release/build-local.sh" "$B/src/scripts/release/"
printf '01\tjurisdictions\t"id", "name"\tselect 1\n' > "$B/base/baseline_spec.tsv"
cp "$B/base/baseline_spec.tsv" "$B/src/scripts/baseline/baseline_spec.tsv"
printf 'places' > "$B/base/01_jurisdictions.copy.zst"
{ printf '# map baseline, source code 0123456789abcdef0123456789abcdef01234567\n'
  printf '01\tjurisdictions\t3\t6\t%s\n' "$(sha "$B/base/01_jurisdictions.copy.zst")"; } > "$B/base/MANIFEST.tsv"
printf 'APP_KEY=\n' > "$B/src/.env.example"
printf '<?php\n' > "$B/src/vendor/autoload.php"; printf '{}\n' > "$B/src/public/build/manifest.json"
# The texts of the interface travel with it (W-0650): the stick build refuses a code folder without them.
mkdir -p "$B/src/public/i18n"; printf '{}\n' > "$B/src/public/i18n/en.json"
printf '#!/usr/bin/env bash\n' > "$B/src/get-started.sh"
printf '.env\n/vendor/\n/public/build/\n/public/i18n/\n/storage/app/\n/dist/\n' > "$B/src/.gitignore"
( cd "$B/src" && git init -q . && git config core.autocrlf false && git add -A 2>/dev/null && git -c user.name=test -c user.email=test@example.org commit -q -m "test code" ) || fail "the test code folder could not be made"
printf 'debian installer image\n' > "$B/debian.iso"
stub "$B/bin" xorriso 'while [ $# -gt 0 ]; do [ "$1" = "-outdev" ] && { echo image > "$2"; }; shift; done; exit 0'
stub "$B/bin" docker 'case "$1 $2" in
  "compose config") printf "fc_app:local\n";;
  "image inspect") case "$4" in *Id*) printf "sha256:%064d\n" 7;; esac;;
  "save -o") echo "image $4" > "$3";;
  "run --rm") out=""; for a in "$@"; do case "$a" in *:/out) out="${a%:/out}";; esac; done
    case "$*" in *live-root.sh*) printf kernel > "$out/vmlinuz"; printf initrd > "$out/initrd.img"; printf system > "$out/filesystem.squashfs";;
      *live-store.sh*) printf store > "$out/store.squashfs";;
      *) echo deb > "$out/docker.io_1_amd64.deb"; echo "Package: docker.io" > "$out/Packages";; esac;;
esac; exit 0'
build() { ( cd "$B/src" && PATH="$B/bin:$REAL_PATH" CGA_USB_SRC="$B/src" CGA_USB_ARCH=amd64 CGA_USB_COMPRESS=0 CGA_DEBIAN_ISO="$B/debian.iso" CGA_DEBIAN_ISO_SHA256="$(sha "$B/debian.iso")" CGA_BASELINE_OUT="$B/base" \
  CGA_USB_OUT="$B/out/statecraft-usb.iso" CGA_USB_STAGE="$B/stage" "$@" bash scripts/install/usb/build-usb.sh ) > "$B/out.txt" 2>&1; }

build env; rc=$?
assert_eq "an image with no live system is made as before" "$rc" "0"
assert_absent "with no live system the menu has no live line" "$B/stage/boot/grub.cfg" "boot=live"
assert_contains "with no live system the install line starts by itself" "$B/stage/boot/grub.cfg" "set default=0"
assert_absent "with no live system nothing goes to /live" "$B/log" "/live"

: > "$B/log"
build env CGA_USB_LIVE=1; rc=$?
assert_eq "an image with the live system is made" "$rc" "0"
G="$B/stage/boot/grub.cfg"; I="$B/stage/boot/isolinux.cfg"
assert_contains "the boot menu has the live line" "$G" "menuentry 'Try Statecraft (no change to this PC)'"
assert_contains "the boot menu keeps the install line" "$G" "menuentry 'Install Statecraft (you choose the disk)'"
assert_contains "the live line starts the live system of the stick" "$G" "linux /live/vmlinuz boot=live live-media-path=/live"
for word in nopersistence noswap systemd.swap=0 systemd.gpt_auto=0; do
  assert_contains "the live line carries $word" "$G" " $word"
  assert_contains "the BIOS live line carries $word" "$I" " $word"
done
live_line=$(grep -F 'boot=live' "$G")
case "$live_line" in *preseed*|*auto=true*) fail "the live line reads the answer file of the installer";; *) pass "the live line starts no installer";; esac
assert_contains "the line that changes nothing starts by itself" "$G" "set default=0"
assert_contains "it is the first line of the menu" <(grep "^menuentry" "$G" | head -n 1) "Try Statecraft"
box_line=$(grep -n "Start Statecraft (it is installed on this PC)" "$G" | cut -d: -f1); try_line=$(grep -n "^menuentry 'Try Statecraft" "$G" | cut -d: -f1)
[ "${box_line:-99}" -lt "${try_line:-0}" ] && pass "a PC that holds an installed box starts that box by itself" || fail "a PC that holds an installed box starts that box by itself"
assert_contains "the box is found by the file the installer leaves" "$G" "--set=box /boot/statecraft-box"
assert_contains "the start program of the disk is started" "$G" "chainloader /EFI/debian/grubx64.efi"
assert_contains "the BIOS menu starts the line that changes nothing by itself" "$I" "default live"
assert_contains "the BIOS menu says how to install" "$I" "type the word install"
assert_contains "the BIOS menu has the install label" "$I" "label install"
assert_contains "the live system goes to /live of the image" "$B/log" "-map $B/stage/live /live"
assert_eq "one xorriso call writes the image" "$(grep -c '^xorriso ' "$B/log")" "1"
assert_contains "the run says that the menu has the live line" "$B/out.txt" "Try Statecraft (no change to this PC)"

printf other > "$B/stage/live/initrd.img"
build env; rc=$?
assert_eq "a changed file of the live system is refused (exit 7)" "$rc" "7"

# -- (3) the start in live mode -----------------------------------------------------------------
echo "(3) the start in live mode"
S="$B/stage/statecraft"
# new_pc <name>: the root folder of a live system, with the files of the stick from (2) as the medium.
# The stub of mount puts what the store holds where the store is opened: two layers and the code.
new_pc() {
  F="$T/$1"; export STUB_LOG="$F/log" STUB_ROOT="$F/root"
  mkdir -p "$F/root/proc" "$F/root/run/live/medium/live" "$F/root/opt/statecraft-live" "$F/bin"; : > "$F/log"
  cp -R "$S" "$F/root/run/live/medium/statecraft"
  printf store > "$F/root/run/live/medium/live/store.squashfs"
  printf '%s  store.squashfs\n' "$(sha "$F/root/run/live/medium/live/store.squashfs")" > "$F/root/run/live/medium/live/LIVE.sha256"
  printf 'BOOT_IMAGE=/live/vmlinuz boot=live live-media-path=/live nopersistence noswap quiet\n' > "$F/root/proc/cmdline"
  printf '/dev/sdb1 /run/live/medium iso9660 ro 0 0\ntmpfs /run tmpfs rw 0 0\noverlay / overlay rw 0 0\n' > "$F/root/proc/mounts"
  printf 'MemTotal:       4000000 kB\nMemAvailable:   3000000 kB\n' > "$F/root/proc/meminfo"
  printf 'ACCOUNT=box\n' > "$F/root/opt/statecraft-live/live.conf"
  stub "$F/bin" swapoff 'exit 0'
  stub "$F/bin" swapon 'printf "%s" "${STUB_SWAP:-}"; exit 0'
  stub "$F/bin" docker 'exit 0'
  stub "$F/bin" systemctl 'exit 0'
  stub "$F/bin" chown 'exit 0'
  stub "$F/bin" ln 'exit 0'
  stub "$F/bin" mount 'for last in "$@"; do :; done
case "$*" in
  "-t squashfs "*) mkdir -p "$last/docker/image" "$last/docker/overlay2/aa/diff" "$last/docker/overlay2/bb/diff" "$last/code"
    echo list > "$last/docker/image/list"; echo A > "$last/docker/overlay2/aa/link"; echo big > "$last/docker/overlay2/aa/diff/program";;
  "-t overlay "*) mkdir -p "$last/scripts"; echo "APP_KEY=" > "$last/.env.example"
    printf "#!/bin/sh\necho \"kiosk KIOSK_YES=\$KIOSK_YES KIOSK_USER=\$KIOSK_USER\" >> \"\$STUB_LOG\"\n" > "$last/scripts/install-kiosk-display.sh";;
esac; exit 0'
  stub "$F/bin" runuser 'echo "pwd=$PWD" >> "$STUB_LOG"; exit ${STUB_START_RC:-0}'
  MEDIUM_SUM="$(tree_sum "$F/root/run/live/medium")"
}
start() { PATH="$F/bin:$REAL_PATH" LIVE_ROOT="$F/root" "$@" bash "$USB/live-start.sh" > "$F/out.txt" 2>&1; }

new_pc installed
printf 'BOOT_IMAGE=/boot/vmlinuz root=UUID=1 ro quiet\n' > "$F/root/proc/cmdline"
start env; rc=$?
assert_eq "a system that is not live is refused (exit 2)" "$rc" "2"
assert_absent "nothing is opened on a system that is not live" "$F/log" "mount "

new_pc mounted
printf '/dev/sda2 /mnt ext4 rw 0 0\n' >> "$F/root/proc/mounts"
start env; rc=$?
assert_eq "a mounted disk of the PC stops live mode (exit 7)" "$rc" "7"
assert_contains "the mounted disk is named" "$F/out.txt" "/dev/sda2"
assert_absent "Docker does not start over a mounted disk" "$F/log" "systemctl start docker"

new_pc swap
start env STUB_SWAP=/dev/sda3; rc=$?
assert_eq "a swap area that stays on stops live mode (exit 7)" "$rc" "7"
assert_contains "the swap areas are switched off first" "$F/log" "swapoff -a"

new_pc small
printf 'MemTotal:       1000 kB\nMemAvailable:   1000 kB\n' > "$F/root/proc/meminfo"
start env; rc=$?
assert_eq "too little memory stops live mode (exit 6)" "$rc" "6"
assert_contains "the line says that an install is still possible" "$F/out.txt" "can still be installed"
assert_absent "Docker does not start with too little memory" "$F/log" "systemctl start docker"

new_pc changed
printf 'other bytes' > "$F/root/run/live/medium/live/store.squashfs"
start env; rc=$?
assert_eq "a changed file of the stick stops live mode (exit 5)" "$rc" "5"
assert_absent "nothing is opened after a changed file" "$F/log" "mount "

new_pc good
find "$F/root" -type f | LC_ALL=C sort > "$F/before.list"
start env; rc=$?
assert_eq "a good start in live mode ends well" "$rc" "0"
A="$F/root/srv/statecraft/app"; D="$F/root/var/lib/docker"
V="$(sed -n 's/^LIGHT_VERSION=//p' "$S/usb.conf")"
assert_contains "the store of the stick is opened read-only" "$F/log" "mount -t squashfs -o loop,ro,nodev $F/root/run/live/medium/live/store.squashfs"
assert_contains "the data folder of Docker is in memory" "$F/log" "mount -t tmpfs"
assert_eq "three mounts and no other: the store, the memory folder, the code" "$(grep -c '^mount ' "$F/log")" "3"
assert_file "the lists of Docker are in memory" "$D/overlay2/aa/link"
assert_no_path "the programs of a layer are not copied to memory" "$D/overlay2/aa/diff/program"
assert_contains "each layer is a link to the stick" "$F/log" "ln -s /run/statecraft-live/store/docker/overlay2/bb/diff $D/overlay2/bb/diff"
assert_absent "no image is copied to memory" "$F/log" "docker load"
assert_contains "Docker starts" "$F/log" "systemctl start docker"
assert_contains "the settings of the live system carry the mark of live mode" "$A/.env.example" "CGA_LIVE_MODE=1"
assert_contains "Statecraft starts as the light install, with no network, no question and no build" "$F/log" "CGA_LIVE_MODE=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no CGA_OFFLINE=1 CGA_VERSION=$V CGA_RELEASE_BASE=file://$F/root/run/live/medium/statecraft/release bash get-started.sh --no-pull --light"
assert_contains "get-started.sh runs in the code folder" "$F/log" "pwd=$A"
assert_contains "the screen opens as the account of the system" "$F/log" "kiosk KIOSK_YES=1 KIOSK_USER=box"
assert_contains "the last lines say that nothing is written to a disk" "$F/out.txt" "nothing is written to its disks"
assert_contains "the last lines say how to install" "$F/out.txt" "restart it from the stick and choose the install line"
assert_eq "the stick is unchanged after the start" "$(tree_sum "$F/root/run/live/medium")" "$MEDIUM_SUM"
assert_no_path "the map baseline is not put in memory" "$A/storage/app/baseline/out"
# Every file the start wrote is under the memory folders of the live system.
find "$F/root" -type f | LC_ALL=C sort > "$F/after.list"
outside=$(comm -13 "$F/before.list" "$F/after.list" | grep -vc -e "^$F/root/run/statecraft-" -e "^$F/root/srv/statecraft/app/" -e "^$D/")
assert_eq "every new file is in a memory folder" "$outside" "0"
for word in 'mkfs' 'parted' 'fdisk' 'dd ' 'grub-install' 'swapon -a' 'apt-get' '/dev/'; do
  assert_absent "the start never calls: $word" "$F/log" "$word"
done
code_words=$(grep -Ev '^[[:space:]]*#' "$USB/live-start.sh" | grep -Ec '(^|[^a-z_-])(mkfs[a-z0-9.]*|parted|fdisk|sfdisk|dd|grub-install|wipefs|apt-get) ')
assert_eq "the start script holds no program that writes a disk" "$code_words" "0"
: > "$F/log"
start env; rc=$?
assert_eq "a second start does nothing" "$rc|$(grep -c . "$F/log")" "0|0"

new_pc failstart
start env STUB_START_RC=1; rc=$?
assert_eq "a start of Statecraft that fails stops live mode (exit 3)" "$rc" "3"
assert_contains "the stop line says that nothing was written to a disk" "$F/out.txt" "Nothing was written to a disk of this PC"
assert_contains "the stop line stays on the first screen" "$F/root/etc/issue.d/statecraft.issue" "Statecraft stopped: Statecraft did not start"
assert_no_path "live mode is not marked as running" "$F/root/run/statecraft-live/done"

# -- (4) the service ----------------------------------------------------------------------------
echo "(4) the service"
U="$USB/statecraft-live.service"
assert_contains "the service runs the start script" "$U" 'ExecStart=/bin/bash /opt/statecraft-live/live-start.sh'
assert_contains "the service runs only in a live system" "$U" 'ConditionKernelCommandLine=boot=live'
assert_contains "the lines show on the first screen" "$U" 'TTYPath=/dev/tty1'
assert_contains "the lines go to that screen on every processor type" "$U" 'StandardOutput=tty'
assert_contains "the login line waits for the start" "$U" 'Before=getty@tty1.service'
assert_contains "the README names live mode" "$USB/README.md" "Try Statecraft (no change to this PC)"
for f in build-live.sh live-root.sh live-store.sh live-start.sh statecraft-live.service; do
  assert_absent "no line of $f has a Windows line end" "$USB/$f" $'\r'
done

echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED"; exit 1
