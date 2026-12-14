<?php

/*
| Lane record-translation (W-0705). Overrides for the sweep that translates public records.
| Every value is empty by default. The sweep then derives it from the box (RecordTranslationSweep).
*/

return [
    // Segments in one call to the engine. Default: four for each usable core, from 4 to 48.
    'batch' => env('CGA_RECORD_TRANSLATION_BATCH'),
    // Seconds one sweep may run. Default: the time between two scheduled sweeps less one minute.
    'seconds' => env('CGA_RECORD_TRANSLATION_SECONDS'),
    // Calls that may fail for one segment before it is marked failed. Default: 3.
    'attempts' => env('CGA_RECORD_TRANSLATION_ATTEMPTS'),
];
