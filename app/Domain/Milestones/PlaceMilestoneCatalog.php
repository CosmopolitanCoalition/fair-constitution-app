<?php

namespace App\Domain\Milestones;

use App\Domain\Achievements\AchievementCatalog;
use InvalidArgumentException;

/**
 * Lane milestones (W-0706): the milestones a place earns, as data.
 *
 * Each entry has an id, a name, a plain description and the event that earns it.
 * Where the K-2 achievement catalog already names the milestone (ACH-JUR-*), the same id is
 * used here. The MLS-* ids are place milestones the K-2 catalog does not name.
 *
 * `source` names the institutional record that proves the event. PlaceMilestoneSweep reads
 * that record in bounded batches. None of these sources is a table of people.
 *
 * A milestone carries no person. The first-resident milestone and the resident levels are
 * read from the published resident counts (legitimacy_snapshots), and only from a count that
 * is at or above the k-anonymity floor and not suppressed. So the first resident is never
 * shown while the count could point at one person.
 *
 * A milestone grants nothing. It changes no vote, no seat and no right.
 */
final class PlaceMilestoneCatalog
{
    public const SOURCE_ELECTIONS       = 'elections';
    public const SOURCE_LEGISLATURES    = 'legislatures';
    public const SOURCE_JUDICIARIES     = 'judiciaries';
    public const SOURCE_JUDICIAL_SEATS  = 'judicial_seats';
    public const SOURCE_BUDGETS         = 'budgets';
    public const SOURCE_STIPEND_RUNS    = 'stipend_runs';
    public const SOURCE_RESIDENT_COUNTS = 'resident_counts';
    public const SOURCE_REVENUE_STREAMS = 'revenue_streams';
    public const SOURCE_AID_REQUESTS    = 'aid_requests';

    /** The order the sweep reads its sources in. */
    public const SOURCES = [
        self::SOURCE_ELECTIONS,
        self::SOURCE_LEGISLATURES,
        self::SOURCE_JUDICIARIES,
        self::SOURCE_JUDICIAL_SEATS,
        self::SOURCE_BUDGETS,
        self::SOURCE_STIPEND_RUNS,
        self::SOURCE_RESIDENT_COUNTS,
        self::SOURCE_REVENUE_STREAMS,
        self::SOURCE_AID_REQUESTS,
    ];

    /**
     * @var array<string, array{name: string, description: string, event: string, source: string, min_residents?: int}>
     */
    public const MILESTONES = [
        'ACH-JUR-001' => ['name' => 'c_personal.mls_name_first_resident', 'description' => 'c_personal.mls_desc_first_resident', 'event' => 'The published count of confirmed residents reaches the privacy floor.', 'source' => self::SOURCE_RESIDENT_COUNTS],
        'ACH-JUR-005' => ['name' => 'c_personal.mls_name_first_election', 'description' => 'c_personal.mls_desc_first_election', 'event' => 'F-ELB-004 certifies a public election of the place.', 'source' => self::SOURCE_ELECTIONS],
        'ACH-JUR-006' => ['name' => 'c_personal.mls_name_first_legislature', 'description' => 'c_personal.mls_desc_first_legislature', 'event' => 'Certification makes the legislature of the place active.', 'source' => self::SOURCE_LEGISLATURES],
        'ACH-JUR-015' => ['name' => 'c_personal.mls_name_first_judiciary', 'description' => 'c_personal.mls_desc_first_judiciary', 'event' => 'A court of the place is created.', 'source' => self::SOURCE_JUDICIARIES],
        'MLS-JUD-001' => ['name' => 'c_personal.mls_name_first_judge', 'description' => 'c_personal.mls_desc_first_judge', 'event' => 'The first judge takes a seat in a court of the place.', 'source' => self::SOURCE_JUDICIAL_SEATS],
        'ACH-JUR-023' => ['name' => 'c_personal.mls_name_first_budget', 'description' => 'c_personal.mls_desc_first_budget', 'event' => 'F-LEG-039 enacts the first budget of the place.', 'source' => self::SOURCE_BUDGETS],
        'ACH-JUR-024' => ['name' => 'c_personal.mls_name_first_stipend', 'description' => 'c_personal.mls_desc_first_stipend', 'event' => 'The civic stipend runs for the place for the first time.', 'source' => self::SOURCE_STIPEND_RUNS],
        'ACH-JUR-025' => ['name' => 'c_personal.mls_name_first_revenue', 'description' => 'c_personal.mls_desc_first_revenue', 'event' => 'An enacted revenue act sets up the first revenue stream of the place.', 'source' => self::SOURCE_REVENUE_STREAMS],
        'ACH-JUR-026' => ['name' => 'c_personal.mls_name_first_aid', 'description' => 'c_personal.mls_desc_first_aid', 'event' => 'The first public request for help in the place is marked as answered.', 'source' => self::SOURCE_AID_REQUESTS],
        'MLS-RES-100' => ['name' => 'c_personal.mls_name_res_100', 'description' => 'c_personal.mls_desc_res_100', 'event' => 'The published resident count reaches 100.', 'source' => self::SOURCE_RESIDENT_COUNTS, 'min_residents' => 100],
        'MLS-RES-1000' => ['name' => 'c_personal.mls_name_res_1000', 'description' => 'c_personal.mls_desc_res_1000', 'event' => 'The published resident count reaches 1,000.', 'source' => self::SOURCE_RESIDENT_COUNTS, 'min_residents' => 1000],
        'MLS-RES-10000' => ['name' => 'c_personal.mls_name_res_10000', 'description' => 'c_personal.mls_desc_res_10000', 'event' => 'The published resident count reaches 10,000.', 'source' => self::SOURCE_RESIDENT_COUNTS, 'min_residents' => 10000],
        'MLS-RES-100000' => ['name' => 'c_personal.mls_name_res_100000', 'description' => 'c_personal.mls_desc_res_100000', 'event' => 'The published resident count reaches 100,000.', 'source' => self::SOURCE_RESIDENT_COUNTS, 'min_residents' => 100000],
        'MLS-RES-1000000' => ['name' => 'c_personal.mls_name_res_1000000', 'description' => 'c_personal.mls_desc_res_1000000', 'event' => 'The published resident count reaches 1,000,000.', 'source' => self::SOURCE_RESIDENT_COUNTS, 'min_residents' => 1000000],
    ];

    /** Election kinds a place's "first election certified" counts. Organization boards and referendums are not. */
    public const PUBLIC_ELECTION_KINDS = ['general', 'special', 'executive', 'judicial'];

    public static function has(string $key): bool
    {
        return isset(self::MILESTONES[$key]);
    }

    /** @return array{name: string, description: string, event: string, source: string, min_residents?: int} */
    public static function get(string $key): array
    {
        if (! isset(self::MILESTONES[$key])) {
            throw new InvalidArgumentException(__('Unknown place milestone [:key].', ['key' => $key]));
        }

        return self::MILESTONES[$key];
    }

    /** @return list<string> the milestone ids one source earns. */
    public static function forSource(string $source): array
    {
        return array_keys(array_filter(self::MILESTONES, static fn (array $m): bool => $m['source'] === $source));
    }

    /**
     * The resident-count milestones a published count earns, the first-resident one included.
     * The floor is the one the reach page uses (LegitimacyService::K_ANON_FLOOR).
     *
     * @return list<string>
     */
    public static function forResidentCount(int $verified, int $floor): array
    {
        if ($verified < $floor) {
            return [];
        }
        $keys = ['ACH-JUR-001'];
        foreach (self::MILESTONES as $key => $m) {
            if (isset($m['min_residents']) && $verified >= $m['min_residents']) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** True when an ACH-* id here is a jurisdiction entry of the K-2 catalog (a drift guard). */
    public static function matchesAchievementCatalog(string $key): bool
    {
        if (! str_starts_with($key, 'ACH-')) {
            return true;
        }

        return AchievementCatalog::has($key)
            && AchievementCatalog::get($key)['scope'] === AchievementCatalog::SCOPE_JURISDICTION;
    }

    /**
     * The catalog for a page: id, name key, description key and the event, in order.
     *
     * @return list<array{id: string, name_key: string, description_key: string, event: string}>
     */
    public static function rows(): array
    {
        $rows = [];
        foreach (self::MILESTONES as $key => $m) {
            $rows[] = ['id' => $key, 'name_key' => $m['name'], 'description_key' => $m['description'], 'event' => \App\Support\Words::of($m['event'])];
        }

        return $rows;
    }
}
