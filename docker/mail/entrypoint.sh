#!/bin/sh
# Lane node-mail (W-0501): sets up Postfix from the files the app writes to storage/app/mail
# (mounted read-only at /etc/cga), starts it in the foreground, and reloads it when the files change.
#
# The rules it sets:
#   - mail is taken only for the domains in /etc/cga/domains, and only for recipients the app knows
#     (each recipient is checked by the policy service while the sender is connected);
#   - nobody outside the box network can send through it, so it is never an open relay;
#   - a client inside the box network may send only from the node's own domains.
set -eu

SRC=/etc/cga
CONF=/etc/postfix/cga

configure() {
    if [ ! -s "$SRC/domains" ] || [ ! -s "$SRC/settings.env" ] || [ ! -s "$SRC/inbound.secret" ]; then
        echo "The settings files are missing. Run: docker compose exec app php artisan node:mail-config" >&2
        return 1
    fi
    mkdir -p "$CONF" /run/cga
    cp "$SRC/domains" "$CONF/domains"
    cp "$SRC/own_senders" "$CONF/own_senders"
    # The pipe and the policy service run as nobody. They read the secret from their own copy.
    cp "$SRC/inbound.secret" /run/cga/secret
    chown nobody /run/cga/secret
    chmod 0400 /run/cga/secret

    MAIL_HOSTNAME=localhost
    MESSAGE_SIZE_LIMIT=26214400
    APP_URL=http://nginx
    # shellcheck disable=SC1090
    . "$SRC/settings.env"
    printf '%s\n' "$APP_URL" > /run/cga/app_url

    # The box network is the subnet of this container's own address. Only it may send.
    SUBNET=$(ip -o -f inet addr show eth0 2>/dev/null | awk '{print $4}' | head -n 1)
    if [ -n "$SUBNET" ]; then
        SUBNET=$(ipcalc -n "$SUBNET" 2>/dev/null | cut -d= -f2)/$(echo "$SUBNET" | cut -d/ -f2)
    fi
    {
        echo "127.0.0.0/8 own_senders"
        [ -n "$SUBNET" ] && echo "$SUBNET own_senders"
    } > "$CONF/mynet.cidr"

    if [ -s "$SRC/tls.crt" ] && [ -s "$SRC/tls.key" ]; then
        # The issued certificate of the domain. The app writes it (NodeMailConfig).
        cp "$SRC/tls.crt" /etc/postfix/tls.crt
        cp "$SRC/tls.key" /etc/postfix/tls.key
        chmod 0600 /etc/postfix/tls.key
        : > /etc/postfix/tls.issued
    elif [ ! -s /etc/postfix/tls.key ] || [ -e /etc/postfix/tls.issued ]; then
        rm -f /etc/postfix/tls.issued
        # A certificate made here, for TLS between mail servers. It names the mail host.
        openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -subj "/CN=$MAIL_HOSTNAME" \
            -keyout /etc/postfix/tls.key -out /etc/postfix/tls.crt >/dev/null 2>&1
        chmod 0600 /etc/postfix/tls.key
    fi

    postconf -e \
        "myhostname=$MAIL_HOSTNAME" \
        "mydestination=localhost" \
        "mynetworks=127.0.0.0/8 ${SUBNET:-}" \
        "inet_interfaces=all" \
        "inet_protocols=all" \
        "maillog_file=/dev/stdout" \
        "message_size_limit=$MESSAGE_SIZE_LIMIT" \
        "virtual_mailbox_domains=$CONF/domains" \
        "virtual_transport=cga" \
        "cga_destination_recipient_limit=1" \
        "smtpd_reject_unlisted_recipient=no" \
        "smtpd_helo_required=yes" \
        "disable_vrfy_command=yes" \
        "smtpd_relay_restrictions=permit_mynetworks, reject_unauth_destination" \
        "smtpd_recipient_restrictions=reject_non_fqdn_recipient, permit_mynetworks, reject_unauth_destination, check_policy_service unix:private/cga-policy" \
        "smtpd_restriction_classes=own_senders" \
        "own_senders=check_sender_access texthash:$CONF/own_senders, reject" \
        "smtpd_sender_restrictions=check_client_access cidr:$CONF/mynet.cidr" \
        "smtpd_tls_security_level=may" \
        "smtpd_tls_cert_file=/etc/postfix/tls.crt" \
        "smtpd_tls_key_file=/etc/postfix/tls.key" \
        "smtp_tls_security_level=may"

    # Outgoing mail goes to the mail provider the operator chose, over TLS with its sign-in.
    # Without one it goes straight to each other mail server.
    RELAY_HOST=
    RELAY_WRAP=no
    if [ -s "$SRC/relay.env" ] && [ -s "$SRC/relay.sasl" ]; then
        # shellcheck disable=SC1090,SC1091
        . "$SRC/relay.env"
    fi
    if [ -n "$RELAY_HOST" ]; then
        (umask 077; cat "$SRC/relay.sasl" > "$CONF/relay_sasl")
        chmod 0600 "$CONF/relay_sasl"
        postconf -e \
            "relayhost=$RELAY_HOST" \
            "smtp_sasl_auth_enable=yes" \
            "smtp_sasl_password_maps=texthash:$CONF/relay_sasl" \
            "smtp_sasl_security_options=noanonymous" \
            "smtp_sasl_tls_security_options=noanonymous" \
            "smtp_tls_wrappermode=$RELAY_WRAP" \
            "smtp_tls_CAfile=/etc/ssl/certs/ca-certificates.crt" \
            "smtp_tls_security_level=secure"
    else
        rm -f "$CONF/relay_sasl"
        postconf -e "relayhost=" "smtp_sasl_auth_enable=no" "smtp_sasl_password_maps=" "smtp_tls_wrappermode=no"
    fi

    postconf -M "cga/unix=cga unix - n n - 10 pipe flags=Rq user=nobody argv=/usr/local/bin/cga-deliver \${sender} \${recipient}"
    postconf -M "cga-policy/unix=cga-policy unix - n n - 0 spawn user=nobody argv=/usr/local/bin/cga-policy"
}

fingerprint() {
    cat "$SRC/domains" "$SRC/own_senders" "$SRC/settings.env" "$SRC/inbound.secret" "$SRC/relay.env" "$SRC/relay.sasl" "$SRC/tls.crt" "$SRC/tls.key" 2>/dev/null | md5sum | cut -d' ' -f1
}

until configure; do
    sleep 30
done
postfix check || true

# Reload when the app writes new files. The check runs once a minute.
(
    last=$(fingerprint)
    while sleep 60; do
        now=$(fingerprint)
        if [ "$now" != "$last" ] && configure; then
            postfix reload || true
            last=$now
        fi
    done
) &

exec postfix start-fg
