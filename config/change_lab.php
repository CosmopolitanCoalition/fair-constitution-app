<?php

/*
 * W-0553, W-0564 - the owner's change lab. These are limits, not switches: the lab is switched on
 * by the node owner on the lab page, and it is off until then.
 */
return [
    // The program that runs host-admin/box_admin.py. The script path is fixed in code.
    'python' => env('CHANGE_LAB_PYTHON', 'python3'),

    // How long one call to box_admin may take, in seconds, for the quick steps and for a deploy.
    'call_seconds' => (int) env('CHANGE_LAB_CALL_SECONDS', 120),
    'deploy_seconds' => (int) env('CHANGE_LAB_DEPLOY_SECONDS', 3600),

    // How long a step of a change request waits while the live code of the box changes, in seconds (W-1111).
    'busy_wait_seconds' => (int) env('CHANGE_LAB_BUSY_WAIT_SECONDS', 1200),

    // How many change requests can be open at one time (W-1111).
    'open_changes' => (int) env('CHANGE_LAB_OPEN_CHANGES', 12),

    // The time and output bounds of one coding agent run in the working copy.
    'agent_seconds' => (int) env('CHANGE_LAB_AGENT_SECONDS', 600),
    'agent_kb' => (int) env('CHANGE_LAB_AGENT_KB', 256),

    // The largest diff the lab stages, in kilobytes.
    'diff_kb' => (int) env('CHANGE_LAB_DIFF_KB', 512),
];
