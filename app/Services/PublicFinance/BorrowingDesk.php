<?php

namespace App\Services\PublicFinance;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\User;
use App\Services\Economy\AccountService;
use Illuminate\Support\Facades\DB;

/**
 * Lane public-finance (W-0703): drawing and repaying a borrowing an act authorised (F-TRE-006).
 *
 *   lend    A person, or the agent of an organization, commits money to an authorised borrowing.
 *           This is the lender's own consent. One lender per borrowing.
 *   draw    A treasury officer moves committed money from the lender's account into the
 *           treasury. Never more than the lender committed, and never more than the act authorised.
 *   repay   A treasury officer pays the lender back from the treasury, up to what was drawn.
 *
 * Every movement is one balanced posting through AccountService and the one ledger.
 */
class BorrowingDesk
{
    public const FORM = 'F-TRE-006';

    private const CITATION = 'Art. II §9 · as implemented';

    public function __construct(
        private readonly AccountService $accounts,
        private readonly TreasuryOffice $office,
        private readonly PublicFinanceEvents $events,
    ) {}

    /** @return array<string, mixed> */
    public function lend(User $actor, string $borrowingId, mixed $amount, ?string $organizationId = null): array
    {
        $amount = TreasuryOffice::money($amount);
        $b = $this->borrowing($borrowingId);

        [$ownerType, $ownerId] = $this->lender($actor, $organizationId);
        $account = $this->accounts->open($ownerType, $ownerId, (string) $b->currency_id, $ownerType === 'users' ? 'user' : 'organization');

        if ($b->lender_account_id !== null && (string) $b->lender_account_id !== (string) $account->id) {
            throw new ConstitutionalViolation(__('This borrowing already has a lender.'), self::CITATION);
        }

        $committed = bcadd(bcadd((string) $b->committed, '0', 6), $amount, 6);
        if (bccomp($committed, bcadd((string) $b->principal, '0', 6), 6) === 1) {
            throw new ConstitutionalViolation(__('A lender cannot commit more than the act authorises.'), self::CITATION);
        }

        DB::table('borrowings')->where('id', $b->id)->update([
            'lender_account_id' => (string) $account->id,
            'committed'         => $committed,
            'updated_at'        => now(),
        ]);

        return ['action' => 'borrowing_committed', 'borrowing_id' => (string) $b->id, 'jurisdiction_id' => (string) $b->jurisdiction_id, 'amount' => $amount];
    }

    /** @return array<string, mixed> */
    public function draw(User $actor, string $borrowingId, mixed $amount): array
    {
        $amount = TreasuryOffice::money($amount);
        $b = $this->borrowing($borrowingId);
        $this->office->assertOfficer($actor, (string) $b->jurisdiction_id, self::FORM);

        if ($b->lender_account_id === null) {
            throw new ConstitutionalViolation(__('No lender has committed money to this borrowing yet.'), self::CITATION);
        }

        $drawn = bcadd(bcadd((string) $b->drawn, '0', 6), $amount, 6);
        if (bccomp($drawn, bcadd((string) $b->principal, '0', 6), 6) === 1) {
            throw new ConstitutionalViolation(__('A draw never goes beyond the amount the act authorised.'), self::CITATION);
        }
        if (bccomp($drawn, bcadd((string) $b->committed, '0', 6), 6) === 1) {
            throw new ConstitutionalViolation(__('A draw never goes beyond what the lender committed.'), self::CITATION);
        }

        $treasury = $this->office->treasuryAccountId((string) $b->jurisdiction_id, (string) $b->currency_id);
        try {
            $entryGroup = $this->accounts->debitToTreasury((string) $b->lender_account_id, $treasury, (string) $b->currency_id, $amount, 'borrowing', 'borrowings', (string) $b->id);
        } catch (\InvalidArgumentException) {
            throw new ConstitutionalViolation(__('The lender\'s account does not hold this amount.'), self::CITATION);
        }

        DB::table('borrowings')->where('id', $b->id)->update(['drawn' => $drawn, 'status' => 'drawn', 'updated_at' => now()]);
        $event = $this->events->record((string) $b->jurisdiction_id, (string) $b->currency_id, 'borrowing_draw',
            'borrowings', (string) $b->id, 'borrowings', (string) $b->id, $amount, $entryGroup, self::FORM);

        return ['action' => 'borrowing_drawn', 'borrowing_id' => (string) $b->id, 'jurisdiction_id' => (string) $b->jurisdiction_id,
            'amount' => $amount, 'entry_group' => $entryGroup, 'finance_event_ids' => [$event]];
    }

    /** @return array<string, mixed> */
    public function repay(User $actor, string $borrowingId, mixed $amount): array
    {
        $amount = TreasuryOffice::money($amount);
        $b = $this->borrowing($borrowingId);
        $this->office->assertOfficer($actor, (string) $b->jurisdiction_id, self::FORM);

        $outstanding = bcsub(bcadd((string) $b->drawn, '0', 6), bcadd((string) $b->repaid, '0', 6), 6);
        if (bccomp($amount, $outstanding, 6) === 1) {
            throw new ConstitutionalViolation(__('A repayment is at most what is still owed.'), self::CITATION);
        }

        $treasury = $this->office->treasuryAccountId((string) $b->jurisdiction_id, (string) $b->currency_id);
        if (bccomp($this->office->lockedBalance($treasury), $amount, 6) === -1) {
            throw new ConstitutionalViolation(__('The treasury does not hold this amount.'), self::CITATION);
        }

        $entryGroup = $this->accounts->creditFromTreasury($treasury, (string) $b->lender_account_id, (string) $b->currency_id, $amount, 'borrowing_repayment');
        $repaid = bcadd(bcadd((string) $b->repaid, '0', 6), $amount, 6);
        $status = bccomp($repaid, bcadd((string) $b->drawn, '0', 6), 6) === 0 ? 'repaid' : 'drawn';

        DB::table('borrowings')->where('id', $b->id)->update(['repaid' => $repaid, 'status' => $status, 'updated_at' => now()]);
        $event = $this->events->record((string) $b->jurisdiction_id, (string) $b->currency_id, 'borrowing_repayment',
            'borrowings', (string) $b->id, 'borrowings', (string) $b->id, $amount, $entryGroup, self::FORM);

        return ['action' => 'borrowing_repaid', 'borrowing_id' => (string) $b->id, 'jurisdiction_id' => (string) $b->jurisdiction_id,
            'amount' => $amount, 'entry_group' => $entryGroup, 'finance_event_ids' => [$event]];
    }

    /** The borrowing under a row lock. Only a borrowing an enacted act authorised moves money. */
    private function borrowing(string $id): object
    {
        $b = $id === '' ? null : DB::table('borrowings')->where('id', $id)->lockForUpdate()->first();

        if ($b === null) {
            throw new ConstitutionalViolation(__('Unknown borrowing.'), self::CITATION);
        }
        if ($b->enacting_act_id === null) {
            throw new ConstitutionalViolation(__('Only a borrowing an enacted act authorised can be used.'), self::CITATION);
        }
        if ($b->status === 'defaulted') {
            throw new ConstitutionalViolation(__('This borrowing is closed.'), self::CITATION);
        }

        return $b;
    }

    /** @return array{0:string, 1:string} */
    private function lender(User $actor, ?string $organizationId): array
    {
        $organizationId = trim((string) $organizationId);
        if ($organizationId === '') {
            return ['users', (string) $actor->getKey()];
        }

        $agent = DB::table('organizations')->where('id', $organizationId)->whereNull('deleted_at')->value('agent_user_id');
        if ($agent === null || (string) $agent !== (string) $actor->getKey()) {
            throw new ConstitutionalViolation(__('Only the agent of an organization lends its money.'), self::CITATION);
        }

        return ['organizations', $organizationId];
    }
}
