<?php

namespace App\Services\Satellite;

use App\Models\User;
use App\Services\OwnSync\OwnSync;
use App\Services\OwnSync\OwnSyncStores;
use App\Support\HostCapacity;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lane satellite-node (W-0723): the catch-up with the main node, with no button.
 *
 * The scheduler calls tick() every minute (own-sync:catch-up). A box syncs each link it asked for
 * as the person's own box, when the time of that link has come:
 *   - after a sync that worked, the next one comes after catch_up.every_s;
 *   - after a try that failed, for example while the car is out of reach, the next try waits
 *     backoff_base_s, then twice that, and so on up to backoff_max_s.
 * So the box finds the main node again soon after it is back in reach, and asks rarely while it
 * is away. One tick syncs at most links_per_tick links. The "Sync now" button of the own-sync page
 * stays; it runs the same sync at once.
 *
 * Only the box that asked for the link starts the catch-up. The main node answers.
 */
class CatchUp
{
    /** The most items of one store the page counts as waiting. More shows as "more than". */
    public const WAITING_LIMIT = 100;

    public function __construct(private readonly OwnSync $sync) {}

    /** True when this node holds the link tables, the sync tables and the columns of this lane. */
    public function ready(): bool
    {
        return OwnBox::ready() && $this->sync->ready()
            && Schema::hasColumn('own_sync_peers', 'next_try_at') && Schema::hasColumn('own_sync_peers', 'fail_count');
    }

    /** @return array{every: int, base: int, max: int, links: int} */
    public static function bounds(): array
    {
        $c = (array) config('satellite.catch_up', []);
        $base = max(5, (int) ($c['backoff_base_s'] ?? 60));

        return [
            'every' => max(30, (int) (($c['every_s'] ?? null) ?: (HostCapacity::hostMemoryGb() < 1.5 ? 300 : 60))),
            'base' => $base,
            'max' => max($base, (int) ($c['backoff_max_s'] ?? 3600)),
            'links' => max(1, (int) ($c['links_per_tick'] ?? 10)),
        ];
    }

    /** The person said or typed something that another box answered, so new records can be there: this box fetches them now. */
    public static function soon(User $by): void
    {
        rescue(function () use ($by) {
            if (DB::table('own_sync_peers')->where('owner_user_id', (string) $by->id)->where('fail_count', 0)->update(['next_try_at' => now()]) > 0) {
                Artisan::queue('own-sync:catch-up');
            }
        }, null, false);
    }

    /** The wait after this many failed tries in a row, in seconds. */
    public static function delayAfter(int $fails): int
    {
        $b = self::bounds();
        if ($fails <= 0) {
            return $b['every'];
        }

        return (int) min($b['max'], $b['base'] * (2 ** min(20, $fails - 1)));
    }

    /**
     * One pass of the catch-up. Returns how many links were synced, how many tries failed and how
     * many links were not due yet.
     *
     * @return array{synced: int, failed: int, waiting: int}
     */
    public function tick(?CarbonInterface $now = null): array
    {
        $out = ['synced' => 0, 'failed' => 0, 'waiting' => 0];
        if (! $this->ready()) {
            return $out;
        }
        $now ??= now();
        $b = self::bounds();
        $own = fn () => DB::table('peer_links as l')->leftJoin('own_sync_peers as p', 'p.link_id', '=', 'l.id')
            ->where('l.kind', 'person')->where('l.direction', 'outgoing')->where('l.own_box', true)->where('l.status', 'active')
            ->whereNotNull('l.requester_user_id');
        // Only the links that are due are read, so a link that waits never holds a due link out of the bounded tick.
        // The longest waiting link goes first.
        $links = $own()->where(fn ($q) => $q->whereNull('p.next_try_at')->orWhere('p.next_try_at', '<=', $now))
            ->orderByRaw('p.next_try_at is not null')->orderBy('p.next_try_at')->orderBy('l.created_at')
            ->limit($b['links'])->select('l.*')->get();
        $out['waiting'] = $own()->where('p.next_try_at', '>', $now)->count();
        foreach ($links as $link) {
            $state = DB::table('own_sync_peers')->where('link_id', $link->id)->first();
            $user = User::query()->find($link->requester_user_id);
            // A link whose person is gone counts as a failed try, so it waits its turn and never fills the tick.
            $result = $user === null ? __('The person of this link is not on this box.') : $this->sync->run($user, (string) $link->id);
            $fails = is_array($result) ? 0 : (int) ($state->fail_count ?? 0) + 1;
            // The sync wrote its state row. The next try and the count of failures are kept beside it.
            $values = ['fail_count' => $fails, 'next_try_at' => $now->copy()->addSeconds(self::delayAfter($fails)), 'updated_at' => now()];
            if (DB::table('own_sync_peers')->where('link_id', $link->id)->update($values) === 0) {
                // A try that stopped before the sync wrote its row: the row is made here, so the wait still holds.
                DB::table('own_sync_peers')->insert($values + ['id' => (string) \Illuminate\Support\Str::uuid(), 'owner_user_id' => (string) $link->requester_user_id,
                    'link_id' => (string) $link->id, 'peer_server_id' => (string) $link->peer_server_id, 'last_run_at' => now(),
                    'last_result' => is_string($result) ? mb_substr($result, 0, 200) : null, 'created_at' => now()]);
            }
            $out[is_array($result) ? 'synced' : 'failed']++;
        }

        return $out;
    }

    /**
     * The state of the catch-up of this person's link to the main node, for the page: when it last
     * worked, the next try, and what waits here to be sent.
     *
     * @return array<string, mixed>|null
     */
    public function status(User $by): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $link = app(OwnBox::class)->mainLink($by);
        if ($link === null) {
            return null;
        }
        $state = DB::table('own_sync_peers')->where('link_id', $link->id)->first();
        $cursors = json_decode((string) ($state->cursors ?? ''), true);
        $stores = app(OwnSyncStores::class);
        $waiting = [];
        foreach (array_keys(OwnSyncStores::STORES) as $store) {
            if (! $stores->has($store)) {
                continue;
            }
            $cursor = $cursors['mine'][$store] ?? null;
            // The same rule as the run: an item still exactly as it came from the main node does not wait.
            $waiting[$store] = $this->sync->waiting($store, (string) $by->id, OwnSyncStores::isCursor($cursor) ? $cursor : null,
                (string) $link->peer_server_id, self::WAITING_LIMIT);
        }

        return [
            'link_id' => (string) $link->id, 'main' => (string) ($link->peer_name ?: $link->peer_server_id),
            'last_run_at' => $state?->last_run_at, 'last_ok_at' => $state?->last_ok_at, 'last_result' => $state?->last_result,
            'next_try_at' => $state?->next_try_at, 'fail_count' => (int) ($state->fail_count ?? 0),
            'waiting' => $waiting, 'waiting_limit' => self::WAITING_LIMIT,
        ];
    }
}
