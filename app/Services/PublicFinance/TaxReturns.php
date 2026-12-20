<?php

namespace App\Services\PublicFinance;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\User;
use App\Services\Economy\AccountService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane public-finance (W-0703): tax returns against an enacted levy (F-IND-018).
 *
 * A resident files for themself. The agent of an organization files for the organization. The
 * amount is computed here from the declared base and the enacted rate, or is the levy's fixed
 * amount. Payment moves money from the filer's account to the jurisdiction's treasury through
 * AccountService and the one ledger.
 *
 * One return per account, levy and period. A second filing for the same period is refused unless
 * it is marked as an amendment. An amendment recomputes the amount: the filer pays the difference,
 * or the treasury refunds it.
 *
 * PRIVACY. A return is private to the filer and the treasury officers. The declared base reaches
 * the handler sealed (encrypted with this node's key), so the audit chain never holds it in clear,
 * not even on a refused filing. What the handler records names the return and its status only.
 *
 * A return is never a condition of voting or candidacy. Nothing in the election or residency
 * code reads this table, and this class gates nothing outside public finance.
 */
class TaxReturns
{
    public const FORM = 'F-IND-018';

    private const CITATION = 'Art. II §9 · as implemented';

    public function __construct(
        private readonly AccountService $accounts,
        private readonly TreasuryOffice $office,
        private readonly PublicFinanceEvents $events,
    ) {}

    /** Seal a declared base for the form payload. The controller calls this; the handler opens it. */
    public static function seal(string $declared): string
    {
        return Crypt::encryptString($declared);
    }

    /**
     * File a return (or an amendment) and pay what is owed when the account holds it.
     *
     * @return array<string, mixed>  what the audit chain records: no amounts
     */
    public function file(User $actor, array $p): array
    {
        $levy = $this->levy((string) ($p['levy_id'] ?? ''));
        // The place the return was filed at must be the place that enacted the levy, so the audit
        // row and the return name the same jurisdiction.
        $place = trim((string) ($p['jurisdiction_id'] ?? ''));
        if ($place !== '' && $place !== (string) $levy->jurisdiction_id) {
            throw new ConstitutionalViolation(__('This levy belongs to another place.'), self::CITATION);
        }
        $period = $this->period((string) ($p['period'] ?? ''), $levy);
        [$ownerType, $ownerId, $filerKind] = $this->filer($actor, $p, $levy);
        $declared = $this->declared($p);
        $assessed = self::compute($declared, (string) $levy->rate, $levy->amount !== null ? (string) $levy->amount : null);

        $account = $this->accounts->open($ownerType, $ownerId, (string) $levy->currency_id, $ownerType === 'users' ? 'user' : 'organization');
        // One filer at a time: the account row lock serializes two filings for the same period.
        DB::table('economic_accounts')->where('id', $account->id)->lockForUpdate()->first();

        $existing = DB::table('tax_filings')
            ->where('account_id', (string) $account->id)
            ->where('levy_id', (string) $levy->id)
            ->where('period', $period)
            ->first();

        $amend = filter_var($p['amend'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($existing !== null && ! $amend) {
            throw new ConstitutionalViolation(
                __('A return for this period is already filed. File an amended return to change it.'),
                self::CITATION
            );
        }
        if ($existing === null && $amend) {
            throw new ConstitutionalViolation(__('There is no return for this period to amend.'), self::CITATION);
        }

        if ($existing === null) {
            $filingId = (string) Str::uuid();
            DB::table('tax_filings')->insert([
                'id'              => $filingId,
                'account_id'      => (string) $account->id,
                'levy_id'         => (string) $levy->id,
                'jurisdiction_id' => (string) $levy->jurisdiction_id,
                'period'          => $period,
                'declared'        => $declared,
                'assessed'        => $assessed,
                'paid'            => 0,
                'status'          => 'assessed',
                'filer_kind'      => $filerKind,
                'amendments'      => 0,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        } else {
            $filingId = (string) $existing->id;
            DB::table('tax_filings')->where('id', $filingId)->update([
                'declared'   => $declared,
                'assessed'   => $assessed,
                'amendments' => (int) ($existing->amendments ?? 0) + 1,
                'updated_at' => now(),
            ]);
        }

        $settled = $this->settle($filingId, $levy, filter_var($p['pay'] ?? true, FILTER_VALIDATE_BOOLEAN));

        // Lane milestones (W-0706): a person who files their own return earns the private economy
        // achievement at once. It keeps the fact of the filing only, never the base or the amount.
        // A savepoint keeps an award failure from undoing the return.
        if ($ownerType === 'users') {
            try {
                DB::transaction(fn () => app(\App\Services\Milestones\EconomyAchievements::class)->awardOne('ACH-ECO-001', (string) $ownerId));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return [
            'action'            => $existing === null ? 'return_filed' : 'return_amended',
            'filing_id'         => $filingId,
            'levy_id'           => (string) $levy->id,
            'period'            => $period,
            'status'            => $settled['status'],
            'finance_event_ids' => $settled['events'],
        ];
    }

    /**
     * Pay what a return still owes, or take a refund the treasury now holds. Only the filer.
     *
     * @return array<string, mixed>
     */
    public function settleFor(User $actor, string $filingId): array
    {
        $filing = DB::table('tax_filings')->where('id', $filingId)->first();
        if ($filing === null || $filing->levy_id === null) {
            throw new ConstitutionalViolation(__('Unknown return.'), self::CITATION);
        }
        if (! $this->owns($actor, (string) $filing->account_id)) {
            throw new ConstitutionalViolation(__('Only the person or organization who filed a return pays it.'), self::CITATION);
        }

        $levy = $this->levy((string) $filing->levy_id, false);
        DB::table('economic_accounts')->where('id', $filing->account_id)->lockForUpdate()->first();
        $settled = $this->settle($filingId, $levy, true);

        return [
            'action'            => 'return_settled',
            'filing_id'         => $filingId,
            'levy_id'           => (string) $levy->id,
            'period'            => (string) $filing->period,
            'status'            => $settled['status'],
            'finance_event_ids' => $settled['events'],
        ];
    }

    /** Does this person own the account, or act as agent of the organization that owns it? */
    public function owns(?User $user, string $accountId): bool
    {
        if ($user === null) {
            return false;
        }
        $binding = DB::table('economic_account_bindings')->where('account_id', $accountId)->first(['owner_type', 'owner_id']);
        if ($binding === null) {
            return false;
        }
        if ($binding->owner_type === 'users') {
            return (string) $binding->owner_id === (string) $user->getKey();
        }
        if ($binding->owner_type === 'organizations') {
            return (string) DB::table('organizations')->where('id', $binding->owner_id)->value('agent_user_id') === (string) $user->getKey();
        }

        return false;
    }

    /** The amount for a declared base under a levy. Pure. */
    public static function compute(string $declared, ?string $rate, ?string $fixedAmount): string
    {
        if ($fixedAmount !== null && $fixedAmount !== '') {
            return bcadd($fixedAmount, '0', 6);
        }

        return bcmul(bcadd($declared, '0', 6), bcadd((string) ($rate ?? '0'), '0', 6), 6);
    }

    // ── Internals ────────────────────────────────────────────────────────

    /** @return array{status:string, events:list<string>} */
    private function settle(string $filingId, object $levy, bool $pay): array
    {
        $filing = DB::table('tax_filings')->where('id', $filingId)->first();
        $assessed = bcadd((string) $filing->assessed, '0', 6);
        $paid = bcadd((string) ($filing->paid ?? '0'), '0', 6);
        $diff = bcsub($assessed, $paid, 6);
        $treasury = $this->office->treasuryAccountId((string) $levy->jurisdiction_id, (string) $levy->currency_id);
        $events = [];
        $entryGroup = null;

        if ($pay && bccomp($diff, '0', 6) === 1
            && bccomp($this->accounts->balance((string) $filing->account_id), $diff, 6) >= 0) {
            $entryGroup = $this->accounts->debitToTreasury((string) $filing->account_id, $treasury, (string) $levy->currency_id, $diff, 'levy', 'tax_filings', $filingId);
            $paid = bcadd($paid, $diff, 6);
            $events[] = $this->events->record((string) $levy->jurisdiction_id, (string) $levy->currency_id, 'levy_payment',
                'revenue_streams', (string) $levy->revenue_stream_id, 'tax_filings', $filingId, $diff, $entryGroup, self::FORM, true);
        } elseif (bccomp($diff, '0', 6) === -1) {
            $refund = bcmul($diff, '-1', 6);
            if (bccomp($this->office->lockedBalance($treasury), $refund, 6) >= 0) {
                $entryGroup = $this->accounts->creditFromTreasury($treasury, (string) $filing->account_id, (string) $levy->currency_id, $refund, 'levy_refund');
                $paid = bcsub($paid, $refund, 6);
                $events[] = $this->events->record((string) $levy->jurisdiction_id, (string) $levy->currency_id, 'levy_refund',
                    'revenue_streams', (string) $levy->revenue_stream_id, 'tax_filings', $filingId, $refund, $entryGroup, self::FORM, true);
            }
        }

        $status = bccomp($paid, $assessed, 6) === 0 ? 'settled' : 'assessed';
        $update = ['paid' => $paid, 'status' => $status, 'updated_at' => now()];
        if ($entryGroup !== null) {
            $update['entry_group'] = $entryGroup;
        }
        DB::table('tax_filings')->where('id', $filingId)->update($update);

        return ['status' => $status, 'events' => $events];
    }

    /** The levy with its stream. Only a levy of an active stream, enacted by an act, takes returns. */
    private function levy(string $levyId, bool $mustBeActive = true): object
    {
        $levy = $levyId === '' ? null : DB::table('levies as l')
            ->join('revenue_streams as r', 'r.id', '=', 'l.revenue_stream_id')
            ->where('l.id', $levyId)
            ->whereNull('r.deleted_at')
            ->first(['l.id', 'l.revenue_stream_id', 'l.base', 'l.rate', 'l.amount', 'l.payer_kind', 'l.period_kind', 'l.starts_on',
                'l.enacting_act_id', 'r.jurisdiction_id', 'r.currency_id', 'r.status as stream_status']);

        if ($levy === null) {
            throw new ConstitutionalViolation(__('Unknown levy.'), self::CITATION);
        }
        if ($mustBeActive && ($levy->stream_status !== 'active' || $levy->enacting_act_id === null)) {
            throw new ConstitutionalViolation(__('A return is filed only against a levy an enacted act put in force.'), self::CITATION);
        }

        return $levy;
    }

    /** The period text for the levy's period kind, never before the levy starts. */
    private function period(string $period, object $levy): string
    {
        $kind = (string) ($levy->period_kind ?? 'year');
        $start = self::periodStart($period, $kind);

        if ($start === null) {
            throw new ConstitutionalViolation(match ($kind) {
                'quarter' => __('A quarter is written like 2027-Q1.'),
                'month'   => __('A month is written like 2027-03.'),
                default   => __('A year is written like 2027.'),
            }, self::CITATION);
        }

        if ($levy->starts_on !== null) {
            $levyStart = CarbonImmutable::parse((string) $levy->starts_on, 'UTC');
            $first = match ($kind) {
                'quarter' => $levyStart->startOfQuarter(),
                'month'   => $levyStart->startOfMonth(),
                default   => $levyStart->startOfYear(),
            };
            if ($start->lt($first)) {
                throw new ConstitutionalViolation(__('This period is before the levy starts.'), self::CITATION);
            }
        }

        return $period;
    }

    /** The first day of a period written as 2027, 2027-Q1 or 2027-03, or null when it does not match the kind. */
    public static function periodStart(string $period, string $kind): ?CarbonImmutable
    {
        return match ($kind) {
            'quarter' => preg_match('/^(\d{4})-Q([1-4])$/', $period, $m)
                ? CarbonImmutable::create((int) $m[1], ((int) $m[2] - 1) * 3 + 1, 1, 0, 0, 0, 'UTC') : null,
            'month' => preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $m)
                ? CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC') : null,
            default => preg_match('/^(\d{4})$/', $period, $m)
                ? CarbonImmutable::create((int) $m[1], 1, 1, 0, 0, 0, 'UTC') : null,
        };
    }

    /** @return array{0:string, 1:string, 2:string} owner type, owner id, filer kind */
    private function filer(User $actor, array $p, object $levy): array
    {
        $orgId = trim((string) ($p['organization_id'] ?? ''));
        $payer = $levy->payer_kind ?? null;

        if ($orgId === '') {
            if ($payer === 'organizations') {
                throw new ConstitutionalViolation(__('This levy is owed by organizations. The agent of the organization files it.'), self::CITATION);
            }

            return ['users', (string) $actor->getKey(), 'person'];
        }

        if ($payer === 'residents') {
            throw new ConstitutionalViolation(__('This levy is owed by residents. Each resident files for themself.'), self::CITATION);
        }

        $org = DB::table('organizations')->where('id', $orgId)->whereNull('deleted_at')->first(['id', 'agent_user_id', 'jurisdiction_id']);
        if ($org === null || (string) $org->agent_user_id !== (string) $actor->getKey()) {
            throw new ConstitutionalViolation(__('Only the agent of an organization files its return.'), self::CITATION);
        }
        if (! TreasuryOffice::inSubtree((string) $org->jurisdiction_id, (string) $levy->jurisdiction_id)) {
            throw new ConstitutionalViolation(__('This organization is not registered in this place.'), self::CITATION);
        }

        return ['organizations', (string) $org->id, 'organization'];
    }

    private function declared(array $p): string
    {
        $raw = $p['declared'] ?? '0';
        if (isset($p['declared_sealed']) && $p['declared_sealed'] !== '') {
            try {
                $raw = Crypt::decryptString((string) $p['declared_sealed']);
            } catch (DecryptException) {
                throw new ConstitutionalViolation(__('The declared amount could not be read. Send the return again.'), self::CITATION);
            }
        }

        return TreasuryOffice::money($raw === '' ? '0' : $raw, true);
    }
}
