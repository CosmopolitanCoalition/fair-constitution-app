# W-1112: the name of the meeting point of the private network (Headscale) on port 443.
# Only the paths that the client programs use are passed on. The pages and the interface that direct the
# program answer inside the box network only. Cloudflare's proxy and tunnel cannot carry this name:
# https://headscale.net/stable/ref/integration/reverse-proxy/
ssl_protocols TLSv1.2 TLSv1.3;

location ~ ^/(ts2021|key|health|derp|derp/probe|derp/latency-check|bootstrap-dns|generate_204)$ {
    set $meeting_upstream meeting;
    proxy_pass http://$meeting_upstream:8080;
    proxy_http_version 1.1;
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header Upgrade           $http_upgrade;
    proxy_set_header Connection        $connection_upgrade;
    proxy_buffering off;
    proxy_request_buffering off;
    # A client keeps one connection open for as long as it is on the network.
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
}

location / {
    return 404;
}
