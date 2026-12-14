<?php

/*
 * Lane districts-read (W-0670). Read-cost settings for the districts map page.
 * Every number here is a setting with a stated default. None of them stops a page from
 * loading: a stored entry past its age is computed again, and a shape that is not stored
 * yet is simplified on the request that first asks for it.
 */
return [
    // Hours a stored page entry stays usable even when its stamp still matches. A district
    // draw, edit, sweep or map import clears entries at once; this bound only limits how long
    // a change made by some other path can stay unseen. 0 turns the bound off.
    'max_age_hours' => (int) env('CGA_DISTRICT_PAGE_MAX_AGE_HOURS', 168),

    // Shapes in one answer of the shape route. Each page simplifies at most this many
    // jurisdictions that are not stored yet, so one request reads a bounded amount of geometry.
    'shape_page_size' => (int) env('CGA_DISTRICT_SHAPE_PAGE_SIZE', 200),

    // The largest page a caller may ask for.
    'shape_page_max' => (int) env('CGA_DISTRICT_SHAPE_PAGE_MAX', 500),
];
