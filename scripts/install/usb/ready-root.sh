#!/bin/sh
# ready-root.sh - runs inside a Debian container and makes the system tree of the finished
# Statecraft system (build-ready.sh starts it).
#
# The finished system is a whole Debian with Statecraft in place: the programs, the screen, the
# code, the container images loaded in Docker, and the volumes of the libraries and the voice.
# The installer of the stick copies it to the disk of a PC. Nothing is installed, unpacked or
# loaded on that PC. What belongs to one box (its keys, its database password, its sizes for
# the memory of the PC) is made at the first start of that box (ready-start.sh).
#
#   /work      a volume of the box that builds. /work/root is the system tree.
#   /usb       the files of scripts/install/usb (read only)
#   /payload   images/*.tar.zst + images.list, code/statecraft-code.tar.gz, voice/, release/
#
# Settings (environment): READY_ACCOUNT, READY_APP_DIR, READY_SUITE, READY_LIGHT_VERSION,
set -eu
account="${READY_ACCOUNT:-statecraft}"
app_dir="${READY_APP_DIR:-/srv/statecraft/fair-constitution-app}"
suite="${READY_SUITE:-trixie}"
light="${READY_LIGHT_VERSION:-}"
# READY_BOARD=pi: the tree is the system part of a Raspberry Pi card (../pi/ready-pi.sh opened it at
# /work/root). It is Raspberry Pi OS with its own kernel, start files, network and disk table: these stay.
board="${READY_BOARD:-pc}"
# The packages of a PC that a Pi has no use for: the start programs of a PC, the installer, PC processors.
pc_only='^(linux-image-.*|live-boot|grub-.*|shim-signed|efibootmgr|parted|squashfs-tools|systemd-resolved|systemd-timesyncd|firmware-.*|.*-microcode)$'
R=/work/root
M=/work/marks
export DEBIAN_FRONTEND=noninteractive
arch="$(dpkg --print-architecture)"
say() { printf '%s %s\n' "$(date '+%T')" "$*"; }
mkdir -p "$M"

apt-get update -qq
apt-get install -y -qq --no-install-recommends ca-certificates zstd >/dev/null
[ "$board" = pi ] || apt-get install -y -qq --no-install-recommends mmdebstrap >/dev/null

if [ "$board" != pi ] && [ ! -f "$M/root" ]; then
  say "[root 1/6] Debian $suite with the programs (the packages are downloaded)"
  rm -rf "${R:?}"; mkdir -p "$R"
  pkgs="$(cat /usb/packages.list /usb/packages-ready.list | tr -d '\r' | grep -Ev '^[[:space:]]*(#|$)' | tr ' ' '\n' | grep -v '^$' | sed "s/@ARCH@/$arch/g" | sort -u | tr '\n' ',')"
  mmdebstrap --components=main,non-free-firmware --include="${pkgs%,}" \
    --aptopt='Apt::Install-Recommends "false"' "$suite" "$R"
  : > "$M/root"
fi

in_root() { chroot "$R" "$@"; }
mounts_on() {
  mountpoint -q "$R/proc" || mount -t proc proc "$R/proc"
  mountpoint -q "$R/sys" || mount --rbind /sys "$R/sys"
  mountpoint -q "$R/dev" || mount --rbind /dev "$R/dev"
  mountpoint -q "$R/run" || mount -t tmpfs tmpfs "$R/run"
}
mounts_off() {
  for m in run dev sys proc; do umount -R "$R/$m" 2>/dev/null || umount -Rl "$R/$m" 2>/dev/null || true; done
}
trap mounts_off EXIT
mounts_on

if [ "$board" = pi ] && [ ! -f "$M/root" ]; then
  say "[root 1/6] The programs, from the sources of Raspberry Pi OS (the packages are downloaded)"
  rm -f "${R:?}/etc/resolv.conf"; cp /etc/resolv.conf "$R/etc/resolv.conf"
  pkgs="$(cat /usb/packages.list /usb/packages-ready.list | tr -d '\r' | grep -Ev '^[[:space:]]*(#|$)' | tr ' ' '\n' | grep -v '^$' | sed "s/@ARCH@/$arch/g" | grep -Ev "$pc_only" | sort -u | tr '\n' ' ')"
  # The programs must not start while they are installed: this is not a running system.
  printf '#!/bin/sh\nexit 101\n' > "$R/usr/sbin/policy-rc.d"; chmod 755 "$R/usr/sbin/policy-rc.d"
  # shellcheck disable=SC2086
  in_root sh -c "apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends $pkgs >/dev/null && apt-get clean"
  rm -f "$R/usr/sbin/policy-rc.d"
  : > "$M/root"
fi

if [ "$board" = pi ] && [ ! -f "$M/base" ]; then
  say "[root 2/6] The groups of the account, the network wait and remote login"
  for g in docker video audio input render plugdev netdev; do
    if in_root getent group "$g" >/dev/null; then in_root usermod -aG "$g" "$account"; fi
  done
  # A Pi with no network cable goes on after 15 seconds.
  mkdir -p "$R/etc/systemd/system/NetworkManager-wait-online.service.d"
  printf '[Service]\nEnvironment=NM_ONLINE_TIMEOUT=15\n' > "$R/etc/systemd/system/NetworkManager-wait-online.service.d/10-statecraft.conf"
  in_root systemctl disable ssh.service ssh.socket >/dev/null 2>&1 || true
  mkdir -p "$R/etc/ssh/sshd_config.d"
  printf 'PasswordAuthentication no\nPermitRootLogin no\n' > "$R/etc/ssh/sshd_config.d/10-statecraft.conf"
  : > "$M/base"
fi

if [ ! -f "$M/base" ]; then
  say "[root 2/6] The account, the network and the start settings"
  in_root getent passwd "$account" >/dev/null || in_root useradd -u 1000 -m -s /bin/bash "$account"
  for g in docker video audio input render plugdev netdev; do
    if in_root getent group "$g" >/dev/null; then in_root usermod -aG "$g" "$account"; fi
  done
  in_root passwd -l "$account" >/dev/null
  echo statecraft > "$R/etc/hostname"
  printf '127.0.0.1 localhost\n127.0.1.1 statecraft\n::1 localhost ip6-localhost ip6-loopback\n' > "$R/etc/hosts"
  mkdir -p "$R/etc/systemd/network"
  printf '[Match]\nName=en* eth*\n\n[Network]\nDHCP=yes\n' > "$R/etc/systemd/network/80-statecraft-dhcp.network"
  in_root systemctl enable systemd-networkd systemd-resolved systemd-timesyncd >/dev/null 2>&1
  printf 'deb http://deb.debian.org/debian %s main non-free-firmware\ndeb http://deb.debian.org/debian %s-updates main non-free-firmware\ndeb http://security.debian.org/debian-security %s-security main non-free-firmware\n' "$suite" "$suite" "$suite" > "$R/etc/apt/sources.list"
  rm -f "${R:?}"/etc/apt/sources.list.d/*.list "${R:?}"/etc/apt/sources.list.d/*.sources
  # The disk of each PC gets its own table of file systems from the installer.
  printf '# The installer of the stick writes this file for the disk of this PC.\n' > "$R/etc/fstab"
  cat > "$R/etc/default/grub" <<'GRUB'
GRUB_DEFAULT=0
GRUB_TIMEOUT_STYLE=hidden
GRUB_TIMEOUT=1
GRUB_DISTRIBUTOR=Debian
GRUB_CMDLINE_LINUX_DEFAULT="loglevel=3"
GRUB_CMDLINE_LINUX=""
GRUB_DISABLE_OS_PROBER=true
GRUB
  # The start program of a PC is written to the default place of the disk too, and an upgrade keeps it there.
  printf 'grub-efi-%s grub2/force_efi_extra_removable boolean true\ngrub-efi-%s grub2/update_nvram boolean false\n' "$arch" "$arch" | in_root debconf-set-selections
  mkdir -p "$R/etc/initramfs-tools/conf.d"
  echo 'RESUME=none' > "$R/etc/initramfs-tools/conf.d/resume"
  # Remote login: off, and without keys. The keys of a box are made on that box.
  in_root systemctl disable ssh.service ssh.socket >/dev/null 2>&1 || true
  rm -f "${R:?}"/etc/ssh/ssh_host_*
  mkdir -p "$R/etc/ssh/sshd_config.d"
  printf 'PasswordAuthentication no\nPermitRootLogin no\n' > "$R/etc/ssh/sshd_config.d/10-statecraft.conf"
  : > "$M/base"
fi

if [ ! -f "$M/code" ]; then
  say "[root 3/6] The Statecraft code in $app_dir"
  rm -rf "${R:?}${app_dir:?}"; mkdir -p "$R$app_dir"
  tar -xzf /payload/code/statecraft-code.tar.gz -C "$R$app_dir"
  in_root chown -R "$account:$account" "$(dirname "$app_dir")"
  mkdir -p "$R/opt/statecraft-ready"
  rm -rf "${R:?}/opt/statecraft-ready/release"
  [ ! -d /payload/release ] || cp -a /payload/release "$R/opt/statecraft-ready/release"
  cp "$R$app_dir/scripts/install/light_lib.sh" "$R/opt/statecraft-ready/light_lib.sh"
  cp /payload/images/images.list "$R/opt/statecraft-ready/images.list"
  voice="$(find /payload/voice -maxdepth 1 -name '*.onnx' 2>/dev/null | head -n 1)"
  { printf 'ACCOUNT=%s\nAPP_DIR=%s\nLIGHT_VERSION=%s\n' "$account" "$app_dir" "$light"
    [ -z "$voice" ] || printf 'VOICE=%s\n' "$(basename "$voice" .onnx)"; } > "$R/opt/statecraft-ready/ready.conf"
  : > "$M/code"
fi

# The programs of the stick and of the first start. They are small, so every run writes them again.
for f in ready-start.sh ready-install.sh ready-server.py ready-page.html ready-words.json ready-screen.sh ready-text.sh ready-preload.sh; do
  tr -d '\r' < "/usb/$f" > "$R/opt/statecraft-ready/$f"; chmod 755 "$R/opt/statecraft-ready/$f"
done
for u in statecraft-ready.service statecraft-install.service statecraft-install-screen.service statecraft-preload.service; do
  tr -d '\r' < "/usb/$u" | sed "s/@ACCOUNT@/$account/g" > "$R/etc/systemd/system/$u"
done
in_root systemctl enable statecraft-ready.service statecraft-install.service statecraft-install-screen.service statecraft-preload.service >/dev/null 2>&1

# The programs of the screen come from the code. A change in them makes them again.
screen_sum="$(cd "$R$app_dir" && cat scripts/install-kiosk-display.sh $(find kiosk -type f | sort) $(find scripts/install -maxdepth 1 -name 'setup_text*.env' | sort) | sha256sum | cut -d' ' -f1)"
if [ "$(cat "$M/screen" 2>/dev/null)" != "$screen_sum" ]; then
  say "[root 4/6] The screen of the box"
  in_root env KIOSK_YES=1 KIOSK_USER="$account" KIOSK_NODE_URL=http://localhost:8080 sh "$app_dir/scripts/install-kiosk-display.sh" || true
  [ -f "$R/etc/systemd/system/statecraft-kiosk.service" ] || { echo "ready-root: the screen service was not written" >&2; exit 1; }
  in_root systemctl enable statecraft-kiosk.service >/dev/null 2>&1 || true
  in_root systemctl set-default graphical.target >/dev/null
  # A PC started from the stick shows the installer. Docker, the Statecraft screen and the first
  # start of a box belong to a PC started from its own disk.
  for u in statecraft-kiosk.service docker.service docker.socket containerd.service; do
    mkdir -p "$R/etc/systemd/system/$u.d"
    printf '[Unit]\nConditionKernelCommandLine=!boot=live\n' > "$R/etc/systemd/system/$u.d/10-not-from-stick.conf"
  done
  printf '%s\n' "$screen_sum" > "$M/screen"
fi

if [ ! -f "$M/docker" ]; then
  say "[root 5/6] The container images and the volumes, in the Docker of the system"
  # Docker runs in this container (the same Debian release as the system) and keeps its data in
  # the system tree. It cannot run inside the tree: it needs a root folder that is a mount.
  apt-get install -y -qq --no-install-recommends docker.io docker-cli >/dev/null
  dockerd --data-root "$R/var/lib/docker" --exec-root /run/ready-docker --pidfile /run/ready-docker.pid \
    --host unix:///run/ready-docker.sock --storage-driver overlay2 --iptables=false --ip6tables=false --bridge=none \
    > /work/dockerd.log 2>&1 &
  D="docker -H unix:///run/ready-docker.sock"
  in_root() { if [ "$1" = docker ]; then "$@"; else chroot "$R" "$@"; fi; }
  i=0
  until in_root $D info >/dev/null 2>&1; do
    i=$((i + 1)); [ "$i" -lt 90 ] || { tail -n 30 /work/dockerd.log >&2; echo "ready-root: Docker did not start in the system tree" >&2; exit 1; }
    sleep 1
  done
  for f in /payload/images/*.tar.zst /payload/images/*.tar; do
    [ -f "$f" ] || continue
    say "      image $(basename "$f")"
    case "$f" in *.zst) zstd -dc "$f" | in_root $D load >/dev/null ;; *) in_root $D load < "$f" >/dev/null ;; esac
  done
  # An image file can hold the image under the name of its build (pi5-app). It gets the names of the list.
  while IFS="$(printf '\t')" read -r f n _; do
    in_root $D image inspect "$n" >/dev/null 2>&1 && continue
    src="$(in_root $D image ls --format '{{.Repository}}' | grep -x "pi5-$(echo "$f" | sed 's/^[0-9]*-//; s/\.tar.*//')" | head -n 1)"
    [ -z "$src" ] || in_root $D tag "$src" "$n"
  done < /payload/images/images.list
  # An image of an earlier run that the list no longer names is removed.
  # A name with no tag in the list is the tag "latest" in Docker.
  want="$(cut -f2 /payload/images/images.list | tr -d '\r' | awk '{ n = $0; sub(/^.*\//, "", n); print (n ~ /:/ ? $0 : $0 ":latest") }' | sort -u)"
  for i in $(in_root $D image ls --format '{{.Repository}}:{{.Tag}}'); do
    printf '%s\n' "$want" | grep -qxF "$i" || in_root $D image rm "$i" >/dev/null 2>&1 || true
  done
  # The light release names its app image by the checksum that Docker gives. The Docker of the box
  # that built the release can give another checksum for the same image than the Docker of this
  # system, so the record is written again from this system's Docker.
  rel="$R/opt/statecraft-ready/release/download/v$light"
  if [ -f "$rel/images-$light.txt" ]; then
    id="$(in_root $D image inspect -f '{{.Id}}' "statecraft-app:$light")"
    case "$id" in sha256:*) ;; *) echo "ready-root: the light app image statecraft-app:$light is not in Docker" >&2; exit 1 ;; esac
    printf 'app=%s\napp_id=%s\n' "statecraft-app:$light" "$id" > "$rel/images-$light.txt"
    ( cd "$rel" && sha256sum "cga-assets-$light.tar.gz" "images-$light.txt" VERSION > SHA256SUMS )
  fi
  project="$(basename "$app_dir")"
  vol() { # NAME: an empty volume with the labels Docker Compose gives it; prints its folder in the tree
    in_root $D volume inspect "${project}_$1" >/dev/null 2>&1 \
      || in_root $D volume create --label "com.docker.compose.project=$project" --label "com.docker.compose.volume=$1" "${project}_$1" >/dev/null
    printf '%s' "$R/var/lib/docker/volumes/${project}_$1/_data"
  }
  if [ -f "$R$app_dir/vendor/autoload.php" ]; then d="$(vol vendor)"; cp -a "$R$app_dir/vendor/." "$d/"; fi
  if [ -d /payload/voice ] && [ -n "$(ls /payload/voice 2>/dev/null)" ]; then d="$(vol voice_piper)"; cp /payload/voice/* "$d/"; fi
  # The database volume is empty here. The stick carries its contents as a file of its own, and
  # the installer puts them in this folder.
  d="$(vol postgres_data)"
  printf '%s\n' "/var/lib/docker/volumes/${project}_postgres_data/_data" > "$R/opt/statecraft-ready/data.folder"
  in_root $D image ls --format '{{.Repository}}:{{.Tag}}' | sort > /work/images.loaded
  # Every image of the list must be in the system. A box with no network cannot get one later.
  for i in $want; do
    grep -qxF "$i" /work/images.loaded || { echo "ready-root: the image $i of the list is not in the system tree" >&2; exit 1; }
  done
  kill "$(cat /run/ready-docker.pid)" 2>/dev/null || true
  i=0; while [ -f /run/ready-docker.pid ] && [ "$i" -lt 60 ]; do i=$((i + 1)); sleep 1; done
  in_root() { chroot "$R" "$@"; }
  : > "$M/docker"
fi

# A program that was added to the list after the system tree was made is installed here.
missing=""
for p in $(sed -e 's/#.*//' -e "s/@ARCH@/$(dpkg --print-architecture)/g" /usb/packages-ready.list | tr -d '\r'); do
  if [ "$board" = pi ] && printf '%s\n' "$p" | grep -Eq "$pc_only"; then continue; fi
  in_root dpkg-query -W -f='${Status}' "$p" 2>/dev/null | grep -q 'install ok installed' || missing="$missing $p"
done
if [ -n "$missing" ]; then
  say "      programs added to the list:$missing"
  rm -f "${R:?}/etc/resolv.conf"; cp /etc/resolv.conf "$R/etc/resolv.conf"
  mount -t proc proc "$R/proc" 2>/dev/null || true
  # shellcheck disable=SC2086
  in_root sh -c "apt-get update -qq && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends $missing >/dev/null && apt-get clean"
  umount "$R/proc" 2>/dev/null || true
fi

# The wake word program of the box. The owner turns listening on in the app (scripts/ops/box_control.py).
voice_req="$R$app_dir/voice-assistant/requirements-satellite.txt"
if [ "$(cat "$M/voice" 2>/dev/null)" != "$(sha256sum < "$voice_req")" ]; then
  say "[root 6/6] The wake word program"
  rm -f "${R:?}/etc/resolv.conf"; cp /etc/resolv.conf "$R/etc/resolv.conf"
  rm -rf "${R:?}/opt/statecraft-voice"; mkdir -p "$R/opt/statecraft-voice"
  in_root python3 -m venv /opt/statecraft-voice/venv
  in_root /opt/statecraft-voice/venv/bin/pip install -q --no-cache-dir -r "$app_dir/voice-assistant/requirements-satellite.txt"
  in_root /opt/statecraft-voice/venv/bin/python -c 'import pymicro_wakeword, pymicro_features'
  sha256sum < "$voice_req" > "$M/voice"
fi

say "[root 6/6] Remote login, cleaning, and the start files"
home="$R/home/$account"
# No login key is in an image. The box makes the key and the password when the owner turns remote login on.
rm -rf "${home:?}/.ssh"
in_root systemctl disable ssh.service >/dev/null 2>&1 || true
rm -f "${R:?}/opt/statecraft-ready/remote-login"
say "      remote login: off, and no login key is in the image"
# The screen of the box: a PC whose graphics part cannot start the screen gets a screen drawn by the processor.
if [ -f "$R/etc/systemd/system/statecraft-kiosk.service" ]; then
  mkdir -p "$R/usr/local/lib/statecraft-kiosk" "$R/etc/systemd/system/statecraft-kiosk.service.d"
  install -m 755 /usb/kiosk-start.sh "$R/usr/local/lib/statecraft-kiosk/kiosk-start.sh"
  printf '[Service]\nExecStart=\nExecStart=/bin/sh /usr/local/lib/statecraft-kiosk/kiosk-start.sh\n' \
    > "$R/etc/systemd/system/statecraft-kiosk.service.d/10-soft-screen.conf"
  # The seal shows until the browser has drawn its first page.
  install -m 755 /usb/seal-screen.py "$R/usr/local/lib/statecraft-kiosk/seal-screen.py"
  install -m 644 /usb/picture/seal.png "$R/usr/local/lib/statecraft-kiosk/seal.png"
  mkdir -p "$R/etc/chromium.d"
  printf '%s\n' '# Statecraft: the screen of a box whose graphics part cannot start it (kiosk-start.sh).' \
    'if [ "${STATECRAFT_SOFT_SCREEN:-}" = 1 ]; then CHROMIUM_FLAGS="$CHROMIUM_FLAGS --disable-gpu"; fi' \
    > "$R/etc/chromium.d/statecraft-soft-screen"
fi
# A PC with more than one network plug: the start of the box goes on when ONE of them has a network.
# The default waits two minutes for every plug, also for a plug with no cable. The limit is 15 seconds.
mkdir -p "$R/etc/systemd/system/systemd-networkd-wait-online.service.d"
printf '[Service]\nExecStart=\nExecStart=/usr/lib/systemd/systemd-networkd-wait-online --any --timeout=15\n' \
  > "$R/etc/systemd/system/systemd-networkd-wait-online.service.d/10-statecraft.conf"
# The screen does not wait for a network: it shows what the box is doing from the first seconds.
sed -i -e '/^After=/s/ network-online.target//' -e '/^Wants=/s/network-online.target //' \
  "$R/etc/systemd/system/statecraft-kiosk.service"
install -m 644 /usb/ready-screen-lib.sh "$R/usr/local/lib/statecraft-kiosk/ready-screen-lib.sh"
# The seal shows from the first second until the Statecraft screen opens. No line of text shows.
sh /usb/boot-picture.sh "$R" "$board"
# The page that tells the person which step of the first start the box is doing.
install -m 755 /usb/ready-status.py "$R/opt/statecraft-ready/ready-status.py"
install -m 644 /usb/statecraft-ready-status.service "$R/etc/systemd/system/statecraft-ready-status.service"
ln -sf ../statecraft-ready-status.service "$R/etc/systemd/system/multi-user.target.wants/statecraft-ready-status.service"
# A computer with little memory keeps memory that is not in use compressed (memory-swap.sh).
install -m 755 /usb/memory-swap.sh "$R/usr/local/lib/statecraft-kiosk/memory-swap.sh"
install -m 644 /usb/statecraft-memory-swap.service "$R/etc/systemd/system/statecraft-memory-swap.service"
in_root systemctl enable statecraft-memory-swap.service >/dev/null 2>&1
# The memory guard ends a helper program before it ends the screen, the database or Docker.
printf '%s\n' 'EARLYOOM_ARGS="-r 3600 --avoid ^(chromium|cage|postgres|dockerd|containerd|sshd)$ --prefer ^(php|python3|python|ffmpeg)$"' > "$R/etc/default/earlyoom"
# The helper for remote login and sound. The owner turns remote login on in the setup or under My Box.
sed -e "s|@APP_DIR@|$app_dir|g" -e "s|@ACCOUNT@|$account|g" /usb/statecraft-box-control.service > "$R/etc/systemd/system/statecraft-box-control.service"
in_root systemctl enable statecraft-box-control.service >/dev/null 2>&1
rm -f "${R:?}"/etc/ssh/ssh_host_*
# The first start of a system switches on the services of its packages. Remote login stays off.
mkdir -p "$R/etc/systemd/system-preset"
printf 'disable ssh.service\ndisable ssh.socket\n' > "$R/etc/systemd/system-preset/00-statecraft.preset"
# On a Pi the network belongs to NetworkManager. The second network program would hold each start for two minutes.
[ "$board" != pi ] || printf 'disable systemd-networkd.service\ndisable systemd-networkd.socket\ndisable systemd-networkd-wait-online.service\n' >> "$R/etc/systemd/system-preset/00-statecraft.preset"
rm -f "${R:?}/etc/resolv.conf"
# The network program of a Pi writes the file itself.
if [ "$board" = pi ]; then : > "$R/etc/resolv.conf"; else ln -s ../run/systemd/resolve/stub-resolv.conf "$R/etc/resolv.conf"; fi
: > "$R/etc/machine-id"; rm -f "${R:?}/var/lib/dbus/machine-id"
in_root apt-get clean
rm -rf "${R:?}"/var/lib/apt/lists/* "${R:?}"/var/cache/apt/*.bin "${R:?}"/var/log/apt/* "${R:?}"/root/.bash_history
find "${R:?}/tmp" "${R:?}/var/tmp" -mindepth 1 -delete 2>/dev/null || true
# A Pi gets the start files of Raspberry Pi OS back (../pi/ready-pi.sh).
[ "$board" = pi ] || in_root update-initramfs -u >/dev/null 2>&1 || in_root update-initramfs -c -k all >/dev/null
ls "$R"/boot/vmlinuz-* "$R"/boot/initrd.img-* >/dev/null
du -skx "$R" | cut -f1 > /work/root.kb
say "The system tree is ready: $(( $(cat /work/root.kb) / 1024 )) MB"
