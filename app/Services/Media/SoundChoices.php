<?php

namespace App\Services\Media;

use App\Models\UserMediaPref;
use Illuminate\Support\Facades\Schema;

/**
 * What one person chose for sound and tracks: the language of the sound track, the language of
 * the captions, whether captions show, and where sound plays.
 *
 * The choices are kept in the person's one player document (user_media_prefs), beside the choices
 * of the video library player. The track keys (audio, cap, captionsOn) are the same keys that
 * player uses, so a language chosen in one player holds in the other. The output is kept under
 * the key "output": "screen" for this screen, or the id of a speaker.
 */
class SoundChoices
{
    public const SCREEN = 'screen';

    private const KEYS = ['audio', 'cap', 'captionsOn', 'output', 'outputName'];

    /** @return array{audio: ?string, cap: ?string, captionsOn: bool, output: string, outputName: ?string} */
    public function get(string $userId): array
    {
        $doc = $this->ready() ? (UserMediaPref::documentFor($userId) ?? []) : [];

        return [
            'audio' => is_string($doc['audio'] ?? null) ? $doc['audio'] : null,
            'cap' => is_string($doc['cap'] ?? null) ? $doc['cap'] : null,
            'captionsOn' => (bool) ($doc['captionsOn'] ?? false),
            'output' => is_string($doc['output'] ?? null) && $doc['output'] !== '' ? $doc['output'] : self::SCREEN,
            'outputName' => is_string($doc['outputName'] ?? null) ? $doc['outputName'] : null,
        ];
    }

    /**
     * Saves the given keys for the person and leaves every other key of the document as it is.
     *
     * @param  array<string, mixed>  $changes
     * @return array{audio: ?string, cap: ?string, captionsOn: bool, output: string, outputName: ?string}
     */
    public function put(string $userId, array $changes): array
    {
        if (! $this->ready()) {
            return $this->get($userId);
        }
        $pref = UserMediaPref::firstOrNew(['user_id' => $userId]);
        $pref->prefs = array_merge($pref->prefs ?? [], array_intersect_key($changes, array_flip(self::KEYS)));
        $pref->save();

        return $this->get($userId);
    }

    /** A node before its database update has no table for the choices. Nothing is kept there. */
    private function ready(): bool
    {
        return Schema::hasTable('user_media_prefs');
    }
}
