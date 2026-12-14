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
    // Lane display-box (W-0741): seconds the node waits for the box's drive and Bluetooth service. A scan or a
    // pairing waits longer: the service's own scan time (scan_seconds in its settings file) plus room to answer.
    'box_seconds' => (int) env('DISPLAY_BOX_SECONDS', 20),
    'box_long_seconds' => (int) env('DISPLAY_BOX_LONG_SECONDS', 75),
    // How often a kiosk display asks for newly plugged-in drives, to show its notice.
    'drive_poll_seconds' => (int) env('DISPLAY_DRIVE_POLL_SECONDS', 10),
];
