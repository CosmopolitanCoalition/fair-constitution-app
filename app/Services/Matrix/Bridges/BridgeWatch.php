<?php

namespace App\Services\Matrix\Bridges;

use App\Models\User;
use App\Services\Auth\AccountClosure;
use App\Services\Backup\BackupAlerts;
use App\Services\Node\BundlePrograms;
use App\Services\Notifier\Notifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-1118 - looks after the links and the bridges, a few times each hour (matrix:check-bridges).
 *
 *   links     each person with a linked account: the bridge says how it stands. A link that must be made again,
 *             or that did not connect for a day, tells its person one time. Nobody else hears of it.
 *   closed    the links of a closed account end, so no message of the outside service arrives for it any more.
 *   programs  a bridge that its owner started and that does not run, or does not answer, on two looks in a row
 *             tells the owner of the box, one time for each stop.
 */
class BridgeWatch
{
    /** A bridge that connects again by itself has this long before the person hears of it. */
    public const WAIT_HOURS = 24;

    public function __construct(private readonly BridgeAccounts $accounts, private readonly BundlePrograms $programs) {}

    /** @return array{asked: int, told: int, stopped: list<string>} */
    public function look(): array
    {
        $out = ['asked' => 0, 'told' => 0, 'stopped' => []];
        if (! $this->accounts->ready()) {
            return $out;
        }
        $last = null;
        do {
            $some = DB::table(BridgeAccounts::TABLE)->when($last !== null, fn ($q) => $q->where('user_id', '>', $last))
                ->distinct()->orderBy('user_id')->limit(100)->pluck('user_id');
            foreach ($some as $uid) {
                $user = User::withTrashed()->find($uid);
                if ($user !== null && ($user->trashed() || in_array((string) $user->status, AccountClosure::STATUSES, true))) {
                    $this->signOut($user);
                } elseif ($user !== null) {
                    rescue(fn () => $this->accounts->refresh($user));
                    $out['asked']++;
                    $out['told'] += $this->tell((string) $uid);
                }
            }
            $last = $some->last();
        } while ($some->count() === 100);
        $out['stopped'] = $this->programs();

        return $out;
    }

    /** A closed account keeps no link. The chats that are here stay with its other data. A bridge that is down is asked again at the next look. */
    private function signOut(User $user): void
    {
        foreach (DB::table(BridgeAccounts::TABLE)->where('user_id', $user->id)->pluck('id') as $id) {
            rescue(fn () => $this->accounts->unlink($user, (string) $id));
        }
    }

    /** Tells the person of each link that needs them. One time for each time the link broke. */
    private function tell(string $uid): int
    {
        if (! Schema::hasColumn(BridgeAccounts::TABLE, 'told_at') || ! Notifier::ready()) {
            return 0;
        }
        $n = 0;
        $rows = DB::table(BridgeAccounts::TABLE)->where('user_id', $uid)
            ->where(fn ($q) => $q->whereIn('state', ['needs', 'ended'])->orWhere(fn ($w) => $w->where('state', 'wait')->where('state_at', '<', now()->subHours(self::WAIT_HOURS))))
            ->where(fn ($q) => $q->whereNull('told_at')->orWhereColumn('told_at', '<', 'state_at'))->get();
        foreach ($rows as $row) {
            // Claimed first, so two looks at the same time tell once.
            if (DB::table(BridgeAccounts::TABLE)->where('id', $row->id)->where('told_at', $row->told_at)->update(['told_at' => now()]) !== 1) {
                continue;
            }
            $name = BridgeCatalog::SERVICES[$row->service]['name'] ?? (string) $row->service;
            $body = $row->state === 'wait'
                ? fn () => __('Your :name account did not connect for a day. New messages do not arrive here. Open Outside chats to look at the link.', ['name' => $name])
                : fn () => __('Your :name account must be linked again. New messages do not arrive here until then.', ['name' => $name]);
            $sent = rescue(fn () => app(Notifier::class)->signal('bridge', 'person', $uid, 2, fn () => __('An outside chat account needs you'), $body,
                'bridge:link:'.$row->id.':'.Carbon::parse($row->state_at)->timestamp, ['open' => BridgeAccounts::PAGE.'?service='.$row->service]));
            $n += $sent === null ? 0 : 1;
        }

        return $n;
    }

    /** @return list<string> the bridges that stand still against the wish of the owner */
    private function programs(): array
    {
        $down = [];
        foreach (BridgeCatalog::SERVICES as $id => $s) {
            $key = 'bridge-watch:'.$id;
            if (! $this->wanted($s['program']) || $this->programs->health($s['program'], true)['ok'] !== false) {
                Cache::forget($key);

                continue;
            }
            $down[] = $id;
            $looks = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $looks, now()->addDays(7));
            // The first look can fall into a restart of the box.
            if ($looks === 2 && Notifier::ready() && ($people = app(BackupAlerts::class)->operators()) !== []) {
                rescue(fn () => app(Notifier::class)->signal('bridge', 'people', null, 2, fn () => __('A bridge to outside chats does not run'),
                    fn () => __('The :name bridge does not answer. The chats of :name do not arrive on this box. Open Tools to add and start it again.', ['name' => $s['name']]),
                    'bridge:program:'.$id, ['people' => $people, 'open' => '/node/bundles']));
            }
        }

        return $down;
    }

    /** Is the last thing the owner asked for this bridge a start? A stop is no fault. */
    private function wanted(string $program): bool
    {
        return $this->programs->ready() && DB::table(BundlePrograms::TABLE)->where('program', $program)->whereIn('action', ['start', 'stop'])
            ->orderByDesc('requested_at')->value('action') === 'start';
    }
}
