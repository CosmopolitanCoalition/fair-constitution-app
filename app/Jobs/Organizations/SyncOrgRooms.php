<?php

namespace App\Jobs\Organizations;

use App\Services\Organizations\Groups\OrgRooms;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1114: puts the right people in the rooms of an organization. With a person: the rooms of that
 * person. With a room: the people of that room. It may run again at any time and changes only what is
 * not right yet.
 */
class SyncOrgRooms implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    /** @var list<int> the waits between the tries, in seconds */
    public array $backoff = [10, 60, 300, 1800];

    public function __construct(public readonly string $organizationId, public readonly ?string $roomId, public readonly ?string $userId = null) {}

    public function handle(OrgRooms $rooms): void
    {
        if ($this->userId !== null) {
            $rooms->syncPerson($this->organizationId, $this->userId);
        } elseif ($this->roomId !== null) {
            $rooms->syncRoom($this->organizationId, $this->roomId);
        }
    }
}
