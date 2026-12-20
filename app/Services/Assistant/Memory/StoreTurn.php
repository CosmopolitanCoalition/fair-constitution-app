<?php

namespace App\Services\Assistant\Memory;

/**
 * W-0517 - remembers, for the turn being answered, which shared stores the assistant read:
 * a store of a household, of an organization or of one named community. OneConversation clears
 * it when a turn starts. Memories reads it when a note is kept in that turn, and writes the
 * stores beside the note. It holds the store, the kind of owner and the owner. It never holds
 * what was read.
 */
class StoreTurn
{
    /** The most stores kept for one turn. */
    private const LIMIT = 20;

    /** @var array<string, array{store: string, kind: string, id: string}> */
    private array $marks = [];

    public function start(): void
    {
        $this->marks = [];
    }

    public function mark(string $store, string $kind, string $ownerId): void
    {
        if ($store === '' || $ownerId === '' || ! in_array($kind, ['household', 'organization', 'community'], true) || count($this->marks) >= self::LIMIT) {
            return;
        }
        $this->marks[$store.'|'.$kind.'|'.$ownerId] = ['store' => $store, 'kind' => $kind, 'id' => $ownerId];
    }

    /** @return list<array{store: string, kind: string, id: string}> */
    public function marks(): array
    {
        return array_values($this->marks);
    }
}
