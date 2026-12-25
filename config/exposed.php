<?php

// W-1112: what App\Services\Node\ExposedServices needs from the settings of the box. A port setting of
// docker compose is a number, or an address and a number (127.0.0.1:8080). Both forms are read.
return [
    // The folder the app and the firewall helper (scripts/ops/box_firewall.py) share.
    'dir' => storage_path('app/firewall'),

    'ports' => [
        'web' => env('NGINX_HOST_PORT', 8080),
        'secure_web' => env('TLS_HOST_PORT', 443),
        'home_calls' => env('LIVEKIT_WSS_PORT', 7443),
        'call_signal' => env('LIVEKIT_HOST_PORT', 7880),
        'call_media' => env('LIVEKIT_UDP_PORT', 7882),
        'chat_sign_in' => env('MAS_HOST_PORT', 8090),
        'stream' => env('STREAM_SERVER_RTMP_PORT', 1935),
        'relay' => env('RELAY_PORT', 51820),
        'relay_web' => env('RELAY_TLS_PORT', 8443),
        'meeting' => env('MEETING_STUN_PORT', 3478),
        'entry' => env('ENTRY_TLS_PORT', 8444),
        'names' => env('NAMES_PORT', 53),
        'mail' => env('MAIL_SMTP_PORT', 25),
        'mail_service' => env('MAIL_SERVICE_PORT', 2525),
        'mail_path' => env('MAIL_PATH_PORT', 2465),
        'developer' => env('VITE_HOST_PORT', 5173),
        'database' => env('POSTGRES_HOST_PORT', 5432),
        'chat' => env('MATRIX_HOST_PORT', 8008),
        'call_queue' => env('LIVEKIT_REDIS_PORT', 6390),
        'cluster_write' => env('HA_PG_WRITE_PORT', 5440),
        'cluster_read' => env('HA_PG_READ_PORT', 5441),
        'cluster_page' => env('HA_STATS_PORT', 7000),
        'hear' => env('VOICE_WHISPER_PORT', 10300),
        'hear_live' => env('VOICE_LIVE_PORT', 10301),
        'speak' => env('VOICE_PIPER_PORT', 10200),
        'device_control' => env('CGA_DEVICE_PORT', 8765),
        'remote_login' => env('BOX_SSH_PORT', 22),
    ],
];
