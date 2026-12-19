<?php

namespace App\Services\Flows\Spoken;

use App\Models\User;

/**
 * Lane F29-W4: a guided flow by voice from a satellite. A satellite is a small box in another room
 * with a microphone and a speaker. It sends sound, not words: this node writes the words down
 * (VoiceSatelliteApiController::turn), then gives them here before the assistant sees them.
 *
 * The flow turn is the same turn the room box runs (SpokenFlows::turn), for the person who owns
 * the satellite's key, keyed by the satellite's key: a step that needs a screen opens the screen
 * in the satellite's room (SpokenRoom). The satellite holds the closed token in memory and sends it
 * back with its next request, as a room box does.
 *
 * SEALED WORDS. The token says when the words just written down are secret (a ballot's order).
 * Then the answer carries no "heard" words, and nothing here writes the words anywhere: no
 * presence, no conversation, no log line.
 *
 * Returns the answer for the satellite, or null when the words are not for a flow: the voice path
 * of the assistant answers them.
 */
class SpokenSatellite
{
    public function __construct(private readonly SpokenFlows $flows) {}

    /** @return array<string, mixed>|null */
    public function turn(User $user, string $keyId, string $heard, ?string $carry): ?array
    {
        $state = SpokenCarry::open((string) $user->getKey(), $carry);
        $secret = is_array($state) && ! empty($state['seal']);
        $out = $this->flows->turn($user, $heard, $state !== null ? $carry : null, $keyId);
        if (($out['mode'] ?? null) !== 'flow') {
            return null;
        }

        return $out + ['heard' => $secret ? '' : $heard, 'approval_window' => 0];
    }
}
