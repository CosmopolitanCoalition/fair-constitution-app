<?php

// The node's own stream server (MediaMTX, compose profile "broadcast"). It receives a room's
// broadcast and sends it on, the way the mail server carries mail.
return [
    // Shared with the stream server container. Empty means the feature is not set up on this node.
    'secret' => env('STREAM_SERVER_SECRET'),
    // Where the app and the stream server exchange the browser's stream. Both containers mount it.
    'pipes' => env('STREAM_SERVER_PIPES', storage_path('app/broadcast')),
    // Public address other tools use to send to, or pull from, this node by RTMP. Empty hides those addresses.
    'rtmp_public' => env('STREAM_SERVER_RTMP_PUBLIC'),
    // The port of the stream server on this host. A box that sends through this one uses it when no public address is set.
    'rtmp_port' => (int) env('STREAM_SERVER_RTMP_PORT', 1935),
    // Picture size. "auto" reads the host's processor count.
    'quality' => env('STREAM_SERVER_QUALITY', 'auto'), // auto | 480 | 720 | 1080
];
