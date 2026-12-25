<?php

/*
 * Work row W-1119, lane 3: the recording of a call or a meeting. An empty value means "derive it from the box"
 * (App\Services\Recordings\RecordingSizing).
 */
return [
    // The folder of the recordings. Empty: the private storage folder of the app. A large disk may be named here.
    'path' => env('CGA_RECORDING_PATH'),
    // The free space, in megabytes, a recording never uses.
    'reserve_mb' => env('CGA_RECORDING_RESERVE_MB'),
    // The picture and the kilobits of one second of picture.
    'width' => env('CGA_RECORDING_WIDTH'),
    'height' => env('CGA_RECORDING_HEIGHT'),
    'video_kbps' => env('CGA_RECORDING_VIDEO_KBPS'),
    // A recording whose device sent nothing for this many seconds ends. What arrived is kept.
    'silent_seconds' => env('CGA_RECORDING_SILENT_SECONDS'),
];
