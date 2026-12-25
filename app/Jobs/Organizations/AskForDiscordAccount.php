<?php

namespace App\Jobs\Organizations;

use App\Services\Notifier\Notifier;
use App\Services\Organizations\Discord\OrgDiscordPeople;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * W-1114: a notice to the members who have not linked a Discord account, because an officer asked for
 * it. One run tells a bounded number of people and hands the place where it stopped to the next run.
 */
class AskForDiscordAccount implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    private const PEOPLE = 100;

    public int $tries = 3;

    public function __construct(public readonly string $organizationId, public readonly string $officerId, public readonly ?string $after = null) {}

    public function handle(Notifier $notifier): void
    {
        $name = (string) DB::table('organizations')->where('id', $this->organizationId)->value('name');
        $ids = OrgDiscordPeople::notLinked($this->organizationId)->when($this->after !== null, fn ($q) => $q->where('ms.user_id', '>', $this->after))
            ->orderBy('ms.user_id')->limit(self::PEOPLE)->pluck('ms.user_id')->map(fn ($v) => (string) $v)->all();
        foreach ($ids as $id) {
            // One notice for each person: a second try of this run finds the same key.
            rescue(fn () => $notifier->toPerson($id, 'organization', 3, fn () => __('Link your Discord account'),
                fn () => __(':organization uses the roles of its Discord server for groups and rooms here. Open your organizations and write your Discord user ID.', ['organization' => $name]),
                'org-discord-ask:'.$this->organizationId.':'.now()->toDateString(), ['by' => $this->officerId, 'open' => '/organizations/mine']));
        }
        if (count($ids) === self::PEOPLE) {
            self::dispatch($this->organizationId, $this->officerId, end($ids));
        }
    }
}
