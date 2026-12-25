<?php

namespace App\Services\Payments\Outside;

use App\Jobs\ReadOutsideMoney;
use App\Models\User;
use App\Services\Credentials\AssetOwners;
use App\Services\Integrations\ConnectGuideDesk;
use App\Services\Payments\PaymentAccounts;
use App\Services\Payments\Providers\ApprovedAtBank;
use App\Services\Payments\Providers\PaymentProviders;
use App\Services\Payments\Providers\ReadProvider;
use App\Services\Payments\Providers\ReadsAtOnce;
use App\Support\CodeWords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Work row W-1117: the balances and the transactions this box reads from a bank or an exchange.
 *
 * The box only reads (MoneyRule). The copies are private to the owner: only a person with the
 * "spending" right sees them (AssetOwners). They never go to another box and never into the community
 * economy. PaymentAccounts keeps the key; each read opens it through PaymentAccounts::readKey, which
 * asks for its rights first.
 *
 * What went wrong is kept as a code (PROBLEMS), so each reader sees it in their own language.
 */
class OutsideMoney
{
    public const PAGE = '/connections/outside-money';

    /** Where a person comes back to from the bank. The owner copies this address to the provider. */
    public const RETURN = self::PAGE.'/approved';

    /**
     * approve    no bank is approved yet                 ended    an approval at a bank is over
     * refused    the provider does not take the key      strong   the key could move money, and it was deleted
     * pay        the provider asks for its payment       bank     the provider says what is wrong at a bank
     * limit      no more reads today                     no_answer  no answer; the box tries again
     */
    public const PROBLEMS = ['approve', 'ended', 'refused', 'strong', 'pay', 'bank', 'limit', 'no_answer'];

    /** The first read goes back this many days. Services allow 90 days in one request. */
    public const FIRST_DAYS = 89;

    /** A later read goes back this many days before the last one, because a bank can add a line late. */
    public const AGAIN_DAYS = 14;

    /** A read that runs longer than this many minutes was stopped. */
    private const STALE = 15;

    /** The days before the end of an approval when the page says to renew it. */
    private const SOON_DAYS = 14;

    public const SHOW = 100;

    public const SHOW_MOST = 1000;

    public function __construct(private readonly AssetOwners $owners, private readonly PaymentAccounts $keys) {}

    public static function ready(): bool
    {
        return Schema::hasTable('outside_money_reads') && Schema::hasTable('outside_money_transactions');
    }

    // ── Reading ──────────────────────────────────────────────────────────────────────────────

    /**
     * Read the connections that are due, the longest wait first. Each is one saved step, so a stopped run goes on at the next one.
     *
     * @param  ?callable(int, int, string, string): void  $step
     * @return array{total: int, ok: int}
     */
    public function sweep(int $limit, ?callable $step = null, float $seconds = 480.0): array
    {
        $providers = PaymentProviders::ids(PaymentProviders::READ);
        if (! self::ready() || $providers === []) {
            return ['total' => 0, 'ok' => 0];
        }
        $until = microtime(true) + $seconds;
        $due = DB::table('payment_accounts as p')->leftJoin('outside_money_reads as r', 'r.account_id', '=', 'p.id')
            ->whereIn('p.provider', $providers)->whereNotNull('p.key_credential_id')
            ->where(fn ($q) => $q->whereNull('r.next_at')->orWhere('r.next_at', '<=', now()))
            ->orderByRaw('CASE WHEN r.next_at IS NULL THEN 0 ELSE 1 END')->orderBy('r.next_at')
            ->limit(max(1, min(500, $limit)))->get(['p.*']);
        $ok = 0;
        foreach ($due as $i => $listed) {
            if (microtime(true) >= $until) {
                break;
            }
            // The reads before this one took time. The owner can have disconnected it, or saved another key.
            $row = $this->keys->find((string) $listed->id);
            $said = $row === null || $row->key_credential_id === null ? 'gone' : $this->read($row, null);
            $ok += $said === 'ok' ? 1 : 0;
            if ($step !== null) {
                $step($i + 1, count($due), (string) $listed->provider, $said);
            }
        }

        return ['total' => count($due), 'ok' => $ok];
    }

    /** The owner asks for a read now. The read runs apart from the page. Returns a sentence when it cannot start. */
    public function ask(User $by, string $accountId): ?string
    {
        $row = $this->mine($by, $accountId);
        if ($row === null) {
            return __('That connection was not found.');
        }
        if ($this->left($row) < 1) {
            return __('The box read this account often enough today. It reads again by itself.');
        }
        ReadOutsideMoney::dispatch((string) $row->id, (string) $by->id);

        return null;
    }

    /** How many more reads this connection has today. */
    private function left(object $row): int
    {
        $r = DB::table('outside_money_reads')->where('account_id', $row->id)->first(['day', 'reads_that_day']);
        $most = (int) PaymentProviders::form((string) $row->provider)['reads_a_day'];

        return $r !== null && substr((string) $r->day, 0, 10) === self::today() ? $most - (int) $r->reads_that_day : $most;
    }

    private static function today(): string
    {
        return now()->utc()->toDateString();
    }

    /**
     * One read of one connection. Returns "ok", "busy", "no_owner" or a code of PROBLEMS.
     *
     * @param  ?string  $actorId  the person who asked for it, or null for the box itself
     */
    public function read(object $row, ?string $actorId): string
    {
        $provider = PaymentProviders::reader((string) $row->provider);
        if ($provider === null || ! self::ready()) {
            return 'refused';
        }
        $form = PaymentProviders::form((string) $row->provider);
        DB::table('outside_money_reads')->insertOrIgnore(['account_id' => $row->id, 'reads_that_day' => 0, 'created_at' => now(), 'updated_at' => now()]);
        // One read at a time. Two at once would count one day's limit twice.
        if (DB::table('outside_money_reads')->where('account_id', $row->id)
            ->where(fn ($q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '<', now()->subMinutes(self::STALE)))
            ->update(['claimed_at' => now()]) === 0) {
            return 'busy';
        }
        $before = DB::table('outside_money_reads')->where('account_id', $row->id)->first();
        $done = ['why' => 'no_answer', 'note' => null, 'read' => false];
        $next = now()->addHours((int) $form['every_hours']);
        try {
            if (! $this->owners->stands((string) $row->owner_type, (string) $row->owner_id)) {
                // The person closed the account, or the household or the organization ended. Nobody is there to read for.
                $done = ['why' => $before->problem, 'note' => $before->note, 'read' => false];
                $next = now()->addDay();

                return 'no_owner';
            }
            if ($this->left($row) < 1) {
                // Not a fault: the last answer stays, and tomorrow the box reads again.
                $done = ['why' => $before->problem, 'note' => $before->note, 'read' => false];
                $next = now()->utc()->addDay()->startOfDay();

                return 'limit';
            }
            $shape = $this->keys->shape($row);
            if ($provider instanceof ApprovedAtBank && $shape['approvals'] === []) {
                $done['why'] = 'approve'; // no call is made before the person approved

                return 'approve';
            }
            $count = substr((string) $before->day, 0, 10) === self::today() ? (int) $before->reads_that_day : 0;
            DB::table('outside_money_reads')->where('account_id', $row->id)->update(['day' => self::today(), 'reads_that_day' => $count + 1]);
            $done = $this->fetch($provider, $row, $shape, $actorId);

            return $done['read'] ? 'ok' : $done['why'];
        } catch (\Throwable $e) {
            // The class only: a message of a failed call can hold the address with the key in it.
            logger()->warning('A read of an outside account failed.', ['provider' => $row->provider, 'error' => $e::class]);

            return 'no_answer';
        } finally {
            if (! $done['read'] && $done['why'] === 'no_answer') {
                $next = now()->addHours(min(2, (int) $form['every_hours']));
            }
            DB::table('outside_money_reads')->where('account_id', $row->id)->update([
                'claimed_at' => null, 'next_at' => $next, 'problem' => $done['why'], 'note' => $done['note'] === null ? null : Amount::line($done['note'], 300), 'updated_at' => now(),
            ] + ($done['read'] ? ['read_at' => now()] : []));
        }
    }

    /** @return array{why: ?string, note: ?string, read: bool} */
    private function fetch(ReadProvider $provider, object $row, array $shape, ?string $actorId): array
    {
        $open = $this->keys->readKey($row, $actorId);
        if ($open['key'] === null) {
            return ['why' => $open['why'] ?? 'no_answer', 'note' => null, 'read' => false];
        }
        $first = now()->subDays(self::FIRST_DAYS)->getTimestamp();
        // One answer for all accounts: it goes back as far as the account that waited longest for its lines.
        $since = min([PHP_INT_MAX, ...DB::table('outside_money_accounts')->where('account_id', $row->id)->pluck('moves_at')->map(fn ($at) => self::since($at, $first))->all()]);
        $since = $since === PHP_INT_MAX ? $first : $since;
        $got = $provider instanceof ReadsAtOnce ? $provider->everything($shape, $open['key'], $since) : $provider->accounts($shape, $open['key']);
        $why = self::code($got['why'] ?? null);
        if (! $got['ok']) {
            return ['why' => $why ?? 'no_answer', 'note' => $got['note'] ?? null, 'read' => false];
        }
        $note = $got['note'] ?? null;
        foreach ($got['accounts'] as $a) {
            $listed = DB::table('outside_money_accounts')->where($this->ownerOf($row))->where('ref', $a['ref'])->first(['id', 'moves_at']);
            $from = self::since($listed?->moves_at, $first);
            // An exchange names every coin it has. One with nothing in it and no change is not listed. One that is listed already is brought up to date.
            if ($a['amount'] === '0' && isset($a['changed']) && $a['changed'] < $first) {
                if ($listed !== null) {
                    $this->keep($row, $a, ['ok' => true, 'transactions' => [], 'partial' => true], true);
                }

                continue;
            }
            $moves = ['ok' => true, 'transactions' => $a['transactions'] ?? [], 'partial' => $a['partial'] ?? false];
            if (! $provider instanceof ReadsAtOnce) {
                $moves = $provider->transactions($shape, $open['key'], $a['ref'], $from);
                if (! $moves['ok']) {
                    [$why, $note] = [self::code($moves['why'] ?? null) ?? 'no_answer', $a['place'] ?? $note];
                }
            }
            // A new account in the one answer for all has only the last days. It gets the whole time at the next read.
            $this->keep($row, $a, $moves, $moves['ok'] && ! ($a['again'] ?? false) && (! $provider instanceof ReadsAtOnce || $since <= $from));
        }

        return ['why' => $why, 'note' => $note, 'read' => true];
    }

    /** Where a read of an account starts, from the time its lines were last read without a hole. Null: never. */
    private static function since(?string $movesAt, int $first): int
    {
        return $movesAt === null ? $first : max($first, Carbon::parse($movesAt)->subDays(self::AGAIN_DAYS)->getTimestamp());
    }

    private static function code(?string $why): ?string
    {
        return $why === null ? null : (in_array($why, self::PROBLEMS, true) ? $why : 'no_answer');
    }

    private function ownerOf(object $row): array
    {
        return ['owner_type' => (string) $row->owner_type, 'owner_id' => (string) $row->owner_id, 'provider' => (string) $row->provider];
    }

    /**
     * Keep one account and its transactions. A line that is here already is written over, so nothing stands two times.
     * $whole: the lines came without a hole, so the next read goes back a short time only.
     */
    private function keep(object $row, array $a, array $moves, bool $whole): void
    {
        DB::transaction(function () use ($row, $a, $moves, $whole) {
            // The connection can end while the provider answers. Then nothing is kept.
            if (DB::table('payment_accounts')->where('id', $row->id)->lockForUpdate()->value('id') === null) {
                return;
            }
            $who = $this->ownerOf($row) + ['ref' => (string) $a['ref']];
            DB::table('outside_money_accounts')->upsert([$who + [
                'id' => (string) Str::uuid(), 'account_id' => $row->id, 'name' => Amount::line($a['name'] ?? '', 160), 'place' => Amount::line($a['place'] ?? '', 160) ?: null,
                'amount' => (string) $a['amount'], 'decimals' => (int) $a['decimals'], 'currency' => (string) $a['currency'],
                'balance_at' => ($a['at'] ?? 0) > 0 ? Carbon::createFromTimestampUTC((int) $a['at']) : null, 'read_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ] + ($whole ? ['moves_at' => now()] : [])], ['owner_type', 'owner_id', 'provider', 'ref'], ['account_id', 'name', 'place', 'amount', 'decimals', 'currency', 'balance_at', 'read_at', 'updated_at', ...($whole ? ['moves_at'] : [])]);
            if (! $moves['ok']) {
                return;
            }
            $id = (string) DB::table('outside_money_accounts')->where($who)->value('id');
            $rows = [];
            foreach ($moves['transactions'] as $t) {
                $rows[(string) $t['ref']] = [
                    'id' => (string) Str::uuid(), 'money_account_id' => $id, 'ref' => (string) $t['ref'], 'amount' => (string) $t['amount'], 'decimals' => (int) $t['decimals'], 'currency' => (string) $t['currency'],
                    'at' => Carbon::createFromTimestampUTC((int) $t['at']), 'kind' => ($t['kind'] ?? '') ?: null, 'text' => Amount::line($t['text'] ?? '', 300), 'pending' => (bool) $t['pending'], 'created_at' => now(), 'updated_at' => now(),
                ];
            }
            foreach (array_chunk(array_values($rows), 200) as $some) {
                DB::table('outside_money_transactions')->upsert($some, ['money_account_id', 'ref'], ['amount', 'decimals', 'currency', 'at', 'kind', 'text', 'pending', 'updated_at']);
            }
            if (! ($moves['partial'] ?? false)) {
                // A waiting line gets another id when it is booked. One the provider no longer names is over.
                $gone = array_diff(DB::table('outside_money_transactions')->where('money_account_id', $id)->where('pending', true)->pluck('ref')->map(fn ($r) => (string) $r)->all(), array_map('strval', array_keys($rows)));
                foreach (array_chunk($gone, 200) as $some) {
                    DB::table('outside_money_transactions')->where('money_account_id', $id)->where('pending', true)->whereIn('ref', $some)->delete();
                }
            }
        });
    }

    // ── The approval at a bank ───────────────────────────────────────────────────────────────

    /** The address the owner copies to a provider that sends people back here. */
    public static function returnUrl(): string
    {
        return url(self::RETURN);
    }

    /** @return list<array{session: string, bank: string, country: string, until: int, accounts: array}> the given approvals of a connection */
    public static function approvals(string $accountId): array
    {
        return ! Schema::hasTable('outside_money_approvals') ? [] : DB::table('outside_money_approvals')->where('account_id', $accountId)->whereNotNull('session_ref')
            ->orderBy('created_at')->limit(50)->get()->map(fn ($r) => [
                'session' => (string) $r->session_ref, 'bank' => (string) $r->bank, 'country' => (string) $r->country,
                'until' => $r->ends_at === null ? 0 : Carbon::parse($r->ends_at)->getTimestamp(), 'accounts' => json_decode((string) $r->accounts, true) ?: [],
            ])->all();
    }

    /** The connection of a provider that needs an approval, for a person who manages it. */
    private function atBank(User $by, string $accountId): ?object
    {
        $row = $this->mine($by, $accountId);

        return $row !== null && PaymentProviders::reader((string) $row->provider) instanceof ApprovedAtBank ? $row : null;
    }

    /** @return array{ok: bool, banks: list<array{name: string, most: int}>, message: string} */
    public function banks(User $by, string $accountId, string $country): array
    {
        $no = fn (string $m) => ['ok' => false, 'banks' => [], 'message' => $m];
        $row = $this->atBank($by, $accountId);
        if ($row === null) {
            return $no(__('That connection was not found.'));
        }
        /** @var ApprovedAtBank $provider */
        $provider = PaymentProviders::reader((string) $row->provider);
        if (! in_array($country, $provider->countries(), true)) {
            return $no(__('Choose a country from the list.'));
        }
        $kept = 'outside-money:banks:'.$row->id.':'.$country;
        $list = cache()->get($kept);
        if (! is_array($list)) {
            $open = $this->keys->readKey($row, (string) $by->id);
            if ($open['key'] === null) {
                return $no((string) $open['message']);
            }
            $list = $this->safely($provider, fn () => $provider->banks($this->keys->shape($row), $open['key'], $country), ['ok' => false, 'banks' => []]);
            if ($list['ok']) {
                cache()->put($kept, $list, now()->addHours(12));
            }
        }

        return $list;
    }

    /** @return array{ok: bool, url?: string, message: string} the page of the bank */
    public function approve(User $by, string $accountId, string $country, string $bank): array
    {
        $list = $this->banks($by, $accountId, $country);
        $chosen = collect($list['banks'])->firstWhere('name', $bank);
        if (! $list['ok'] || $chosen === null) {
            return ['ok' => false, 'message' => $list['message'] ?: __('Choose a bank from the list.')];
        }
        $row = $this->atBank($by, $accountId);
        /** @var ApprovedAtBank $provider */
        $provider = PaymentProviders::reader((string) $row->provider);
        $open = $this->keys->readKey($row, (string) $by->id);
        if ($open['key'] === null) {
            return ['ok' => false, 'message' => (string) $open['message']];
        }
        // 180 days is the most the rules of Europe allow. A bank can allow fewer.
        $until = now()->getTimestamp() + min(180 * 86400 - 3600, $chosen['most'] > 0 ? $chosen['most'] - 60 : PHP_INT_MAX);
        $state = Str::random(48);
        $out = $this->safely($provider, fn () => $provider->askApproval($this->keys->shape($row), $open['key'], $bank, $country, $until, $state, self::returnUrl()), ['ok' => false]);
        if ($out['ok']) {
            // An approval that was started and not finished is left behind here.
            DB::table('outside_money_approvals')->where('account_id', $row->id)->whereNull('session_ref')->delete();
            DB::table('outside_money_approvals')->insert([
                'id' => (string) Str::uuid(), 'account_id' => $row->id, 'asked_by' => (string) $by->id, 'bank' => $bank, 'country' => $country,
                'state_hash' => hash('sha256', $state), 'state_until' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $out;
    }

    /**
     * The person came back from the bank.
     *
     * @return array{ok: bool, message: string, owner: array{0: string, 1: string}|null}
     */
    public function back(User $by, string $state, string $code): array
    {
        $a = self::ready() && $state !== '' ? DB::table('outside_money_approvals')->where('state_hash', hash('sha256', $state))->where('asked_by', (string) $by->id)
            ->where('state_until', '>', now())->first() : null;
        $row = $a === null ? null : $this->atBank($by, (string) $a->account_id);
        if ($row === null) {
            return ['ok' => false, 'message' => __('This approval is not known here, or it took too long. Start again and approve at the bank.'), 'owner' => null];
        }
        $owner = [(string) $row->owner_type, (string) $row->owner_id];
        // The word works one time, also when two pages come back at once.
        if (DB::table('outside_money_approvals')->where('id', $a->id)->whereNotNull('state_hash')->update(['state_hash' => null, 'updated_at' => now()]) === 0 || $code === '') {
            DB::table('outside_money_approvals')->where('id', $a->id)->whereNull('session_ref')->delete();

            return ['ok' => false, 'message' => __('The bank gave no approval. Nothing is read.'), 'owner' => $owner];
        }
        /** @var ApprovedAtBank $provider */
        $provider = PaymentProviders::reader((string) $row->provider);
        $open = $this->keys->readKey($row, (string) $by->id);
        $shape = $this->keys->shape($row);
        $out = $open['key'] === null ? ['ok' => false, 'message' => (string) $open['message']]
            : $this->safely($provider, fn () => $provider->approved($shape, $open['key'], $code), ['ok' => false]);
        if (! $out['ok'] || $out['accounts'] === []) {
            DB::table('outside_money_approvals')->where('id', $a->id)->delete();
            if ($out['ok']) {
                rescue(fn () => $provider->endApproval($shape, $open['key'], $out['session']), null, false);
            }

            return ['ok' => false, 'message' => $out['ok'] ? __('The bank approved, but it gave no account. Link your accounts at :name first, then approve again.', ['name' => $provider->name()]) : $out['message'], 'owner' => $owner];
        }
        // A new approval at the same bank takes the place of the old one.
        $old = DB::table('outside_money_approvals')->where('account_id', $row->id)->where('bank', $a->bank)->where('country', $a->country)->whereNotNull('session_ref')->get(['id', 'session_ref']);
        DB::transaction(function () use ($a, $row, $old, $out) {
            DB::table('outside_money_approvals')->where('id', $a->id)->update([
                'session_ref' => $out['session'], 'ends_at' => Carbon::createFromTimestampUTC($out['until']), 'accounts' => json_encode($out['accounts']), 'state_until' => null, 'updated_at' => now(),
            ]);
            DB::table('outside_money_approvals')->whereIn('id', $old->pluck('id')->all())->delete();
            $this->dueNow((string) $row->id);
        });
        foreach ($old as $o) {
            rescue(fn () => $provider->endApproval($shape, $open['key'], (string) $o->session_ref), null, false);
        }
        ReadOutsideMoney::dispatch((string) $row->id, (string) $by->id);

        return ['ok' => true, 'message' => __(':bank approved the reading. The box reads your accounts now.', ['bank' => $a->bank]), 'owner' => $owner];
    }

    private function safely(ReadProvider $provider, \Closure $call, array $no): array
    {
        try {
            return $call();
        } catch (\Throwable) {
            return $no + ['message' => __(':name did not answer. Try again in a moment.', ['name' => $provider->name()])];
        }
    }

    // ── The key changed, or the connection ends (PaymentAccounts calls these) ─────────────────

    /** A key was saved. The next run reads at once. Another app has no approval yet. */
    public function connected(string $accountId, bool $otherApp): void
    {
        if (! self::ready()) {
            return;
        }
        if ($otherApp) {
            DB::table('outside_money_approvals')->where('account_id', $accountId)->delete();
        }
        $this->dueNow($accountId);
    }

    private function dueNow(string $accountId): void
    {
        DB::table('outside_money_reads')->where('account_id', $accountId)->update(['next_at' => null, 'problem' => null, 'note' => null, 'updated_at' => now()]);
    }

    /** The connection ends. The copies go too when the owner says so. Else they stay and are not read again. */
    public function ended(object $row, bool $forget): void
    {
        if (! self::ready()) {
            return;
        }
        DB::table('outside_money_reads')->where('account_id', $row->id)->delete();
        DB::table('outside_money_approvals')->where('account_id', $row->id)->delete();
        if ($forget) {
            $this->drop($this->ownerOf($row));
        } else {
            DB::table('outside_money_accounts')->where('account_id', $row->id)->update(['account_id' => null, 'updated_at' => now()]);
        }
    }

    /** Delete the copies of a provider that is not connected any more. */
    public function forget(User $by, string $ownerType, string $ownerId, string $provider): ?string
    {
        if (! self::ready() || ! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return __('You do not manage that holder.');
        }
        if ($this->keys->account($ownerType, $ownerId, $provider) !== null) {
            return __('This account is still connected. Disconnect it first.');
        }
        $this->drop(['owner_type' => $ownerType, 'owner_id' => $ownerId, 'provider' => $provider]);

        return null;
    }

    private function drop(array $who): void
    {
        foreach (DB::table('outside_money_accounts')->where($who)->limit(1000)->pluck('id') as $id) {
            // In parts, so a long history holds no lock for long.
            do {
                $some = DB::table('outside_money_transactions')->where('money_account_id', $id)->limit(1000)->pluck('id')->all();
                DB::table('outside_money_transactions')->whereIn('id', $some)->delete();
            } while (count($some) === 1000);
            DB::table('outside_money_accounts')->where('id', $id)->delete();
        }
    }

    /** Did the box read this connection before? */
    public static function wasRead(string $accountId): bool
    {
        return self::ready() && DB::table('outside_money_reads')->where('account_id', $accountId)->whereNotNull('read_at')->exists();
    }

    // ── The page ─────────────────────────────────────────────────────────────────────────────

    /** A connection of this kind that the person manages, or null. */
    private function mine(User $by, string $accountId): ?object
    {
        $row = self::ready() ? $this->keys->find($accountId) : null;

        return $row !== null && PaymentProviders::kind((string) $row->provider) === PaymentProviders::READ
            && $this->owners->manages($by, (string) $row->owner_type, (string) $row->owner_id, 'spending') ? $row : null;
    }

    /**
     * Everything the page shows for one owner, or null when this person does not manage the owner. No key is in it.
     *
     * @param  ?string  $only  the id of one account, for the list of transactions
     * @return array<string, mixed>|null
     */
    public function view(User $by, string $ownerType, string $ownerId, ?string $only = null, int $show = self::SHOW): ?array
    {
        if (! $this->owners->manages($by, $ownerType, $ownerId, 'spending')) {
            return null;
        }
        $out = ['ready' => self::ready(), 'holder' => ['type' => $ownerType, 'id' => $ownerId, 'label' => $this->owners->label($ownerType, $ownerId)],
            'connections' => [], 'offers' => [], 'accounts' => [], 'left' => [], 'transactions' => [], 'only' => null, 'more' => false, 'show' => self::SHOW];
        if (! $out['ready']) {
            return $out;
        }
        $saved = collect($this->keys->forOwner($ownerType, $ownerId, PaymentProviders::READ))->keyBy('provider');
        $reads = DB::table('outside_money_reads')->whereIn('account_id', $saved->pluck('id')->all())->get()->keyBy('account_id');
        foreach (PaymentProviders::forms(PaymentProviders::READ) as $f) {
            $href = ConnectGuideDesk::paymentsHref($f['id'], $ownerType, $ownerId);
            $c = $saved->get($f['id']);
            if ($c === null) {
                if (in_array($ownerType, $f['owners'], true)) {
                    $out['offers'][] = ['id' => $f['id'], 'name' => $f['name'], 'does' => PaymentProviders::does($f['id']), 'href' => $href];
                }

                continue;
            }
            $r = $reads->get($c['id']);
            $provider = PaymentProviders::reader($f['id']);
            $out['connections'][] = [
                'id' => $c['id'], 'provider' => $f['id'], 'name' => $f['name'], 'href' => $href, 'key_set' => $c['key_set'],
                'read_at' => self::iso($r?->read_at), 'tried_at' => self::iso($r?->updated_at), 'next_at' => self::iso($r?->next_at),
                'reading' => $r?->claimed_at !== null && Carbon::parse($r->claimed_at)->gt(now()->subMinutes(self::STALE)),
                'problem' => $c['key_set'] ? self::code($r?->problem) : ($r?->problem === 'strong' ? 'strong' : 'refused'), 'note' => $r?->note,
                'ends_there' => $f['ends_there'], 'console' => $f['console'],
                'countries' => $provider instanceof ApprovedAtBank ? $provider->countries() : [],
                'approvals' => $provider instanceof ApprovedAtBank ? array_map(fn ($a) => [
                    'bank' => $a['bank'], 'country' => $a['country'], 'ends_at' => gmdate('c', $a['until']),
                    'state' => $a['until'] <= now()->getTimestamp() ? 'over' : ($a['until'] <= now()->getTimestamp() + self::SOON_DAYS * 86400 ? 'soon' : 'good'),
                ], self::approvals($c['id'])) : [],
            ];
        }
        $accounts = DB::table('outside_money_accounts')->where('owner_type', $ownerType)->where('owner_id', $ownerId)->orderBy('provider')->orderBy('place')->orderBy('name')->limit(300)->get();
        $names = fn ($a) => (string) ($a->name !== '' ? $a->name : ($a->place ?? PaymentProviders::find((string) $a->provider)?->name() ?? $a->provider));
        $out['accounts'] = $accounts->map(fn ($a) => [
            'id' => (string) $a->id, 'provider' => (string) $a->provider, 'provider_name' => PaymentProviders::find((string) $a->provider)?->name() ?? (string) $a->provider,
            'name' => $names($a), 'place' => $a->place, 'amount' => Amount::decimal((string) $a->amount, (int) $a->decimals), 'currency' => (string) $a->currency,
            'at' => self::iso($a->balance_at), 'read_at' => self::iso($a->read_at), 'connected' => $a->account_id !== null,
        ])->all();
        $out['left'] = $accounts->whereNull('account_id')->groupBy('provider')->reject(fn ($g, $p) => $saved->has($p))
            ->map(fn ($g, $p) => ['provider' => (string) $p, 'name' => PaymentProviders::find((string) $p)?->name() ?? (string) $p, 'accounts' => $g->count()])->values()->all();
        $only = $only !== null && $accounts->contains('id', $only) ? $only : null;
        $show = max(1, min(self::SHOW_MOST, $show));
        $rows = $accounts->isEmpty() ? collect() : DB::table('outside_money_transactions')->whereIn('money_account_id', $only !== null ? [$only] : $accounts->pluck('id')->all())
            ->orderByDesc('at')->orderByDesc('id')->limit($show + 1)->get();
        $byId = $accounts->keyBy('id');
        $out['transactions'] = $rows->take($show)->map(fn ($t) => [
            'id' => (string) $t->id, 'account' => $names($byId[$t->money_account_id]), 'amount' => Amount::decimal((string) $t->amount, (int) $t->decimals), 'currency' => (string) $t->currency,
            'at' => self::iso($t->at), 'text' => implode('. ', array_filter([CodeWords::of($t->kind, true), (string) $t->text], fn ($s) => $s !== '')), 'pending' => (bool) $t->pending,
        ])->values()->all();

        return ['only' => $only, 'more' => $rows->count() > $show && $show < self::SHOW_MOST, 'show' => $show] + $out;
    }

    private static function iso(mixed $at): ?string
    {
        return $at === null ? null : Carbon::parse((string) $at)->utc()->toIso8601String();
    }
}
