#!/bin/sh
# The room proof of W-0797, read from the log of the voice loop. Run on the box, over SSH.
#
#   sh scripts/ops/room_proof.sh --since '2026-12-16 10:00:00'               the account that runs it
#   sudo sh scripts/ops/room_proof.sh --user anna --since '2026-12-16 10:00:00'
#   sh scripts/ops/room_proof.sh --file journal.txt --since '2026-12-16 10:00:00'   a saved journal text
#
# It reads the journal of the user service statecraft-voice.service from the start time on
# (journalctl -o short-iso) and counts three lines of the loop (voice-assistant/statecraft_voice/loop.py):
#   wake word     "wake word heard (...)" or "wake word interrupted ..."
#   transcript    "transcript: ..."
#   answer        "answer sent to the speaker: N words"
# It prints PASS when each is there at least once after the start time, in that order (the first wake word
# before the first transcript, the first transcript before the first answer). Else it prints FAIL and
# what is absent. It prints counts only: no words of a request leave the box through this script.
# Exit code: 0 PASS, 1 FAIL, 2 a wrong call.
set -u

since=""; user=""; file=""; unit="statecraft-voice.service"
while [ $# -gt 0 ]; do
  case "$1" in
    --since) since="${2:-}"; shift ;;
    --user) user="${2:-}"; shift ;;
    --file) file="${2:-}"; shift ;;
    --unit) unit="${2:-}"; shift ;;
    -h|--help) sed -n '2,17p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "room_proof: unknown option $1" >&2; exit 2 ;;
  esac
  shift
done

# The start time as YYYY-MM-DD HH:MM:SS. A T in place of the space and a time with no seconds are taken.
since=$(printf '%s' "$since" | tr 'T' ' ')
case "$since" in
  [0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]\ [0-9][0-9]:[0-9][0-9]) since="$since:00" ;;
  [0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]\ [0-9][0-9]:[0-9][0-9]:[0-9][0-9]) ;;
  *) echo "room_proof: give the start time as --since 'YYYY-MM-DD HH:MM:SS' (the local time of the box)." >&2; exit 2 ;;
esac

read_journal() {
  if [ -n "$file" ]; then
    cat "$file"
    return
  fi
  if ! command -v journalctl >/dev/null 2>&1; then
    echo "room_proof: journalctl is absent on this box." >&2
    return 1
  fi
  if [ -z "$user" ] || [ "$user" = "$(id -un)" ]; then
    journalctl --user -u "$unit" --since "$since" -o short-iso --no-pager
  else
    uid=$(id -u "$user" 2>/dev/null) || { echo "room_proof: there is no account $user." >&2; return 1; }
    journalctl --user-unit "$unit" "_UID=$uid" --since "$since" -o short-iso --no-pager
  fi
}

[ -z "$file" ] || [ -r "$file" ] || { echo "room_proof: cannot read $file" >&2; exit 2; }
text=$(read_journal) || exit 1

# short-iso: 2026-12-16T10:00:01+0000 host python[123]: <line of the loop>
printf '%s\n' "$text" | awk -v since="$since" '
  /^[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]T[0-9][0-9]:[0-9][0-9]:[0-9][0-9]/ {
    t = substr($0, 1, 19); sub("T", " ", t)
    if (t < since) next
    n++
    msg = $0; sub(/^[^ ]+ [^ ]+ [^:]+: /, "", msg)
    # seq: 0 = waiting for a wake word, 1 = wake word seen, 2 = transcript after it, 3 = answer after that.
    if (msg ~ /^wake word (heard|interrupted)/) { w++; if (seq == 0) seq = 1 }
    else if (msg ~ /^transcript: /)              { s++; if (seq == 1) seq = 2 }
    else if (msg ~ /^answer sent to the speaker: [0-9]+ words/) { a++; if (seq == 2) seq = 3 }
  }
  END {
    printf "Since %s: %d wake word, %d transcript, %d spoken answer lines.\n", since, w, s, a
    bad = ""
    if (!w) bad = bad " no wake word;"
    if (!s) bad = bad " no transcript;"
    if (!a) bad = bad " no spoken answer;"
    if (bad == "" && seq < 3) bad = " the lines are not in the order wake word, transcript, answer;"
    if (bad == "") { print "PASS"; exit 0 }
    sub(/;$/, "", bad)
    print "FAIL:" bad
    exit 1
  }'
