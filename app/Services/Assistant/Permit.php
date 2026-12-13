<?php

namespace App\Services\Assistant;

/**
 * The answer "yes" from the assistant permission check for one tool call.
 * AssistantAccess is the only class that makes one. A tool handler runs only with a permit,
 * and it reads shared rows only from the households the permit names.
 */
final class Permit
{
    /**
     * @param  ?string  $userId  the person the call is for. Null for a guest on a shared display.
     * @param  'read'|'write'  $need  what the call does to its store
     * @param  list<string>  $households  households whose shared rows the call may read
     * @param  list<string>  $writable  households whose shared rows the call may change
     * @param  ?Locked\LockedView  $locked  lane locked-assistant (W-0608): what the call may know about the person's locked area
     */
    public function __construct(
        public readonly ?string $userId,
        public readonly string $toolId,
        public readonly string $need,
        public readonly array $households = [],
        public readonly array $writable = [],
        public readonly bool $guest = false,
        public readonly ?Locked\LockedView $locked = null,
    ) {}
}
