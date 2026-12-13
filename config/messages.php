<?php

// Person-to-person messages: how a conversation is protected, and what a file in one may be.
return [
    // How a new conversation is protected.
    //   auto    an encrypted Matrix room when this node runs Matrix, else sealed storage on this box
    //   sealed  always sealed storage on this box, so the page itself reads and writes the messages
    'encryption' => env('MESSAGES_ENCRYPTION', 'auto'),

    'attachments' => [
        // The largest file one message carries, in megabytes. Follows the household file limit when not set.
        'max_mb' => (int) env('MESSAGES_FILE_MAX_MB', env('HOUSEHOLD_FILE_MAX_MB', 25)),
        // The private disk the files live on, under messages/<conversation id>/. Follows the household disk when not set.
        'disk' => env('MESSAGES_FILES_DISK', env('HOUSEHOLD_FILES_DISK', 'local')),
    ],

    // The most people one group conversation holds.
    'group_max' => (int) env('MESSAGES_GROUP_MAX', 50),
];
