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

    // Work row W-1119, lane 5: a stream of another tool as a tile in a call. STREAMS_IN=on in .env turns it on, empty
    // turns it off. The same word gives the call server its queue to the program "stream_ingress" (docker-compose.yml).
    // scripts/ops/bundle_supervisor.py writes it when the operator starts or stops the program "Streams into calls".
    'streams_in' => (string) env('STREAMS_IN') !== '',
    // Where that program reads a stream from the stream server, inside the box.
    'pull_from' => env('STREAM_SERVER_PULL', 'srt://mediamtx:8890'),
];
