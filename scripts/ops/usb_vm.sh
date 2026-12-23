#!/usr/bin/env bash
# usb_vm.sh - a virtual PC on this box, to try the Statecraft stick and a clean install as a person
# does (W-0813, W-0814, W-0793, W-0610). QEMU runs in a container, so no program is installed on the box.
#
#   bash scripts/ops/usb_vm.sh start [--iso FILE] [--net none|on]   start the PC (from the stick when --iso is given)
#   bash scripts/ops/usb_vm.sh shot FILE.png        a picture of the screen of the PC
#   bash scripts/ops/usb_vm.sh key KEY [KEY...]     press keys, one after the other (names of QEMU: ret, down, tab, ctrl-alt-f2)
#   bash scripts/ops/usb_vm.sh type "TEXT"          type a text (US keyboard)
#   bash scripts/ops/usb_vm.sh click X Y            move the pointer to a point of the screen (0 to 100 percent) and click
#   bash scripts/ops/usb_vm.sh serial "TEXT"        send a text to the serial line of the PC (its lines are in VM_DIR/serial.log)
#   bash scripts/ops/usb_vm.sh state                runs or off, the memory it uses, the size of its disk on this box
#   bash scripts/ops/usb_vm.sh wait-off [SECONDS]   wait until the PC is off (default 1200)
#   bash scripts/ops/usb_vm.sh power                press the power button; the system of the PC shuts down
#   bash scripts/ops/usb_vm.sh cut                  pull the plug
#   bash scripts/ops/usb_vm.sh hash                 the sha256 of the whole disk of the PC (only when it is off)
#   bash scripts/ops/usb_vm.sh read PATH [PATH...]  print files of the installed system (only when it is off; the disk is read only)
#   bash scripts/ops/usb_vm.sh new-disk             a new blank disk (only when it is off)
#   bash scripts/ops/usb_vm.sh plug [MB]            plug a USB stick with a few small files into the running PC (W-0741; default 64 MB)
#   bash scripts/ops/usb_vm.sh unplug               pull that stick out
#   bash scripts/ops/usb_vm.sh remove               the PC, its disk and its container image leave this box
#
# Settings: VM_DIR (default ~/statecraft-vm/pc), VM_MEM_MB (3072), VM_DISK_GB (15), VM_CPUS (the cores of
# this box less one), VM_BOOT (uefi; bios on an amd64 box), VM_PORT (18080: with --net on, this port of the
# box leads to port 8080 of the PC), VM_CACHE (writeback; unsafe is several times faster on a spinning disk
# and still holds every write after `cut`, but not after a power cut of this box). The PC uses the processor of the box (/dev/kvm), so it has the same type.
set -uo pipefail

DIR="${VM_DIR:-$HOME/statecraft-vm/pc}"
MEM="${VM_MEM_MB:-3072}"; DISK_GB="${VM_DISK_GB:-15}"; PORT="${VM_PORT:-18080}"; CACHE="${VM_CACHE:-writeback}"
cores=$(nproc 2>/dev/null || echo 2); CPUS="${VM_CPUS:-$(( cores > 1 ? cores - 1 : 1 ))}"
NAME=statecraft-usb-vm; IMAGE=statecraft-usb-vm:local
die() { printf 'usb_vm: %s\n' "$1" >&2; exit "${2:-2}"; }
for n in "$MEM" "$DISK_GB" "$PORT" "$CPUS"; do [[ $n =~ ^[0-9]{1,6}$ ]] || die "a setting is not a whole number"; done
[[ $CACHE == writeback || $CACHE == unsafe ]] || die "VM_CACHE is writeback or unsafe"
running() { [ "$(docker inspect -f '{{.State.Running}}' "$NAME" 2>/dev/null)" = true ]; }
off() { ! running || die "the PC runs. Switch it off first (power or cut)"; }
monitor() { running || die "the PC is off"; printf '%s\n' "$@" | docker exec -i "$NAME" socat - UNIX-CONNECT:/vm/monitor >/dev/null; }
make_image() {
  docker image inspect "$IMAGE" >/dev/null 2>&1 && return 0
  docker build -q -t "$IMAGE" - >/dev/null <<'DOCKER' || die "the container image of the PC could not be made"
FROM debian:13
RUN apt-get update && apt-get install -y --no-install-recommends socat qemu-utils dosfstools mtools \
    $(if [ "$(dpkg --print-architecture)" = arm64 ]; then echo qemu-system-arm qemu-efi-aarch64; else echo qemu-system-x86 ovmf; fi) \
 && rm -rf /var/lib/apt/lists/*
DOCKER
}
new_disk() { mkdir -p "$DIR"; rm -f "$DIR/disk.raw" "$DIR/vars.fd"; truncate -s "${DISK_GB}G" "$DIR/disk.raw"; }

cmd="${1:-}"; shift || true
case "$cmd" in
  start)
    iso=""; net=none
    while [ $# -gt 0 ]; do case "$1" in --iso) iso="$(realpath "$2")"; shift ;; --net) net="$2"; shift ;; *) die "unknown option $1" ;; esac; shift; done
    [ -c /dev/kvm ] || die "this box has no /dev/kvm"
    off; docker rm -f "$NAME" >/dev/null 2>&1
    [ -z "$iso" ] || [ -f "$iso" ] || die "no image at $iso"
    free_mb=$(awk '/^MemAvailable:/{print int($2/1024)}' /proc/meminfo)
    # earlyoom stops the largest program when less than a tenth of the memory is free (read on Vinculum
    # 2026-12-22: it stopped this PC and a program of the box). A tenth and 256 MB stay free.
    keep_mb=$(awk '/^MemTotal:/{print int($2/10240) + 256}' /proc/meminfo)
    [ "$free_mb" -ge $(( MEM + keep_mb )) ] || die "this box has $free_mb MB free; the PC needs $MEM MB and $keep_mb MB stay free. Give a smaller VM_MEM_MB or wait"
    make_image
    [ -f "$DIR/disk.raw" ] || new_disk
    rm -f "$DIR/monitor" "$DIR/qmp" "$DIR/serial" "$DIR/serial.log"
    case "$(uname -m)" in
      aarch64|arm64)
        args=(qemu-system-aarch64 -machine virt,gic-version=host -device virtio-gpu-pci,xres=1280,yres=720)
        code=/usr/share/AAVMF/AAVMF_CODE.no-secboot.fd; vars=/usr/share/AAVMF/AAVMF_VARS.fd ;;
      *)
        args=(qemu-system-x86_64 -machine q35 -device virtio-vga,xres=1280,yres=720)
        code=/usr/share/OVMF/OVMF_CODE_4M.fd; vars=/usr/share/OVMF/OVMF_VARS_4M.fd ;;
    esac
    [ "${VM_BOOT:-uefi}" = bios ] || args+=(-drive "if=pflash,format=raw,readonly=on,file=$code" -drive if=pflash,format=raw,file=/vm/vars.fd)
    args+=(-accel kvm -cpu host -smp "$CPUS" -m "$MEM" -display none -monitor unix:/vm/monitor,server,nowait -qmp unix:/vm/qmp,server,nowait -chardev socket,id=ser,path=/vm/serial,server=on,wait=off,logfile=/vm/serial.log -serial chardev:ser
      -device qemu-xhci,id=usb -device usb-kbd,bus=usb.0 -device usb-tablet,bus=usb.0
      -drive if=none,id=disk,format=raw,cache=$CACHE,discard=unmap,file=/vm/disk.raw -device virtio-blk-pci,drive=disk,bootindex=2)
    opts=(--device /dev/kvm -v "$DIR:/vm")
    if [ -n "$iso" ]; then
      opts+=(-v "$iso:/stick.iso:ro")
      args+=(-drive if=none,id=stick,format=raw,readonly=on,file=/stick.iso -device usb-storage,bus=usb.0,drive=stick,removable=on,bootindex=1)
    fi
    if [ "$net" = on ]; then
      opts+=(-p "$PORT:18080"); args+=(-netdev user,id=lan,hostfwd=tcp::18080-:8080 -device virtio-net-pci,netdev=lan,romfile=)
    else
      opts+=(--network none); args+=(-nic none)
    fi
    docker run -d --name "$NAME" "${opts[@]}" "$IMAGE" sh -c '[ -f /vm/vars.fd ] || cp "$0" /vm/vars.fd; exec "$@"' "$vars" "${args[@]}" >/dev/null || die "the PC did not start"
    sleep 2; running || { docker logs "$NAME" 2>&1 | tail -n 5 >&2; die "the PC stopped at once"; }
    echo "The PC runs: $MEM MB, $CPUS cores, ${iso:+started from $(basename "$iso"), }network $net." ;;
  shot)
    [ -n "${1:-}" ] || die "name the picture file"
    monitor "screendump /vm/shot.png -f png"; sleep 1
    docker exec "$NAME" cat /vm/shot.png > "$1" && echo "$1" ;;
  key) lines=(); for k in "$@"; do [[ $k =~ ^[a-z0-9_-]{1,40}$ ]] || die "not a key name: $k"; lines+=("sendkey $k 60"); done
    for l in "${lines[@]}"; do monitor "$l"; sleep 0.2; done ;;
  type)
    text="${1:-}"; keys=()
    for ((i = 0; i < ${#text}; i++)); do
      c="${text:$i:1}"
      case "$c" in
        [a-z0-9]) keys+=("$c") ;; [A-Z]) keys+=("shift-$(printf '%s' "$c" | tr 'A-Z' 'a-z')") ;;
        ' ') keys+=(spc) ;; .) keys+=(dot) ;; ,) keys+=(comma) ;; -) keys+=(minus) ;; _) keys+=(shift-minus) ;; /) keys+=(slash) ;;
        :) keys+=(shift-semicolon) ;; '|') keys+=(shift-backslash) ;; '@') keys+=(shift-2) ;; '=') keys+=(equal) ;; '!') keys+=(shift-1) ;;
        '>') keys+=(shift-dot) ;; '<') keys+=(shift-comma) ;; ';') keys+=(semicolon) ;; '&') keys+=(shift-7) ;; '*') keys+=(shift-8) ;;
        '$') keys+=(shift-4) ;; '(') keys+=(shift-9) ;; ')') keys+=(shift-0) ;; "'") keys+=(apostrophe) ;; '"') keys+=(shift-apostrophe) ;;
        '+') keys+=(shift-equal) ;; '?') keys+=(shift-slash) ;; '#') keys+=(shift-3) ;; '%') keys+=(shift-5) ;; '~') keys+=(shift-grave_accent) ;;
        '{') keys+=(shift-bracket_left) ;; '}') keys+=(shift-bracket_right) ;; '[') keys+=(bracket_left) ;; ']') keys+=(bracket_right) ;; '\\') keys+=(backslash) ;;
        *) die "this sign cannot be typed: $c" ;;
      esac
    done
    { for k in "${keys[@]}"; do echo "sendkey $k 40"; sleep 0.09; done; } | docker exec -i "$NAME" socat - UNIX-CONNECT:/vm/monitor >/dev/null ;;
  click)
    [[ ${1:-} =~ ^[0-9]{1,3}(\.[0-9]+)?$ && ${2:-} =~ ^[0-9]{1,3}(\.[0-9]+)?$ ]] || die "give two numbers from 0 to 100"
    x=$(awk -v v="$1" 'BEGIN{printf "%d", v*327.67}'); y=$(awk -v v="$2" 'BEGIN{printf "%d", v*327.67}')
    running || die "the PC is off"
    press() { printf '{"execute":"input-send-event","arguments":{"events":[{"type":"btn","data":{"down":%s,"button":"left"}}]}}\n' "$1"; }
    { echo '{"execute":"qmp_capabilities"}'; sleep 0.2
      printf '{"execute":"input-send-event","arguments":{"events":[{"type":"abs","data":{"axis":"x","value":%s}},{"type":"abs","data":{"axis":"y","value":%s}}]}}\n' "$x" "$y"; sleep 0.3
      press true; sleep 0.1; press false; sleep 0.2; } | docker exec -i "$NAME" socat - UNIX-CONNECT:/vm/qmp >/dev/null ;;
  serial) running || die "the PC is off"; printf '%b' "${1:-}" | docker exec -i "$NAME" socat - UNIX-CONNECT:/vm/serial >/dev/null ;;
  state)
    if running; then docker stats --no-stream --format 'runs, memory {{.MemUsage}}' "$NAME"; else echo off; fi
    [ ! -f "$DIR/disk.raw" ] || echo "disk on this box: $(du -h "$DIR/disk.raw" | cut -f1)" ;;
  wait-off)
    t="${1:-1200}"; w=0; while running; do [ "$w" -lt "$t" ] || die "the PC still runs after $t seconds" 1; sleep 5; w=$((w + 5)); done; echo "off after $w seconds" ;;
  power) monitor system_powerdown ;;
  cut) docker rm -f "$NAME" >/dev/null 2>&1; echo off ;;
  hash) off; sha256sum "$DIR/disk.raw" | cut -d' ' -f1 ;;
  read)
    off; make_image; [ $# -gt 0 ] || die "name a file"
    # On a box that used no loop device since its start, the first call makes them; the next container sees them.
    [ -b /dev/loop0 ] || docker run --rm --privileged --network none "$IMAGE" losetup -f >/dev/null 2>&1
    # The largest partition is the system. It is opened read-only, with no journal replay.
    docker run --rm --privileged --network none -v "$DIR:/vm:ro" "$IMAGE" sh -c '
      off=$(partx -b -g -o START,SECTORS /vm/disk.raw | sort -k2 -n | tail -n 1 | awk "{print \$1 * 512}")
      mount -o "ro,noload,loop,offset=$off" /vm/disk.raw /mnt || exit 1
      for f in "$@"; do for g in /mnt$f; do echo "== ${g#/mnt}"; if [ -d "$g" ]; then ls -la "$g"; else cat "$g"; fi; done; done' _ "$@" ;;
  new-disk) off; new_disk; echo "a blank disk of $DISK_GB GB" ;;
  plug)
    # W-0741: a USB stick is plugged in while the PC runs, as a person does. The stick is a file of this box with a
    # label and a few small files (a text, a picture). The display of the installed system then shows its notice.
    mb="${1:-64}"; [[ $mb =~ ^[0-9]{1,5}$ && $mb -ge 16 ]] || die "give the size of the stick in MB (16 or more)"
    running || die "the PC is off"
    [ ! -f "$DIR/plug.img" ] || die "a stick is plugged in already. Pull it out first (unplug)"
    docker exec "$NAME" sh -c '
      set -e; mb="$1"; d=$(mktemp -d); mkdir -p "$d/pictures" "$d/notes"
      printf "This stick was plugged in by the desk (W-0741).\n" > "$d/hello.txt"
      printf "A second text file, in a folder.\n" > "$d/notes/readme.txt"
      printf "%s" iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg== | base64 -d > "$d/pictures/dot.png"
      truncate -s "${mb}M" /vm/plug.img
      if command -v mkfs.vfat >/dev/null 2>&1 && command -v mcopy >/dev/null 2>&1; then
        mkfs.vfat -n DESKSTICK /vm/plug.img >/dev/null
        mcopy -i /vm/plug.img -s "$d/hello.txt" "$d/notes" "$d/pictures" ::
      else
        mke2fs -q -F -t ext4 -L DESKSTICK -d "$d" /vm/plug.img
      fi
      rm -rf "$d"' _ "$mb" || { rm -f "$DIR/plug.img"; die "the stick could not be made"; }
    monitor "drive_add 0 if=none,id=plug0,format=raw,file=/vm/plug.img" "device_add usb-storage,bus=usb.0,drive=plug0,id=plugdev0,removable=on"
    echo "A USB stick of $mb MB is plugged in (label DESKSTICK: hello.txt, notes/readme.txt, pictures/dot.png)." ;;
  unplug)
    running && monitor "device_del plugdev0"
    sleep 1; rm -f "$DIR/plug.img"; echo "The stick is pulled out." ;;
  remove) docker rm -f "$NAME" >/dev/null 2>&1; rm -rf "$DIR"; docker rmi "$IMAGE" >/dev/null 2>&1; echo "The PC and its disk are removed." ;;
  *) sed -n '2,27p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
