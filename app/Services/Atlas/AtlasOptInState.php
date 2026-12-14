<?php

namespace App\Services\Atlas;

/**
 * Lane atlas-boot (W-0693) - the opt-in control of the Atlas page, as the page reads it.
 *
 * A visitor sees the control as unavailable with a note to sign in. A signed-in person sees
 * whether they are on the map, and the two addresses that put them on and take them off.
 */
class AtlasOptInState
{
    public function __construct(
        private readonly AtlasPeople $people,
        private readonly AtlasSettings $settings,
    ) {}

    /** @return array{available: bool, on: bool, url: string|null, note: string|null, floor: int} */
    public function forViewer(?string $userId): array
    {
        $floor = $this->settings->kFloor();
        if ($userId === null) {
            return [
                'available' => false, 'on' => false, 'url' => null, 'floor' => $floor,
                'note' => __('Sign in to put yourself on the map.'),
            ];
        }
        if (! $this->people->ready()) {
            return [
                'available' => false, 'on' => false, 'url' => null, 'floor' => $floor,
                'note' => __('The map is not ready on this node yet.'),
            ];
        }

        return [
            'available' => true,
            'on' => $this->people->isOn($userId),
            'url' => '/settings/map/presence',
            'floor' => $floor,
            'note' => null,
        ];
    }
}
