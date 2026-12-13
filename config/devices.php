<?php

/*
 * Paired screens (W-0549).
 *
 * car_navigation_url: the address the Navigation button of the car layout opens. It is a link out
 * of Statecraft. Use an https address of a map site, or "geo:0,0" to open the map app of a phone
 * or tablet.
 */
return [
    'car_navigation_url' => env('CAR_NAVIGATION_URL', 'https://www.openstreetmap.org/'),
];
