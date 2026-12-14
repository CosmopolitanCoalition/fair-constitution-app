<?php

namespace App\Services\Powers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Services\SettingsResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0716: the age of consent and majority (Art. V §5), an amendable setting.
 *
 * The value lives in the nullable column constitutional_settings.age_of_majority and is read
 * through the generic settings walk (SettingsResolver): the place's own row, then the nearest
 * ancestor that sets it, then the default of 18. Only an encompassing jurisdiction sets it, by
 * the act F-LEG-047, so a leaf place always inherits it.
 *
 * The bounds 16 to 21 are this lane's own setting bound. The validator's bounds list holds no
 * bound for this key, so the act checks it here. The operator may change the bound.
 *
 * Voting and standing for office never read this value (Art. I, Art. V §5).
 */
class AgeOfMajority
{
    public const KEY = 'age_of_majority';

    public const DEFAULT = 18;

    public const MIN = 16;

    public const MAX = 21;

    public const CITATION = 'Art. V §5 · bound as implemented';

    private ?bool $column = null;

    /** @var array<string, int> user id => age, for one request */
    private array $byUser = [];

    public function __construct(private readonly SettingsResolver $settings) {}

    /** True when the settings table carries the column. Older fixtures do not. */
    public function stored(): bool
    {
        return $this->column ??= Schema::hasTable('constitutional_settings') && Schema::hasColumn('constitutional_settings', self::KEY);
    }

    /** The age that applies in a place: its own value, the nearest ancestor's, or the default. */
    public function forJurisdiction(string $jurisdictionId): int
    {
        if (! $this->stored()) {
            return self::DEFAULT;
        }

        return $this->settings->resolveInt($jurisdictionId, self::KEY, self::DEFAULT);
    }

    /** The place a person lives in: the deepest active residency. Null when the person has none. */
    public function residenceOf(string $userId): ?string
    {
        if (! Schema::hasTable('residency_confirmations')) {
            return null;
        }
        $id = DB::table('residency_confirmations')->where('user_id', $userId)->where('is_active', true)
            ->orderByRaw('CASE WHEN depth IS NULL THEN 1 ELSE 0 END')->orderBy('depth')->value('jurisdiction_id');

        return $id !== null ? (string) $id : null;
    }

    /** The age that applies to a person, read from the chain of the place they live in. */
    public function forUser(string $userId): int
    {
        if (isset($this->byUser[$userId])) {
            return $this->byUser[$userId];
        }
        $place = $this->residenceOf($userId);

        return $this->byUser[$userId] = $place !== null ? $this->forJurisdiction($place) : self::DEFAULT;
    }

    /** Refuse a value outside the bound. */
    public static function assertInBounds(mixed $value): int
    {
        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new ConstitutionalViolation(__('The age of majority is a whole number of years.'), self::CITATION);
        }
        $years = (int) $value;
        if ($years < self::MIN || $years > self::MAX) {
            throw new ConstitutionalViolation(
                __('The age of majority must be from :min to :max years. :value is outside that range.', ['min' => self::MIN, 'max' => self::MAX, 'value' => $years]),
                self::CITATION
            );
        }

        return $years;
    }

    /**
     * Write the value on the place's own settings row and return the value it replaced.
     * A place with no row of its own gets a copy of the nearest ancestor's row first, so the
     * other settings it inherits keep their values.
     */
    public function write(string $jurisdictionId, int $years, ?string $lawId): ?int
    {
        $row = DB::table('constitutional_settings')->where('jurisdiction_id', $jurisdictionId)->first();
        if ($row === null) {
            $this->copyNearest($jurisdictionId);
            $row = DB::table('constitutional_settings')->where('jurisdiction_id', $jurisdictionId)->first();
        }
        $old = $row->{self::KEY} ?? null;
        DB::table('constitutional_settings')->where('id', $row->id)->update([
            self::KEY => $years,
            'last_amended_by_act_id' => $lawId,
            'last_amended_at' => now(),
            'updated_at' => now(),
        ]);
        $this->settings->flush();
        $this->byUser = [];

        return $old !== null ? (int) $old : null;
    }

    /** A new settings row for the place, copied from the nearest ancestor that has one. */
    private function copyNearest(string $jurisdictionId): void
    {
        $current = $jurisdictionId;
        $source = null;
        for ($depth = 0; $depth < 32 && $source === null; $depth++) {
            $parent = DB::table('jurisdictions')->where('id', $current)->value('parent_id');
            if ($parent === null) {
                break;
            }
            $source = DB::table('constitutional_settings')->where('jurisdiction_id', $parent)->first();
            $current = (string) $parent;
        }

        $copy = $source !== null ? (array) $source : [];
        $copy['id'] = (string) Str::uuid();
        $copy['jurisdiction_id'] = $jurisdictionId;
        $copy['last_amended_by_act_id'] = null;
        $copy['last_amended_at'] = null;
        foreach (['last_amendment_route', 'last_amendment_process_id'] as $column) {
            if (array_key_exists($column, $copy)) {
                $copy[$column] = null;
            }
        }
        $copy['created_at'] = now();
        $copy['updated_at'] = now();
        DB::table('constitutional_settings')->insert($copy);
    }
}
