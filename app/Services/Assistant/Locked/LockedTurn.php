<?php

namespace App\Services\Assistant\Locked;

/**
 * W-0608 - remembers, for the turn being answered, whether the answer read a locked item.
 * OneConversation clears it when a turn starts and asks it when the turn is stored.
 * It holds one yes or no. It never holds the item.
 */
class LockedTurn
{
    private bool $used = false;

    public function start(): void
    {
        $this->used = false;
    }

    public function mark(): void
    {
        $this->used = true;
    }

    public function used(): bool
    {
        return $this->used;
    }
}
