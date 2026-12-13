<?php

/**
 * Shared displays (a TV kiosk that a household shares).
 * idle_minutes is the default wait before an unused display goes back to the person picker.
 * The operator can change it on the Security page. Zero turns the idle timer off.
 */
return [
    'idle_minutes' => (int) env('DISPLAY_IDLE_MINUTES', 15),
    'idle_max_minutes' => 720,
];
