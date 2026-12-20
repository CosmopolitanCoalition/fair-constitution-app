<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Models\Election;
use App\Models\User;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Judiciary\CaseFilingService;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF5-B: the sample worlds of the citizen path (scenario builders `town`, `open-election`,
 * `advocate-case` of Practice\Scenarios). Built inside the rehearsal on every practice request and
 * rolled back with it. Nothing here runs outside a rehearsal.
 *
 *   town           a sample region and a sample town inside it. No geometry and no address: the
 *                  person declares a home in the sample town by its name. Nothing else is made: the
 *                  person's own claim is the act of the flow.
 *   open-election  a sample town, the person's active residency in it, and a sample general
 *                  election in its approval phase (the only phase that takes a candidacy). With
 *                  `board` the town's election board runs it (work row W-0872).
 *   advocate-case  a sample town and its appointed court of five seats: the cast `judges` hold the
 *                  first seats (a panel of three), the person practising is an advocate registered
 *                  with the court (and holds the sample training of the advocate track, as every
 *                  sample office holder does: Worlds\SampleOffices), and a civil case the person
 *                  filed for the cast `client` (F-ADV-001) stands at `paneled`, the stage that takes
 *                  motions and evidence.
 *
 * Ids are the same on every request of one person and one scenario (a name-based UUID), so a place
 * or election id the screen holds from one request is the same id in the next one.
 */
final class CitizenWorlds
{
    /** @var array<string, true> the sample towns of the open rehearsal */
    private static array $towns = [];

    /** @var array<string, true> the sample elections of the open rehearsal */
    private static array $elections = [];

    /** @var array<string, true> the sample cases of the open rehearsal */
    private static array $cases = [];

    public static function reset(): void
    {
        self::$towns = [];
        self::$elections = [];
        self::$cases = [];
    }

    /** @return list<string> */
    public static function practiceTowns(): array
    {
        return Rehearsal::open() ? array_keys(self::$towns) : [];
    }

    /** @return list<string> */
    public static function practiceElections(): array
    {
        return Rehearsal::open() ? array_keys(self::$elections) : [];
    }

    /** @return list<string> */
    public static function practiceCases(): array
    {
        return Rehearsal::open() ? array_keys(self::$cases) : [];
    }

    /**
     * Builds one thing. Only inside a rehearsal.
     *
     * @param  array<string, array{user: User, name: string, acts?: bool}>  $cast
     * @return array<string, mixed>
     */
    public function build(string $make, array $with, FlowHolder $holder, array $cast, string $scenario, string $as): array
    {
        SampleOffices::assertRehearsal();
        $key = fn (string $part): string => Uuid::uuid5(Uuid::NAMESPACE_URL,
            'statecraft-practice:'.$scenario.':'.$holder->key.':'.$as.':'.$part)->toString();

        return match ($make) {
            'town' => $this->town($with, $key),
            'open-election' => $this->openElection($with, $key, $holder->user, $cast),
            'advocate-case' => $this->advocateCase($with, $key, $holder->user, $cast),
        };
    }

    private function place(string $id, string $name, int $level, ?string $parent = null): void
    {
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => 'practice-'.$id, 'adm_level' => $level,
            'parent_id' => $parent, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function town(array $with, \Closure $key): array
    {
        $region = $key('region');
        $town = $key('town');
        $this->place($region, (string) ($with['region'] ?? 'Sample region'), 2);
        $this->place($town, (string) ($with['town'] ?? 'Sample town'), 4, $region);
        self::$towns[$town] = true;

        return ['town_id' => $town, 'region_id' => $region];
    }

    /** @param  array<string, array{user: User, name: string, acts?: bool}>  $cast */
    private function openElection(array $with, \Closure $key, ?User $holder, array $cast = []): array
    {
        $place = $key('place');
        $this->place($place, (string) ($with['place'] ?? 'Sample town'), 4);
        $election = $key('election');
        DB::table('elections')->insert([
            'id' => $election, 'jurisdiction_id' => $place, 'kind' => Election::KIND_GENERAL, 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_APPROVAL_OPEN, 'trigger' => 'scheduled', 'approval_opens_at' => now(),
            'finalist_cutoff_at' => now()->addDays(30), 'ranked_opens_at' => now()->addDays(31), 'ranked_closes_at' => now()->addDays(45),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($holder !== null) {
            DB::table('residency_confirmations')->insert([
                'id' => $key('residency'), 'user_id' => (string) $holder->getKey(), 'jurisdiction_id' => $place, 'days_confirmed' => 30,
                'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true, 'is_active' => true,
                'depth' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            SampleOffices::forget($holder);
        }
        self::$elections[$election] = true;

        // Work row W-0870 sibling W-0872: with `board`, the place's election board (the cast member
        // holds a seat and the sample training) runs the election, and the election has one
        // at-large race of the town, the footprint the board's validation reads (F-ELB-002).
        $board = is_string($with['board'] ?? null) && isset($cast[$with['board']]) ? $cast[$with['board']]['user'] : null;
        if ($board !== null) {
            $boardId = $key('board');
            DB::table('election_boards')->insert(['id' => $boardId, 'jurisdiction_id' => $place, 'is_bootstrap' => false,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('election_board_members')->insert(['id' => $key('board-member'), 'election_board_id' => $boardId,
                'user_id' => (string) $board->getKey(), 'status' => 'seated', 'term_starts_on' => now()->toDateString(),
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('elections')->where('id', $election)->update(['election_board_id' => $boardId]);
            DB::table('election_races')->insert(['id' => $key('race'), 'election_id' => $election, 'jurisdiction_id' => $place,
                'seat_kind' => 'type_b', 'seats' => 5, 'finalist_count' => 5, 'electorate_type' => 'residents',
                'status' => Election::STATUS_APPROVAL_OPEN, 'created_at' => now(), 'updated_at' => now()]);
            SampleOffices::trained($board, 'F-ELB-002');
            SampleOffices::forget($board);

            return ['election_id' => $election, 'jurisdiction_id' => $place, 'board_id' => $boardId];
        }

        return ['election_id' => $election, 'jurisdiction_id' => $place];
    }

    /** @param  array<string, array{user: User, name: string, acts?: bool}>  $cast */
    private function advocateCase(array $with, \Closure $key, ?User $holder, array $cast): array
    {
        if ($holder === null) {
            return [];
        }
        $now = now();
        $place = $key('place');
        $this->place($place, 'Sample town', 4);
        $court = $key('court');
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => (string) ($with['court'] ?? 'Sample court'),
            'type' => 'appointed', 'min_judges' => CourtWorld::SEATS, 'judge_count' => CourtWorld::SEATS, 'term_years' => 10, 'status' => 'appointed',
            'created_at' => $now, 'updated_at' => $now]);

        // The bench: the cast judges, odd and at least three, then vacant seats to five.
        $bench = [];
        foreach ((array) ($with['judges'] ?? []) as $name) {
            if (is_string($name) && isset($cast[$name]) && count($bench) < CourtWorld::SEATS) {
                $bench[$name] = $cast[$name]['user'];
            }
        }
        if (count($bench) % 2 === 0) {
            array_pop($bench);
        }
        $seats = [];
        $n = 0;
        foreach ($bench as $name => $user) {
            $n++;
            $seats[$name] = $key('seat:'.$name);
            DB::table('judicial_seats')->insert(['id' => $seats[$name], 'judiciary_id' => $court, 'user_id' => (string) $user->getKey(), 'seat_number' => $n,
                'status' => 'seated', 'seat_class' => 'committee_nominated', 'term_starts_on' => $now->toDateString(),
                'term_ends_on' => $now->copy()->addYears(10)->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
            // A judge with a scripted move rules on the docket: the sample training of the judge track.
            if ($cast[$name]['acts'] ?? true) {
                SampleOffices::trained($user, 'F-JDG-014');
            }
            SampleOffices::forget($user);
        }
        for ($n++; $n <= CourtWorld::SEATS; $n++) {
            DB::table('judicial_seats')->insert(['id' => $key('seat:'.$n), 'judiciary_id' => $court, 'seat_number' => $n, 'status' => 'vacant',
                'seat_class' => 'committee_nominated', 'created_at' => $now, 'updated_at' => $now]);
        }

        // The person practising: an advocate registered with this court (F-IND-015 made this row for real).
        $advocate = $key('advocate');
        DB::table('advocates')->insert(['id' => $advocate, 'user_id' => (string) $holder->getKey(), 'judiciary_id' => $court,
            'jurisdiction_id' => $place, 'status' => 'registered', 'registered_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::trained($holder, 'F-ADV-002');
        SampleOffices::forget($holder);

        $client = is_string($with['client'] ?? null) && isset($cast[$with['client']]) ? $cast[$with['client']]['user'] : null;
        $case = $key('case');
        $panel = $key('panel');
        $title = (string) ($with['title'] ?? 'Sample case');
        DB::table('cases')->insert(['id' => $case, 'docket_no' => 'case-sample-'.substr(str_replace('-', '', $case), 0, 8), 'judiciary_id' => $court,
            'jurisdiction_id' => $place, 'kind' => CourtCase::KIND_CIVIL, 'title' => $title,
            'statement_of_claim' => 'Sample claim of a sample case. It has no effect.', 'claimed_severity' => 'minor', 'court_severity' => 'minor',
            'filed_via_form' => 'F-ADV-001', 'filed_by_user_id' => (string) $holder->getKey(),
            'filed_on_behalf_of_user_id' => $client !== null ? (string) $client->getKey() : null, 'advocate_id' => $advocate,
            'status' => CourtCase::STATUS_PANELED, 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $first = array_key_first($bench);
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case, 'judiciary_id' => $court, 'size' => count($bench), 'severity_basis' => 'minor',
            'presiding_judge_seat_id' => $first !== null ? $seats[$first] : null, 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($bench as $name => $user) {
            DB::table('panel_judges')->insert(['id' => $key('panel-judge:'.$name), 'panel_id' => $panel, 'judicial_seat_id' => $seats[$name],
                'user_id' => (string) $user->getKey(), 'is_presiding' => $name === $first, 'screening_result' => 'cleared', 'status' => 'seated',
                'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('cases')->where('id', $case)->update(['panel_id' => $panel]);

        // The opening docket entry, by the real docket writer.
        app(CaseFilingService::class)->docket(CourtCase::query()->findOrFail($case), [
            'filing_form' => 'F-ADV-001',
            'filing_kind' => CaseFiling::KIND_CASE_FILING,
            'filed_by_user_id' => (string) $holder->getKey(),
            'filed_by_role' => 'R-21',
            'advocate_id' => $advocate,
            'title' => $title,
            'enforce_attach_window' => false,
        ]);
        self::$cases[$case] = true;

        return ['id' => $case, 'judiciary_id' => $court, 'jurisdiction_id' => $place];
    }
}
