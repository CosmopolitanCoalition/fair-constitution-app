<?php

/**
 * Shared displays (a TV kiosk that a household shares).
 * idle_minutes is the default wait before an unused display goes back to the person picker.
 * The operator can change it on the Security page. Zero turns the idle timer off.
 */
return [
    'idle_minutes' => (int) env('DISPLAY_IDLE_MINUTES', 15),
    'idle_max_minutes' => 720,
    // Lane people-at-screen (W-0538): the scores of a voice match. A strong match must reach speaker_strong
    // and lead the next person by speaker_margin. Below speaker_weak a voice is nobody's.
    'speaker_strong' => (float) env('DISPLAY_SPEAKER_STRONG', 0.80),
    'speaker_weak' => (float) env('DISPLAY_SPEAKER_WEAK', 0.55),
    'speaker_margin' => (float) env('DISPLAY_SPEAKER_MARGIN', 0.08),
    // Lane assistant-modes (W-0733): minutes a display stays in a mode with no use before it goes back to its
    // default mode. The operator can change it on the modes settings page. Zero keeps the mode.
    'mode_idle_minutes' => (int) env('DISPLAY_MODE_IDLE_MINUTES', 30),
    // Lane layouts-undo (W-0734, W-0735): the smallest tile a layout may draw, in CSS pixels; how many earlier
    // layouts "back" can return to; how often the screens page reads its layout; and how long "undo that" works.
    'layout_tile_min_width' => (int) env('DISPLAY_LAYOUT_TILE_MIN_WIDTH', 320),
    'layout_tile_min_height' => (int) env('DISPLAY_LAYOUT_TILE_MIN_HEIGHT', 220),
    'layout_history' => (int) env('DISPLAY_LAYOUT_HISTORY', 10),
    'layout_poll_seconds' => (int) env('DISPLAY_LAYOUT_POLL_SECONDS', 3),
    'undo_seconds' => (int) env('DISPLAY_UNDO_SECONDS', 120),
    // Lane display-box (W-0741): seconds the node waits for the box's drive and Bluetooth service. A scan or a
    // pairing waits longer: the service's own scan time (scan_seconds in its settings file) plus room to answer.
    'box_seconds' => (int) env('DISPLAY_BOX_SECONDS', 20),
    'box_long_seconds' => (int) env('DISPLAY_BOX_LONG_SECONDS', 75),
    // How often a kiosk display asks for newly plugged-in drives, to show its notice.
    'drive_poll_seconds' => (int) env('DISPLAY_DRIVE_POLL_SECONDS', 10),
    // Lane box-files (W-0741): a copy from a USB drive into the media folder. Bytes asked for in one read (the box
    // gives at most its own stream_max_bytes), seconds one queued step runs before it hands on, the most files in
    // one copy, and the free space kept back on the disk of the media folder.
    'copy_chunk_bytes' => (int) env('DISPLAY_COPY_CHUNK_BYTES', 4 * 1024 * 1024),
    'copy_step_seconds' => (int) env('DISPLAY_COPY_STEP_SECONDS', 20),
    'copy_max_files' => (int) env('DISPLAY_COPY_MAX_FILES', 5000),
    'copy_reserve_bytes' => (int) env('DISPLAY_COPY_RESERVE_BYTES', 256 * 1024 * 1024),
];
