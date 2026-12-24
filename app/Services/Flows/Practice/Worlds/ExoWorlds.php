<?php

namespace App\Services\Flows\Practice\Worlds;

use App\Jobs\Elections\TabulateRaceJob;
use App\Models\Election;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\ElectionLifecycleService;
use App\Services\Flows\Civic\CivicFiling;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

/**
 * Lane GF6-B: the sample worlds of the flows executive-order, certify-election, start-organization
 * and propose-bill (scenario builders `exo-executive`, `exo-count`, `exo-town`, `exo-chamber` of
 * Practice\Scenarios). Each is built inside the rehearsal's rolled-back transaction on every
 * practice request. The rows are real rows of the real tables; every act on them goes through the
 * real engine and its gates. Nothing here runs outside a rehearsal.
 *
 *   exo-executive  a sample place, its chamber, one law in force there, and its executive
 *                  (a committee, delegated). The person practising holds a seated principal
 *                  seat; the cast members named in `members` hold the other principal seats.
 *   exo-count      a sample place, its chamber and its election board. The person practising
 *                  holds a seated board seat. One election had its ranked vote: the cast members
 *                  named in `voters` cast their ballots through the real ballot form (F-IND-007),
 *                  the election clock closed the vote (ElectionLifecycleService::closeRanked) and
 *                  the count ran through the real count job (TabulateRaceJob, which calls the
 *                  protected counting service). Nothing here counts. A second election takes
 *                  candidacies: the cast member `applicant` has a candidacy waiting for the board.
 *   exo-town       a sample place where the person practising is a resident.
 *   exo-chamber    a sample place and its chamber of one house. The person practising and the
 *                  cast members named in `members` hold seats. No bill is before it.
 *
 * Each office holder of a sample world holds the sample training of the form's track
 * (SampleOffices::trained), so the training gate reads a completion that is rolled back.
 */
final class ExoWorlds
{
    /**
     * @param  array<string, array{user: User, name: string, acts?: bool}>  $cast
     * @return array<string, mixed>
     */
    public function build(string $make, ?User $holder, array $cast, array $with): array
    {
        SampleOffices::assertRehearsal();
        if ($holder === null) {
            return [];
        }
        $names = fn (string $key) => array_values(array_filter((array) ($with[$key] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));

        return match ($make) {
            'exo-executive' => $this->executive($holder, $cast, $names('members'), $with),
            'exo-count' => $this->count($holder, $cast, $with),
            'exo-town' => $this->town($holder),
            'exo-chamber' => $this->chamber($holder, $cast, $names('members')),
        };
    }

    private function executive(User $holder, array $cast, array $names, array $with): array
    {
        $now = now();
        $place = SampleOffices::place(__('Sample town'));
        $legislature = $this->legislature($place, 5);
        // The law's id is stable for the person (as CitizenWorlds keys its elections): the basis the
        // person picks on one request names the same law when the world is built again for the act.
        $law = Uuid::uuid5(Uuid::NAMESPACE_URL, 'statecraft-practice:exo-executive:'.$holder->getKey().':law')->toString();
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $place, 'legislature_id' => $legislature,
            'act_number' => __('Act :number', ['number' => $now->year.'-1']), 'title' => (string) ($with['law'] ?? __('Sample public works act')), 'kind' => 'ordinary',
            'scale' => json_encode([$place]), 'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1,
            'effective_at' => $now, 'enacted_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $executive = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $place, 'type' => 'committee', 'term_number' => 1,
            'status' => 'delegated', 'source_legislature_id' => $legislature, 'delegated_member_count' => 5,
            'created_at' => $now, 'updated_at' => $now]);
        $members = [];
        foreach (['holder' => $holder] + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names)) as $key => $user) {
            $id = (string) Str::uuid();
            DB::table('executive_members')->insert(['id' => $id, 'executive_id' => $executive, 'user_id' => (string) $user->getKey(),
                'role' => 'principal', 'rank' => min(4, count($members)), 'joined_at' => $now->toDateString(),
                'selection' => 'delegated_proportional', 'status' => 'seated', 'created_at' => $now, 'updated_at' => $now]);
            $members[$key] = $id;
            if ($key === 'holder') {
                SampleOffices::trained($user, 'F-EXE-005');
            }
            SampleOffices::forget($user);
        }

        return ['id' => $executive, 'jurisdiction_id' => $place, 'law_id' => $law, 'member_id' => $members['holder']];
    }

    private function count(User $holder, array $cast, array $with): array
    {
        $now = now();
        $place = SampleOffices::place((string) ($with['place'] ?? __('Sample town')));
        $person = fn (string $ref): ?User => $ref === 'holder' ? $holder : ($cast[$ref]['user'] ?? null);
        $candidates = array_values(array_filter((array) ($with['candidates'] ?? []), fn ($n) => is_string($n) && isset($cast[$n])));
        $voters = array_keys(array_filter((array) ($with['ballots'] ?? []), fn ($o, $n) => is_string($n) && isset($cast[$n]), ARRAY_FILTER_USE_BOTH));
        $seats = max(1, (int) ($with['seats'] ?? 2));
        $legislature = $this->legislature($place, 5);

        // The election board of the place: the person practising holds a seat on it.
        $board = (string) Str::uuid();
        DB::table('election_boards')->insert(['id' => $board, 'jurisdiction_id' => $place, 'legislature_id' => $legislature,
            'is_bootstrap' => false, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $member = (string) Str::uuid();
        DB::table('election_board_members')->insert(['id' => $member, 'election_board_id' => $board, 'user_id' => (string) $holder->getKey(),
            'status' => 'seated', 'term_starts_on' => $now->toDateString(), 'created_at' => $now, 'updated_at' => $now]);
        SampleOffices::trained($holder, 'F-ELB-004');
        SampleOffices::trained($holder, 'F-ELB-006');
        SampleOffices::forget($holder);

        // Everyone in the world lives in the place: the voters, the candidates and the applicant.
        $applicant = is_string($with['applicant'] ?? null) && isset($cast[$with['applicant']]) ? (string) $with['applicant'] : null;
        foreach (array_unique([...$candidates, ...$voters, ...($applicant !== null ? [$applicant] : [])]) as $ref) {
            $this->resident($person($ref), $place);
        }

        // The election that had its ranked vote.
        $election = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_RANKED_OPEN, 'trigger' => 'scheduled', 'election_board_id' => $board, 'legislature_id' => $legislature,
            'ranked_opens_at' => $now->copy()->subDays(7), 'ranked_closes_at' => $now->copy()->subMinute(), 'created_at' => $now, 'updated_at' => $now]);
        // The step that opens a vote makes its ballot key (W-0762).
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(Election::query()->findOrFail($election));
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_b',
            'seats' => $seats, 'finalist_count' => count($candidates), 'electorate_type' => 'residents', 'status' => Election::STATUS_RANKED_OPEN,
            'created_at' => $now, 'updated_at' => $now]);
        $candidacies = [];
        foreach ($candidates as $i => $ref) {
            $candidacies[$ref] = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $candidacies[$ref], 'election_id' => $election, 'race_id' => $race,
                'user_id' => (string) $cast[$ref]['user']->getKey(), 'status' => 'finalist', 'residency_attested_at' => $now,
                'validated_at' => $now->copy()->subMinutes(60 - $i), 'created_at' => $now, 'updated_at' => $now]);
        }

        // The ballots: each voter casts through the real ballot form, so the ballot box seals each one.
        foreach ((array) ($with['ballots'] ?? []) as $voter => $order) {
            if (! isset($cast[$voter])) {
                continue;
            }
            $rankings = array_values(array_filter(array_map(fn ($r) => $candidacies[$r] ?? null, (array) ($with['orders'][$order] ?? []))));
            $cast_ = CivicFiling::file('F-IND-007', $cast[$voter]['user'], ['race_id' => $race, 'jurisdiction_id' => $place, 'rankings' => $rankings]);
            if (($cast_['status'] ?? null) !== 'accepted') {
                throw new \LogicException('A sample ballot was not accepted: '.($cast_['reason'] ?? '?'));
            }
        }

        // The clock closes the vote and the count job counts: the paths the box itself runs.
        $lifecycle = app(ElectionLifecycleService::class);
        $model = Election::query()->findOrFail($election);
        $lifecycle->closeRanked($model);
        $lifecycle->markTabulating($model);
        app()->call([new TabulateRaceJob($race), 'handle']);
        // Work row W-0876: the count finished when the vote closed, before this request. An audit the
        // person orders now compares its re-run with a count that is earlier than the order
        // (TabulateRaceJob::resolveAudit reads the prior count as one completed before the order).
        DB::table('tabulations')->where('race_id', $race)->update(['completed_at' => $now->copy()->subSeconds(30)]);

        // The next election takes candidacies: one waits for the board.
        $next = (string) Str::uuid();
        $nextRace = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $next, 'jurisdiction_id' => $place, 'kind' => 'general', 'voting_method' => 'stv_droop',
            'status' => Election::STATUS_APPROVAL_OPEN, 'trigger' => 'scheduled', 'election_board_id' => $board,
            'approval_opens_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('election_races')->insert(['id' => $nextRace, 'election_id' => $next, 'jurisdiction_id' => $place, 'seat_kind' => 'type_b',
            'seats' => $seats, 'finalist_count' => count($candidates), 'electorate_type' => 'residents', 'status' => Election::STATUS_APPROVAL_OPEN,
            'created_at' => $now, 'updated_at' => $now]);
        $waiting = null;
        if ($applicant !== null) {
            $waiting = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $waiting, 'election_id' => $next, 'user_id' => (string) $cast[$applicant]['user']->getKey(),
                'status' => 'registered', 'residency_attested_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }

        return ['id' => $board, 'jurisdiction_id' => $place, 'election_id' => $election, 'race_id' => $race,
            'next_election_id' => $next, 'candidacy_id' => $waiting, 'legislature_id' => $legislature];
    }

    private function town(User $holder): array
    {
        $place = SampleOffices::place(__('Sample town'));
        $this->resident($holder, $place);

        return ['id' => $place, 'jurisdiction_id' => $place];
    }

    private function chamber(User $holder, array $cast, array $names): array
    {
        $now = now();
        $place = SampleOffices::place(__('Sample town'));
        $legislature = $this->legislature($place, 1 + count($names));
        $members = [];
        foreach (['holder' => $holder] + array_combine($names, array_map(fn ($n) => $cast[$n]['user'], $names)) as $key => $user) {
            $id = (string) Str::uuid();
            DB::table('legislature_members')->insert(['id' => $id, 'legislature_id' => $legislature, 'user_id' => (string) $user->getKey(),
                'seat_type' => 'a', 'status' => LegislatureMember::STATUS_SEATED, 'seat_no' => count($members) + 1,
                'seated_on' => $now->toDateString(), 'seated_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            $members[$key] = $id;
            if ($key === 'holder') {
                SampleOffices::trained($user, 'F-LEG-003');
            }
            // Work row W-0878: every member moves and votes in the open sitting.
            SampleOffices::trained($user, 'F-LEG-007');
            SampleOffices::trained($user, 'F-LEG-004');
            SampleOffices::forget($user);
        }
        // Work row W-0878: the chamber sits now, every member present, so a motion can be made.
        $session = (string) Str::uuid();
        DB::table('legislature_sessions')->insert(['id' => $session, 'legislature_id' => $legislature, 'session_no' => 1,
            'status' => \App\Models\LegislatureSession::STATUS_OPEN, 'scheduled_for' => $now, 'opened_at' => $now, 'serving_at_open' => count($members),
            'quorum_required' => intdiv(count($members), 2) + 1, 'agenda' => '[]', 'created_at' => $now, 'updated_at' => $now]);
        foreach ($members as $memberId) {
            DB::table('session_attendance')->insert(['id' => (string) Str::uuid(), 'session_id' => $session, 'member_id' => $memberId,
                'status' => 'present', 'recorded_via_form' => 'F-LEG-002', 'recorded_at' => $now]);
        }

        return ['id' => $legislature, 'jurisdiction_id' => $place, 'member_id' => $members['holder'], 'session_id' => $session];
    }

    /** A sample chamber of one house, active, with no member yet. */
    private function legislature(string $place, int $seats): string
    {
        $id = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $id, 'jurisdiction_id' => $place, 'term_number' => 1, 'status' => 'active',
            'total_seats' => $seats, 'type_a_seats' => $seats, 'type_b_seats' => 0, 'quorum_required' => intdiv($seats, 2) + 1,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function resident(?User $user, string $place): void
    {
        if ($user === null) {
            return;
        }
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $user->getKey(),
            'jurisdiction_id' => $place, 'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true,
            'candidacy_right_active' => true, 'is_active' => true, 'depth' => 0, 'created_at' => now(), 'updated_at' => now()]);
        SampleOffices::forget($user);
    }
}
