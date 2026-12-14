#!/bin/sh
# Lane node-mail (W-0501): Postfix pipes each received message here, once for each recipient
# (argument 1 is the sender, argument 2 the recipient). The message goes to the app
# (POST /internal/mail/inbound). The exit code tells Postfix what happened:
#   0   the app kept it
#   67  no such person (the message bounces)
#   73  too large, or a relay attempt (the message bounces)
#   75  also when the secret is wrong (403), so no mail is lost while the settings are fixed
#   75  try again later (the message stays in the queue)
set -u

SECRET=$(cat /run/cga/secret 2>/dev/null || true)
APP=$(cat /run/cga/app_url 2>/dev/null || echo http://nginx)

code=$(curl -s -m 120 -o /dev/null -w '%{http_code}' -X POST \
    -H "X-Node-Mail-Secret: $SECRET" \
    -H "X-Mail-From: ${1:-}" \
    -H "X-Mail-To: ${2:-}" \
    -H "Content-Type: message/rfc822" \
    --data-binary @- \
    "$APP/internal/mail/inbound" 2>/dev/null || echo 000)

case "$code" in
    200) exit 0 ;;
    422) exit 67 ;;
    409|413) exit 73 ;;
    *) exit 75 ;;
esac
