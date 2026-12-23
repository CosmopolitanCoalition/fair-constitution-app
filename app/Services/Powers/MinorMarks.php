<?php

namespace App\Services\Powers;

use App\Services\Household\HouseholdKit;
use App\Services\Household\Households;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0716: the minor mark of a household member follows the age of majority.
 *
 * A member with a birth date is a minor while today is before the birthday on which they reach
 * the age of majority of the place they live in (AgeOfMajority::forUser). The mark then follows
 * the household child rules that already exist: a minor adult becomes a child, a child who comes
 * of age becomes an adult, a guest keeps the guest role with the mark. A head is never changed
 * by this rule. A member with no birth date keeps the mark the head set by hand.
 *
 * Only household rows are read and written. Voting and candidacy never read the mark.
 */
class MinorMarks
{
    private ?bool $ready = null;

    public function __construct(private readonly AgeOfMajority $ages) {}

    /** True when the membership table has both the birth date and the minor flag. */
    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable('household_members')
            && Schema::hasColumn('household_members', 'birth_date')
            && Schema::hasColumn('household_members', 'is_minor');
    }

    /** Is a person with this birth date a minor today, under this age of majority? */
    public static function isMinor(string $birthDate, int $ageOfMajority, ?CarbonImmutable $today = null): bool
    {
        $today ??= CarbonImmutable::now('UTC');
        $comesOfAge = CarbonImmutable::parse($birthDate, 'UTC')->startOfDay()->addYears($ageOfMajority);

        return $today->startOfDay()->lessThan($comesOfAge);
    }

    /**
     * Set or clear a member's birth date, then apply the mark. Returns a problem in plain words,
     * or null. The head sets any member's date. A member who is not marked a minor sets their own.
     */
    public function setBirthDate(string $byId, string $householdId, string $userId, ?string $birthDate): ?string
    {
        if (! $this->ready()) {
            return __('Birth dates are not set up on this box yet.');
        }
        $households = app(Households::class);
        $by = $households->membership($byId, $householdId);
        $target = $households->membership($userId, $householdId);
        if ($target === null) {
            return __('That person is not an active member.');
        }
        if ($byId !== $userId && $by?->role !== 'head') {
            return __('Only the head of the household sets the birth date of another member.');
        }
        // A member marked a minor cannot end the mark by entering an earlier date. The head sets it.
        if ($byId === $userId && $target->role !== 'head' && (! empty($target->is_minor) || $target->role === 'child')) {
            return __('The head of the household sets the birth date of a minor.');
        }
        if ($birthDate !== null) {
            $valid = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $birthDate, $parts) === 1
                && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
            if (! $valid || CarbonImmutable::parse($birthDate, 'UTC')->isFuture()) {
                return __('Give a birth date in the past, as year, month and day.');
            }
            if ($target->role === 'head' && self::isMinor($birthDate, $this->ages->forUser($userId))) {
                return __('A minor cannot be the head of a household. Make another member the head first.');
            }
        }
        DB::table('household_members')->where('id', $target->id)->update(['birth_date' => $birthDate, 'updated_at' => now()]);
        $this->apply((string) $target->id);

        return null;
    }

    /**
     * Apply the mark to one membership row from its birth date. Returns true when the row changed.
     */
    public function apply(string $memberRowId): bool
    {
        if (! $this->ready()) {
            return false;
        }
        $row = DB::table('household_members')->where('id', $memberRowId)->first();
        if ($row === null || $row->birth_date === null || $row->role === 'head') {
            return false;
        }

        $minor = self::isMinor(substr((string) $row->birth_date, 0, 10), $this->ages->forUser((string) $row->user_id));
        // The household child rules: the child role always means a minor, and a minor adult is a child.
        $role = match (true) {
            $minor && $row->role === 'adult' => 'child',
            ! $minor && $row->role === 'child' => 'adult',
            default => (string) $row->role,
        };
        if ($role === $row->role && (bool) $row->is_minor === $minor) {
            return false;
        }

        DB::table('household_members')->where('id', $row->id)->update(['role' => $role, 'is_minor' => $minor, 'updated_at' => now()]);
        if ($role !== $row->role) {
            // A child cannot be named to take over as head, and the grants of the preset follow the role.
            if ($role === 'child' && Schema::hasColumn('households', 'successor_user_id')) {
                DB::table('households')->where('id', $row->household_id)->where('successor_user_id', $row->user_id)->update(['successor_user_id' => null]);
            }
            app(HouseholdKit::class)->syncGrants((string) $row->household_id, false);
        }

        return true;
    }

    /**
     * Apply the mark to every member with a birth date. Bounded: chunks of 200 by id over the
     * household rows that carry a birth date. Returns how many rows changed.
     */
    public function refreshAll(?callable $progress = null): int
    {
        if (! $this->ready()) {
            return 0;
        }
        $changed = 0;
        $seen = 0;
        DB::table('household_members')->whereNotNull('birth_date')->whereIn('status', ['active', 'invited'])
            ->select(['id'])->chunkById(200, function ($rows) use (&$changed, &$seen, $progress) {
                foreach ($rows as $row) {
                    $changed += $this->apply((string) $row->id) ? 1 : 0;
                }
                $seen += count($rows);
                if ($progress !== null) {
                    $progress($seen, $changed);
                }
            });

        return $changed;
    }
}
