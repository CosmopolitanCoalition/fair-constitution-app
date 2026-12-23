<?php

namespace App\Jobs\Organizations;

use App\Services\Organizations\Discord\OrgDiscordRoles;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1106: compares the membership level of one person in one organization with the Discord roles
 * the node gave, and gives or takes a role. Runs after each membership change. A try that Discord
 * could not answer runs again; a change Discord refuses is left for the officers with one plain line.
 */
class SyncDiscordRoles implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(public readonly string $organizationId, public readonly string $userId) {}

    /** @return list<int> the waits between the tries, in seconds */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(OrgDiscordRoles $roles): void
    {
        $out = $roles->sync($this->organizationId, $this->userId);
        if ($out['retry'] && $this->job !== null && $this->attempts() < $this->tries) {
            $this->release($this->backoff()[min($this->attempts(), 4) - 1] ?? 1800);
        }
    }
}
