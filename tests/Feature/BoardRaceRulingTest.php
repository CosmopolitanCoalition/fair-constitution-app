<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\Candidacy;
use App\Models\Election;
use App\Models\ElectionRace;
use App\Models\User;
use App\Services\ElectionLifecycleService;
use App\Services\TabulationRecorder;
use App\Services\Organizations\OrgBoardElectionService;
use App\Services\VoteCountingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\OrgFlowSupport;
use Tests\TestCase;

/**
 * Operator rulings 2026-12-19 on the board election of an organization (work rows W-0959, W-0960).
 *
 *   org-board-ten-seats       ONE at-large ranked proportional race for each side of the board,
 *                             whatever the number of seats, with the open period of a legislature
 *                             election. Two sides give two races.
 *   org-race-needs-residency  A board race needs no residency of any kind. A member or a worker
 *                             with no recorded home stands and votes. The same person is still
 *                             refused in a race for a public office.
 */
class BoardRaceRulingTest extends TestCase
{
    use OrgFlowSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootOrg();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->dropCivic();
        parent::tearDown();
    }

    /** A board of the organization with vacant seats of each side. */
    private function board(string $org, int $ownerSeats, int $workerSeats): Board
    {
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org,
            'owner_seats' => $ownerSeats, 'worker_seats' => 0, 'worker_headcount' => 0, 'composition_valid' => true,
            'status' => Board::STATUS_FORMING, 'created_at' => now(), 'updated_at' => now()]);
        $no = 0;
        foreach ([[BoardSeat::CLASS_OWNER_ELECTED, $ownerSeats], [BoardSeat::CLASS_WORKER_ELECTED, $workerSeats]] as [$class, $n]) {
            for ($i = 0; $i < $n; $i++) {
                DB::table('board_seats')->insert(['id' => (string) Str::uuid(), 'board_id' => $board, 'seat_class' => $class, 'seat_no' => ++$no,
                    'is_chair' => false, 'status' => BoardSeat::STATUS_VACANT, 'created_at' => now(), 'updated_at' => now()]);
            }
        }
        DB::table('organizations')->where('id', $org)->update(['board_id' => $board]);

        return Board::query()->findOrFail($board);
    }

    public function test_twelve_worker_seats_open_one_race_of_twelve_and_two_sides_give_two_races_with_the_legislature_period(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-02-01 12:00:00', 'UTC'));
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $ann, 'member_owned');
        // The organization's own window setting no longer moves the dates.
        DB::table('organizations')->where('id', $org)->update(['settings' => json_encode(['board_nomination_window_days' => 60])]);
        $board = $this->board($org, 10, 12);
        $service = app(OrgBoardElectionService::class);
        $period = app(ElectionLifecycleService::class)->defaultDates($place);

        $workers = $service->openWorkerElection($board);
        $owners = $service->openOwnerElection($board);

        foreach ([[$workers, 12, ElectionRace::ELECTORATE_WORKERS], [$owners, 10, ElectionRace::ELECTORATE_OWNERS]] as [$election, $seats, $side]) {
            $races = ElectionRace::query()->where('election_id', $election->id)->get();
            $this->assertCount(1, $races, 'one race for the side');
            $this->assertSame($seats, (int) $races[0]->seats);
            $this->assertSame($side, $races[0]->electorate_type);
            $this->assertNull($races[0]->district_id, 'at-large');
            foreach (['finalist_cutoff_at', 'ranked_opens_at', 'ranked_closes_at'] as $date) {
                $this->assertSame($period[$date]->toIso8601String(), $election->{$date}->toIso8601String(), $date.' is the legislature election period');
            }
        }
        $this->assertSame(2, ElectionRace::query()->count(), 'two sides give two races');
    }

    public function test_a_twelve_seat_board_race_is_counted_as_one_ranked_proportional_race_by_workers_with_no_home(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $ann, 'member_owned');
        $candidates = [];
        for ($i = 1; $i <= 14; $i++) {
            $candidates[] = $this->person('Candidate '.$i);
        }
        [$race, $candidacies] = $this->realBoardRace($org, $place, 'workers', 12, $candidates);

        // Thirty workers with no recorded home vote. Each ranks every candidate, from a different start.
        $engine = app(ConstitutionalEngine::class);
        for ($v = 0; $v < 30; $v++) {
            $voter = $this->person('Worker '.$v);
            $this->worker($org, $voter);
            $this->assertSame(0, DB::table('residency_confirmations')->where('user_id', $voter->id)->count());
            $order = array_merge(array_slice($candidacies, $v % 14), array_slice($candidacies, 0, $v % 14));
            $engine->file('F-IND-007', $voter, ['race_id' => $race, 'rankings' => $order]);
        }
        $this->assertSame(30, DB::table('ballot_envelopes')->where('race_id', $race)->count());

        $result = app(VoteCountingService::class)->countStv(app(TabulationRecorder::class)->countInput(ElectionRace::query()->findOrFail($race)))->toArray();
        $this->assertCount(12, $result['elected'], 'one count fills the twelve seats');
    }

    public function test_a_worker_with_no_recorded_home_stands_and_votes_in_the_board_race_and_is_refused_in_a_public_race(): void
    {
        $ann = $this->person('Ann');
        $cy = $this->person('Cy');
        $place = $this->realPlace('Riverton', [$ann, $cy]);
        $org = $this->realOrg($place, $ann, 'member_owned');
        $bo = $this->person('Bo'); // a worker, with no residency anywhere
        $this->worker($org, $bo);
        $this->assertSame(0, DB::table('residency_confirmations')->where('user_id', $bo->id)->count());
        $engine = app(ConstitutionalEngine::class);

        // Stand: the board election is in its nomination phase.
        [$race] = $this->realBoardRace($org, $place, 'workers', 2, [$this->person('Di'), $this->person('Ed')]);
        $election = (string) DB::table('election_races')->where('id', $race)->value('election_id');
        DB::table('elections')->where('id', $election)->update(['status' => Election::STATUS_APPROVAL_OPEN]);
        $engine->file('F-IND-011', $bo, ['election_id' => $election]);
        $this->assertSame(Candidacy::STATUS_VALIDATED, DB::table('candidacies')->where('user_id', $bo->id)->value('status'));

        // Vote: the ranked window opens.
        DB::table('elections')->where('id', $election)->update(['status' => Election::STATUS_RANKED_OPEN]);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        $finalist = (string) DB::table('candidacies')->where('race_id', $race)->where('status', Candidacy::STATUS_FINALIST)->value('id');
        $engine->file('F-IND-007', $bo, ['race_id' => $race, 'rankings' => [$finalist]]);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('race_id', $race)->where('user_id', $bo->id)->count());

        // A public office: the same person is refused, to stand and to vote.
        $public = $this->realCandidacy($place, $cy, true);
        $row = DB::table('candidacies')->where('id', $public)->first(['election_id', 'race_id']);
        DB::table('candidacies')->where('id', $public)->update(['status' => Candidacy::STATUS_FINALIST]);
        DB::table('elections')->where('id', $row->election_id)->update(['status' => Election::STATUS_APPROVAL_OPEN]);
        $this->refused(fn () => $engine->file('F-IND-011', $bo, ['election_id' => (string) $row->election_id, 'residency_attested' => true]));
        DB::table('elections')->where('id', $row->election_id)->update(['status' => Election::STATUS_RANKED_OPEN]);
        $this->refused(fn () => $engine->file('F-IND-007', $bo, ['race_id' => (string) $row->race_id, 'rankings' => [$public]]));
        $this->assertSame(0, DB::table('ballot_envelopes')->where('race_id', $row->race_id)->count());
        $this->assertSame(1, DB::table('candidacies')->where('user_id', $bo->id)->count());
    }

    /**
     * Operator ruling 2026-12-19, night (rubric shareholder-board-race, work row W-1005): holding shares
     * is membership in a share organization. No work role and no residency are needed.
     */
    public function test_a_person_who_only_holds_shares_stands_and_votes_on_the_owners_side_and_a_person_with_nothing_is_refused(): void
    {
        $ann = $this->person('Ann');
        $place = $this->realPlace('Riverton', [$ann]);
        $org = $this->realOrg($place, $ann, 'stock');
        $bo = $this->person('Bo'); // holds shares: no membership row, no worker row, no residency anywhere
        DB::table('org_ownership_stakes')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'holder_type' => 'users',
            'holder_id' => $bo->id, 'units' => 10, 'acquired_via' => 'issue', 'as_of' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $cy = $this->person('Cy'); // sold every share: the stake is closed
        DB::table('org_ownership_stakes')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'holder_type' => 'users',
            'holder_id' => $cy->id, 'units' => 10, 'acquired_via' => 'issue', 'as_of' => now()->subYear(), 'ended_at' => now()->subDay(),
            'created_at' => now(), 'updated_at' => now()]);
        $di = $this->person('Di'); // no stake, no membership
        foreach ([$bo, $cy, $di] as $person) {
            $this->assertSame(0, DB::table('org_memberships')->where('user_id', $person->id)->count());
            $this->assertSame(0, DB::table('org_workers')->where('user_id', $person->id)->count());
            $this->assertSame(0, DB::table('residency_confirmations')->where('user_id', $person->id)->count());
        }
        $roles = app(\App\Services\RoleService::class);
        $this->assertContains('R-24', $roles->rolesFor($bo), 'holding shares is membership');
        $this->assertNotContains('R-24', $roles->rolesFor($cy));
        $this->assertNotContains('R-24', $roles->rolesFor($di));
        $engine = app(ConstitutionalEngine::class);

        // Stand: the owners' election is in its nomination phase.
        [$race] = $this->realBoardRace($org, $place, 'owners', 2, [$this->person('Ed'), $this->person('Flo')]);
        $election = (string) DB::table('election_races')->where('id', $race)->value('election_id');
        DB::table('elections')->where('id', $election)->update(['status' => Election::STATUS_APPROVAL_OPEN]);
        $engine->file('F-IND-011', $bo, ['election_id' => $election]);
        $this->assertSame(Candidacy::STATUS_VALIDATED, DB::table('candidacies')->where('user_id', $bo->id)->value('status'));
        foreach ([$cy, $di] as $person) {
            $this->turnedAway(fn () => $engine->file('F-IND-011', $person, ['election_id' => $election]));
        }
        $this->assertSame(0, DB::table('candidacies')->whereIn('user_id', [$cy->id, $di->id])->count());

        // Vote: the ranked window opens.
        DB::table('elections')->where('id', $election)->update(['status' => Election::STATUS_RANKED_OPEN]);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        $finalist = (string) DB::table('candidacies')->where('race_id', $race)->where('status', Candidacy::STATUS_FINALIST)->value('id');
        $engine->file('F-IND-007', $bo, ['race_id' => $race, 'rankings' => [$finalist]]);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('race_id', $race)->where('user_id', $bo->id)->count());
        foreach ([$cy, $di] as $person) {
            $this->turnedAway(fn () => $engine->file('F-IND-007', $person, ['race_id' => $race, 'rankings' => [$finalist]]));
        }
        $this->assertSame(1, DB::table('ballot_envelopes')->where('race_id', $race)->count());

        // The guided flow of the board election finds the organization of the holder.
        $this->assertSame([$org], \App\Services\Flows\Civic\BoardElectionGuide::orgsOf((string) $bo->id));
        $this->assertSame([], \App\Services\Flows\Civic\BoardElectionGuide::orgsOf((string) $cy->id));

        // The workers' side stays the workers' side: shares give no place in it.
        [$workersRace, $workerCandidacies] = $this->realBoardRace($this->realOrg($place, $ann, 'stock', 'business', 'Riverton Mill'), $place, 'workers', 2, [$this->person('Gus')]);
        $this->turnedAway(fn () => $engine->file('F-IND-007', $bo, ['race_id' => $workersRace, 'rankings' => $workerCandidacies]));
    }

    private function turnedAway(callable $fn): void
    {
        try {
            $fn();
            $this->fail('A person with no place in the board race was accepted.');
        } catch (ConstitutionalViolation $e) {
            $this->assertNotSame('', $e->getMessage());
        }
    }

    private function refused(callable $fn): void
    {
        try {
            $fn();
            $this->fail('A person with no residency was accepted in a public race.');
        } catch (ConstitutionalViolation $e) {
            $this->assertStringContainsString('Art. I', $e->getMessage().' '.$e->citation);
        }
    }
}
