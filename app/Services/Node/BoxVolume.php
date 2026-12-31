<?php

namespace App\Services\Node;

use App\Models\User;

/**
 * "Volume up", "set the volume to 30" and "mute" for the sound of a box, through the helper of the box
 * (BoxControl). The words come from the person at that box. A turn that another box of the person
 * answered brings the change back (VoiceRelay), so it is always the box the person speaks to that gets louder.
 *
 * A change is one word: up:10, down:10, set:30, mute or unmute.
 */
class BoxVolume
{
    /** The screen act that carries a change back to the box the person speaks to. */
    public const ACT = 'box_volume';

    public function __construct(private readonly BoxControl $box) {}

    /** True when the helper of this box runs and has a sound output, and the person may change it. */
    public function ready(string $userId): bool
    {
        $s = $this->box->state();

        return $s['helper'] === 'on' && ($s['sound']['available'] ?? false) && (bool) User::query()->whereKey($userId)->value('is_operator');
    }

    /** Asks the helper for the change. Null when it is asked, else the reason in words. */
    public function change(string $userId, string $change): ?string
    {
        if (preg_match('/^(?:(up|down|set):(\d{1,3})|(mute|unmute))$/D', $change, $m) !== 1) {
            return null;
        }
        if (! $this->ready($userId)) {
            return __('I cannot control the room devices for this account.');
        }
        if (isset($m[3])) {
            return $this->box->askSound(null, null, $m[3] === 'mute');
        }
        $state = $this->box->state();
        // Two quick changes add up: the one the helper has not done yet counts.
        $now = (int) (((array) $state['wanted'])['sound']['volume'] ?? $state['sound']['volume'] ?? 50);
        $by = (int) $m[2];
        $level = max(0, min(100, match ($m[1]) { 'up' => $now + $by, 'down' => $now - $by, default => $by }));

        // A louder box is not a silent one.
        return $this->box->askSound(null, $level, $m[1] === 'down' ? null : false);
    }
}
