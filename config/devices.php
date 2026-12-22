<?php

/*
 * Paired screens (W-0549).
 *
 * car_navigation_url: the address the Navigation button of the car layout opens. It is a link out
 * of Statecraft. Use an https address of a map site, or "geo:0,0" to open the map app of a phone
 * or tablet.
 *
 * The driving rule of the car layout (W-0925). While the car moves, the car pages show no typing
 * field and no message body: the driver speaks and the car reads aloud.
 * car_speed_source: "device" reads the speed from the position service of the screen. "simulated"
 * takes the speed from the simulator strip of the car home page, for a development box.
 * car_moving_mps: a speed at or above this many metres per second means moving.
 * car_parked_after_s: the speed stays below the limit for this many seconds before the screen
 * counts as parked again.
 */
return [
    'car_navigation_url' => env('CAR_NAVIGATION_URL', 'https://www.openstreetmap.org/'),
    'car_speed_source' => env('CAR_SPEED_SOURCE', 'device'),
    'car_moving_mps' => (float) env('CAR_MOVING_MPS', 2),
    'car_parked_after_s' => (int) env('CAR_PARKED_AFTER_S', 10),
];
