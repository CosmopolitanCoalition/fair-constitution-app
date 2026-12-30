#!/usr/bin/env bash
# ask-box-in.sh ADDRESS [NAME] - asks a Statecraft box to let this computer in for remote login, with no password.
#
# On the screen of the box, open Remote login (in the first setup, or under My Box). Then run this. The box shows the
# name of this computer and a number of six digits. When the number here is the same, the owner presses Let it in there.
# This computer hands over the public half of its key and nothing else. LET_IN_KEY names another key file.
set -euo pipefail
at="${1:?the address of the box, for example 192.168.1.230}"; name="${2:-$(hostname)}"
key="${LET_IN_KEY:-$HOME/.ssh/voyager}"
case "$at" in http*) url="${at%/}" ;; *:*) url="http://$at" ;; *) url="http://$at:8080" ;; esac
[ -f "$key.pub" ] || { echo "No key at $key. Make one with: ssh-keygen -t ed25519 -f $key"; exit 2; }
py="$(command -v python3 || command -v python)"
field() { "$py" -c 'import json,sys
try: v=json.load(sys.stdin).get(sys.argv[1])
except Exception: v=None
print("" if v is None else v)' "$1" | tr -d '\r'; }
said="$("$py" -c 'import json,sys; print(json.dumps({"name":sys.argv[1],"key":open(sys.argv[2]).read().strip()}))' "$name" "$key.pub" \
  | curl -sS -m 15 -X POST -H 'Content-Type: application/json' -H 'Accept: application/json' --data-binary @- "$url/api/box-control/knock")"
id="$(printf '%s' "$said" | field id)"; number="$(printf '%s' "$said" | field number)"
[ -n "$id" ] || { echo "The box does not listen now. Open Remote login on its screen, and run this again. Its answer: ${said:0:200}"; exit 3; }
echo "The number is $number. Press Let it in on the box when it shows the same number."
for _ in $(seq 1 60); do
  got="$(curl -sS -m 10 -H 'Accept: application/json' "$url/api/box-control/knock/$id" || true)"
  case "$(printf '%s' "$got" | field answer)" in
    yes) if [ "$(printf '%s' "$got" | field on)" = True ]; then
        host="${url#*://}"; host="${host%%[:/]*}"
        echo "This computer is in: ssh -i $key -p $(printf '%s' "$got" | field port) $(printf '%s' "$got" | field account)@$host"; exit 0
      fi ;;
    no) echo "The box said no."; exit 4 ;;
  esac
  sleep 2
done
echo "No answer came from the box."; exit 5
