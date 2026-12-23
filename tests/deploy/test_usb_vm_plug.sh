#!/usr/bin/env bash
# The plug and unplug commands of scripts/ops/usb_vm.sh (work row W-0741), with a faked docker. No PC starts.
#   bash tests/deploy/test_usb_vm_plug.sh
set -uo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; REPO="$(cd "$HERE/../.." && pwd)"; VM="$REPO/scripts/ops/usb_vm.sh"
FAILS=0
pass() { echo "  PASS: $1"; }
fail() { echo "  FAIL: $1" >&2; FAILS=$((FAILS + 1)); }
WS="$(mktemp -d)"; trap 'rm -rf "$WS"' EXIT
mkdir -p "$WS/bin" "$WS/vm"
cat > "$WS/bin/docker" <<'STUB'
#!/usr/bin/env bash
case "$1" in
  inspect) cat "$STUB_DIR/running" 2>/dev/null || echo false ;;
  exec)
    if [[ "$*" == *socat* ]]; then cat >> "$STUB_DIR/monitor"; else echo "EXEC $*" | tr '\n' ' ' >> "$STUB_DIR/log"; echo >> "$STUB_DIR/log"; : > "$STUB_VM/plug.img"; fi ;;
  *) echo "DOCKER $*" >> "$STUB_DIR/log" ;;
esac
exit 0
STUB
chmod +x "$WS/bin/docker"
run() { env PATH="$WS/bin:$PATH" STUB_DIR="$WS" STUB_VM="$WS/vm" VM_DIR="$WS/vm" bash "$VM" "$@" 2>&1; }

echo "(1) the PC is off: no stick"
out=$(run plug); [[ "$out" == *"the PC is off"* ]] && pass "plug says the PC is off" || fail "plug with the PC off: $out"
[[ ! -e "$WS/monitor" ]] && pass "nothing is sent to the PC" || fail "a command was sent to a PC that is off"

echo "(2) a stick is plugged into the running PC"
echo true > "$WS/running"
out=$(run plug 32); [[ "$out" == *"32 MB is plugged in"* ]] && pass "plug reports the stick" || fail "plug: $out"
grep -Fq "drive_add 0 if=none,id=plug0,format=raw,file=/vm/plug.img" "$WS/monitor" && pass "the stick file becomes a drive" || fail "no drive_add"
grep -Fq "device_add usb-storage,bus=usb.0,drive=plug0,id=plugdev0,removable=on" "$WS/monitor" && pass "the drive is a removable USB stick on the USB bus" || fail "no device_add"
grep -Fq "DESKSTICK" "$WS/log" && grep -Fq "hello.txt" "$WS/log" && pass "the stick has a label and files" || fail "the stick is empty"
out=$(run plug); [[ "$out" == *"plugged in already"* ]] && pass "a second stick is refused" || fail "second plug: $out"
out=$(run plug abc 2>&1); [[ "$out" == *"size of the stick"* ]] && pass "a size that is not a number is refused" || fail "bad size: $out"

echo "(3) the stick is pulled out"
out=$(run unplug); [[ "$out" == *"pulled out"* ]] && pass "unplug reports it" || fail "unplug: $out"
grep -Fq "device_del plugdev0" "$WS/monitor" && pass "the USB device is removed from the PC" || fail "no device_del"
[[ ! -e "$WS/vm/plug.img" ]] && pass "the stick file is removed" || fail "the stick file stays"

echo "(4) the container image has the tools for a FAT stick"
grep -Fq "dosfstools mtools" "$VM" && pass "dosfstools and mtools are in the image" || fail "the image lacks the FAT tools"

[[ $FAILS -eq 0 ]] && { echo; echo "All checks passed."; exit 0; } || { echo; echo "$FAILS check(s) failed."; exit 1; }
