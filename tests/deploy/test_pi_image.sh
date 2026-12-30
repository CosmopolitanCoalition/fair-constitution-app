#!/usr/bin/env bash
#
# test_pi_image.sh - the Statecraft card image for a Raspberry Pi (W-0815).
#
# Runs the REAL files of scripts/install/pi (build-pi.sh, pi-image.sh, firstboot-satellite.sh), the
# REAL scripts/install/usb/build-usb.sh and firstboot.sh, and the REAL scripts/baseline/
# load_baseline.sh in temp folders. Every outside program is a stub on PATH that logs its call
# (docker, chroot, apt-get, dpkg, systemctl, usermod, runuser, chown, xz). The docker stub runs the
# real pi-image.sh for the modes build and check, with two folders that stand for the two parts of
# the card. No image is opened, no loop device is used, no network is used, no card is written,
# and no file outside the temp folders is touched.
#
#   (1) the builder      build-pi.sh refuses a box that is not arm64 (2), a missing or wrong sha256
#                        of the Raspberry Pi OS image (2, 3), and a node address for the pi5 set (2);
#                        --dry-run changes nothing
#   (2) the pi5 card     the files are the ones of the USB stick, made by build-usb.sh with no
#                        Debian image and no xorriso; the packages come from the Raspberry Pi OS
#                        image; the card is marked BOARD=pi; the image and its sha256 are written;
#                        a second run collects nothing again
#   (3) the image work   the account of Raspberry Pi OS gets its name and a locked password; the
#                        keyboard question and cloud-init are off; SSH stays off; the first start
#                        is armed; the kernel line switches the memory control on; the check passes,
#                        and fails (9) on a changed file, on a switched-on SSH and on a password
#   (4) the pi3 card     no container image, no database, no map data and no Docker package; the
#                        screen programs, the code of the screen and the voice, and the wake word
#                        packages; the file for the node address
#   (5) first start pi5  firstboot.sh with BOARD=pi leaves the network and the package sources of
#                        Raspberry Pi OS as they are
#   (6) first start pi3  firstboot-satellite.sh refuses a changed file (5); with no node address it
#                        stops (6) with the words for the person and installs no screen; with the
#                        address it installs from the card only, sets up the screen for that node
#                        and the voice satellite with no network, starts no Docker, and cleans up;
#                        a voice setup that fails does not stop the screen
#
# Run from the repo:  bash tests/deploy/test_pi_image.sh
#
set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
PI="$REPO/scripts/install/pi"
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
line_of() { grep -n -F -- "$2" "$1" 2>/dev/null | head -n 1 | cut -d: -f1; }
assert_before() {
  local a b; a=$(line_of "$2" "$3"); b=$(line_of "$2" "$4")
  [[ -n "$a" && -n "$b" && "$a" -lt "$b" ]] && pass "$1" || fail "$1 (line '$3' = ${a:-none}, line '$4' = ${b:-none})"
}

T="$(mktemp -d 2>/dev/null || mktemp -d -t pi)"
trap 'rm -rf "$T"' EXIT
REAL_PATH="$PATH"
stub() {
  mkdir -p "$1"
  { printf '#!/usr/bin/env bash\necho "%s $*" >> "$STUB_LOG"\n' "$2"; printf '%s\n' "$3"; } > "$1/$2"
  chmod +x "$1/$2"
}

# ── the code folder and the box of the build ───────────────────────────────────────────────────
B="$T/build"; export STUB_LOG="$B/log"
mkdir -p "$B/src/scripts/install" "$B/src/scripts/baseline" "$B/src/scripts/release" "$B/src/public/build" "$B/src/public/i18n" "$B/src/vendor" \
  "$B/src/storage/app/secret" "$B/src/kiosk" "$B/src/voice-assistant" "$B/src/device-control" "$B/base"
cp -R "$USB" "$B/src/scripts/install/usb"; cp -R "$PI" "$B/src/scripts/install/pi"
cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/voice_licences.tsv" "$REPO/scripts/install/room-headless.sh" "$B/src/scripts/install/"
cp "$REPO/scripts/baseline/load_baseline.sh" "$B/src/scripts/baseline/"
cp "$REPO/scripts/release/build-local.sh" "$B/src/scripts/release/"
cp "$REPO/scripts/install-kiosk-display.sh" "$REPO/scripts/kiosk-display.conf.example" "$B/src/scripts/"
cp "$REPO/voice-assistant/install-satellite.sh" "$REPO/voice-assistant/requirements-satellite.txt" "$B/src/voice-assistant/"
echo kiosk > "$B/src/kiosk/kiosk.sh"; echo dc > "$B/src/device-control/README.md"
printf '01\tjurisdictions\t"id", "name"\tselect 1\n' > "$B/base/baseline_spec.tsv"
cp "$B/base/baseline_spec.tsv" "$B/src/scripts/baseline/baseline_spec.tsv"
printf 'places' > "$B/base/01_jurisdictions.copy.zst"
{ printf '# map baseline, source code 0123456789abcdef0123456789abcdef01234567\n'
  printf '01\tjurisdictions\t3\t6\t%s\n' "$(sha "$B/base/01_jurisdictions.copy.zst")"; } > "$B/base/MANIFEST.tsv"
printf 'APP_KEY=\n' > "$B/src/.env.example"; printf 'DB_PASSWORD=not-for-the-card\n' > "$B/src/.env"
printf 'a private file\n' > "$B/src/storage/app/secret/file.txt"
printf '<?php\n' > "$B/src/vendor/autoload.php"; printf 'hash\n' > "$B/src/vendor/.installed-hash"
printf '{}\n' > "$B/src/public/build/manifest.json"; printf '{}\n' > "$B/src/public/i18n/en.json"
printf '#!/usr/bin/env bash\n' > "$B/src/get-started.sh"
printf '.env\n/vendor/\n/public/build/\n/public/i18n/\n/storage/app/\n/dist/\n' > "$B/src/.gitignore"
( cd "$B/src" && git init -q . && git config core.autocrlf false && git add -A 2>/dev/null && git -c user.name=test -c user.email=test@example.org commit -q -m "test code" ) || fail "the test code folder could not be made"
printf 'raspberry pi os image\n' > "$B/raspios.img"

# new_card DIR: two folders that stand for the two parts of a Raspberry Pi OS card.
new_card() {
  mkdir -p "$1/root/etc/systemd/system/multi-user.target.wants" "$1/root/etc/ssh/sshd_config.d" "$1/root/etc/cloud" "$1/root/home/pi" "$1/root/root" "$1/boot"
  printf 'root:x:0:0:root:/root:/bin/bash\npi:x:1000:1000::/home/pi:/usr/sbin/nologin\n' > "$1/root/etc/passwd"
  printf 'root:*:20000:0:99999:7:::\npi::20000:0:99999:7:::\n' > "$1/root/etc/shadow"
  printf 'pi:x:1000:\n' > "$1/root/etc/group"; printf 'pi:100000:65536\n' > "$1/root/etc/subuid"
  echo unit > "$1/root/etc/systemd/system/multi-user.target.wants/userconfig.service"
  echo ban > "$1/root/etc/ssh/sshd_config.d/rename_user.conf"; echo raspberrypi > "$1/root/etc/hostname"
  printf 'console=serial0,115200 console=tty1 root=PARTUUID=2cbb566d-02 rootfstype=ext4 fsck.repair=yes rootwait resize\n' > "$1/boot/cmdline.txt"
  : > "$1/boot/user-data"
}
# chroot ROOT CMD...: the account programs of the card, on the files of the fake card.
stub "$B/bin" chroot 'r="$1"; shift
case "$1 $2" in
  "usermod -l") sed -i "s/^$4:/$3:/" "$r/etc/passwd" "$r/etc/shadow";;
  "usermod -m") sed -i "s|^\($5:[^:]*:[^:]*:[^:]*:[^:]*\):[^:]*:|\1:$4:|" "$r/etc/passwd";;
  "usermod -s") sed -i "s|^\($4:.*\):[^:]*$|\1:$3|" "$r/etc/passwd";;
  "usermod -p") sed -i "s|^$4:[^:]*:|$4:$3:|" "$r/etc/shadow";;
  "groupmod -n") sed -i "s/^$4:/$3:/" "$r/etc/group";;
esac; exit 0'
stub "$B/bin" xorriso 'exit 0'
stub "$B/bin" xz 'cat "${@: -1}"'
# docker: the image names of Compose, the saved images, and the container of the image work. For
# the modes build and check the REAL pi-image.sh runs on the folders of the fake card.
stub "$B/bin" docker 'case "$1 $2" in
  "compose config") printf "fc_app:local\nredis:7.4-alpine\nnginx:1.27-alpine\n";;
  "image inspect") name="$3"; [ "$3" = -f ] && name="$5"
    case "$4" in *Layers*) echo "[\"$name\"]";; *Id*) printf "sha256:%064d\n" 7;; esac;;
  "save -o") echo "image $4" > "$3";;
  "build "*|"tag "*) ;;
  "run --rm")
    mode="${@: -1}"; out=""; files=""; payload=""; envs=()
    while [ $# -gt 0 ]; do case "$1" in
      -v) case "$2" in *:/out) out="${2%:/out}";; *:/pi:ro) files="${2%:/pi:ro}";; *:/payload:ro) payload="${2%:/payload:ro}";; esac; shift;;
      -e) envs+=("$2"); shift;; esac; shift; done
    case "$mode" in
      debs) list="$(for e in "${envs[@]}"; do case "$e" in PI_LIST=*) echo "${e#PI_LIST=}";; esac; done)"
        echo deb > "$out/one_1_arm64.deb"; grep -Ev "^[[:space:]]*(#|$)" "$files/$list" | sed "s/^/Package: /" > "$out/Packages";;
      wheels) echo whl > "$out/pymicro_wakeword-2.5.0-py3-none-any.whl";;
      build|check) [ -z "${STUB_CARD:-}" ] && exit 0
        env "${envs[@]}" PI_FILES="$files" PI_PAYLOAD="$payload" PI_ROOT="$STUB_CARD/root" PI_BOOT="$STUB_CARD/boot" bash "$files/pi-image.sh" "$mode"; exit $?;;
    esac;;
esac; exit 0'
build() { ( cd "$B/src" && PATH="$B/bin:$REAL_PATH" CGA_PI_SRC="$B/src" CGA_PI_HOST_ARCH=arm64 CGA_USB_COMPRESS=0 CGA_PI_OS_IMAGE="$B/raspios.img" CGA_BASELINE_OUT="$B/base" \
  "$@" bash scripts/install/pi/build-pi.sh ${BUILD_ARGS:-} ) > "$B/out.txt" 2>&1; }
GOOD="CGA_PI_OS_SHA256=$(sha "$B/raspios.img")"

# ── (1) the builder ────────────────────────────────────────────────────────────────────────────
echo "(1) the builder"
build env "$GOOD" CGA_PI_HOST_ARCH=other CGA_PI_STAGE="$B/s0"; rc=$?
assert_eq "a box that is not arm64 is refused (exit 2)" "$rc" "2"
build env CGA_PI_OS_SHA256= CGA_PI_STAGE="$B/s0"; rc=$?
assert_eq "no sha256 of the Raspberry Pi OS image is refused (exit 2)" "$rc" "2"
build env "CGA_PI_OS_SHA256=$(printf 'f%.0s' $(seq 64))" CGA_PI_STAGE="$B/s0"; rc=$?
assert_eq "a Raspberry Pi OS image that differs from its sha256 is refused (exit 3)" "$rc" "3"
assert_no_path "nothing is written for a refused image" "$B/s0"
build env "$GOOD" CGA_PI_NODE_URL=http://192.0.2.10:8080 CGA_PI_STAGE="$B/s0"; rc=$?
assert_eq "a node address for the pi5 set is refused (exit 2)" "$rc" "2"
build env "$GOOD" CGA_PI_SET=pi3 CGA_PI_NODE_URL=http://192.0.2.10:8080/path CGA_PI_STAGE="$B/s0"; rc=$?
assert_eq "a node address with a path is refused (exit 2)" "$rc" "2"
build env "$GOOD" CGA_PI_SET=pi9 CGA_PI_STAGE="$B/s0"; rc=$?
assert_eq "an unknown set is refused (exit 2)" "$rc" "2"
: > "$B/log"
BUILD_ARGS=--dry-run build env "$GOOD" CGA_PI_STAGE="$B/dry" CGA_PI_OUT="$B/dry-out/card.img"; rc=$?
assert_eq "the dry run ends well" "$rc" "0"
assert_no_path "the dry run writes no work folder" "$B/dry"
assert_no_path "the dry run writes no image" "$B/dry-out"
assert_absent "the dry run starts no container" "$B/log" "docker run"
assert_contains "the dry run prints the image step" "$B/out.txt" "[dry run] \$ docker run --rm --privileged"

# ── (2) the pi5 card ───────────────────────────────────────────────────────────────────────────
echo "(2) the pi5 card"
C5="$T/card5"; new_card "$C5"; : > "$B/log"
build env "$GOOD" STUB_CARD="$C5" CGA_PI_STAGE="$B/s5" CGA_PI_OUT="$B/out5/statecraft-pi5.img" CGA_PI_ACCOUNT=box CGA_PI_HOSTNAME=kitchen; rc=$?
assert_eq "a good run for the pi5 set ends well" "$rc" "0"
[ "$rc" = 0 ] || tail -n 5 "$B/out.txt" >&2
S5="$B/s5/statecraft"
cp "$B/log" "$B/log.first"; cp "$B/out.txt" "$B/out.first"
for f in firstboot.sh statecraft-firstboot.service packages.list usb.conf light_lib.sh setup_txt.sh setup_text.env PAYLOAD.sha256 code/statecraft-code.tar.gz images/images.list debs/Packages baseline/out/MANIFEST.tsv; do
  assert_file "the pi5 card holds $f" "$S5/$f"
done
assert_contains "the card is marked as a Raspberry Pi card" "$S5/usb.conf" "BOARD=pi"
assert_contains "the first start gets the chosen account" "$S5/usb.conf" "ACCOUNT=box"
assert_absent "no xorriso runs: the card is not a Debian installer" "$B/log" "xorriso"
assert_contains "the packages are read with the programs of the Raspberry Pi OS image" "$B/log" "-e PI_LIST=packages.list -v $B/s5/work:/work:ro -v $B/s5/debs:/out debian:13 bash /pi/pi-image.sh debs"
assert_contains "the packages of the card are the list of the stick" "$S5/debs/Packages" "Package: docker.io"
assert_before "the packages are collected before the files of the card are written" "$B/log" "pi-image.sh debs" "docker save"
assert_before "the files are written before the image is made" "$B/log" "docker save" "pi-image.sh build"
assert_before "the image is checked after it is made" "$B/log" "pi-image.sh build" "pi-image.sh check"
assert_file "the image is written" "$B/out5/statecraft-pi5.img"
assert_eq "the sha256 file names the image" "$(cut -d' ' -f1 "$B/out5/statecraft-pi5.img.sha256")" "$(sha "$B/out5/statecraft-pi5.img")"
assert_contains "the last lines say how to write the card" "$B/out.txt" "Raspberry Pi Imager"
tar -tzf "$S5/code/statecraft-code.tar.gz" > "$B/code5.list"
grep -Eq '(^|/)\.env$' "$B/code5.list" && fail "the settings file .env is on the card" || pass "the settings file .env is not on the card"
assert_absent "nothing of storage/app is on the card" "$B/code5.list" "storage/app/secret"
: > "$B/log"
build env "$GOOD" STUB_CARD="$C5" CGA_PI_STAGE="$B/s5" CGA_PI_OUT="$B/out5/statecraft-pi5.img" CGA_PI_ACCOUNT=box CGA_PI_HOSTNAME=kitchen; rc=$?
assert_eq "a second run ends well" "$rc" "0"
assert_absent "a second run collects no package again" "$B/log" "pi-image.sh debs"
assert_absent "a second run saves no container image again" "$B/log" "docker save"
assert_contains "a second run makes and checks the image again" "$B/log" "pi-image.sh check"
build env "$GOOD" CGA_USB_PAYLOAD_ONLY=1 CGA_DEBIAN_ISO= bash -c 'cd . && CGA_USB_SRC="$PWD" CGA_USB_ARCH=arm64 CGA_USB_STAGE="$0/only" CGA_USB_DEBS_DIR="$0/s5/debs" bash scripts/install/usb/build-usb.sh; echo "rc=$?" > "$0/only.rc"; exit 1' "$B" 2>/dev/null
assert_eq "build-usb.sh writes its files with no Debian image when only the files are asked" "$(cat "$B/only.rc" 2>/dev/null)" "rc=0"
assert_no_path "the files alone are not marked as a Raspberry Pi card" "$B/only/boot"
assert_absent "the files of a PC stick carry no board mark" "$B/only/statecraft/usb.conf" "BOARD="

# ── (3) the image work ─────────────────────────────────────────────────────────────────────────
echo "(3) the image work"
R="$C5/root"; BT="$C5/boot"
assert_file "the files of the card are in the system part" "$R/opt/statecraft-usb/firstboot.sh"
assert_file "the service of the first start is in place" "$R/etc/systemd/system/statecraft-firstboot.service"
[ -e "$R/etc/systemd/system/multi-user.target.wants/statecraft-firstboot.service" ] && pass "the first start is armed" || fail "the first start is not armed"
assert_contains "the account of Raspberry Pi OS has the chosen name" "$R/etc/passwd" "box:x:1000:1000::/home/box:/bin/bash"
assert_absent "the account pi is gone" "$R/etc/passwd" "pi:x:"
assert_contains "the password of the account is locked" "$R/etc/shadow" 'box:!:'
assert_contains "the group of the account has its name" "$R/etc/group" "box:x:1000:"
assert_contains "the id ranges of the account have its name" "$R/etc/subuid" "box:100000"
assert_no_path "the keyboard question of Raspberry Pi OS is not started" "$R/etc/systemd/system/multi-user.target.wants/userconfig.service"
assert_eq "the keyboard question cannot be started" "$(readlink "$R/etc/systemd/system/userconfig.service")" "/dev/null"
assert_file "cloud-init is off" "$R/etc/cloud/cloud-init.disabled"
assert_eq "the Pi has the chosen host name" "$(cat "$R/etc/hostname")" "kitchen"
assert_contains "the Pi finds its own name" "$R/etc/hosts" "kitchen"
assert_contains "the kernel line switches the memory control on" "$BT/cmdline.txt" "rootwait resize cgroup_enable=memory cgroup_memory=1"
assert_eq "the kernel line is one line" "$(grep -c . "$BT/cmdline.txt")" "1"
assert_contains "the card says what it is, for a person at a PC" "$BT/statecraft-card.txt" "Statecraft card for a Raspberry Pi. Set: pi5."
assert_no_path "a pi5 card has no file for a node address" "$BT/statecraft-node.txt"
assert_contains "the account programs run inside the system of the card" "$B/log.first" "chroot $R usermod -l box pi"
assert_contains "every point of the check is printed" "$B/out.first" "ok: every file of the card equals the checksum list"
assert_contains "the check ends with its result" "$B/out.first" "Every point holds."
assert_absent "no point of the check failed" "$B/out.first" "FAILED:"
check() { PATH="$B/bin:$REAL_PATH" PI_SET="${SETNAME:-pi5}" PI_ACCOUNT=box PI_HOSTNAME=kitchen PI_ROOT="$1/root" PI_BOOT="$1/boot" bash "$PI/pi-image.sh" check > "$B/check.txt" 2>&1; }
check "$C5"; assert_eq "the check of the good card ends well" "$?" "0"
printf 'other bytes' > "$R/opt/statecraft-usb/images/01-fc_app_local.tar"
check "$C5"; assert_eq "a changed file fails the check (exit 9)" "$?" "9"
assert_contains "the failed point is named" "$B/check.txt" "FAILED: every file of the card equals the checksum list"
echo "image fc_app:local" > "$R/opt/statecraft-usb/images/01-fc_app_local.tar"
check "$C5"; assert_eq "the repaired card passes again" "$?" "0"
: > "$BT/ssh"; check "$C5"; assert_eq "a card that switches SSH on fails the check (exit 9)" "$?" "9"; rm -f "$BT/ssh"
sed -i 's/^root:\*:/root:set:/' "$R/etc/shadow"; check "$C5"; assert_eq "a card with a password fails the check (exit 9)" "$?" "9"
assert_contains "the password point is named" "$B/check.txt" "FAILED: no account has a password"
sed -i 's/^root:set:/root:*:/' "$R/etc/shadow"
mkdir -p "$R/home/box/.ssh"; : > "$R/home/box/.ssh/authorized_keys"; check "$C5"; assert_eq "a card with a login key fails the check (exit 9)" "$?" "9"
rm -rf "$R/home/box/.ssh"
NOPI="$T/nopi"; mkdir -p "$NOPI/root/etc" "$NOPI/boot"
PATH="$B/bin:$REAL_PATH" PI_FILES="$B/s5/files" PI_PAYLOAD="$S5" PI_ROOT="$NOPI/root" PI_BOOT="$NOPI/boot" bash "$PI/pi-image.sh" build > "$B/nopi.txt" 2>&1
assert_eq "an image that is not Raspberry Pi OS is refused (exit 8)" "$?" "8"

# ── (4) the pi3 card ───────────────────────────────────────────────────────────────────────────
echo "(4) the pi3 card"
C3="$T/card3"; new_card "$C3"; : > "$B/log"
build env "$GOOD" STUB_CARD="$C3" CGA_PI_SET=pi3 CGA_PI_STAGE="$B/s3" CGA_PI_OUT="$B/out3/statecraft-pi3.img" CGA_PI_NODE_URL=http://192.0.2.10:8080; rc=$?
assert_eq "a good run for the pi3 set ends well" "$rc" "0"
[ "$rc" = 0 ] || tail -n 5 "$B/out.txt" >&2
S3="$B/s3/statecraft"
for f in firstboot.sh statecraft-firstboot.service packages.list usb.conf setup_txt.sh setup_text.env PAYLOAD.sha256 code/statecraft-code.tar.gz debs/Packages wheels/pymicro_wakeword-2.5.0-py3-none-any.whl; do
  assert_file "the pi3 card holds $f" "$S3/$f"
done
cmp -s "$S3/firstboot.sh" "$PI/firstboot-satellite.sh" && pass "the first start of the pi3 card is the satellite one" || fail "the first start of the pi3 card is not firstboot-satellite.sh"
assert_no_path "the pi3 card holds no container image" "$S3/images"
assert_no_path "the pi3 card holds no map data" "$S3/baseline"
assert_absent "no container image is saved for the pi3 card" "$B/log" "docker save"
assert_absent "Docker is not among the packages of the pi3 card" "$S3/debs/Packages" "docker"
assert_contains "the screen is among the packages of the pi3 card" "$S3/debs/Packages" "Package: chromium"
tar -tzf "$S3/code/statecraft-code.tar.gz" > "$B/code3.list"
assert_contains "the code holds the screen install" "$B/code3.list" "scripts/install-kiosk-display.sh"
assert_contains "the code holds the room voice install" "$B/code3.list" "scripts/install/room-headless.sh"
assert_contains "the code holds the voice loop" "$B/code3.list" "voice-assistant/requirements-satellite.txt"
assert_absent "the code holds no library" "$B/code3.list" "vendor/"
assert_absent "the code holds no interface" "$B/code3.list" "public/"
( cd "$S3" && sha256sum -c --quiet PAYLOAD.sha256 ) >/dev/null 2>&1 && pass "every file of the pi3 card equals the checksum list" || fail "the checksum list of the pi3 card does not hold"
assert_contains "the node address is on the part of the card every PC can open" "$C3/boot/statecraft-node.txt" "http://192.0.2.10:8080"
assert_contains "the kernel line of a pi3 card is not changed" "$C3/boot/cmdline.txt" "rootwait resize"
assert_absent "a pi3 card needs no memory control for containers" "$C3/boot/cmdline.txt" "cgroup_enable"
assert_eq "the pi3 card has its own host name" "$(cat "$C3/root/etc/hostname")" "statecraft-room"
assert_contains "the pi3 card passes its check" "$B/out.txt" "ok: the card carries no container image, no database and no map data"
assert_contains "remote login is off on a card, unless the maker asked for it" "$C3/boot/statecraft-node.txt" "remote-login=off"
assert_contains "the last lines name the node file" "$B/out.txt" "statecraft-node.txt"

# ── (5) the first start of a pi5 card ──────────────────────────────────────────────────────────
echo "(5) the first start of a pi5 card"
F="$T/first5"; export STUB_LOG="$F/log"; mkdir -p "$F/root/opt" "$F/bin"; : > "$F/log"
cp -R "$S5" "$F/root/opt/statecraft-usb"
stub "$F/bin" sh 'case "$1" in */install-kiosk-display.sh) echo "kiosk KIOSK_USER=$KIOSK_USER" >> "$STUB_LOG"; exit 0;; esac; exec /bin/sh "$@"'
for p in apt-get dpkg systemctl usermod chown docker sleep; do stub "$F/bin" "$p" 'exit 0'; done
stub "$F/bin" runuser 'marks="$PWD/storage/app/baseline/load"
case "$*" in
  *"baseline:fetch --state"*) mkdir -p "$marks"; : > "$marks/jurisdictions.loaded"; printf "jurisdictions\t3\t3\n" > "$marks/counts.tsv"; echo "{\"state\":\"loaded\",\"error\":null}";;
esac; exit 0'
PATH="$F/bin:$REAL_PATH" FIRSTBOOT_ROOT="$F/root" FIRSTBOOT_POLL_SECONDS=0 CGA_INSTALL_MODE=full bash "$F/root/opt/statecraft-usb/firstboot.sh" > "$F/out.txt" 2>&1; rc=$?
assert_eq "the first start of a pi5 card ends well" "$rc" "0"
[ "$rc" = 0 ] || tail -n 5 "$F/out.txt" >&2
assert_contains "the line says that Raspberry Pi OS keeps its network" "$F/out.txt" "The network and the package sources of Raspberry Pi OS stay as they are."
assert_absent "the network service of the PC stick is not switched on" "$F/log" "systemd-networkd"
assert_no_path "no network file of the PC stick is written" "$F/root/etc/systemd/network/80-statecraft-dhcp.network"
assert_no_path "the package sources of Raspberry Pi OS are not replaced" "$F/root/etc/apt/sources.list"
assert_no_path "the package source of the card is removed" "$F/root/etc/apt/sources.list.d/statecraft-usb.list"
assert_contains "the packages come from the card only" "$F/log" "Dir::Etc::sourceparts=- "
assert_contains "the screen is set up as the account of the card" "$F/log" "kiosk KIOSK_USER=box"
assert_file "the first start is marked finished" "$F/root/var/lib/statecraft-firstboot/done"

# ── (6) the first start of a pi3 card ──────────────────────────────────────────────────────────
echo "(6) the first start of a pi3 card"
new_pi3() {
  F="$T/$1"; export STUB_LOG="$F/log"; mkdir -p "$F/root/opt" "$F/root/boot/firmware" "$F/bin"; : > "$F/log"
  cp -R "$S3" "$F/root/opt/statecraft-usb"
  for p in dpkg systemctl chown; do stub "$F/bin" "$p" 'exit 0'; done
  stub "$F/bin" apt-get 'exit 0'
  stub "$F/bin" docker 'exit 0'
  # sh SCRIPT: the two real installers are replaced by a line in the log; every other call is real.
  stub "$F/bin" sh 'case "$1" in
    */install-kiosk-display.sh) echo "kiosk KIOSK_YES=$KIOSK_YES KIOSK_USER=$KIOSK_USER KIOSK_NODE_URL=$KIOSK_NODE_URL" >> "$STUB_LOG"; exit 0;;
    */room-headless.sh) echo "voice ROOM_USER=$ROOM_USER ROOM_SPEECH=$ROOM_SPEECH ROOM_NODE_URL=$ROOM_NODE_URL ROOM_INSTALL_PACKAGES=$ROOM_INSTALL_PACKAGES ROOM_NO_DOCKER=$ROOM_NO_DOCKER PIP_NO_INDEX=$PIP_NO_INDEX PIP_FIND_LINKS=$PIP_FIND_LINKS" >> "$STUB_LOG"; exit ${STUB_VOICE_RC:-0};;
  esac; exec /bin/sh "$@"'
}
first3() { PATH="$F/bin:$REAL_PATH" FIRSTBOOT_ROOT="$F/root" "$@" bash "$F/root/opt/statecraft-usb/firstboot.sh" > "$F/out.txt" 2>&1; }

new_pi3 changed3
printf 'other bytes' > "$F/root/opt/statecraft-usb/wheels/pymicro_wakeword-2.5.0-py3-none-any.whl"
first3 env; rc=$?
assert_eq "a changed file of the card stops the first start (exit 5)" "$rc" "5"
assert_absent "nothing is installed after a changed file" "$F/log" "apt-get"

new_pi3 nonode
first3 env; rc=$?
assert_eq "a card with no node address stops the first start (exit 6)" "$rc" "6"
assert_contains "the person reads what to do" "$F/root/etc/issue.d/statecraft.issue" "open the file statecraft-node.txt on the card, write the address of the node in one line"
assert_absent "no screen is set up with no node" "$F/log" "kiosk KIOSK_YES"
assert_no_path "the first start is not marked finished with no node" "$F/root/var/lib/statecraft-firstboot/done"
printf '# The address of your Statecraft node, in one line, such as:\r\n# http://192.0.2.10:8080\r\nhttp://192.0.2.77:8080/\r\n' > "$F/root/boot/firmware/statecraft-node.txt"
: > "$F/log"
first3 env; rc=$?
assert_eq "with the address written, the next start goes on and ends well" "$rc" "0"
[ "$rc" = 0 ] || tail -n 5 "$F/out.txt" >&2
assert_absent "a finished step does not run again: the packages" "$F/log" "apt-get"
assert_contains "the screen opens the node of the file, with no question" "$F/log" "kiosk KIOSK_YES=1 KIOSK_USER=statecraft KIOSK_NODE_URL=http://192.0.2.77:8080"
assert_contains "the voice is a satellite of that node, from the card only" "$F/log" "voice ROOM_USER=statecraft ROOM_SPEECH=node ROOM_NODE_URL=http://192.0.2.77:8080 ROOM_INSTALL_PACKAGES=no ROOM_NO_DOCKER=1 PIP_NO_INDEX=1 PIP_FIND_LINKS=/var/lib/statecraft-firstboot/wheels"
assert_before "the screen is set up before the voice" "$F/log" "kiosk KIOSK_YES=1" "voice ROOM_USER"
assert_absent "no Docker program is started on a pi3 card" "$F/log" "docker "
assert_file "the scripts are in the code folder" "$F/root/srv/statecraft/app/scripts/install/room-headless.sh"
assert_file "the wake word packages stay for the voice setup" "$F/root/var/lib/statecraft-firstboot/wheels/pymicro_wakeword-2.5.0-py3-none-any.whl"
assert_file "the first start is marked finished" "$F/root/var/lib/statecraft-firstboot/done"
assert_no_path "the files of the card leave the disk" "$F/root/opt/statecraft-usb"
assert_no_path "the package source of the card is removed" "$F/root/etc/apt/sources.list.d/statecraft-usb.list"
assert_contains "the last line names the node" "$F/out.txt" "This Pi is ready. The screen shows the Statecraft node at http://192.0.2.77:8080."

new_pi3 login3
printf 'http://192.0.2.10:8080\r\nremote-login=on\r\n' > "$F/root/boot/firmware/statecraft-node.txt"
for s in ssh-keygen chpasswd; do printf '#!/bin/sh\n[ "$0" = "${0%%chpasswd}" ] || cat > "%s"\nexit 0\n' "$F/pw" > "$F/bin/$s"; chmod +x "$F/bin/$s"; done
printf '#!/bin/sh\necho 192.0.2.55\n' > "$F/bin/hostname"; chmod +x "$F/bin/hostname"
first3 env FIRSTBOOT_LOGIN_WAIT=1 FIRSTBOOT_TTY=/dev/null; rc=$?
assert_eq "a card with remote login on ends well" "$rc" "0"
pw="$(sed -n 's/^statecraft://p' "$F/pw")"
assert_eq "the Pi made a password of 16 signs in four parts" "$(printf '%s' "$pw" | grep -cE '^([a-z2-9]{4}-){3}[a-z2-9]{4}$')" "1"
assert_contains "the screen shows the password" "$F/out.txt" "$pw"
assert_contains "the screen shows the address" "$F/out.txt" "ssh statecraft@192.0.2.55"
assert_eq "the password is in no file of the Pi" "$(grep -rlF -- "$pw" "$F/root" | wc -l | tr -d ' ')" "0"

new_pi3 good3
printf 'http://192.0.2.10:8080\n' > "$F/root/boot/firmware/statecraft-node.txt"
first3 env STUB_VOICE_RC=1; rc=$?
assert_eq "a voice setup that is not complete does not stop the first start" "$rc" "0"
assert_contains "the line says that the screen works" "$F/out.txt" "The voice satellite is not complete"
assert_contains "the packages come from the card only" "$F/log" "Dir::Etc::sourcelist=$F/root/etc/apt/sources.list.d/statecraft-usb.list -o Dir::Etc::sourceparts=- "
assert_eq "every apt-get call reads the card only" "$(grep -c '^apt-get ' "$F/log")" "$(grep -c '^apt-get .*Dir::Etc::sourceparts=- ' "$F/log")"
assert_contains "the screen and sound programs are installed" "$F/log" "install -y --no-install-recommends cage chromium curl"
: > "$F/log"; cp -R "$S3" "$F/root/opt/statecraft-usb"
first3 env; rc=$?
assert_eq "a start after the finished first start does nothing" "$rc|$(grep -c . "$F/log")" "0|0"

echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED"; exit 1
