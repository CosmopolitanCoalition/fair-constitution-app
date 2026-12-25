<?php

namespace App\Jobs\Organizations;

use App\Services\Organizations\Discord\OrgDiscordPeople;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * W-1114: reads the Discord roles of one member who proved their account, and puts them in the groups
 * of these roles. When Discord is busy the hourly run reads the person again.
 */
class ReadDiscordGroups implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    public function __construct(public readonly string $organizationId, public readonly string $userId) {}

    public function handle(OrgDiscordPeople $people): void
    {
        $people->readPerson($this->organizationId, $this->userId);
    }
}
