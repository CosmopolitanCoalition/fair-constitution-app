<?php

// W-1112: the private network between linked boxes. A box can be the meeting point (Headscale, compose
// service "meeting") and each box joins with a client program (compose service "private-net").
// The hosted Tailscale service is never used.
return [
    // The folders the app shares with the two programs.
    'meeting_dir' => storage_path('app/meeting'),
    'client_dir' => storage_path('app/private-net'),
    // The copy of the data of the meeting point. The folder app/private is part of the sealed backup of the files.
    'copy_dir' => storage_path('app/private/meeting-copy'),

    // Where the app asks the meeting point, inside the box network.
    'api' => env('MEETING_API_URL', 'http://meeting:8080'),

    // The public name of a public box (docker-compose.public.yml). Its front makes the certificate of net.<name>.
    'public_hostname' => env('PUBLIC_HOSTNAME'),

    // The one port a box answers on the private network, for signed messages of linked boxes (docker/private-net/pass.cfg).
    'mesh_port' => 7480,
    // What a personal device may reach on the boxes of its own household.
    'device_ports' => [80, 443],

    // Seconds. A standby waits this long for each place it has in the line before it takes the role.
    'take_after' => (int) env('MEETING_TAKE_AFTER', 300),
    'hello_every' => 300,
    'key_lifetime' => 3600,
];
