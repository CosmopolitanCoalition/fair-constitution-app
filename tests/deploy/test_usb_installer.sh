#!/usr/bin/env bash
#
# test_usb_installer.sh - the Statecraft USB installer (W-0813).
#
# Runs the REAL files of scripts/install/usb (preseed.cfg, pick-disk.sh, late.sh, build-usb.sh,
# firstboot.sh) and the REAL scripts/baseline/load_baseline.sh in temp folders. Every outside
# program is a stub on PATH that logs its call (xorriso, docker, apt-get, systemctl, usermod,
# runuser, chown, in-target, list-devices, mount). No installer runs, no disk is written, no
# network is used, and no file outside the temp folders is touched.
#
#   (1) the answer file   the person answers the language, the account, the password and the disk; no
#                         network and no mirror; no password and no key; the last step is late.sh
#   (2) the start program goes to the disk of the new system, never to the stick
#   (3) the last step     late.sh copies the files of the stick and arms the first start
#   (4) the image         build-usb.sh refuses a Debian image that differs from its sha256 (3),
#                         code with no built interface (4), a changed map baseline file (5) and
#                         an image that is not on the box (6); a good run writes the files of the
#                         stick with a checksum list that holds, never .env or storage/app, and
#                         one xorriso call that keeps the boot records; a second run saves no
#                         image again; --dry-run changes nothing
#   (5) the first start   firstboot.sh refuses a changed file (5) before anything is installed;
#                         a good run installs from the stick only, loads the images, puts the
#                         code and the baseline in place, starts Statecraft with no update and no
#                         build, loads the base and checks the row counts, sets up the screen,
#                         and cleans up; a PC with little memory gets the light install; a count that differs stops the run (4); a run that
#                         stopped goes on after its last finished step
#   (6) get-started.sh    CGA_INTERFACE_PREBUILT=1 with a built interface runs no build; without
#                         a built interface the build runs
#
# Run from the repo:  bash tests/deploy/test_usb_installer.sh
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
line_of() { grep -n -F -- "$2" "$1" 2>/dev/null | head -n 1 | cut -d: -f1; }
assert_before() {
  local a b; a=$(line_of "$2" "$3"); b=$(line_of "$2" "$4")
  [[ -n "$a" && -n "$b" && "$a" -lt "$b" ]] && pass "$1" || fail "$1 (line '$3' = ${a:-none}, line '$4' = ${b:-none})"
}

T="$(mktemp -d 2>/dev/null || mktemp -d -t usb)"
trap 'rm -rf "$T"' EXIT
REAL_PATH="$PATH"

# stub <dir> <name> <body>: a program on PATH that logs its call to $STUB_LOG, then runs the body.
stub() {
  mkdir -p "$1"
  { printf '#!/usr/bin/env bash\necho "%s $*" >> "$STUB_LOG"\n' "$2"; printf '%s\n' "$3"; } > "$1/$2"
  chmod +x "$1/$2"
}

# ── (1) the answer file ────────────────────────────────────────────────────────────────────────
echo "(1) the answer file"
P="$USB/preseed.cfg"
for key in 'passwd/root-login boolean false' 'clock-setup/utc boolean true' 'partman-auto/choose_recipe select atomic' \
  'pkgsel/run_tasksel boolean false' 'apt-setup/no_mirror boolean true' 'grub-installer/force-efi-extra-removable boolean true' 'popularity-contest/participate boolean false'; do
  assert_contains "the answer is given: $key" "$P" "$key"
done
grep -v '^#' "$P" > "$T/answers"
for key in debian-installer/locale keyboard-configuration netcfg/get_hostname passwd/user time/zone partman-auto/method partman-auto/disk partman/confirm \
  partman-partitioning/confirm partman/choose_partition partman-md partman-lvm grub-installer/bootdev finish-install/reboot_in_progress; do
  assert_absent "the person answers it, not the file: $key" "$T/answers" "$key"
done
assert_contains "no network is set up during the install" "$P" 'd-i netcfg/enable boolean false'
assert_contains "no package mirror is used" "$P" 'd-i apt-setup/use_mirror boolean false'
assert_contains "no time server is asked" "$P" 'd-i clock-setup/ntp boolean false'
assert_contains "the name of the PC is asked before the disk" "$P" 'd-i partman/early_command string sh /cdrom/statecraft/ask-name.sh'
assert_contains "the last step is late.sh" "$P" 'd-i preseed/late_command string sh /cdrom/statecraft/late.sh'
assert_contains "the signed grub is installed, so a PC with Secure Boot starts the disk" "$T/answers" 'd-i pkgsel/include string grub-efi-amd64-signed efibootmgr'
assert_absent "no password is in the answer file" "$T/answers" 'password'
assert_absent "no key is in the answer file" "$P" 'ssh-'
assert_absent "no line of the answer file has a Windows line end" "$P" $'\r'

# ── (2) the disk of the start program ──────────────────────────────────────────────────────────
echo "(2) the disk of the start program"
D="$T/disk"; export STUB_LOG="$D/log"; mkdir -p "$D"; : > "$D/log"
stub "$D/bin" debconf-set 'exit 0'
stub "$D/bin" mount 'printf "%s\n" "$STUB_MOUNTS"'
# readlink of a folder that is no link gives the folder, so real folders stand for the links of /sys.
stub "$D/bin" readlink 'case "$2" in */sdb2) echo "$STUB_SYS/devices/sdb/sdb2";; */nvme0n1p2) echo "$STUB_SYS/devices/nvme0n1/nvme0n1p2";; */sdc1) echo "$STUB_SYS/devices/sdc/sdc1";; esac'
for part in sdb2 nvme0n1p2 sdc1; do mkdir -p "$D/sys/class/block/$part"; : > "$D/sys/class/block/$part/partition"; done
boot_disk() { : > "$D/log"; PATH="$D/bin:$REAL_PATH" STUB_SYS="$D/sys" BOOT_SYS="$D/sys" STUB_MOUNTS="$1" sh "$USB/boot-disk.sh"; grep -F debconf-set "$D/log"; }
assert_eq "the start program goes to the disk of the new system, not to the stick" "$(boot_disk $'/dev/sda1 on /cdrom type vfat (ro)\n/dev/sdb2 on /target type ext4 (rw)')" "debconf-set grub-installer/bootdev /dev/sdb"
assert_eq "an NVMe disk is named without its partition" "$(boot_disk '/dev/nvme0n1p2 on /target type ext4 (rw)')" "debconf-set grub-installer/bootdev /dev/nvme0n1"
assert_eq "a separate boot partition decides" "$(boot_disk $'/dev/sdb2 on /target type ext4 (rw)\n/dev/sdc1 on /target/boot type ext4 (rw)')" "debconf-set grub-installer/bootdev /dev/sdc"
assert_eq "an unusual layout: the installer asks" "$(boot_disk '/dev/mapper/vg-root on /target type ext4 (rw)')" ""
assert_contains "the name question arms that step" "$USB/ask-name.sh" "sh /cdrom/statecraft/boot-disk.sh"

# The question for the name also takes the stick out of the list of disks. The debconf program of the
# installer is a stub: it answers from two shell variables.
N="$T/name"; mkdir -p "$N"
cat > "$N/confmodule" <<'STUB'
VALUE=""
db_get() { RET="$VALUE"; }; db_set() { VALUE="$2"; }; db_fset() { :; }
db_input() { echo asked >> "$STUB_NAME/asked"; VALUE="${STUB_ANSWER:-}"; }; db_go() { :; }
STUB
printf 'for partdev in $PARTDEVS; do\n\tset -- $partdev\n\t\tdevice=$1\n\t\techo "$device"\ndone\n' > "$N/list.real"
sed -e "s#/usr/share/debconf/confmodule#$N/confmodule#" -e "s#/usr/lib/post-base-installer.d#$N/hooks#" -e "s#/tmp/statecraft-hostname#$N/hostname#" "$USB/ask-name.sh" > "$N/ask-name.sh"
ask_name() { # MOUNT LINE; the disks that the installer lists after it
  cp "$N/list.real" "$N/list"; rm -f "$N/asked" "$N/hostname"; printf '%s\n' "$1" > "$N/mounts"
  STUB_NAME="$N" CGA_MOUNTS="$N/mounts" CGA_SYS_BLOCK="$N/block" CGA_PARTMAN_LIST="$N/list" CGA_HOSTNAME_FILE="$N/typed" sh "$N/ask-name.sh"
  PARTDEVS="/dev/sda /dev/sdaa /dev/vda" sh -e "$N/list" | tr '\n' ' '
}
mkdir -p "$N/sys/sda/sda1" "$N/block"; : > "$N/sys/sda/sda1/partition"; ln -s "$N/sys/sda/sda1" "$N/block/sda1"; ln -s "$N/sys/sda" "$N/block/sda"
export STUB_ANSWER=kitchen
assert_eq "a stick with a raw copy is not in the list of disks" "$(ask_name '/dev/sda /cdrom iso9660 ro 0 0')" "/dev/sdaa /dev/vda "
assert_eq "the name of the person is kept" "$(cat "$N/hostname")" "kitchen"
assert_eq "a stick with a file copy is not in the list of disks" "$(ask_name '/dev/sda1 /cdrom vfat ro 0 0')" "/dev/sdaa /dev/vda "
assert_eq "with no known stick every disk is in the list" "$(ask_name 'tmpfs /tmp tmpfs rw 0 0')" "/dev/sda /dev/sdaa /dev/vda "
echo Office > "$N/typed"
ask_name '/dev/sda /cdrom iso9660 ro 0 0' > /dev/null
assert_eq "a name that the installer asked before is taken" "$(cat "$N/hostname")" "office"
assert_eq "and the person is not asked again" "$([ -e "$N/asked" ] && echo asked)" ""
echo 'bad name' > "$N/typed"
ask_name '/dev/sda /cdrom iso9660 ro 0 0' > /dev/null
assert_eq "a wrong name is asked again" "$(cat "$N/hostname")" "kitchen"
rm -f "$N/typed"; unset STUB_ANSWER
assert_contains "a PC with no network card shows no list of drivers" "$P" 'd-i ethdetect/module_select select no ethernet card'

# A PC whose memory for start entries is full: the installer writes the start program without the entry.
printf '\t\tlog-output -t grub-installer $chroot $ROOT grub-install $grub_install_params "$bootdev" || CODE=$?\n' > "$D/gi"
for _ in 1 2; do STUB_SYS="$D/sys" BOOT_SYS="$D/sys" STUB_MOUNTS="" STUB_LOG="$D/log" PATH="$D/bin:$REAL_PATH" BOOT_GRUB_INSTALLER="$D/gi" BOOT_RETRY="$D/retry.sh" sh "$USB/boot-disk.sh"; done
grub_try() { # RESULT-WITH-ENTRY RESULT-WITHOUT PACKAGE
  { printf 'info() { :; }\nlog-output() { shift 2; "$@"; }\nin_new() { shift; case "$1" in grub-install) echo "$*"; case "$*" in *--no-nvram*) return %s ;; esac; return %s ;; esac; cat; }\n' "$2" "$1"
    printf 'chroot=in_new; ROOT=/target; grub_package=%s; bootdev=dummy; grub_install_params=--force; CODE=0\n' "$3"; cat "$D/gi"; echo 'echo "code $CODE"'; } > "$D/try.sh"
  bash "$D/try.sh" | tr '\n' ';'; }
assert_eq "the start entry is saved when there is room" "$(grub_try 0 0 grub-efi-amd64)" "grub-install --force dummy;code 0;"
assert_eq "with no room the start program is written without the entry" "$(grub_try 1 0 grub-efi-amd64)" "grub-install --force dummy;grub-efi-amd64 grub2/update_nvram boolean false;grub-install --force --no-nvram dummy;code 0;"
assert_contains "another fault still stops the installer" <(grub_try 1 1 grub-efi-amd64) "code 1"
assert_eq "a BIOS PC has no second try" "$(grub_try 1 0 grub-pc)" "grub-install --force dummy;code 1;"

# ── (3) the last step of the installer ─────────────────────────────────────────────────────────
echo "(3) the last step of the installer"
L="$T/late"; export STUB_LOG="$L/log"; mkdir -p "$L/cdrom/statecraft/images" "$L/target"
cp "$USB/firstboot.sh" "$USB/statecraft-firstboot.service" "$L/cdrom/statecraft/"
echo img > "$L/cdrom/statecraft/images/01-a.tar"
mkdir -p "$L/target/etc/default"; printf 'root:x:0:0::/root:/bin/sh\nana:x:1000:1000:Ana,,,:/home/ana:/bin/bash\n' > "$L/target/etc/passwd"
printf 'LANG="es_ES.UTF-8"\n' > "$L/target/etc/default/locale"; : > "$L/cdrom/statecraft/setup_text.es.env"; printf 'kitchen\n' > "$L/name"
printf 'ACCOUNT=box\nHOSTNAME=statecraft\n' > "$L/cdrom/statecraft/usb.conf"
stub "$L/bin" in-target 'exit 0'
# The installer has no du. With the du of this machine the test passed, and the real installer stopped here.
stub "$L/bin" du 'exit 127'
PATH="$L/bin:$REAL_PATH" LATE_NAME_FILE="$L/name" LATE_CDROM="$L/cdrom" LATE_TARGET="$L/target" sh "$USB/late.sh"; rc=$?
assert_eq "late.sh ends well" "$rc" "0"
assert_file "the install script is on the disk" "$L/target/opt/statecraft-usb/firstboot.sh"
assert_file "the files of the stick are on the disk" "$L/target/opt/statecraft-usb/images/01-a.tar"
assert_file "the service of the first start is in place" "$L/target/etc/systemd/system/statecraft-firstboot.service"
assert_eq "the box gets its host name, which the installer without a network does not set" "$(cat "$L/target/etc/hostname")" "kitchen"
assert_contains "the box finds its own name" "$L/target/etc/hosts" "kitchen"
assert_contains "the first start gets the account the person made" "$L/target/opt/statecraft-usb/box.conf" "ACCOUNT=ana"
assert_contains "the first start speaks the language the person chose" "$L/target/opt/statecraft-usb/box.conf" "CGA_SETUP_LANG=es"
assert_file "the disk is marked, so the stick does not install a second time" "$L/target/boot/statecraft-box"
assert_contains "the first start is armed in the new system" "$L/log" "in-target systemctl enable statecraft-firstboot.service"
# The copy takes minutes, so the installer shows the copied amount (its programs are stubs here).
stub "$L/bin" debconf-loadtemplate 'exit 0'
printf 'db_subst() { echo "$2=$3" >> "$LATE_SEEN"; }; db_progress() { echo "$1 $2" >> "$LATE_SEEN"; }\n' > "$L/confmodule"
stub "$L/bin" cp '/bin/cp "$@"; case "$1" in -a) sleep 1;; esac'
rm -rf "$L/target/opt"; export LATE_SEEN="$L/seen"
DEBIAN_HAS_FRONTEND=1 LATE_CONFMODULE="$L/confmodule" LATE_STEP=0.2 PATH="$L/bin:$REAL_PATH" LATE_NAME_FILE="$L/name" LATE_CDROM="$L/cdrom" LATE_TARGET="$L/target" sh "$USB/late.sh"; rc=$?
assert_eq "the copy with a progress line ends well" "$rc" "0"
assert_contains "the screen shows the copied amount" "$L/seen" "INFO statecraft/copy"
assert_file "the files are on the disk after it" "$L/target/opt/statecraft-usb/images/01-a.tar"
assert_eq "the amount is a number" "$(grep -c '^TOTAL=[0-9][0-9]*$' "$L/seen" | sed 's/^[1-9][0-9]*$/yes/')" "yes"
stub "$L/bin" df 'exit 1'; rm -rf "$L/target/opt"
DEBIAN_HAS_FRONTEND=1 LATE_CONFMODULE="$L/confmodule" LATE_STEP=0.2 PATH="$L/bin:$REAL_PATH" LATE_NAME_FILE="$L/name" LATE_CDROM="$L/cdrom" LATE_TARGET="$L/target" sh "$USB/late.sh"; rc=$?
assert_eq "an amount that cannot be read does not stop the copy" "$rc" "0"
rm -f "$L/bin/df"
stub "$L/bin" cp 'case "$1" in -a) exit 1;; *) /bin/cp "$@";; esac'
PATH="$L/bin:$REAL_PATH" LATE_NAME_FILE="$L/name" LATE_CDROM="$L/cdrom" LATE_TARGET="$L/target" sh "$USB/late.sh" 2>/dev/null; rc=$?
assert_eq "a copy that fails stops the installer step" "$rc" "1"
rm -f "$L/bin/cp"
rm -rf "$L/cdrom/statecraft"
PATH="$L/bin:$REAL_PATH" LATE_NAME_FILE="$L/name" LATE_CDROM="$L/cdrom" LATE_TARGET="$L/target" sh "$USB/late.sh" 2>/dev/null; rc=$?
assert_eq "a stick with no Statecraft files stops the installer step" "$rc" "1"
U="$USB/statecraft-firstboot.service"
assert_contains "the service runs the install script" "$U" 'ExecStart=/bin/bash /opt/statecraft-usb/firstboot.sh'
assert_contains "the service runs only until the first start is finished" "$U" 'ConditionPathExists=!/var/lib/statecraft-firstboot/done'
assert_contains "the service has no time limit" "$U" 'TimeoutStartSec=infinity'
assert_contains "the lines of the first start show on the first screen" "$U" 'TTYPath=/dev/tty1'
assert_contains "the lines go to that screen on every processor type" "$U" 'StandardOutput=tty'
assert_contains "the login line waits for the first start" "$U" 'Before=getty@tty1.service'

# ── (4) the image ──────────────────────────────────────────────────────────────────────────────
echo "(4) the image"
B="$T/build"; export STUB_LOG="$B/log"; mkdir -p "$B/src/scripts/install" "$B/src/scripts/baseline" "$B/src/public/build" "$B/src/vendor" "$B/src/storage/app/secret" "$B/base"
cp -R "$USB" "$B/src/scripts/install/usb"
cp "$REPO/scripts/baseline/load_baseline.sh" "$B/src/scripts/baseline/"
cp "$REPO/scripts/install/setup_txt.sh" "$REPO/scripts/install/setup_text.env" "$REPO/scripts/install/light_lib.sh" "$REPO/scripts/install/voice_licences.tsv" "$B/src/scripts/install/"
mkdir -p "$B/src/scripts/release" && cp "$REPO/scripts/release/build-local.sh" "$B/src/scripts/release/"
printf '01\tjurisdictions\t"id", "name"\tselect 1\n02\tlegislatures\t"id"\tselect 1\n' > "$B/base/baseline_spec.tsv"
cp "$B/base/baseline_spec.tsv" "$B/src/scripts/baseline/baseline_spec.tsv"
printf 'places' > "$B/base/01_jurisdictions.copy.zst"; printf 'chambers' > "$B/base/02_legislatures.copy.zst"
{ printf '# map baseline, source code 0123456789abcdef0123456789abcdef01234567\n'
  printf '01\tjurisdictions\t3\t6\t%s\n' "$(sha "$B/base/01_jurisdictions.copy.zst")"
  printf '02\tlegislatures\t2\t8\t%s\n' "$(sha "$B/base/02_legislatures.copy.zst")"; } > "$B/base/MANIFEST.tsv"
printf 'APP_KEY=\n' > "$B/src/.env.example"; printf 'DB_PASSWORD=not-for-the-stick\n' > "$B/src/.env"
printf 'a private file\n' > "$B/src/storage/app/secret/file.txt"
printf '<?php\n' > "$B/src/vendor/autoload.php"; printf 'hash\n' > "$B/src/vendor/.installed-hash"
printf '#!/usr/bin/env bash\n' > "$B/src/get-started.sh"
printf '.env\n/vendor/\n/public/build/\n/public/i18n/\n/storage/app/\n/dist/\n' > "$B/src/.gitignore"
( cd "$B/src" && git init -q . && git config core.autocrlf false && git add -A 2>/dev/null && git -c user.name=test -c user.email=test@example.org commit -q -m "test code" ) || fail "the test code folder could not be made"
printf 'debian installer image\n' > "$B/debian.iso"
stub "$B/bin" xorriso 'while [ $# -gt 0 ]; do [ "$1" = "-outdev" ] && { echo image > "$2"; }; shift; done; exit 0'
# The web app and its workers are two images with the same layers, as Compose builds them.
stub "$B/bin" docker 'case "$1 $2" in
  "compose config") printf "fc_app:local\nfc_horizon:local\nredis:7.4-alpine\nnginx:1.27-alpine\n";;
  "image inspect") name="$3"; [ "$3" = -f ] && name="$5"
    case " ${STUB_MISSING_IMAGE:-} " in *" $name "*) exit 1;; esac
    case "$4" in *Layers*) case "$name" in fc_*) echo "[\"app\"]";; *) echo "[\"$name\"]";; esac;; *Id*) printf "sha256:%064d\n" 7;; esac;;
  "save -o") echo "image $4" > "$3";;
  "run --rm") case "$*" in *app_voice_piper:/d:ro*) v="$(mktemp -d)"; echo model > "$v/en_US-ljspeech-high.onnx"; echo "{}" > "$v/en_US-ljspeech-high.onnx.json"; tar -C "$v" -cf - .; exit 0;; esac
    out=""; for a in "$@"; do case "$a" in *:/out) out="${a%:/out}";; esac; done; echo deb > "$out/docker.io_1_amd64.deb"; echo "Package: docker.io" > "$out/Packages";;
esac; exit 0'
build() { ( cd "$B/src" && PATH="$B/bin:$REAL_PATH" CGA_USB_SRC="$B/src" CGA_USB_ARCH=amd64 CGA_USB_COMPRESS=0 CGA_DEBIAN_ISO="$B/debian.iso" CGA_BASELINE_OUT="$B/base" \
  CGA_USB_OUT="$B/out/statecraft-usb.iso" CGA_USB_STAGE="$B/stage" "$@" bash scripts/install/usb/build-usb.sh ${BUILD_ARGS:-} ) > "$B/out.txt" 2>&1; }
GOOD_ISO="CGA_DEBIAN_ISO_SHA256=$(sha "$B/debian.iso")"

build env "CGA_DEBIAN_ISO_SHA256=$(printf 'f%.0s' $(seq 64))"; rc=$?
assert_eq "a Debian image that differs from its sha256 is refused (exit 3)" "$rc" "3"
assert_no_path "nothing is written for a refused Debian image" "$B/stage"
build env CGA_DEBIAN_ISO_SHA256=; rc=$?
assert_eq "no sha256 of the Debian image is refused (exit 2)" "$rc" "2"
build env "$GOOD_ISO"; rc=$?
assert_eq "code with no built interface is refused (exit 4)" "$rc" "4"
printf '{}\n' > "$B/src/public/build/manifest.json"
build env "$GOOD_ISO"; rc=$?
assert_eq "a built interface with no texts is refused (exit 4)" "$rc" "4"
mkdir -p "$B/src/public/i18n"; printf '{}\n' > "$B/src/public/i18n/en.json"
printf 'changed' > "$B/base/02_legislatures.copy.zst"
build env "$GOOD_ISO"; rc=$?
assert_eq "a changed map baseline file is refused (exit 5)" "$rc" "5"
assert_no_path "no image is written for a changed map baseline file" "$B/out/statecraft-usb.iso"
printf 'chambers' > "$B/base/02_legislatures.copy.zst"
# People pass an image on, so a voice with no licence row stops the build (voice_licences.tsv).
build env "$GOOD_ISO" CGA_PIPER_VOICE=en_US-lessac-high; rc=$?
assert_eq "a voice that may not be passed on stops the image" "$rc" "6"
assert_contains "the refusal names the voice" "$B/out.txt" "en_US-lessac-high"
build env "$GOOD_ISO" STUB_MISSING_IMAGE=redis:7.4-alpine; rc=$?
assert_eq "a container image that is not on the box is refused (exit 6)" "$rc" "6"
assert_contains "the missing image is named" "$B/out.txt" "redis:7.4-alpine"
assert_contains "each container image is saved (the app, before the refusal)" "$B/log" "docker save -o $B/stage/statecraft/images/01-fc_app_local.tar.part fc_app:local"

: > "$B/log"
BUILD_ARGS=--dry-run build env "$GOOD_ISO" CGA_USB_STAGE="$B/dry-stage" CGA_USB_OUT="$B/dry-out/usb.iso"; rc=$?
assert_eq "the dry run ends well" "$rc" "0"
assert_no_path "the dry run writes no stick file" "$B/dry-stage/statecraft"
assert_no_path "the dry run writes no image" "$B/dry-out"
assert_absent "the dry run saves no container image" "$B/log" "docker save"
assert_absent "the dry run starts no xorriso" "$B/log" "xorriso"
assert_contains "the dry run prints the image step" "$B/out.txt" "[dry run] \$ xorriso"

: > "$B/log"
build env "$GOOD_ISO" CGA_USB_ACCOUNT=box CGA_USB_HOSTNAME=kitchen; rc=$?
assert_eq "a good run ends well" "$rc" "0"
S="$B/stage/statecraft"
for f in preseed.cfg ask-name.sh boot-disk.sh late.sh firstboot.sh statecraft-firstboot.service packages.list usb.conf setup_txt.sh setup_text.env PAYLOAD.sha256 \
  code/statecraft-code.tar.gz images/images.list debs/Packages baseline/out/MANIFEST.tsv baseline/out/baseline_spec.tsv baseline/out/01_jurisdictions.copy.zst; do
  assert_file "the stick holds $f" "$S/$f"
done
assert_contains "the installer proposes the chosen name of the PC" "$S/usb.conf" "HOSTNAME=kitchen"
assert_contains "the settings of the first start name the account" "$S/usb.conf" "ACCOUNT=box"
( cd "$S" && sha256sum -c --quiet PAYLOAD.sha256 ) > /dev/null 2>&1 && pass "every file of the stick equals the checksum list" || fail "the checksum list does not hold"
listed=$(grep -c . "$S/PAYLOAD.sha256"); onstick=$(find "$S" -type f ! -name PAYLOAD.sha256 | wc -l | tr -d ' ')
assert_eq "the checksum list names every file of the stick" "$listed" "$onstick"
tar -tzf "$S/code/statecraft-code.tar.gz" > "$B/code.list"
assert_contains "the code holds the tracked files" "$B/code.list" "./get-started.sh"
assert_contains "the code holds the libraries" "$B/code.list" "./vendor/.installed-hash"
assert_contains "the code holds the built interface" "$B/code.list" "./public/build/manifest.json"
assert_contains "the code holds the texts of the interface" "$B/code.list" "./public/i18n/en.json"
grep -Eq '(^|/)\.env$' "$B/code.list" && fail "the settings file .env is on the stick" || pass "the settings file .env is not on the stick"
assert_absent "nothing of storage/app is on the stick" "$B/code.list" "storage/app/secret"
assert_absent "an image saved by the run before is not saved again" "$B/log" "images/01-fc_app_local.tar.part"
assert_file "the app image is on the stick" "$S/images/01-fc_app_local.tar"
assert_absent "the images with the same layers are on the stick one time" "$S/images/images.list" "fc_horizon_local.tar"
assert_contains "the file of the web app names its workers too" "$S/images/images.list" "$(printf '01-fc_app_local.tar\tfc_horizon:local\tfull')"
assert_contains "the database cache is for both install kinds" "$S/images/images.list" "$(printf '03-redis_7.4-alpine.tar\tredis:7.4-alpine\tboth')"
V="$(sed -n 's/^LIGHT_VERSION=//p' "$S/usb.conf")"
assert_contains "the stick holds the app image of the light install" "$S/images/images.list" "$(printf 'statecraft-app:%s\tlight' "$V")"
R="$S/release/download/v$V"
( cd "$R" && sha256sum -c --quiet SHA256SUMS ) >/dev/null 2>&1 && pass "the light release on the stick equals its checksum list" || fail "the light release on the stick has no good checksum list"
assert_contains "the light release names its app image by its checksum" "$R/images-$V.txt" "app_id=sha256:"
tar -tzf "$R/cga-assets-$V.tar.gz" 2>/dev/null | grep '^public/build/manifest.json$' >/dev/null && pass "the light release holds the interface" || fail "the light release holds no interface"
assert_file "the rule that chooses the install kind is on the stick" "$S/light_lib.sh"
assert_contains "each container image is saved (the cache)" "$B/log" "docker save -o $S/images/03-redis_7.4-alpine.tar.part redis:7.4-alpine"
assert_contains "the speech service is on the stick, for the full install" "$S/images/images.list" "$(printf 'rhasspy/wyoming-piper:latest\tfull')"
assert_file "the voice the box speaks with is on the stick" "$S/voice/en_US-ljspeech-high.onnx"
assert_contains "the voice is in the checksum list" "$S/PAYLOAD.sha256" "voice/en_US-ljspeech-high.onnx"
assert_contains "the image list names each file" "$S/images/images.list" "03-redis_7.4-alpine.tar"
assert_eq "one xorriso call writes the image" "$(grep -c '^xorriso ' "$B/log")" "1"
assert_contains "the boot records of the Debian image are kept" "$B/log" "-boot_image any replay"
assert_contains "the files of the stick go to /statecraft" "$B/log" "-map $S /statecraft"
assert_contains "the boot menu of the image is replaced" "$B/log" "/boot/grub/grub.cfg"
assert_contains "the boot menu says that the person chooses the disk" "$B/stage/boot/grub.cfg" "you choose the disk"
assert_contains "the boot line reads the answer file" "$B/stage/boot/grub.cfg" "vmlinuz preseed/file=/cdrom/statecraft/preseed.cfg"
assert_absent "the boot line hides no question" "$B/stage/boot/grub.cfg" "priority="
assert_contains "the menu starts shim of the disk, which Secure Boot accepts" "$B/stage/boot/grub.cfg" "set boxfile=/EFI/debian/shimx64.efi"
assert_absent "a disk with no signed start file is not started by itself" "$B/stage/boot/grub.cfg" "grubx64.efi"
assert_contains "the BIOS boot menu reads the answer file too" "$B/stage/boot/isolinux.cfg" "preseed/file=/cdrom/statecraft/preseed.cfg"
assert_file "the image is written" "$B/out/statecraft-usb.iso"
assert_file "the sha256 of the image is written" "$B/out/statecraft-usb.iso.sha256"

: > "$B/log"
build env "$GOOD_ISO" CGA_USB_ACCOUNT=box CGA_USB_HOSTNAME=kitchen; rc=$?
assert_eq "a second run ends well" "$rc" "0"
assert_absent "a second run saves no container image again" "$B/log" "docker save"
assert_absent "a second run collects no package again" "$B/log" ":/out"
( cd "$S" && sha256sum -c --quiet PAYLOAD.sha256 ) > /dev/null 2>&1 && pass "the checksum list holds after the second run" || fail "the checksum list does not hold after the second run"
build env "$GOOD_ISO" CGA_USB_ARCH=arm64 CGA_USB_STAGE="$B/arm" CGA_USB_OUT="$B/arm-out/usb.iso"; rc=$?
assert_eq "an image for an arm64 PC is made" "$rc" "0"
assert_contains "the arm64 image starts the arm64 installer" "$B/arm/boot/grub.cfg" "linux /install.a64/vmlinuz"
assert_contains "the arm64 image installs the signed grub of arm64" "$B/arm/statecraft/preseed.cfg" "grub-efi-arm64-signed efibootmgr"
assert_contains "the arm64 menu starts shim of the disk" "$B/arm/boot/grub.cfg" "set boxfile=/EFI/debian/shimaa64.efi"
assert_contains "the arm64 image is written by xorriso" "$B/log" "-outdev $B/arm-out/usb.iso"
grep -F -- "-outdev $B/arm-out/usb.iso" "$B/log" | grep -q isolinux && fail "the arm64 image has a BIOS menu" || pass "the arm64 image has no BIOS menu"
: > "$B/log"
build env "$GOOD_ISO" CGA_USB_BASELINE=0 CGA_BASELINE_OUT="$B/no-such-folder" CGA_USB_STAGE="$B/small" CGA_USB_OUT="$B/small-out/usb.iso"; rc=$?
assert_eq "a small stick with no map files is made on a box that holds none" "$rc" "0"
assert_contains "it says that the box downloads the map data" "$B/out.txt" "The box downloads it in the background when it has a network."
assert_no_path "the small stick carries no map file" "$B/small/statecraft/baseline"
assert_contains "the first start of the small stick knows it" "$B/small/statecraft/usb.conf" "BASELINE=0"
assert_absent "a stick with the map files has no such line" "$S/usb.conf" "BASELINE="
# A file that a FAT32 stick cannot hold is stored in pieces.
mkdir -p "$B/bigbase"; cp "$B/base/"* "$B/bigbase/"; head -c 2500000 /dev/urandom > "$B/bigbase/01_jurisdictions.copy.zst"
sed -i "s/^01\tjurisdictions\t.*/01\tjurisdictions\t3\t2500000\t$(sha "$B/bigbase/01_jurisdictions.copy.zst")/" "$B/bigbase/MANIFEST.tsv"
build env "$GOOD_ISO" CGA_USB_CUT_MB=1 CGA_BASELINE_OUT="$B/bigbase" CGA_USB_STAGE="$B/cut" CGA_USB_OUT="$B/cut-out/usb.iso"; rc=$?
assert_eq "a stick with a large file is made" "$rc" "0"
assert_eq "the large file is on the stick in pieces only" "$(ls "$B/cut/statecraft/baseline/out" | grep -c '^01_jurisdictions.copy.zst.cut0[0-2]$')|$(ls "$B/cut/statecraft/baseline/out" | grep -c '^01_jurisdictions.copy.zst$')" "3|0"
mkdir -p "$B/novendor"; mv "$B/src/vendor" "$B/novendor/"
stub "$B/dbin" docker 'case "$*" in "exec fc_app test -f /var/www/html/vendor/autoload.php") exit 0;; "exec fc_app tar -C /var/www/html -cf - vendor") tar -C "$STUB_NOVENDOR" -cf - vendor; exit 0;; esac
exec "$STUB_REAL_DOCKER" "$@"'
build env "$GOOD_ISO" PATH="$B/dbin:$B/bin:$REAL_PATH" STUB_NOVENDOR="$B/novendor" STUB_REAL_DOCKER="$B/bin/docker" CGA_USB_STAGE="$B/vol" CGA_USB_OUT="$B/vol-out/usb.iso"; rc=$?
assert_eq "a box that keeps the libraries in the volume of the app makes an image" "$rc" "0"
tar -tzf "$B/vol/statecraft/code/statecraft-code.tar.gz" 2>/dev/null | grep '^./vendor/autoload.php$' >/dev/null && pass "the libraries of the volume are on the stick" || fail "the libraries of the volume are not on the stick"
mv "$B/novendor/vendor" "$B/src/vendor"

assert_contains "the set of programs is complete by itself, whatever the build container has" "$USB/build-usb.sh" "Dir::State::status=/tmp/none -o Dir::Cache::archives=/out"
assert_contains "the base packages of Debian are in the set" "$USB/build-usb.sh" "'?priority(required)'"
assert_contains "a set with a part missing stops the build" "$USB/build-usb.sh" "-s install --no-install-recommends \$PKGS"
assert_contains "the reason of a failed install is in the log" "$USB/firstboot.sh" '$pkgs 2>&1 | tee -a "$LOG"'

# ── (5) the first start of the box ─────────────────────────────────────────────────────────────
echo "(5) the first start of the box"
# new_box <name>: a root folder with the files of the stick from (4) at /opt/statecraft-usb, and the stubs.
new_box() {
  F="$T/$1"; export STUB_LOG="$F/log"
  mkdir -p "$F/root/opt" "$F/bin"; : > "$F/log"
  cp -R "$S" "$F/root/opt/statecraft-usb"
  # The code file of (4) holds no screen script: the test puts a stub of it in the code folder.
  mkdir -p "$F/root/srv/statecraft/app/scripts"
  printf '#!/bin/sh\necho "kiosk KIOSK_YES=$KIOSK_YES KIOSK_USER=$KIOSK_USER" >> "$STUB_LOG"\n' > "$F/root/srv/statecraft/app/scripts/install-kiosk-display.sh"
  stub "$F/bin" apt-get 'exit ${STUB_APT_RC:-0}'
  stub "$F/bin" dpkg 'exit 0'
  stub "$F/bin" systemctl 'exit 0'
  stub "$F/bin" usermod 'exit 0'
  stub "$F/bin" chown 'exit 0'
  stub "$F/bin" docker 'exit 0'
  stub "$F/bin" sleep 'exit 0'
  # runuser -u ACCOUNT -- CMD...: the load is carried out by the fake host step below.
  stub "$F/bin" runuser 'app="$PWD"; marks="$app/storage/app/baseline/load"
case "$*" in
  *"baseline:fetch --state"*)
    n=$(cat "$STUB_DIR/polls" 2>/dev/null || echo 0); n=$((n + 1)); echo "$n" > "$STUB_DIR/polls"
    [ "$n" -gt "${STUB_SILENT:-0}" ] || exit 1
    if [ ! -f "$STUB_DIR/started" ]; then echo "{\"state\":\"fetched\",\"error\":null}"
    elif [ "$n" -lt 4 ] && [ "${STUB_END:-loaded}" != failed ]; then mkdir -p "$marks"; : > "$marks/jurisdictions.loaded"; echo "{\"state\":\"loading\",\"error\":null}"
    else mkdir -p "$marks"; : > "$marks/legislatures.loaded"
      printf "jurisdictions\t3\t3\nlegislatures\t2\t%s\n" "${STUB_COUNT:-2}" > "$marks/counts.tsv"
      echo "{\"state\":\"${STUB_END:-loaded}\",\"error\":null}"; fi;;
  *"baseline:fetch"*) : > "$STUB_DIR/started"
    a=$(cat "$STUB_DIR/asks" 2>/dev/null || echo 0); a=$((a + 1)); echo "$a" > "$STUB_DIR/asks"
    [ "$a" -gt "${STUB_BUSY:-0}" ] || { echo busy; exit 1; };;
  *"get-started.sh"*) [ -f "$STUB_DIR/fail-start" ] && exit 1; echo "pwd=$PWD" >> "$STUB_LOG"; printf "COMPOSE_FILE=\nVOICE_PIPER_VOICE=x\n" > .env;;
esac; exit 0'
}
first() { PATH="$F/bin:$REAL_PATH" STUB_DIR="$F" FIRSTBOOT_ROOT="$F/root" FIRSTBOOT_POLL_SECONDS=0 CGA_INSTALL_MODE="${MODE:-full}" "$@" bash "$F/root/opt/statecraft-usb/firstboot.sh" > "$F/out.txt" 2>&1; }

new_box pieces
rm -rf "$F/root/opt/statecraft-usb"; cp -R "$B/cut/statecraft" "$F/root/opt/statecraft-usb"
printf 'ACCOUNT=ana\nCGA_SETUP_LANG=xx\n' > "$F/root/opt/statecraft-usb/box.conf"
first env; rc=$?
assert_eq "the first start with a file in pieces ends well" "$rc" "0"
assert_eq "the pieces are joined to the same file" "$(sha "$F/root/srv/statecraft/app/storage/app/baseline/out/01_jurisdictions.copy.zst")" "$(sha "$B/bigbase/01_jurisdictions.copy.zst")"
assert_eq "no piece stays" "$(ls "$F/root/srv/statecraft/app/storage/app/baseline/out" | grep -c cut)" "0"
assert_contains "the account of the person is used, not the default" "$F/log" "usermod -aG docker ana"

new_box changed
printf 'other bytes' > "$F/root/opt/statecraft-usb/images/01-fc_app_local.tar"
first env; rc=$?
assert_eq "a changed file of the stick stops the first start (exit 5)" "$rc" "5"
assert_contains "the changed file is named" "$F/out.txt" "a file of the stick changed: images/01-fc_app_local.tar"
assert_absent "nothing is installed after a changed file" "$F/log" "apt-get"
assert_absent "no image is loaded after a changed file" "$F/log" "docker load"
assert_no_path "the first start is not marked finished" "$F/root/var/lib/statecraft-firstboot/done"

new_box after-a-cut
STUB_SILENT=2 first env STUB_SILENT=2; rc=$?
assert_eq "a first start that goes on while the app still starts ends well" "$rc" "0"
assert_contains "it says that it waits for the app" "$F/out.txt" "Waiting for Statecraft to start"
assert_eq "it asks for the load once" "$(grep -c 'artisan baseline:fetch$' "$F/log")" "1"

new_box busy
first env STUB_BUSY=99; rc=$?
assert_eq "a load of before the cut that the app finds late is followed to its end" "$rc" "0"
assert_eq "it asks for that load once" "$(cat "$F/asks")" "1"

new_box good
first env; rc=$?
assert_eq "a good first start ends well" "$rc" "0"
A="$F/root/srv/statecraft/app"
assert_contains "the packages come from the stick only" "$F/log" "Dir::Etc::sourcelist=$F/root/etc/apt/sources.list.d/statecraft-usb.list -o Dir::Etc::sourceparts=- "
assert_eq "every apt-get call reads the stick only" "$(grep -c '^apt-get ' "$F/log")" "$(grep -c '^apt-get .*Dir::Etc::sourceparts=- ' "$F/log")"
assert_contains "Docker and the screen programs are installed" "$F/log" "install -y --no-install-recommends docker.io docker-compose docker-buildx git curl ca-certificates openssl python3 zstd sudo earlyoom cage chromium"
assert_before "packages that a power cut left half set up are finished first" "$F/log" "dpkg --force-confdef --force-confold --configure -a" "install -y --no-install-recommends docker.io"
assert_contains "Docker is started" "$F/log" "systemctl enable --now docker"
assert_contains "the account joins the docker group" "$F/log" "usermod -aG docker box"
assert_contains "the app image is loaded" "$F/log" "docker load -i $F/root/opt/statecraft-usb/images/01-fc_app_local.tar"
assert_contains "the cache image is loaded" "$F/log" "docker load -i $F/root/opt/statecraft-usb/images/03-redis_7.4-alpine.tar"
assert_absent "the image of the light install is not loaded on a PC with the full install" "$F/log" "statecraft-app"
assert_contains "the libraries go to the volume Compose asks for" "$F/log" "docker volume create --label com.docker.compose.project=app --label com.docker.compose.volume=vendor app_vendor"
assert_contains "the volume is filled with no network" "$F/log" "docker run --rm --network none --entrypoint sh -v app_vendor:/to"
assert_before "the libraries are in place before Statecraft starts" "$F/log" "app_vendor:/to" "get-started.sh --no-pull"
assert_before "the voice of the box is put in its volume after Statecraft starts" "$F/log" "get-started.sh --no-pull" "app_voice_piper:/to"
assert_contains "the speech service starts alone" "$F/log" "runuser -u box -- docker compose up -d --no-deps piper"
assert_contains "the speech service stays a part of the box at its next start" "$A/.env" "COMPOSE_FILE=docker-compose.yml:docker-compose.speech.yml"
assert_contains "the box speaks with the voice of the stick" "$A/.env" "VOICE_PIPER_VOICE=en_US-ljspeech-high"
assert_before "the voice is on before the screen opens" "$F/log" "up -d --no-deps piper" "kiosk KIOSK_YES=1"
assert_file "the code is in the code folder" "$A/get-started.sh"
assert_file "the built interface is in the code folder" "$A/public/build/manifest.json"
assert_file "the map baseline is in the baseline folder of the app" "$A/storage/app/baseline/out/MANIFEST.tsv"
assert_file "the map baseline files are in the baseline folder of the app" "$A/storage/app/baseline/out/02_legislatures.copy.zst"
assert_contains "Statecraft starts with no code update, no question and no interface build" "$F/log" "runuser -u box -- env CGA_NO_PULL=1 CGA_SYSTEM_CHANGES=yes CGA_INTERFACE_PREBUILT=1 CGA_ROOM_VOICE=no CGA_ROOM_SCREEN=no bash get-started.sh --no-pull --full"
assert_contains "get-started.sh runs in the code folder" "$F/log" "pwd=$A"
assert_contains "the base is handed to the load with no node named" "$F/log" "runuser -u box -- docker compose exec -T app php artisan baseline:fetch"
assert_contains "the load is announced with the number of tables" "$F/out.txt" "[9/9] Loading the base: the communities and the map data, 2 tables"
assert_eq "the first start does not wait for the end of the load" "$(ls "$A/storage/app/baseline/load" | grep -c legislatures.loaded)" "0"
assert_contains "the screen is set up with no question, as the account of the box" "$F/log" "kiosk KIOSK_YES=1 KIOSK_USER=box"
assert_before "the packages are installed before an image is loaded" "$F/log" "apt-get " "docker load"
assert_before "the images are loaded before Statecraft starts" "$F/log" "docker load" "get-started.sh --no-pull"
assert_before "Statecraft starts before the base loads" "$F/log" "get-started.sh --no-pull" "artisan baseline:fetch"
assert_before "the screen opens before the base loads" "$F/log" "kiosk KIOSK_YES=1" "artisan baseline:fetch"
assert_before "the network is on before the base loads" "$F/log" "systemctl enable --now systemd-networkd" "artisan baseline:fetch"
assert_file "the first start is marked finished" "$F/root/var/lib/statecraft-firstboot/done"
assert_contains "the service of the first start is switched off" "$F/log" "systemctl disable statecraft-firstboot.service"
assert_no_path "the files of the stick leave the disk" "$F/root/opt/statecraft-usb"
assert_no_path "the sudo rule of the first start is removed" "$F/root/etc/sudoers.d/statecraft-firstboot"
assert_no_path "the package source of the stick is removed" "$F/root/etc/apt/sources.list.d/statecraft-usb.list"
assert_contains "the box gets its network by DHCP" "$F/root/etc/systemd/network/80-statecraft-dhcp.network" "DHCP=yes"
assert_contains "every step line has its count and the time" "$F/out.txt" "[3/9] Loading container image 1 of 4: 01-fc_app_local.tar (0 min)"
: > "$F/log"; cp -R "$S" "$F/root/opt/statecraft-usb"
first env; rc=$?
assert_eq "a start after the finished first start does nothing" "$rc|$(grep -c . "$F/log")" "0|0"

new_box light
MODE=light first env; rc=$?
assert_eq "a first start on a PC with little memory ends well" "$rc" "0"
assert_contains "the person reads which install the PC gets" "$F/out.txt" "This PC gets the light install"
assert_contains "the light app image is loaded" "$F/log" "statecraft-app_$V.tar"
assert_contains "the cache image is loaded on a light PC too" "$F/log" "03-redis_7.4-alpine.tar"
assert_absent "the images of the full install are not loaded on a light PC" "$F/log" "01-fc_app_local.tar"
assert_absent "a light PC gets no library volume" "$F/log" "docker volume create"
assert_contains "the light install reads the release on the stick, with no network" "$F/log" "CGA_OFFLINE=1 CGA_VERSION=$V CGA_RELEASE_BASE=file:///opt/statecraft-usb/release bash get-started.sh --no-pull --light"

new_box small
cp "$B/small/statecraft/usb.conf" "$F/root/opt/statecraft-usb/usb.conf"
rm -rf "$F/root/opt/statecraft-usb/baseline"
( cd "$F/root/opt/statecraft-usb" && find . -type f ! -name PAYLOAD.sha256 | sed 's|^\./||' | while IFS= read -r f; do printf '%s  %s\n' "$(sha "$f")" "$f"; done > PAYLOAD.sha256 )
first env; rc=$?
assert_eq "a first start from a small stick ends well" "$rc" "0"
assert_contains "the person reads that the map data comes later" "$F/out.txt" "[5/9] This stick carries no map data."
assert_absent "no load is asked for files that are not here" "$F/log" "baseline:fetch"
assert_contains "Statecraft starts" "$F/log" "get-started.sh --no-pull"
assert_contains "the screen is set up" "$F/log" "kiosk KIOSK_YES=1"

new_box failed
first env STUB_END=failed; rc=$?
assert_eq "a load that failed at its start stops the first start (exit 4)" "$rc" "4"
assert_contains "the person has the screen all the same" "$F/log" "kiosk KIOSK_YES"
assert_no_path "the first start is not marked finished over a failed load" "$F/root/var/lib/statecraft-firstboot/done"
assert_no_path "the sudo rule is removed when the run stops" "$F/root/etc/sudoers.d/statecraft-firstboot"

new_box resume
: > "$F/fail-start"
first env; rc=$?
assert_eq "a start of Statecraft that fails stops the first start (exit 3)" "$rc" "3"
assert_absent "the base is not loaded before Statecraft runs" "$F/log" "artisan baseline:fetch"
rm -f "$F/fail-start"; : > "$F/log"
first env; rc=$?
assert_eq "the next start of the box goes on and ends well" "$rc" "0"
assert_absent "a finished step does not run again: the packages" "$F/log" "apt-get"
assert_absent "a finished step does not run again: the images" "$F/log" "docker load"
assert_contains "the step that stopped runs again" "$F/log" "get-started.sh --no-pull"
assert_file "the first start is marked finished after the second run" "$F/root/var/lib/statecraft-firstboot/done"

# ── (6) get-started.sh: no interface build on a box that carries the built interface ───────────
echo "(6) get-started.sh"
G="$T/gs"; export STUB_LOG="$G/log"; mkdir -p "$G/public/build" "$G/public/i18n"; : > "$G/log"; printf '{}\n' > "$G/public/i18n/en.json"
stub "$G/bin" docker 'exit 0'
gs_build() { ( cd "$G" && PATH="$G/bin:$REAL_PATH" bash -c '
  say() { printf "%s\n" "$*"; }; txt() { printf "%s" "$2"; }; get_env() { :; }; clamp() { echo "$1"; }; fail() { echo "FAIL $*"; exit 1; }
  eval "$(sed -n "/^build_interface() {/,/^}/p" "$1")"; build_interface' _ "$REPO/get-started.sh" ) > "$G/out.txt" 2>&1; }
printf '{}\n' > "$G/public/build/manifest.json"
CGA_INTERFACE_PREBUILT=1 gs_build; rc=$?
assert_eq "the step ends well" "$rc" "0"
assert_absent "a box that carries the built interface runs no build" "$G/log" "docker compose run"
assert_contains "the line says that no build runs" "$G/out.txt" "The interface on this box is already built. No build runs."
rm -f "$G/public/build/manifest.json"; : > "$G/log"
CGA_INTERFACE_PREBUILT=1 gs_build
assert_contains "with no built interface the build runs" "$G/log" "docker compose run --rm --no-deps"
printf '{}\n' > "$G/public/build/manifest.json"; rm -f "$G/public/i18n/en.json"; : > "$G/log"
CGA_INTERFACE_PREBUILT=1 gs_build
assert_contains "with no texts of the interface the build runs" "$G/log" "docker compose run --rm --no-deps"
printf '{}\n' > "$G/public/i18n/en.json"; : > "$G/log"
gs_build
assert_contains "without the setting the build runs as before" "$G/log" "docker compose run --rm --no-deps"
assert_contains "the line is in the text file of the installers" "$REPO/scripts/install/setup_text.env" "S0_1_build_prebuilt=The interface on this box is already built. No build runs."

echo
if [[ "$FAILS" -eq 0 ]]; then echo "ALL PASS"; exit 0; fi
echo "$FAILS FAILED"; exit 1
