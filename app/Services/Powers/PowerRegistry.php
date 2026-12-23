<?php

namespace App\Services\Powers;

use App\Domain\Engine\ConstitutionalViolation;
use Illuminate\Support\Facades\DB;

/**
 * W-0715: the joint and reserved powers, and which jurisdictions may use each one.
 *
 * The list is data in config/constitution/powers.php. A power names a class of jurisdiction:
 * every place, an encompassing place, or the most encompassing place. The class is read from
 * the tree, never from a country code.
 *
 * "Encompassing" follows the existing code. The disintermediation process calls the parent of
 * an intermediary "the encompassing jurisdiction": a place that contains other places. So an
 * encompassing jurisdiction here is a place with at least one direct child place that is not
 * deleted. "Most encompassing" follows CurrencyService::assertRoot: the place with no parent.
 * Both reads are one indexed lookup on jurisdictions (by id, and by parent_id with EXISTS).
 */
class PowerRegistry
{
    public const EVERY = 'every';

    public const ENCOMPASSING = 'encompassing';

    public const MOST_ENCOMPASSING = 'most_encompassing';

    /** @var array<string, array{has_constituents: bool, is_root: bool}> */
    private array $memo = [];

    /** @return array<string, array<string, mixed>> every power, by key, in the order of the file */
    public function all(): array
    {
        return \App\Support\Words::of((array) config('constitution.powers', []), ['label', 'name', 'title', 'description']);
    }

    /** @return array<string, mixed>|null */
    public function power(string $key): ?array
    {
        $power = $this->all()[$key] ?? null;

        return is_array($power) ? $power : null;
    }

    /**
     * The two features the classes read. Null when the place does not exist.
     *
     * @return array{has_constituents: bool, is_root: bool}|null
     */
    public function features(string $jurisdictionId): ?array
    {
        if (isset($this->memo[$jurisdictionId])) {
            return $this->memo[$jurisdictionId];
        }

        $row = DB::table('jurisdictions')->where('id', $jurisdictionId)->whereNull('deleted_at')->first(['id', 'parent_id']);
        if ($row === null) {
            return null;
        }

        return $this->memo[$jurisdictionId] = [
            'has_constituents' => DB::table('jurisdictions')->where('parent_id', $jurisdictionId)->whereNull('deleted_at')->exists(),
            'is_root' => $row->parent_id === null,
        ];
    }

    /**
     * May this place use the power, and why. The reason is a short code the page turns into words.
     *
     * @return array{may_use: bool, reason: string}
     */
    public function check(string $powerKey, string $jurisdictionId): array
    {
        $power = $this->power($powerKey);
        $features = $this->features($jurisdictionId);
        if ($power === null || $features === null) {
            return ['may_use' => false, 'reason' => 'unknown'];
        }

        return match ((string) $power['levels']) {
            self::EVERY => ['may_use' => true, 'reason' => 'every_place'],
            self::ENCOMPASSING => $features['has_constituents']
                ? ['may_use' => true, 'reason' => 'has_constituents']
                : ['may_use' => false, 'reason' => 'no_constituents'],
            self::MOST_ENCOMPASSING => $features['is_root']
                ? ['may_use' => true, 'reason' => 'is_top']
                : ['may_use' => false, 'reason' => 'has_parent'],
            default => ['may_use' => false, 'reason' => 'unknown'],
        };
    }

    /** Refuse an act of a power this place may not use. The refusal names the article. */
    public function assertMayUse(string $powerKey, string $jurisdictionId, string $formId): void
    {
        $check = $this->check($powerKey, $jurisdictionId);
        if ($check['may_use']) {
            return;
        }

        $power = $this->power($powerKey);
        $name = (string) ($power['name'] ?? $powerKey);
        $message = match ($check['reason']) {
            'no_constituents' => __(':power belongs to encompassing jurisdictions. This place contains no other places, so it may not use it.', ['power' => $name]),
            'has_parent' => __(':power belongs to the most encompassing jurisdiction. This place has a parent, so it may not use it.', ['power' => $name]),
            default => __('This place may not use :power.', ['power' => $name]),
        };

        throw new ConstitutionalViolation($message, ((string) ($power['citation'] ?? 'Art. V §5')).' ('.$formId.')');
    }

    /**
     * Every power with the answer for one place, for the powers page.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(string $jurisdictionId): array
    {
        $out = [];
        foreach ($this->all() as $key => $power) {
            $check = $this->check((string) $key, $jurisdictionId);
            $out[] = [
                'key' => (string) $key,
                'name' => (string) $power['name'],
                'description' => (string) $power['description'],
                'kind' => (string) $power['kind'],
                'levels' => (string) $power['levels'],
                'citation' => (string) $power['citation'],
                'form' => $power['form'] ?? null,
                'may_use' => $check['may_use'],
                'reason' => $check['reason'],
            ];
        }

        return $out;
    }
}
