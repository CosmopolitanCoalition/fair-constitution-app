<?php

namespace App\Services\PublicFinance;

use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Executive;
use App\Models\ExecutiveMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane public-finance (W-0703): who holds the treasury office of a place, and where its money sits.
 *
 * A treasury officer is a seated principal member of the executive of the jurisdiction. The
 * executive administers what the legislature appropriated and borrowed, so the same people
 * draw and repay borrowings, award grants and read the tax returns of the place.
 *
 * The treasury is the jurisdiction's treasury account in one currency. The ledger keeps its
 * balance. This class only finds or opens the account row; it never writes a balance.
 */
class TreasuryOffice
{
    public const CITATION = 'Art. II §9 · as implemented';

    /** The serving executive of a jurisdiction, or null when none stands. */
    public function executiveFor(string $jurisdictionId): ?Executive
    {
        return Executive::query()
            ->where('jurisdiction_id', $jurisdictionId)
            ->whereNull('deleted_at')
            ->whereNotIn('status', [Executive::STATUS_DISSOLVED, Executive::STATUS_REVERTED])
            ->orderBy('created_at')
            ->first();
    }

    /** The person's seated principal seat on this executive, or null. */
    public function seatOn(?User $user, string $executiveId): ?ExecutiveMember
    {
        if ($user === null) {
            return null;
        }

        return ExecutiveMember::query()
            ->where('executive_id', $executiveId)
            ->where('user_id', (string) $user->getKey())
            ->where('status', ExecutiveMember::STATUS_SEATED)
            ->where('role', ExecutiveMember::ROLE_PRINCIPAL)
            ->first();
    }

    /** The person's treasury office in this jurisdiction, or null. */
    public function officer(?User $user, string $jurisdictionId): ?ExecutiveMember
    {
        $executive = $this->executiveFor($jurisdictionId);

        return $executive === null ? null : $this->seatOn($user, (string) $executive->id);
    }

    public function assertOfficer(?User $user, string $jurisdictionId, string $formId): ExecutiveMember
    {
        $seat = $this->officer($user, $jurisdictionId);

        if ($seat === null) {
            throw new ConstitutionalViolation(
                __(':form is filed by a seated member of the executive of this place.', ['form' => $formId]),
                self::CITATION
            );
        }

        return $seat;
    }

    /** The jurisdiction's treasury account in this currency. Opened with a zero balance when absent. */
    public function treasuryAccountId(string $jurisdictionId, string $currencyId): string
    {
        $find = fn () => DB::table('treasury_accounts')
            ->where('owner_type', 'jurisdictions')
            ->where('owner_id', $jurisdictionId)
            ->where('currency_id', $currencyId)
            ->whereNull('deleted_at')
            ->value('id');

        $id = $find();

        if ($id === null) {
            DB::table('treasury_accounts')->insertOrIgnore([
                'id'          => (string) Str::uuid(),
                'owner_type'  => 'jurisdictions',
                'owner_id'    => $jurisdictionId,
                'currency_id' => $currencyId,
                'balance'     => 0,
                'public'      => true,
                'label'       => __('Treasury'),
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
            $id = $find();
        }

        return (string) $id;
    }

    /** The treasury balance as the ledger left it, read under a row lock. */
    public function lockedBalance(string $treasuryAccountId): string
    {
        $balance = DB::table('treasury_accounts')->where('id', $treasuryAccountId)->lockForUpdate()->value('balance');

        return bcadd((string) ($balance ?? '0'), '0', 6);
    }

    /** The root jurisdiction's currency: issuance belongs to the most encompassing place (Art. V §5). */
    public function rootCurrencyId(): ?string
    {
        $rootId = DB::table('jurisdictions')->whereNull('parent_id')->whereNull('deleted_at')->value('id');

        if ($rootId === null) {
            return null;
        }

        $id = DB::table('currencies')->where('jurisdiction_id', $rootId)->whereNull('deleted_at')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * A decimal with six places. A value that is not a plain decimal is refused. Zero is
     * refused unless $allowZero is set; a negative value is always refused.
     */
    public static function money(mixed $value, bool $allowZero = false): string
    {
        $text = trim((string) $value);

        if (! preg_match('/^\d{1,18}(\.\d{1,6})?$/', $text)) {
            throw new ConstitutionalViolation(__('An amount is a plain number, for example 120.50.'), self::CITATION);
        }

        $amount = bcadd($text, '0', 6);

        if (! $allowZero && bccomp($amount, '0', 6) !== 1) {
            throw new ConstitutionalViolation(__('An amount is more than zero.'), self::CITATION);
        }

        return $amount;
    }

    /** Is $candidate inside (or equal to) $root's subtree? A bounded walk up parent_id. */
    public static function inSubtree(string $candidate, string $root): bool
    {
        $current = $candidate;

        for ($depth = 0; $depth < 16; $depth++) {
            if ($current === $root) {
                return true;
            }
            $parent = DB::table('jurisdictions')->where('id', $current)->value('parent_id');
            if ($parent === null) {
                return false;
            }
            $current = (string) $parent;
        }

        return false;
    }
}
