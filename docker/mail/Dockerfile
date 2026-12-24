# Lane node-mail (W-0501): the node mail server. Postfix from the Alpine packages, with curl for
# the two calls to the app (the recipient check and the hand-over of each message).
FROM alpine:3.20

RUN apk add --no-cache postfix cyrus-sasl cyrus-sasl-login ca-certificates curl openssl tini \
    && mkdir -p /run/cga

COPY entrypoint.sh /usr/local/bin/cga-mail-entrypoint
COPY policy.sh /usr/local/bin/cga-policy
COPY deliver.sh /usr/local/bin/cga-deliver
RUN chmod 0755 /usr/local/bin/cga-mail-entrypoint /usr/local/bin/cga-policy /usr/local/bin/cga-deliver

EXPOSE 25 2525 2465
HEALTHCHECK --interval=60s --timeout=5s --retries=3 CMD postfix status || exit 1
ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/cga-mail-entrypoint"]
