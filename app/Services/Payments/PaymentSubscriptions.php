<?php

namespace App\Services\Payments;

use App\Jobs\Payments\StopDuesPayment;
use App\Services\Payments\Providers\PaymentProviders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-1104: the monthly and yearly payments that run at a provider, and their end.
 *
 * A repeat payment is kept when the provider reports its first charge. The dues of a membership
 * stop when the membership ends, when the member comes onto another level, and when the level has
 * no price any more. A member can also stop their own dues: the provider then takes no more money,
 * and the time that is paid stays paid. An end the provider refuses is kept as one plain line, and
 * a bounded sweep (payments:subscriptions-sweep) tries again.
 */
class PaymentSubscriptions
{
    public const ACTIVE = 'active';

    /** The member stopped it. It ends at the provider after the time that is paid. */
    public const ENDING = 'ending';

    /** To be ended now. The provider has not confirmed it yet. */
    public const STOP = 'stop';

    public const ENDED = 'ended';

    /** The most memberships one removed price queues at once. The sweep does the rest. */
    private const QUEUE_MAX = 2000;

    public function __construct(private readonly PaymentAccounts $accounts) {}

    /** The provider reported a charge of this repeat payment. */
    public function keep(string $accountId, ?string $buttonId, string $ref, ?string $subject): void
    {
        if (! DuesSignal::ready() || $ref === '') {
            return;
        }
        DB::table('payment_subscriptions')->insertOrIgnore(['id' => (string) Str::uuid(), 'account_id' => $accountId, 'button_id' => $buttonId, 'subject_id' => $subject,
            'provider_ref' => mb_substr($ref, 0, 120), 'state' => self::ACTIVE, 'created_at' => now(), 'updated_at' => now()]);
        if ($subject !== null) {
            // A payment that arrives after the person left is ended too.
            StopDuesPayment::dispatch($subject)->afterCommit();
        }
    }

    /**
     * Ends each repeat payment of this membership that its level does not ask for any more.
     *
     * @return bool true when a later try is useful
     */
    public function settle(string $membershipId): bool
    {
        if (! DuesSignal::ready() || ! Str::isUuid($membershipId)) {
            return false;
        }
        $retry = false;
        foreach (DB::table('payment_subscriptions')->where('subject_id', strtolower($membershipId))->whereIn('state', [self::ACTIVE, self::ENDING, self::STOP])->limit(20)->get() as $s) {
            if ((string) $s->state === self::STOP || ! $this->wanted($s)) {
                $retry = $this->end($s) || $retry;
            }
        }

        return $retry;
    }

    /** The member stops their own dues. Null when it is done, or one plain sentence. */
    public function stopAfterPaidTime(string $membershipId): ?string
    {
        $rows = DuesSignal::ready() ? DB::table('payment_subscriptions')->where('subject_id', $membershipId)->where('state', self::ACTIVE)->limit(20)->get() : collect();
        if ($rows->isEmpty()) {
            return __('You have no repeat payment here.');
        }
        foreach ($rows as $s) {
            $out = $this->ask($s, false);
            if (! $out['ok'] && ! $out['gone']) {
                return $out['message'];
            }
            DB::table('payment_subscriptions')->where('id', $s->id)->update(['state' => $out['gone'] ? self::ENDED : self::ENDING, 'last_error' => null, 'checked_at' => now(), 'updated_at' => now()]);
        }

        return null;
    }

    /** Does a repeat payment of this membership go on? */
    public function runs(string $membershipId): bool
    {
        return DuesSignal::ready() && DB::table('payment_subscriptions')->where('subject_id', $membershipId)->where('state', self::ACTIVE)->exists();
    }

    /** The repeat payments that still run through one provider account. */
    public function running(string $accountId): int
    {
        return DuesSignal::ready() ? DB::table('payment_subscriptions')->where('account_id', $accountId)->whereIn('state', [self::ACTIVE, self::STOP])->count() : 0;
    }

    /** The level has no price any more: each member who pays it is checked. */
    public function priceRemoved(string $buttonId): void
    {
        if (! DuesSignal::ready()) {
            return;
        }
        DB::table('payment_subscriptions')->where('button_id', $buttonId)->whereIn('state', [self::ACTIVE, self::ENDING])->whereNotNull('subject_id')->update(['state' => self::STOP, 'updated_at' => now()]);
        foreach (DB::table('payment_subscriptions')->where('button_id', $buttonId)->where('state', self::STOP)->limit(self::QUEUE_MAX)->pluck('subject_id') as $id) {
            StopDuesPayment::dispatch((string) $id)->afterCommit();
        }
    }

    /** @return list<array{name: string, message: string}> one plain line for each end a provider refused, for the officers */
    public function problems(string $orgId): array
    {
        if (! DuesSignal::ready()) {
            return [];
        }
        $rows = DB::table('payment_subscriptions as s')->join('payment_accounts as a', 'a.id', '=', 's.account_id')->join('org_memberships as m', 'm.id', '=', 's.subject_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')->where('a.owner_type', 'organization')->where('a.owner_id', $orgId)->where('s.state', self::STOP)->whereNotNull('s.last_error')
            ->orderByDesc('s.checked_at')->limit(50)->get(['u.name', 'u.display_name', 's.last_error']);

        return $rows->map(fn ($r) => ['name' => (string) ($r->display_name ?: $r->name), 'message' => (string) $r->last_error])->values()->all();
    }

    /**
     * The sweep: the ends a provider has not confirmed, the oldest check first. One committed step each.
     *
     * @param  callable(int, int): void|null  $progress  done, total
     * @return array{done: int, ended: int, problems: int}
     */
    public function sweep(int $limit, ?callable $progress = null): array
    {
        $out = ['done' => 0, 'ended' => 0, 'problems' => 0];
        if (! DuesSignal::ready()) {
            return $out;
        }
        $rows = DB::table('payment_subscriptions')->where('state', self::STOP)->orderByRaw('checked_at is not null')->orderBy('checked_at')->limit(max(1, min(500, $limit)))->get();
        foreach ($rows as $s) {
            $this->end($s);
            $out['done']++;
            $out[DB::table('payment_subscriptions')->where('id', $s->id)->value('state') === self::ENDED ? 'ended' : 'problems']++;
            if ($progress !== null) {
                $progress($out['done'], $rows->count());
            }
        }

        return $out;
    }

    /** Is the membership active at the level this payment is the price of? */
    private function wanted(object $s): bool
    {
        $m = DB::table('org_memberships')->where('id', $s->subject_id)->where('status', 'active')->whereNull('deleted_at')->first(['level_id']);
        $b = $s->button_id !== null ? DB::table('payment_buttons')->where('id', $s->button_id)->whereNull('deleted_at')->first(['level_id']) : null;

        return $m !== null && $b !== null && $m->level_id !== null && (string) $m->level_id === (string) $b->level_id;
    }

    /** Ends one repeat payment now. True when a later try is useful. */
    private function end(object $s): bool
    {
        DB::table('payment_subscriptions')->where('id', $s->id)->update(['state' => self::STOP, 'updated_at' => now()]);
        $out = $this->ask($s, true);
        $done = $out['ok'] || $out['gone'];
        DB::table('payment_subscriptions')->where('id', $s->id)->update(['state' => $done ? self::ENDED : self::STOP,
            'last_error' => $done ? null : mb_substr($out['message'], 0, 300), 'checked_at' => now(), 'updated_at' => now()]);

        return ! $done && $out['retry'];
    }

    /** @return array{ok: bool, gone: bool, retry: bool, message: string} */
    private function ask(object $s, bool $now): array
    {
        $account = $this->accounts->find((string) $s->account_id);
        $provider = $account !== null ? PaymentProviders::get((string) $account->provider) : null;
        $key = $provider !== null ? $this->accounts->secret($account, 'key', null) : null;
        if ($key === null) {
            return ['ok' => false, 'gone' => false, 'retry' => false, 'message' => __('The payment provider is not connected any more. End this repeat payment on the page of the provider.')];
        }

        return $provider->endRepeat($this->accounts->shape($account), $key, (string) $s->provider_ref, $now);
    }
}
