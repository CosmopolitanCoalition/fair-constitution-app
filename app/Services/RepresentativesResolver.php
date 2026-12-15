<?php

namespace App\Services;

use App\Models\Legislature;
use App\Models\LegislatureMember;
use App\Models\ResidencyConfirmation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Who represents this person? (mockups-v3-wiring Phase 2 — the unified
 * profile's Representatives tab, and the assistant's "my representatives".)
 *
 * The chain is pure residency facts, never a stored role: active
 * residency_confirmations → those jurisdictions' ACTIVE legislatures →
 * the CURRENT members (elected|seated) of the unit the person votes in.
 *
 * THE PERSON'S OWN UNIT, NEVER THE WHOLE CHAMBER (2027-01-09). The planet
 * chamber alone holds 1,999 seats. A member represents this person when:
 *  - the member's district (or the district of the race that elected them)
 *    holds one of the person's places (legislature_district_jurisdictions);
 *  - the race that elected them is a Type B clump whose panel holds one of
 *    the person's places (legislature_type_b_panel_jurisdictions);
 *  - the race that elected them is an at-large race of one of the person's
 *    places (a per-child Type B race, or a plain at-large chamber);
 *  - the member carries no district and no race, and the chamber holds at
 *    most DISTRICT_MAX such members (a small at-large chamber).
 * A chamber where none of this resolves is returned as a count and a link
 * to its chamber page, never as a member list.
 *
 * Every read is bounded on its input: the person's places (a handful), the
 * legislatures on those places, those legislatures' member rows read with
 * narrow columns, races by primary key, and names for the matched members
 * only, NAME_CHUNK ids at a time.
 *
 * Rows are ordered most-local first (adm_level DESCENDING), then by seat_no.
 */
class RepresentativesResolver
{
    /** The district ceiling (Art. II §2): an at-large unit never holds more. */
    public const DISTRICT_MAX = 9;

    /** The most ids one users read carries. */
    public const NAME_CHUNK = 300;

    /** The most ids one races read carries. */
    private const RACE_CHUNK = 500;

    /**
     * The person's own representatives, most-local first.
     *
     * @return list<array{
     *     member_id: string,
     *     name: string|null,
     *     seat_no: int|null,
     *     seat_type: string|null,
     *     is_speaker: bool,
     *     term_ends_on: string|null,
     *     legislature_id: string,
     *     jurisdiction: array{name: string|null, slug: string|null, adm_level: int|null},
     * }>
     */
    public function forUser(User $user): array
    {
        return $this->resolve($user)['members'];
    }

    /**
     * Both halves: the resolved members, and the chambers above the person
     * whose unit could not be resolved (a count and a link, no names).
     *
     * @return array{
     *     members: list<array<string, mixed>>,
     *     chambers: list<array{legislature_id: string, members: int, href: string,
     *         jurisdiction: array{name: string|null, slug: string|null, adm_level: int|null}}>,
     * }
     */
    public function resolve(User $user): array
    {
        $empty = ['members' => [], 'chambers' => []];

        $places = ResidencyConfirmation::query()
            ->active()
            ->where('user_id', (string) $user->id)
            ->pluck('jurisdiction_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all();

        if ($places === []) {
            return $empty;
        }

        $legislatures = Legislature::query()
            ->whereIn('jurisdiction_id', $places)
            ->where('status', Legislature::STATUS_ACTIVE)
            ->with('jurisdiction:id,name,slug,adm_level')
            ->get(['id', 'jurisdiction_id'])
            ->keyBy(fn (Legislature $l) => (string) $l->id);

        if ($legislatures->isEmpty()) {
            return $empty;
        }
        $legislatureIds = $legislatures->keys()->all();

        // Districts of these legislatures that hold one of the person's places.
        // Bounded by the places (the jurisdiction_id index on the join table).
        $districts = array_fill_keys(DB::table('legislature_district_jurisdictions as ldj')
            ->join('legislature_districts as ld', 'ld.id', '=', 'ldj.district_id')
            ->whereIn('ldj.jurisdiction_id', $places)
            ->whereIn('ld.legislature_id', $legislatureIds)
            ->whereNull('ld.deleted_at')
            ->distinct()
            ->pluck('ld.id')
            ->map(fn ($id) => (string) $id)
            ->all(), true);

        // Type B clumps that hold one of the person's places.
        $panels = array_fill_keys(DB::table('legislature_type_b_panel_jurisdictions')
            ->whereIn('jurisdiction_id', $places)
            ->distinct()
            ->pluck('panel_id')
            ->map(fn ($id) => (string) $id)
            ->all(), true);

        // The members of these chambers, narrow columns, no user join. The
        // names are read later for the matched members only.
        // The representatives of a real community are real people only (W-0494).
        $members = \App\Support\CommunityMode::people(LegislatureMember::query())
            ->current()
            ->whereIn('legislature_id', $legislatureIds)
            ->get(['id', 'legislature_id', 'user_id', 'seat_type', 'seat_no', 'is_speaker',
                'term_ends_on', 'district_id', 'elected_in_race_id']);

        $races = $this->races($members
            ->whereNull('district_id')
            ->pluck('elected_in_race_id')
            ->filter()
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values()
            ->all());

        $placeSet = array_fill_keys($places, true);
        $matched = [];
        $unitless = [];
        $seated = [];

        foreach ($members as $member) {
            $leg = (string) $member->legislature_id;
            $seated[$leg] = ($seated[$leg] ?? 0) + 1;

            if ($member->district_id !== null) {
                if (isset($districts[(string) $member->district_id])) {
                    $matched[$leg][] = $member;
                }

                continue;
            }

            $race = $member->elected_in_race_id !== null ? ($races[(string) $member->elected_in_race_id] ?? null) : null;
            if ($race === null) {
                $unitless[$leg][] = $member;

                continue;
            }

            $inside = match (true) {
                $race->district_id !== null => isset($districts[(string) $race->district_id]),
                $race->type_b_panel_id !== null => isset($panels[(string) $race->type_b_panel_id]),
                default => isset($placeSet[(string) $race->jurisdiction_id]),
            };
            if ($inside) {
                $matched[$leg][] = $member;
            }
        }

        // A small chamber with no district and no race is one at-large unit.
        foreach ($unitless as $leg => $rows) {
            if (count($rows) <= self::DISTRICT_MAX) {
                foreach ($rows as $row) {
                    $matched[$leg][] = $row;
                }
            }
        }

        $chosen = array_merge(...array_values($matched ?: [[]]));
        $names = $this->names(array_values(array_unique(array_map(fn ($m) => (string) $m->user_id, $chosen))));

        $rows = collect($chosen)
            ->map(function (LegislatureMember $member) use ($legislatures, $names) {
                $jurisdiction = $legislatures->get((string) $member->legislature_id)?->jurisdiction;

                return [
                    'member_id'      => (string) $member->id,
                    'name'           => $names[(string) $member->user_id] ?? null,
                    'seat_no'        => $member->seat_no,
                    'seat_type'      => $member->seat_type,
                    'is_speaker'     => (bool) $member->is_speaker,
                    'term_ends_on'   => $member->term_ends_on?->toDateString(),
                    'legislature_id' => (string) $member->legislature_id,
                    'jurisdiction'   => $this->place($jurisdiction),
                ];
            })
            ->sortBy([
                ['jurisdiction.adm_level', 'desc'],
                ['seat_no', 'asc'],
            ])
            ->values()
            ->all();

        $chambers = collect($seated)
            ->filter(fn (int $count, string $leg) => ! isset($matched[$leg]))
            ->map(fn (int $count, string $leg) => [
                'legislature_id' => $leg,
                'members'        => $count,
                'href'           => '/legislatures/'.$leg.'/chamber',
                'jurisdiction'   => $this->place($legislatures->get($leg)?->jurisdiction),
            ])
            ->sortByDesc('jurisdiction.adm_level')
            ->values()
            ->all();

        return ['members' => $rows, 'chambers' => $chambers];
    }

    /** @return array{name: string|null, slug: string|null, adm_level: int|null} */
    private function place($jurisdiction): array
    {
        return [
            'name'      => $jurisdiction?->name,
            'slug'      => $jurisdiction?->slug,
            'adm_level' => $jurisdiction?->adm_level,
        ];
    }

    /**
     * Races by primary key, RACE_CHUNK at a time.
     *
     * @param  list<string>  $ids
     * @return array<string, object>
     */
    private function races(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::RACE_CHUNK) as $chunk) {
            foreach (DB::table('election_races')
                ->whereIn('id', $chunk)
                ->whereNull('deleted_at')
                ->get(['id', 'district_id', 'type_b_panel_id', 'jurisdiction_id']) as $race) {
                $out[(string) $race->id] = $race;
            }
        }

        return $out;
    }

    /**
     * Display names for the matched members only, NAME_CHUNK ids per read.
     *
     * @param  list<string>  $ids
     * @return array<string, string|null>
     */
    private function names(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, self::NAME_CHUNK) as $chunk) {
            foreach (DB::table('users')->whereIn('id', $chunk)->whereNull('deleted_at')->get(['id', 'name', 'display_name']) as $user) {
                $out[(string) $user->id] = $user->display_name ?? $user->name;
            }
        }

        return $out;
    }
}
