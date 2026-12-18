<?php

namespace App\Services\Demo\Display;

use App\Services\ActivationService;
use App\Services\Demo\HashChainRandom;

/**
 * Made-up government data for one place, for a display-only demo (W-0828).
 *
 * Pure. No database query, no cache, no clock. The same node seed and place give the same
 * result on any box. Nothing here is written anywhere and no engine runs.
 *
 * Every text that is not a person's name or a place name is an i18n key in c_demo.json.
 *
 * Return shape:
 * [
 *  'place' => ['id' => string, 'name' => string, 'population' => ?int],
 *  'people' => ['residents' => ?int],
 *  'legislature' => [
 *      'seats' => int,
 *      'districts' => [['n' => int, 'seats' => int], ...],        // at most 40
 *      'district_count' => int,                                   // the true count
 *      'members' => [['name' => string, 'district' => int], ...], // at most 40
 *      'more' => int,                                             // seats minus listed members
 *  ],
 *  'executive' => [
 *      'head' => ['name' => string, 'role_key' => string],
 *      'ministers' => [['name' => string, 'role_key' => string, 'department_key' => string], ...], // 4 to 6
 *  ],
 *  'court' => ['judges' => [['name' => string], ...]],            // 5, 7 or 9
 *  'organizations' => [                                           // 3 to 5
 *      ['name_key' => string, 'name_params' => array<string, string>, 'type_key' => string], ...
 *  ],
 *  'activity' => [['kind_key' => string, 'params' => array, 'days_ago' => int], ...], // 6 to 8
 *  'notes' => list<string>,                                       // i18n keys
 * ]
 *
 * An organization name needs words such as "Cooperative", so it is returned as a key plus
 * params (place or family), never as assembled English text.
 *
 * Person names come from DemoNames, in the place's own languages and name order.
 */
final class DemoDisplay
{
    /** The most districts and members listed. The counts carry the rest. */
    public const LIST_CAP = 40;

    public const SEAT_MIN = 5;

    public const SEAT_MAX = 9;

    public const HEAD_ROLE_KEY = 'demo_role_head';

    /** @var list<string> */
    public const MINISTER_ROLE_KEYS = [
        'demo_role_minister_finance',
        'demo_role_minister_health',
        'demo_role_minister_education',
        'demo_role_minister_transport',
        'demo_role_minister_environment',
        'demo_role_minister_housing',
        'demo_role_minister_justice',
        'demo_role_minister_culture',
    ];

    /** Organization type key => the name pattern key and the param it takes. */
    public const ORG_TYPES = [
        'demo_org_type_cooperative' => ['demo_org_name_cooperative', 'place'],
        'demo_org_type_nonprofit' => ['demo_org_name_nonprofit', 'place'],
        'demo_org_type_business' => ['demo_org_name_business', 'family'],
        'demo_org_type_party' => ['demo_org_name_party', 'place'],
        'demo_org_type_common_good' => ['demo_org_name_common_good', 'place'],
        'demo_org_type_school' => ['demo_org_name_school', 'family'],
    ];

    /** @var list<string> */
    public const ACTIVITY_KEYS = [
        'demo_activity_bill_introduced',
        'demo_activity_vote_held',
        'demo_activity_member_seated',
        'demo_activity_order_issued',
        'demo_activity_ruling_issued',
        'demo_activity_org_registered',
        'demo_activity_meeting_held',
        'demo_activity_petition_opened',
    ];

    public const NOTE_MADE_UP = 'demo_note_made_up';

    public const NOTE_POPULATION_NOT_MEASURED = 'demo_note_population_not_measured';

    public const NOTE_CHAMBER_BELOW_BAND = 'demo_note_chamber_below_band';

    /** The most draws spent looking for a fresh name. Bounded on purpose. */
    private const NAME_ATTEMPTS = 2000;

    private function __construct() {}

    /**
     * @param  array{id: string, name: string, population?: ?int, official_languages?: list<string>}  $place
     * @return array<string, mixed>
     */
    public static function forPlace(array $place, string $nodeSeed = ''): array
    {
        $id = (string) ($place['id'] ?? '');
        $name = (string) ($place['name'] ?? '');
        $population = isset($place['population']) ? (int) $place['population'] : null;
        $languages = array_values(array_filter(
            (array) ($place['official_languages'] ?? []),
            static fn ($l) => is_string($l) && $l !== ''
        ));
        if ($languages === []) {
            $languages = ['en'];
        }

        $seed = $nodeSeed.'|'.$id;
        $rng = new HashChainRandom($seed.':display');
        // Names come from DemoNames in index order. A repeat is skipped, so no name appears
        // twice in one result. The loop is bounded.
        $index = 0;
        $used = [];
        $lastFamily = '';
        $nextName = function () use ($seed, $languages, &$index, &$used, &$lastFamily): string {
            for ($i = 0; $i < self::NAME_ATTEMPTS; $i++) {
                $person = DemoNames::make($seed, $languages, $index++);
                if (! isset($used[$person['name']])) {
                    $used[$person['name']] = true;
                    $lastFamily = $person['family'];

                    return $person['name'];
                }
            }
            // Not reached in practice: the lists hold far more names than one result uses.
            $name = '#'.$index++;
            $used[$name] = true;
            $lastFamily = $name;

            return $name;
        };

        $notes = [self::NOTE_MADE_UP];
        if ($population === null || $population <= 0) {
            $seats = self::SEAT_MIN;
            $notes[] = self::NOTE_POPULATION_NOT_MEASURED;
        } else {
            $seats = ActivationService::cubeRootSeats($population);
            if ($seats < self::SEAT_MIN) {
                $notes[] = self::NOTE_CHAMBER_BELOW_BAND;
            }
        }

        $sizes = self::districtSizes($seats);
        $districts = [];
        foreach (array_slice($sizes, 0, self::LIST_CAP) as $i => $s) {
            $districts[] = ['n' => $i + 1, 'seats' => $s];
        }

        // Members in district order, up to the cap.
        $members = [];
        foreach ($sizes as $i => $s) {
            for ($k = 0; $k < $s && count($members) < self::LIST_CAP; $k++) {
                $members[] = ['name' => $nextName(), 'district' => $i + 1];
            }
            if (count($members) >= self::LIST_CAP) {
                break;
            }
        }

        $head = ['name' => $nextName(), 'role_key' => self::HEAD_ROLE_KEY];
        $ministerKeys = self::pick(self::MINISTER_ROLE_KEYS, $rng->between(4, 6), $rng);
        $ministers = array_map(fn (string $k) => [
            'name' => $nextName(),
            'role_key' => $k,
            'department_key' => self::departmentKey($k),
        ], $ministerKeys);

        $judgeCount = [5, 7, 9][$rng->between(0, 2)];
        $judges = [];
        for ($i = 0; $i < $judgeCount; $i++) {
            $judges[] = ['name' => $nextName()];
        }

        $organizations = [];
        foreach (self::pick(array_keys(self::ORG_TYPES), $rng->between(3, 5), $rng) as $typeKey) {
            [$nameKey, $param] = self::ORG_TYPES[$typeKey];
            if ($param === 'place') {
                $value = $name;
            } else {
                $nextName();
                $value = $lastFamily;
            }
            $organizations[] = ['name_key' => $nameKey, 'name_params' => [$param => $value], 'type_key' => $typeKey];
        }

        $activity = [];
        $daysAgo = 0;
        $kinds = self::pick(self::ACTIVITY_KEYS, $rng->between(6, 8), $rng);
        foreach ($kinds as $i => $kind) {
            if ($i > 0) {
                $daysAgo += $rng->between(1, 5);
            }
            $activity[] = [
                'kind_key' => $kind,
                'params' => self::activityParams($kind, $seats, count($sizes), $members, $ministers, $judges, $population, $rng),
                'days_ago' => $daysAgo,
            ];
        }

        return [
            'place' => ['id' => $id, 'name' => $name, 'population' => $population],
            'people' => ['residents' => ($population !== null && $population > 0) ? $population : null],
            'legislature' => [
                'seats' => $seats,
                'districts' => $districts,
                'district_count' => count($sizes),
                'members' => $members,
                'more' => $seats - count($members),
            ],
            'executive' => ['head' => $head, 'ministers' => $ministers],
            'court' => ['judges' => $judges],
            'organizations' => $organizations,
            'activity' => $activity,
            'notes' => $notes,
        ];
    }

    /**
     * Split a chamber into districts by arithmetic only. Seats spread as evenly as possible.
     * From 5 seats up every district holds 5 to 9 seats and the sum is exact. The start is
     * n = ceil(seats / 9). When that n cannot hold the band, the next n that can is used.
     * Below 5 seats the band cannot be met, so the chamber is one district of all its seats.
     *
     * @return list<int>
     */
    public static function districtSizes(int $seats): array
    {
        if ($seats <= 0) {
            return [];
        }
        if ($seats <= self::SEAT_MAX) {
            return [$seats];
        }
        $n = (int) ceil($seats / self::SEAT_MAX);
        $limit = intdiv($seats, self::SEAT_MIN);
        while ($n <= $limit && ! self::fits($seats, $n)) {
            $n++;
        }
        if (! self::fits($seats, $n)) {
            // Not reached for any seats value from 5 up. Kept so the method never loops.
            $n = (int) ceil($seats / self::SEAT_MAX);
        }
        $base = intdiv($seats, $n);
        $extra = $seats % $n;
        $sizes = [];
        for ($i = 0; $i < $n; $i++) {
            $sizes[] = $base + ($i < $extra ? 1 : 0);
        }

        return $sizes;
    }

    private static function fits(int $seats, int $n): bool
    {
        if ($n <= 0) {
            return false;
        }
        $base = intdiv($seats, $n);
        $top = $base + ($seats % $n > 0 ? 1 : 0);

        return $base >= self::SEAT_MIN && $top <= self::SEAT_MAX;
    }

    /**
     * Draw $count distinct items in a seeded order.
     *
     * @param  list<string>  $items
     * @return list<string>
     */
    private static function pick(array $items, int $count, HashChainRandom $rng): array
    {
        for ($i = count($items) - 1; $i > 0; $i--) {
            $j = $rng->between(0, $i);
            [$items[$i], $items[$j]] = [$items[$j], $items[$i]];
        }

        return array_slice($items, 0, min($count, count($items)));
    }

    /** The department a minister leads: demo_role_minister_finance gives demo_dept_finance. */
    public static function departmentKey(string $roleKey): string
    {
        return 'demo_dept_'.substr($roleKey, strlen('demo_role_minister_'));
    }

    /**
     * Params for one activity line: names and whole numbers only.
     *
     * @param  list<array{name: string, district: int}>  $members
     * @param  list<array{name: string, role_key: string}>  $ministers
     * @param  list<array{name: string}>  $judges
     * @return array<string, int|string>
     */
    private static function activityParams(string $kind, int $seats, int $districtCount, array $members, array $ministers, array $judges, ?int $population, HashChainRandom $rng): array
    {
        $member = $members[$rng->between(0, count($members) - 1)];

        return match ($kind) {
            'demo_activity_bill_introduced' => ['person' => $member['name'], 'number' => $rng->between(1, 120)],
            'demo_activity_vote_held' => self::voteParams($seats, $rng),
            'demo_activity_member_seated' => ['person' => $member['name'], 'district' => $member['district']],
            'demo_activity_order_issued' => ['person' => $ministers[$rng->between(0, count($ministers) - 1)]['name']],
            'demo_activity_ruling_issued' => ['person' => $judges[$rng->between(0, count($judges) - 1)]['name']],
            'demo_activity_org_registered' => ['person' => $member['name']],
            'demo_activity_meeting_held' => ['district' => $rng->between(1, $districtCount)],
            'demo_activity_petition_opened' => ['count' => self::signatures($population, $rng)],
            default => [],
        };
    }

    /** @return array{yes: int, no: int} */
    private static function voteParams(int $seats, HashChainRandom $rng): array
    {
        $yes = $rng->between(intdiv($seats, 2) + 1, $seats);

        return ['yes' => $yes, 'no' => $rng->between(0, $seats - $yes)];
    }

    private static function signatures(?int $population, HashChainRandom $rng): int
    {
        $cap = ($population !== null && $population > 0) ? min($population, 5000) : 200;

        return $rng->between(1, max(1, $cap));
    }
}
