#!/usr/bin/env bash
# pi-image.sh - the image work of the Raspberry Pi card (W-0815). build-pi.sh starts it in a
# container; /pi holds this file and the files it reads.
#
#   debs     reads the packages of /pi/$PI_LIST, with what they need, into /out. The package
#            program of the Raspberry Pi OS image (/work/base.img) does the reading, from the
#            sources that image names. The image is opened read-only: every change goes to memory.
#   wheels   reads the Python packages of /pi/requirements-satellite.txt into /out, as files.
#   build    puts the files of /payload into /work/card.img: grows the image, copies the files to
#            /opt/statecraft-usb, arms the first start, names the account, and switches off the
#            first-start questions of Raspberry Pi OS.
#   check    opens /work/card.img read-only and checks every point of "build". Exit 9: a point failed.
#
# For the tests, PI_ROOT and PI_BOOT name two folders that stand for the two parts of the card:
# then no image is opened and no loop device is used (modes build and check).
#   PI_SET pi5|pi3   PI_ACCOUNT   PI_HOSTNAME   PI_SPARE_MB   PI_NODE_URL   PI_VERSION   PI_LIST
set -uo pipefail

MODE="${1:-}"
FILES="${PI_FILES:-/pi}"
PAYLOAD="${PI_PAYLOAD:-/payload}"
WORK="${PI_WORK:-/work}"
OUT_DIR="${PI_OUT:-/out}"
SET="${PI_SET:-pi5}"
ACCOUNT="${PI_ACCOUNT:-statecraft}"
HOSTNAME_BOX="${PI_HOSTNAME:-statecraft}"
SPARE_MB="${PI_SPARE_MB:-256}"
NODE_URL="${PI_NODE_URL:-}"
MNT="${PI_MNT:-/mnt/pi}"

say() { printf '%s\n' "$*"; }
die() { printf 'pi-image: %s\n' "$*" >&2; cleanup; exit 8; }
MOUNTS=()
cleanup() {
  local i
  for (( i=${#MOUNTS[@]}-1; i>=0; i-- )); do umount "${MOUNTS[$i]}" 2>/dev/null || umount -l "${MOUNTS[$i]}" 2>/dev/null || true; done
  MOUNTS=()
}
trap cleanup EXIT
[[ $ACCOUNT =~ ^[a-z][a-z0-9-]{0,30}$ ]] || die "the account name is not plain"
[[ $HOSTNAME_BOX =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$ ]] || die "the host name is not plain"
[[ $SET == pi5 || $SET == pi3 ]] || die "the set is pi5 or pi3"

tools() {
  export DEBIAN_FRONTEND=noninteractive
  apt-get update -qq >/dev/null 2>&1 && apt-get install -y -qq --no-install-recommends "$@" >/dev/null 2>&1 \
    || die "the programs of the image work could not be installed in the container ($*)"
}
# part IMG N: prints "start size" of partition N, in sectors of 512 bytes.
part() { sfdisk -d "$1" | sed -n "s/^.*[^0-9]$2 : start= *\([0-9]*\), size= *\([0-9]*\).*/\1 \2/p" | head -n 1; }
# mount_part IMG N DIR [ro]: mounts partition N of the image file.
mount_part() {
  local se; se="$(part "$1" "$2")"; [ -n "$se" ] || die "the image has no partition $2"
  # shellcheck disable=SC2086
  set -- "$1" "$2" "$3" "${4:-rw}" $se
  mkdir -p "$3"
  mount -o "$4,loop,offset=$(( $5 * 512 )),sizelimit=$(( $6 * 512 ))" "$1" "$3" || die "partition $2 of the image could not be opened"
  MOUNTS+=("$3")
}
in_root() { chroot "$ROOT" "$@"; }

# ── debs ────────────────────────────────────────────────────────────────────────────────────────
do_debs() {
  local img="$WORK/base.img" list="$FILES/${PI_LIST:-packages.list}" pkgs
  [ -f "$img" ] || die "no Raspberry Pi OS image at $img"
  [ -f "$list" ] || die "no package list at $list"
  pkgs="$(grep -Ev '^[[:space:]]*(#|$)' "$list" | tr -d '\r' | tr '\n' ' ')"
  [ -n "${pkgs// /}" ] || die "the package list names no package"
  tools fdisk apt-utils
  mount_part "$img" 2 "$MNT/lower" ro
  # The system of the image with a layer in memory over it: the package program writes its lists
  # there, and the image file stays as it is.
  mkdir -p "$MNT/mem"; mount -t tmpfs tmpfs "$MNT/mem" || die "no memory layer"; MOUNTS+=("$MNT/mem")
  mkdir -p "$MNT/mem/up" "$MNT/mem/wk" "$MNT/sys"
  mount -t overlay overlay -o "lowerdir=$MNT/lower,upperdir=$MNT/mem/up,workdir=$MNT/mem/wk" "$MNT/sys" || die "the layer over the image could not be made"
  MOUNTS+=("$MNT/sys")
  mkdir -p "$MNT/sys/out-debs"; mount --bind "$OUT_DIR" "$MNT/sys/out-debs" || die "the package folder could not be bound"; MOUNTS+=("$MNT/sys/out-debs")
  mount -t proc proc "$MNT/sys/proc" || die "no /proc for the package program"; MOUNTS+=("$MNT/sys/proc")
  cat /etc/resolv.conf > "$MNT/sys/etc/resolv.conf" 2>/dev/null || true
  say "Reading the package lists of the sources the image names"
  chroot "$MNT/sys" apt-get -o Acquire::Retries=3 update || die "the package lists could not be read"
  say "Downloading the packages: $pkgs"
  mkdir -p "$OUT_DIR/partial"
  # shellcheck disable=SC2086
  chroot "$MNT/sys" env DEBIAN_FRONTEND=noninteractive apt-get install -y --download-only --no-install-recommends \
    -o Acquire::Retries=3 -o Dir::Cache::archives=/out-debs -o APT::Sandbox::User=root $pkgs || die "the packages could not be downloaded"
  cleanup
  ( cd "$OUT_DIR" && rm -rf lock partial && apt-ftparchive packages . > Packages ) || die "the package list of the card could not be written"
  chmod -R a+rX "$OUT_DIR"; chown -R "$(stat -c %u:%g "$OUT_DIR/..")" "$OUT_DIR" 2>/dev/null || true
  say "Collected: $(find "$OUT_DIR" -name '*.deb' | wc -l | tr -d ' ') packages, $(du -sm "$OUT_DIR" | cut -f1) MB"
}

# ── wheels ──────────────────────────────────────────────────────────────────────────────────────
do_wheels() {
  [ -f "$FILES/requirements-satellite.txt" ] || die "no requirements file"
  tools python3 python3-pip ca-certificates
  python3 -m pip download --no-cache-dir --only-binary=:all: -d "$OUT_DIR" -r "$FILES/requirements-satellite.txt" \
    || die "the Python packages could not be downloaded as ready files"
  chmod -R a+rX "$OUT_DIR"; chown -R "$(stat -c %u:%g "$OUT_DIR/..")" "$OUT_DIR" 2>/dev/null || true
  say "Collected: $(find "$OUT_DIR" -name '*.whl' | wc -l | tr -d ' ') Python packages"
}

# ── build ───────────────────────────────────────────────────────────────────────────────────────
# customize: every change to the two parts of the card. ROOT is the system, BOOT the part every PC
# can open (FAT).
customize() {
  local first line f
  [ -f "$PAYLOAD/firstboot.sh" ] && [ -f "$PAYLOAD/PAYLOAD.sha256" ] || die "the files of the card are not at $PAYLOAD"
  [ -f "$ROOT/etc/passwd" ] && [ -f "$BOOT/cmdline.txt" ] || die "the image is not a Raspberry Pi OS image (no /etc/passwd or no cmdline.txt)"
  say "Copying the Statecraft files to the card"
  rm -rf "$ROOT/opt/statecraft-usb"; mkdir -p "$ROOT/opt/statecraft-usb" "$ROOT/etc/systemd/system/multi-user.target.wants"
  cp -a "$PAYLOAD/." "$ROOT/opt/statecraft-usb/" || die "the files could not be copied (is the image large enough?)"
  chown -R 0:0 "$ROOT/opt/statecraft-usb" 2>/dev/null || true
  # The first start: the same service as the USB stick.
  cp "$PAYLOAD/statecraft-firstboot.service" "$ROOT/etc/systemd/system/statecraft-firstboot.service" || die "the service file could not be written"
  chmod 644 "$ROOT/etc/systemd/system/statecraft-firstboot.service"
  ( cd "$ROOT/etc/systemd/system/multi-user.target.wants" && ln -sfn ../statecraft-firstboot.service statecraft-firstboot.service ) || die "the first start could not be armed"

  # The account. Raspberry Pi OS ships one account (number 1000) and asks its name and a password
  # at the first start, with a keyboard. Here it gets its name now and a locked password, and the
  # question is switched off. No password and no key is written.
  first="$(awk -F: '$3 == 1000 { print $1; exit }' "$ROOT/etc/passwd")"
  if [ -z "$first" ]; then
    in_root useradd --create-home --uid 1000 --shell /bin/bash "$ACCOUNT" || die "the account could not be made"
  elif [ "$first" != "$ACCOUNT" ]; then
    in_root usermod -l "$ACCOUNT" "$first" && in_root usermod -m -d "/home/$ACCOUNT" "$ACCOUNT" || die "the account could not be named"
    in_root groupmod -n "$ACCOUNT" "$first" 2>/dev/null || true
    for f in "$ROOT/etc/subuid" "$ROOT/etc/subgid"; do [ ! -f "$f" ] || sed -i "s/^$first:/$ACCOUNT:/" "$f"; done
  fi
  in_root usermod -s /bin/bash "$ACCOUNT" || die "the shell of the account could not be set"
  in_root usermod -p '!' "$ACCOUNT" || die "the password of the account could not be locked"
  rm -f "$ROOT/etc/systemd/system/multi-user.target.wants/userconfig.service" "$ROOT/etc/ssh/sshd_config.d/rename_user.conf"
  ln -sfn /dev/null "$ROOT/etc/systemd/system/userconfig.service"
  # cloud-init would make the account "pi" again and set its own host name at the first start.
  if [ -d "$ROOT/etc/cloud" ]; then : > "$ROOT/etc/cloud/cloud-init.disabled"; fi
  # No remote login: the files that switch SSH on, or name an account, never ride on the card.
  rm -f "$BOOT/ssh" "$BOOT/ssh.txt" "$BOOT/userconf" "$BOOT/userconf.txt"

  printf '%s\n' "$HOSTNAME_BOX" > "$ROOT/etc/hostname"
  printf '127.0.0.1\tlocalhost\n::1\t\tlocalhost ip6-localhost ip6-loopback\n127.0.1.1\t%s\n' "$HOSTNAME_BOX" > "$ROOT/etc/hosts"

  # Docker sets a memory limit on each part only when the kernel line switches the memory control on.
  # shellcheck source=/dev/null
  . "$FILES/light_lib.sh"
  line="$(cat "$BOOT/cmdline.txt")"
  if [ "$SET" = pi5 ] && ! cga_cmdline_has_memory "$(printf '%s' "$line" | tr '\r\n' '  ')"; then
    printf '%s\n' "$(cga_cmdline_with_memory "$line")" > "$BOOT/cmdline.txt" || die "the kernel line could not be written"
  fi

  # Two text files a person can read on any PC.
  { printf 'Statecraft card for a Raspberry Pi. Set: %s. Code: %s.\r\n' "$SET" "${PI_VERSION:-unknown}"
    printf 'Put the card in the Pi, plug in the screen and the network cable, then the power.\r\n'
    printf 'The Pi sets itself up. Do not take the power away before the screen shows Statecraft.\r\n'; } > "$BOOT/statecraft-card.txt"
  if [ "$SET" = pi3 ]; then
    { printf '# The address of your Statecraft node, in one line, such as:\r\n# http://192.0.2.10:8080\r\n'
      printf '# This Pi shows the screen of that node and sends speech to it.\r\n'
      [ -z "$NODE_URL" ] || printf '%s\r\n' "$NODE_URL"; } > "$BOOT/statecraft-node.txt"
  fi
}

do_build() {
  local img="$WORK/card.img" need have add se
  if [ -n "${PI_ROOT:-}" ]; then ROOT="$PI_ROOT"; BOOT="${PI_BOOT:?}"; customize; return 0; fi
  [ -f "$img" ] || die "no image at $img"
  tools fdisk e2fsprogs
  need=$(( $(du -sm "$PAYLOAD" | cut -f1) + SPARE_MB ))
  mount_part "$img" 2 "$MNT/root" ro
  have=$(df -m --output=avail "$MNT/root" | tail -n 1 | tr -d ' ')
  cleanup
  add=$(( need - have )); [ "$add" -gt 0 ] || add=0
  # The file system keeps a share for itself: one MB in twenty more, and whole MB.
  add=$(( add + add / 20 + 16 ))
  say "The files need $need MB, the image has $have MB free: the image grows by $add MB"
  truncate -s "+${add}M" "$img" || die "the image could not be made larger"
  echo ', +' | sfdisk --no-reread -N 2 "$img" >/dev/null 2>&1 || die "the system part of the image could not be made larger"
  se="$(part "$img" 2)"
  # shellcheck disable=SC2086
  set -- $se
  LOOP="$(losetup -f --show -o $(( $1 * 512 )) --sizelimit $(( $2 * 512 )) "$img")" || die "no loop device"
  e2fsck -f -y "$LOOP" >/dev/null 2>&1; [ $? -le 1 ] || { losetup -d "$LOOP"; die "the file system of the image has errors"; }
  resize2fs "$LOOP" >/dev/null 2>&1 || { losetup -d "$LOOP"; die "the file system could not be made larger"; }
  losetup -d "$LOOP"
  mount_part "$img" 2 "$MNT/root"; mount_part "$img" 1 "$MNT/boot"
  ROOT="$MNT/root"; BOOT="$MNT/boot"
  customize
  sync
  say "Free on the card image after the copy: $(df -m --output=avail "$ROOT" | tail -n 1 | tr -d ' ') MB"
  cleanup
}

# ── check ───────────────────────────────────────────────────────────────────────────────────────
BAD=0
ok()  { say "  ok: $1"; }
bad() { say "  FAILED: $1"; BAD=$((BAD + 1)); }
is()  { if eval "$2" >/dev/null 2>&1; then ok "$1"; else bad "$1"; fi; }
do_check() {
  local img="$WORK/card.img" p shadow codelist
  if [ -n "${PI_ROOT:-}" ]; then ROOT="$PI_ROOT"; BOOT="${PI_BOOT:?}"; else
    [ -f "$img" ] || die "no image at $img"
    tools fdisk
    mount_part "$img" 2 "$MNT/root" ro; mount_part "$img" 1 "$MNT/boot" ro
    ROOT="$MNT/root"; BOOT="$MNT/boot"
  fi
  p="$ROOT/opt/statecraft-usb"
  # The names of the code file are read one time (a search that ends early would stop tar).
  codelist="$(mktemp)"; tar -tzf "$p/code/statecraft-code.tar.gz" > "$codelist" 2>/dev/null || true
  is "the checksum list of the files is on the card" '[ -s "$p/PAYLOAD.sha256" ]'
  is "every file of the card equals the checksum list ($(grep -c . "$p/PAYLOAD.sha256" 2>/dev/null || echo 0) files)" '( cd "$p" && sha256sum -c --quiet PAYLOAD.sha256 )'
  is "the checksum list names every file" '[ "$(grep -c . "$p/PAYLOAD.sha256")" = "$(find "$p" -type f ! -name PAYLOAD.sha256 | wc -l | tr -d " ")" ]'
  is "the first start script is on the card" '[ -f "$p/firstboot.sh" ]'
  is "the first start is armed" '[ -e "$ROOT/etc/systemd/system/multi-user.target.wants/statecraft-firstboot.service" ] && grep -q "ExecStart=/bin/bash /opt/statecraft-usb/firstboot.sh" "$ROOT/etc/systemd/system/statecraft-firstboot.service"'
  is "the first start has not run on this image" '[ ! -e "$ROOT/var/lib/statecraft-firstboot/done" ]'
  is "the account $ACCOUNT is on the card" 'grep -q "^$ACCOUNT:x:1000:" "$ROOT/etc/passwd"'
  shadow="$(grep "^$ACCOUNT:" "$ROOT/etc/shadow" 2>/dev/null | cut -d: -f2)"
  is "the password of the account is locked" 'case "$shadow" in "!"*|"*"*) true ;; *) false ;; esac'
  is "no account has a password" '! awk -F: '"'"'$2 != "" && $2 !~ /^[!*]/ { f = 1 } END { exit !f }'"'"' "$ROOT/etc/shadow"'
  is "no login key is on the card" '! find "$ROOT/home" "$ROOT/root" -name authorized_keys 2>/dev/null | grep -q .'
  is "the remote login (SSH) is not switched on" '[ ! -e "$BOOT/ssh" ] && [ ! -e "$BOOT/ssh.txt" ] && [ ! -e "$ROOT/etc/systemd/system/multi-user.target.wants/ssh.service" ]'
  is "the keyboard question of Raspberry Pi OS is off" '[ ! -e "$ROOT/etc/systemd/system/multi-user.target.wants/userconfig.service" ] && [ "$(readlink "$ROOT/etc/systemd/system/userconfig.service")" = /dev/null ]'
  is "cloud-init is off" '[ ! -d "$ROOT/etc/cloud" ] || [ -f "$ROOT/etc/cloud/cloud-init.disabled" ]'
  is "the host name is $HOSTNAME_BOX" '[ "$(cat "$ROOT/etc/hostname")" = "$HOSTNAME_BOX" ]'
  is "no settings file of the build box is on the card" '! find "$p" -name ".env" | grep -q .'
  is "the card says what it is" 'grep -q "Statecraft card" "$BOOT/statecraft-card.txt"'
  if [ "$SET" = pi5 ]; then
    is "the kernel line switches the memory control on" 'grep -q "cgroup_enable=memory" "$BOOT/cmdline.txt" && grep -q "cgroup_memory=1" "$BOOT/cmdline.txt"'
    is "the kernel line is one line" '[ "$(grep -c . "$BOOT/cmdline.txt")" = 1 ]'
    is "the card is marked as a Raspberry Pi card" 'grep -qx "BOARD=pi" "$p/usb.conf"'
    is "the container images are on the card" '[ -s "$p/images/images.list" ] && ls "$p"/images/*.tar* >/dev/null'
    is "the code with the built interface is on the card" 'grep -q "public/build/manifest.json" "$codelist"'
    is "the map baseline with its manifest is on the card" '[ -s "$p/baseline/out/MANIFEST.tsv" ]'
    is "Docker is among the packages of the card" 'grep -q "^Package: docker.io$" "$p/debs/Packages"'
  else
    is "the card has the file for the node address" '[ -f "$BOOT/statecraft-node.txt" ]'
    is "the card carries no container image, no database and no map data" '[ ! -e "$p/images" ] && [ ! -e "$p/baseline" ]'
    is "the screen programs are among the packages of the card" 'grep -q "^Package: cage$" "$p/debs/Packages" && grep -q "^Package: chromium$" "$p/debs/Packages"'
    is "Docker is not among the packages of the card" '! grep -q "^Package: docker.io$" "$p/debs/Packages"'
    is "the wake word packages are on the card" 'ls "$p"/wheels/pymicro_wakeword-*.whl >/dev/null'
    is "the code of the screen and the voice is on the card" 'grep -q "^voice-assistant/install-satellite.sh$" "$codelist" && grep -q "^scripts/install-kiosk-display.sh$" "$codelist" && grep -q "^scripts/install/room-headless.sh$" "$codelist"'
  fi
  rm -f "$codelist"; cleanup
  if [ "$BAD" -gt 0 ]; then say "$BAD points failed"; exit 9; fi
  say "Every point holds."
}

case "$MODE" in
  debs) do_debs ;;
  wheels) do_wheels ;;
  build) do_build ;;
  check) do_check ;;
  *) die "the mode is debs, wheels, build or check" ;;
esac
exit 0
