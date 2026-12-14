#!/bin/sh
# Lane node-mail (W-0501): the Postfix policy service. For each recipient Postfix sends a block of
# "name=value" lines that ends with an empty line. This script asks the app (POST /internal/mail/check)
# and writes the app's answer back: DUNNO lets the mail in, REJECT refuses it, DEFER asks to try later.
# When the app does not answer, the sender is asked to try later. Nothing is let in without an answer.
set -u

SECRET=$(cat /run/cga/secret 2>/dev/null || true)
APP=$(cat /run/cga/app_url 2>/dev/null || echo http://nginx)
sender=""
recipient=""

while IFS= read -r line; do
    line=$(printf '%s' "$line" | tr -d '\r')
    if [ -z "$line" ]; then
        answer=$(curl -s -m 10 -X POST \
            -H "X-Node-Mail-Secret: $SECRET" \
            -H "X-Mail-From: $sender" \
            -H "X-Mail-To: $recipient" \
            "$APP/internal/mail/check" 2>/dev/null || true)
        case "$answer" in
            action=*) printf '%s\n\n' "$answer" ;;
            *) printf 'action=DEFER_IF_PERMIT 4.3.0 Try later\n\n' ;;
        esac
        sender=""
        recipient=""
        continue
    fi
    case "$line" in
        sender=*) sender=${line#sender=} ;;
        recipient=*) recipient=${line#recipient=} ;;
    esac
done
