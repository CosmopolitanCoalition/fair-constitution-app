#!/bin/sh
# ready-text.sh - the installer as text, for a PC whose screen cannot show the installer page.
# ready-screen.sh starts it. It asks the same program as the page (ready-server.py), so the steps
# and the rules are the same: choose the disk, confirm, one progress line, restart.
api="http://localhost:${READY_PORT:-8080}"
ask() { curl -fsS -H 'X-Statecraft: 1' -H 'Content-Type: application/json' "$@"; }
field() { python3 -c 'import json,sys; d=json.load(sys.stdin); a=sys.argv[2:]; print(eval(sys.argv[1]))' "$@"; }
clear 2>/dev/null || true
printf '\n  STATECRAFT\n\n'
while :; do
  list="$(ask "$api/api/disks")" || { printf '  The installer is starting. Wait.\n'; sleep 3; continue; }
  phase="$(ask "$api/api/state" | field 'd["phase"]')"
  case "$phase" in disk|copying|finishing|done) break ;; esac
  printf '  Choose the disk for Statecraft. Everything on that disk is erased.\n\n'
  printf '%s' "$list" | field '"\n".join("   %d  %s  %d GB%s" % (i + 1, x["name"], x["bytes"] // 10**9, "" if x["fits"] else "  (too small)") for i, x in enumerate(d["disks"])) or "   No disk was found in this PC."'
  printf '\n  Type the number of the disk and press Enter (or only Enter to look again): '
  read -r n || { sleep 5; continue; }
  disk="$(printf '%s' "$list" | field '(lambda k: d["disks"][k]["disk"] if 0 <= k < len(d["disks"]) and d["disks"][k]["fits"] else "")(int(a[0]) - 1 if a[0].isdigit() else -1)' "$n")"
  [ -n "$disk" ] || { printf '\n'; continue; }
  printf '\n  Everything on %s is erased. This cannot be undone.\n  Type YES and press Enter to erase and install: ' "$disk"
  read -r yes || continue
  [ "$yes" = YES ] || { printf '\n'; continue; }
  ask -X POST -d "{\"disk\":\"$disk\",\"language\":\"en\"}" "$api/api/install" >/dev/null || { printf '  The copy did not start.\n\n'; continue; }
  break
done
printf '\n  Copying Statecraft to the disk. Leave the USB drive in. Do not switch the PC off.\n\n'
while :; do
  s="$(ask "$api/api/state")" || { sleep 2; continue; }
  phase="$(printf '%s' "$s" | field 'd["phase"]')"
  printf '\r  %s %%   ' "$(printf '%s' "$s" | field 'd["percent"]')"
  case "$phase" in
    done) break ;;
    failed) printf '\n\n  The copy did not finish. The disk may have a fault.\n  Press Enter to choose a disk again. '; read -r _; exec sh "$0" ;;
  esac
  sleep 3
done
printf '\n\n  Statecraft is on this PC.\n  Take the USB drive out. Then press Enter to restart. '
read -r _
ask -X POST "$api/api/restart" >/dev/null
sleep 60
