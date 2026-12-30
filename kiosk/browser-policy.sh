#!/bin/sh
# The browser rules of the display (lane sec-box, W-0659), and the lock rule of the desk tool
# (operator ruling 2026-12-23, desk-tool-on-locked-screen).
#
# The rules turn off the developer tools, the print dialog, downloads, the file chooser, private and
# guest windows, and the file, view-source and browser-internal addresses. They apply to every
# Chromium and Chrome on this box.
#
# The ruling: the rule "no developer tools" is off only while the desk tool port is set. The desk
# tool (scripts/ops/fleet/kiosk_drive.mjs) uses the developer tools of the browser, so with the rule
# on the browser refuses it. This program reads LOCK_BROWSER and KIOSK_DRIVE_PORT from the settings
# file and writes the rules:
#   LOCK_BROWSER=yes, port empty or not valid   every rule on, the developer tools off (value 2)
#   LOCK_BROWSER=yes, a valid port (1024-65535) every rule on, the developer tools allowed (value 1)
#   LOCK_BROWSER=no                             no rules file
# Every other rule is the same in both cases. A file is written only when its text differs.
#
# Who runs it: the display installer (scripts/install-kiosk-display.sh), and the display service as
# root before each start of the screen (ExecStartPre). So the rule follows the setting at the next
# restart of the screen, with no install run. It reads only the settings file under /etc, which only
# root writes. The display account's own files are never read, so that account cannot turn the rule off.
#
#   sh browser-policy.sh [--root DIR] [--conf FILE] [--state]
#     --root DIR    every path sits under DIR (the staged install and the tests)
#     --conf FILE   the settings file (default: <root>/etc/statecraft-kiosk/kiosk.conf)
#     --state       write nothing; print one line: "tools=off port=" | "tools=on port=9222" | "rules=off"
#   KIOSK_POLICY_DIRS   the policy folders (default: the three that Chromium and Chrome read)
# Exit 0 = the rules match the settings. Exit 1 = a file could not be written.
set -eu

POLICY_NAME=statecraft-kiosk.json
POLICY_DIRS="${KIOSK_POLICY_DIRS:-/etc/chromium/policies/managed /etc/chromium-browser/policies/managed /etc/opt/chrome/policies/managed}"

root=""
conf=""
state_only=0
while [ $# -gt 0 ]; do
  case "$1" in
    --root) [ $# -ge 2 ] || { echo "browser-policy: --root needs a folder" >&2; exit 2; }; root="${2%/}"; shift ;;
    --conf) [ $# -ge 2 ] || { echo "browser-policy: --conf needs a file" >&2; exit 2; }; conf="$2"; shift ;;
    --state) state_only=1 ;;
    *) echo "browser-policy: unknown option $1" >&2; exit 2 ;;
  esac
  shift
done
[ -n "$conf" ] || conf="$root/etc/statecraft-kiosk/kiosk.conf"

# One value of the settings file. The file is read as text and never run as a program.
setting() {
  [ -r "$conf" ] || return 0
  sed -n "s/^[[:space:]]*$1[[:space:]]*=[[:space:]]*//p" "$conf" | tail -n 1 | tr -d '\r' | sed -e 's/[[:space:]]*$//' -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'\$/\1/"
}

# drive_port_valid VALUE: the same test as screen_drive_flags (kiosk/screen-wait.sh). The browser gets
# the port only for a whole number from 1024 to 65535, so the rule is off only for such a number.
drive_port_valid() {
  case "$1" in
    ''|*[!0-9]*) return 1 ;;
  esac
  [ "${#1}" -le 5 ] && [ "$1" -ge 1024 ] && [ "$1" -le 65535 ]
}

lock=$(setting LOCK_BROWSER)
[ -n "$lock" ] || lock=yes
port=$(setting KIOSK_DRIVE_PORT)
tools=2
if drive_port_valid "$port"; then tools=1; else port=""; fi

if [ "$state_only" = 1 ]; then
  if [ "$lock" != yes ]; then echo "rules=off"
  elif [ "$tools" = 1 ]; then echo "tools=on port=$port"
  else echo "tools=off port="
  fi
  exit 0
fi

rules() {
  cat <<POLICY
{
  "DeveloperToolsAvailability": $tools,
  "PrintingEnabled": false,
  "DownloadRestrictions": 3,
  "AllowFileSelectionDialogs": false,
  "IncognitoModeAvailability": 1,
  "BrowserGuestModeEnabled": false,
  "BrowserAddPersonEnabled": false,
  "BrowserSignin": 0,
  "SyncDisabled": true,
  "PasswordManagerEnabled": false,
  "TranslateEnabled": false,
  "TaskManagerEndProcessEnabled": false,
  "EditBookmarksEnabled": false,
  "ExternalProtocolDialogShowAlwaysOpenCheckbox": false,
  "URLBlocklist": ["file://*", "view-source:*", "chrome://*", "chrome-untrusted://*", "devtools://*", "chrome-extension://*", "javascript://*", "mailto:*", "tel:*", "sms:*", "ssh:*", "ftp://*"]
}
POLICY
}

failed=0
for d in $POLICY_DIRS; do
  file="$root$d/$POLICY_NAME"
  if [ "$lock" = yes ]; then
    mkdir -p "$root$d" 2>/dev/null || { echo "browser-policy: cannot make $root$d" >&2; failed=1; continue; }
    new="$file.statecraft-new"
    if ! rules > "$new" 2>/dev/null; then echo "browser-policy: cannot write $file" >&2; rm -f "$new" 2>/dev/null || true; failed=1; continue; fi
    if [ -f "$file" ] && cmp -s "$new" "$file"; then
      rm -f "$new"
    else
      mv -f "$new" "$file" || { echo "browser-policy: cannot write $file" >&2; failed=1; continue; }
      echo "changed $file"
    fi
    chmod 644 "$file" 2>/dev/null || true
  elif [ -e "$file" ]; then
    rm -f "$file" || { echo "browser-policy: cannot remove $file" >&2; failed=1; continue; }
    echo "changed $file"
  fi
done

if [ "$lock" != yes ]; then echo "browser rules: off (LOCK_BROWSER=no)"
elif [ "$tools" = 1 ]; then echo "browser rules: on, the developer tools are allowed while the desk tool port $port is set"
else echo "browser rules: on, the developer tools are off"
fi
exit "$failed"
