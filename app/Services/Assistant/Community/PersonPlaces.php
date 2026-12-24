<?php

namespace App\Services\Assistant\Community;

use App\Models\User;
use App\Services\RoleService;
use App\Support\SpokenTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * W-0599 - what the community read tools share: the places a person is a resident of,
 * the legislatures of those places, the answer for a person with no residency, and one
 * way to say a time.
 *
 * The places come from RoleService::associationsFor, the same read the civic pages use.
 * Every read here is by the person's id or by the ids of the person's own places.
 */
final class PersonPlaces
{
    /** The page where a person confirms where they live. */
    public const RESIDENCY_PAGE = '/civic/residency';

    /** The most places one answer looks at. A residency chain is a handful of places. */
    private const PLACE_CAP = 12;

    /** The most legislatures one answer looks at. */
    private const LEGISLATURE_CAP = 24;

    public function __construct(private readonly RoleService $roles) {}

    /** The person, or null when the id names nobody. One read by the primary key. */
    public function person(string $userId): ?User
    {
        return User::query()->find($userId);
    }

    /**
     * The places the person is a confirmed resident of, the most local place first.
     *
     * @return list<array{id: string, name: ?string, slug: ?string, adm_level: int}>
     */
    public function of(string $userId): array
    {
        $user = $this->person($userId);
        if ($user === null) {
            return [];
        }
        $rows = array_map(fn (array $r) => [
            'id' => (string) $r['id'], 'name' => $r['name'], 'slug' => $r['slug'], 'adm_level' => (int) $r['adm_level'],
        ], $this->roles->associationsFor($user));
        usort($rows, fn (array $a, array $b) => $b['adm_level'] <=> $a['adm_level']);

        return array_slice($rows, 0, self::PLACE_CAP);
    }

    /**
     * The active legislatures of the given places, in the order of the places.
     *
     * @param  list<array{id: string, name: ?string, slug: ?string, adm_level: int}>  $places
     * @return list<array{id: string, jurisdiction_id: string, place: string, next_meeting_due_by: ?string}>
     */
    public function legislatures(array $places): array
    {
        if ($places === []) {
            return [];
        }
        $order = [];
        foreach ($places as $i => $p) {
            $order[$p['id']] = ['rank' => $i, 'name' => (string) ($p['name'] ?? __('your community'))];
        }
        $rows = DB::table('legislatures')->whereIn('jurisdiction_id', array_keys($order))
            ->where('status', 'active')->whereNull('deleted_at')
            ->limit(self::LEGISLATURE_CAP)->get(['id', 'jurisdiction_id', 'next_meeting_due_by']);
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (string) $row->id, 'jurisdiction_id' => (string) $row->jurisdiction_id,
                'place' => $order[(string) $row->jurisdiction_id]['name'],
                'next_meeting_due_by' => $row->next_meeting_due_by !== null ? (string) $row->next_meeting_due_by : null,
            ];
        }
        usort($out, fn (array $a, array $b) => $order[$a['jurisdiction_id']]['rank'] <=> $order[$b['jurisdiction_id']]['rank']);

        return $out;
    }

    /**
     * The answer for a person with no confirmed residency. It says what is missing and where to fix it.
     *
     * @return array{text: string, data: array<string, mixed>}
     */
    public static function missing(string $need): array
    {
        $page = ['residency_page' => self::RESIDENCY_PAGE];

        return [
            'text' => match ($need) {
                'elections' => __('You have no confirmed residency yet, so I cannot tell which elections are yours. Confirm where you live first. Page: :residency_page', $page),
                'representatives' => __('You have no confirmed residency yet, so I cannot tell who represents you. Confirm where you live first. Page: :residency_page', $page),
                default => __('You have no confirmed residency yet, so I cannot tell which legislature is yours. Confirm where you live first. Page: :residency_page', $page),
            },
            'data' => ['missing' => 'residency', 'href' => self::RESIDENCY_PAGE],
        ];
    }

    /** The person's time zone. UTC when none is saved or it cannot be read. */
    public function zone(string $userId): string
    {
        try {
            $zone = (string) (DB::table('users')->where('id', $userId)->value('timezone') ?: 'UTC');
            new \DateTimeZone($zone);

            return $zone;
        } catch (\Throwable) {
            return 'UTC';
        }
    }

    /** One time in plain words, in the given time zone. A stored time with no zone is read as UTC. */
    public static function when(mixed $at, string $zone = 'UTC'): ?string
    {
        if ($at === null || $at === '') {
            return null;
        }
        try {
            $time = $at instanceof \DateTimeInterface ? CarbonImmutable::instance($at) : CarbonImmutable::parse((string) $at, 'UTC');

            return SpokenTime::date($time->setTimezone($zone), 'D j M Y, H:i T');
        } catch (\Throwable) {
            return null;
        }
    }

    /** The same time as an ISO 8601 string, for the data of an answer. */
    public static function iso(mixed $at): ?string
    {
        if ($at === null || $at === '') {
            return null;
        }
        try {
            return ($at instanceof \DateTimeInterface ? CarbonImmutable::instance($at) : CarbonImmutable::parse((string) $at, 'UTC'))->utc()->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
