<?php

namespace Tests\Feature;

use App\Services\Devices\DeviceDisplay;
use Tests\TestCase;

/**
 * Work row W-0925: the driving rule of the car layout, the part the node gives the screen.
 * The screen side (moving hides typing fields and message text, parked restores them, with a
 * simulated speed source) is proven in tests/js/carMotion.test.mjs. No database is used.
 */
class CarMotionTest extends TestCase
{
    public function test_the_car_frame_carries_the_rule_with_the_device_source_by_default(): void
    {
        config(['devices.car_speed_source' => 'device', 'devices.car_moving_mps' => 2, 'devices.car_parked_after_s' => 10]);
        $this->assertSame(['source' => 'device', 'moving_mps' => 2.0, 'parked_after_s' => 10], DeviceDisplay::carProps()['motion']);
    }

    public function test_a_development_box_turns_the_simulated_source_on(): void
    {
        config(['devices.car_speed_source' => 'simulated', 'devices.car_moving_mps' => 3.5, 'devices.car_parked_after_s' => 0]);
        $this->assertSame(['source' => 'simulated', 'moving_mps' => 3.5, 'parked_after_s' => 0], DeviceDisplay::carMotion());
    }

    public function test_a_value_that_is_not_usable_gives_the_safe_default(): void
    {
        config(['devices.car_speed_source' => 'anything', 'devices.car_moving_mps' => -1, 'devices.car_parked_after_s' => 99999]);
        $this->assertSame(['source' => 'device', 'moving_mps' => 2.0, 'parked_after_s' => 10], DeviceDisplay::carMotion());
        config(['devices.car_moving_mps' => 'fast', 'devices.car_parked_after_s' => -5]);
        $this->assertSame(['source' => 'device', 'moving_mps' => 2.0, 'parked_after_s' => 10], DeviceDisplay::carMotion());
    }
}
