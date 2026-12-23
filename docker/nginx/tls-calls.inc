# Call signalling over a secure socket. The call server is optional: with none running the answer is 502.
ssl_protocols TLSv1.2 TLSv1.3;

location / {
    set $calls_upstream livekit;
    proxy_pass http://$calls_upstream:7880;
    proxy_http_version 1.1;
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $remote_addr;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header Upgrade           $http_upgrade;
    proxy_set_header Connection        $connection_upgrade;
    proxy_read_timeout 600s;
    proxy_send_timeout 600s;
}
