# Lane home-shares (W-0729): the home file share of the node.
# Samba from the Alpine packages. The node writes the settings; this image only runs the server.
FROM alpine:3.20
RUN apk add --no-cache samba-server samba-common-tools tini
COPY entrypoint.sh /usr/local/bin/folders-entrypoint.sh
RUN chmod 0755 /usr/local/bin/folders-entrypoint.sh
EXPOSE 445
ENTRYPOINT ["/sbin/tini", "--", "/usr/local/bin/folders-entrypoint.sh"]
