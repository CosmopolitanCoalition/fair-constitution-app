<?php

namespace App\Services\Assistant\Voice;

use App\Services\Node\NodeChoices;

/**
 * How the assistant answers one person (lane GF11): short answers or full ones, and answers read
 * aloud or shown as words only. Kept in the person's "voice" choice beside the speech choices of
 * SpeechStyle. The Voice page (JarvisController::voiceSettings) and the voice-setup guide call it.
 */
final class VoiceChoice
{
    public function __construct(private readonly NodeChoices $choices) {}

    /** @return array{short: bool, read_aloud: bool} */
    public function get(string $userId): array
    {
        $v = $this->choices->get($userId, 'voice') ?? [];

        return ['short' => (bool) ($v['short'] ?? false), 'read_aloud' => (bool) ($v['read_aloud'] ?? true)];
    }

    /** Saves the two choices and keeps the other voice choices. */
    public function set(string $userId, bool $short, bool $readAloud): void
    {
        $this->choices->put($userId, 'voice', ['short' => $short, 'read_aloud' => $readAloud] + ($this->choices->get($userId, 'voice') ?? []));
    }
}
