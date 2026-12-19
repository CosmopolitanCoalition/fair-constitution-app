<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Flows\Offers\FlowOffers;
use App\Services\Flows\Offers\OfferFacts;
use App\Support\HostCapacity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Lane GF8: the notice of a guide for a role the person gained (FlowOffers::noticeRoleGains).
 *
 * A person who opens the box gets the check at once (GET /api/flows/offers). This pass reaches the
 * people who are away: the people with a phone or a browser that takes notices (web_push_subscriptions).
 * It walks them in bounded chunks by id and keeps its place in the cache, so a stop costs one chunk
 * and the next run goes on from there. The chunk is sized from the host (FLOW_OFFER_SWEEP_CHUNK
 * overrides it). Each chunk prints its count and the time it took.
 */
class FlowRoleNoticesCommand extends Command
{
    protected $signature = 'flows:role-notices {--budget=45 : seconds this run may take}';

    protected $description = 'Send one notice for each role a person gained, naming the guide for it';

    private const CURSOR = 'flows:role-notices:cursor';

    public function handle(FlowOffers $offers, OfferFacts $facts): int
    {
        if (! FlowOffers::available() || ! OfferFacts::has('web_push_subscriptions')) {
            $this->info('No offer marks or no notice devices on this box. Nothing to do.');

            return self::SUCCESS;
        }
        $chunk = (int) (env('FLOW_OFFER_SWEEP_CHUNK') ?: max(25, min(500, HostCapacity::cpuCores() * 25)));
        $budget = max(5, (int) $this->option('budget'));
        $started = microtime(true);
        $after = (string) Cache::get(self::CURSOR, '');
        $checked = 0;
        $sent = 0;
        while (microtime(true) - $started < $budget) {
            $t = microtime(true);
            $ids = DB::table('web_push_subscriptions')->when($after !== '', fn ($q) => $q->where('user_id', '>', $after))
                ->orderBy('user_id')->distinct()->limit($chunk)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
            if ($ids === []) {
                Cache::forget(self::CURSOR);
                $this->info('The pass reached the end. The next run starts again from the first person.');
                break;
            }
            foreach (User::query()->whereIn('id', $ids)->get() as $user) {
                $sent += count(rescue(fn () => $offers->noticeRoleGains($user), []));
                $checked++;
            }
            $facts->forget();
            $after = end($ids);
            Cache::put(self::CURSOR, $after, now()->addDay());
            $this->info(sprintf('Chunk of %d people checked in %.1f s. %d checked and %d notices sent in this run.',
                count($ids), microtime(true) - $t, $checked, $sent));
        }

        return self::SUCCESS;
    }
}
