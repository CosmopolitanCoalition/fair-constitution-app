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
];
