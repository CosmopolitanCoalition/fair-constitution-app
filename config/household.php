<?php

// What a household shares beyond calendars, task lists and notes: its files.
return [
    'files' => [
        // The largest single file, in megabytes.
        'max_mb' => (int) env('HOUSEHOLD_FILE_MAX_MB', 25),
        // The most one household keeps in total, in megabytes.
        'max_total_mb' => (int) env('HOUSEHOLD_FILES_TOTAL_MB', 2048),
        // The private disk the files live on, under households/<household id>/.
        'disk' => env('HOUSEHOLD_FILES_DISK', 'local'),
        // The file types a household keeps. The ending of the name picks the type the download is sent as.
        'types' => [
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
            'md' => 'text/plain',
            'csv' => 'text/csv',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'heic' => 'image/heic',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'odt' => 'application/vnd.oasis.opendocument.text',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
            'odp' => 'application/vnd.oasis.opendocument.presentation',
            'rtf' => 'application/rtf',
            'zip' => 'application/zip',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/mp4',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'ics' => 'text/calendar',
            'vcf' => 'text/vcard',
        ],
    ],
];
