<?php

namespace App\Services\Media;

/**
 * Sound output to a speaker or a group of speakers that is not this screen.
 *
 * The player, the sound settings page and the assistant's media tools all speak to this interface.
 * It names no brand. One implementation exists (ConnectorSpeakerOutput), which uses the services
 * the person connected. Another kind of output is another implementation of this interface.
 *
 * A speaker is an array:
 *   id       the id to pass back to this interface
 *   name     the name the person sees and says
 *   source   the connected service the speaker comes from
 *   group    true when it is a group of speakers that play together
 *   members  how many speakers play together
 *   state    playing, paused, idle or off, when the service says so
 *   volume   0 to 100, or null when the service does not say
 *   title    what is playing, or null
 */
interface SpeakerOutput
{
    /** The actions act() takes. */
    public const ACTIONS = ['play', 'pause', 'stop', 'next', 'previous', 'volume', 'volume_up', 'volume_down', 'mute', 'unmute'];

    /** True when the person connected a service that can list speakers. */
    public function connected(string $userId): bool;

    /** @return list<array<string, mixed>> the person's speakers and speaker groups */
    public function speakers(string $userId): array;

    /** @return array<string, mixed>|null the speaker a spoken name means */
    public function find(string $userId, string $spoken): ?array;

    /** @return array<string, mixed>|null the speaker with this id */
    public function byId(string $userId, string $speakerId): ?array;

    /**
     * Run one action on a speaker. $value is the level for the action "volume", 0 to 100.
     * Returns an empty string when it was done, else one sentence that says why not.
     */
    public function act(string $userId, string $speakerId, string $action, ?int $value = null): string;

    /**
     * Play one sound file on a speaker. $url is an address the speaker itself can open.
     * $title ends with the ending of the file (".mp3"), which tells the sound type.
     * $queue true adds the file after what plays now. Returns an empty string when it was done,
     * else one sentence that says why not.
     */
    public function playMedia(string $userId, string $speakerId, string $url, string $title, bool $queue = false): string;
}
