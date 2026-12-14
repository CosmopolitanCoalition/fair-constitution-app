<?php

/*
 * The bounds of a routine run. Each one can be set in the environment of the node.
 * The defaults are the values the routines engine used before this file existed.
 */
return [
    // The longest one step may take, in seconds. A step that took longer ends the run after it.
    'step_seconds' => (float) env('ROUTINES_STEP_SECONDS', 10),
    // The longest one stretch of a run may take, in seconds. A wait or a question starts a new stretch.
    'routine_seconds' => (float) env('ROUTINES_ROUTINE_SECONDS', 25),
    // How long an approval request or a question of a routine stays open, in minutes.
    'approval_minutes' => (int) env('ROUTINES_APPROVAL_MINUTES', 60),
    // The most steps one run may take, counted over every stretch. A loop stops here.
    'max_steps_per_run' => (int) env('ROUTINES_MAX_STEPS_PER_RUN', 100),
    // The longest a wait step may wait, in minutes. Seven days.
    'max_wait_minutes' => (int) env('ROUTINES_MAX_WAIT_MINUTES', 10080),
    // A run older than this many days is closed when it would go on.
    'run_days' => (int) env('ROUTINES_RUN_DAYS', 8),
];
