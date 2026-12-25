# One name of the box on port 443: every request goes to the web server of the app.
ssl_protocols TLSv1.2 TLSv1.3;
client_max_body_size 25m;

location / {
    set $app_upstream nginx;
    proxy_pass http://$app_upstream:80;
    proxy_http_version 1.1;
    proxy_set_header Host              $host;
    proxy_set_header X-Real-IP         $sender;
    proxy_set_header X-Forwarded-For   $sender_line;
    proxy_set_header X-Forwarded-Proto https;
    proxy_set_header X-Forwarded-Host  $host;
    proxy_set_header X-Forwarded-Port  $asked_port;
    proxy_set_header Upgrade           $http_upgrade;
    proxy_set_header Connection        $connection_upgrade;
}
