<?php

/*
 * Work row W-0967: transcription and translation of meetings. Every value is derived from the box
 * (App\Services\Transcripts\TranscriptSizing). An env value replaces the derived one. An empty
 * value means "derive from the host".
 */
return [
    // The seconds of room audio in one piece.
    'chunk_seconds' => env('CGA_TRANSCRIPT_CHUNK_SECONDS'),
    // The pieces the box turns into text at the same time.
    'lanes' => env('CGA_TRANSCRIPT_LANES'),
    // The megabytes of audio that may wait on the disk.
    'backlog_mb' => env('CGA_TRANSCRIPT_BACKLOG_MB'),
    // Work row W-0935: the seconds of room audio in one piece for live captions that are not kept.
    'caption_seconds' => env('CGA_CAPTION_SECONDS'),
    // Work row W-1119: the names of the speakers. The service of this box that tells voices apart (the service
    // "meeting-voices" of docker-compose.voice-assistant.yml). An empty host turns it off. "same" is how near two
    // voices must be to count as one. The limits for a name are those of a shared display (config/display.php).
    'speakers' => [
        'host' => env('CGA_SPEAKERS_HOST', 'meeting-voices'),
        'port' => (int) env('CGA_SPEAKERS_PORT', 10302),
        'same' => (float) env('CGA_SPEAKERS_SAME', 0.72),
    ],
];
