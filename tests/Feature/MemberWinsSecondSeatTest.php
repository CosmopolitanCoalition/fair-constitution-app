<?php

namespace Tests\Feature;

use App\Jobs\Elections\RunCountbackJob;
use App\Models\ClockTimer;
use App\Models\Election;
use App\Models\ElectionCertification;
use App\Models\LegislatureMember;
use App\Models\Term;
use App\Models\Vacancy;
use App\Services\CertificationService;
use App\Services\ClockService;
use App\Services\ElectionLifecycleService;
use App\Services\ReferendumService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Operator ruling 2026-12-19 (rubric member-wins-second-seat): a sitting member who wins a
 * special election for another seat of the same legislature loses the first seat at certification.
 *
 *   - the first seat ends with the reason won_another_seat, and its term row keeps its end date;
 *   - the new seat is written in the same certification, with the end date of the seat it fills;
 *   - the first seat opens its own vacancy through the one vacancy path, and its countback is queued;
 *   - the person holds exactly one current seat (the rule legislature_members_one_current);
 *   - the certified races and counts are not changed.
 *
 * Runs on the sqlite fixture connection (Flows/Concerns/CivicFlowFixture).
 */
class MemberWinsSecondSeatTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCivic(['election_races', 'tabulations', 'race_results', 'vacancies', 'clock_timers']);
        $this->mock(ClockService::class, function (MockInterface $m) {
            $m->shouldReceive('arm')->andReturnUsing(fn () => new ClockTimer);
            $m->shouldReceive('cancel')->andReturnTrue();
        });
        $this->mock(ReferendumService::class, fn (MockInterface $m) => $m->shouldReceive('certifyForElection')->andReturn([]));
        $this->mock(ElectionLifecycleService::class);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_winner_of_a_second_seat_loses_the_first_seat_at_certification(): void
    {
        Queue::fake();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active', 'term_ends_on' => '2030-06-01']);
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');

        // Ann sits in seat 1. Seat 2 (Bo) is vacated and a special election fills it.
        $seat = function (string $userId, int $no, string $status) use ($legislature, $place): array {
            $member = (string) Str::uuid();
            $term = (string) Str::uuid();
            DB::table('terms')->insert(['id' => $term, 'office_kind' => 'legislature_seat', 'office_type' => 'legislature_members', 'office_id' => $member,
                'holder_user_id' => $userId, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'term_class' => Term::CLASS_LOCKSTEP,
                'starts_on' => '2025-06-01', 'ends_on' => '2030-06-01',
                'status' => $status === 'seated' ? Term::STATUS_ACTIVE : Term::STATUS_VACATED]);
            DB::table('legislature_members')->insert(['id' => $member, 'legislature_id' => $legislature, 'user_id' => $userId, 'seat_type' => 'a',
                'seat_no' => $no, 'status' => $status, 'seated_on' => '2025-06-01', 'term_ends_on' => '2030-06-01', 'term_id' => $term]);

            return [$member, $term];
        };
        [$first, $firstTerm] = $seat((string) $ann->id, 1, 'seated');
        [$vacated] = $seat((string) $bo->id, 2, 'vacated');

        $vacancy = (string) Str::uuid();
        DB::table('vacancies')->insert(['id' => $vacancy, 'seat_type' => 'legislature_members', 'seat_id' => $vacated, 'legislature_id' => $legislature,
            'jurisdiction_id' => $place, 'status' => Vacancy::STATUS_SPECIAL_SCHEDULED, 'detected_at' => now(), 'declared_at' => now()]);
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'kind' => Election::KIND_SPECIAL,
            'status' => 'tabulating', 'vacancy_id' => $vacancy]);
        $race = (string) Str::uuid();
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_a',
            'seats' => 1, 'finalist_count' => 2, 'status' => 'tabulating']);
        $candidacy = (string) Str::uuid();
        DB::table('candidacies')->insert(['id' => $candidacy, 'election_id' => $election, 'race_id' => $race, 'user_id' => $ann->id,
            'status' => 'finalist', 'residency_attested_at' => now()]);
        $tabulation = (string) Str::uuid();
        DB::table('tabulations')->insert(['id' => $tabulation, 'race_id' => $race, 'kind' => 'initial', 'engine_version' => 'test', 'seats' => 1,
            'status' => 'complete', 'completed_at' => now(), 'record_hash' => str_repeat('a', 64)]);
        DB::table('race_results')->insert(['id' => (string) Str::uuid(), 'tabulation_id' => $tabulation, 'candidacy_id' => $candidacy,
            'round_elected' => 1, 'seat_no' => 1, 'vote_share_norm' => 1]);
        $countsBefore = [DB::table('tabulations')->get()->toJson(), DB::table('race_results')->get()->toJson()];

        $result = DB::transaction(fn () => app(CertificationService::class)->certify(
            Election::query()->findOrFail($election),
            (new ElectionCertification)->forceFill(['certified_at' => '2027-03-01 12:00:00']),
        ));

        // The first seat ended with its reason. Its term row keeps the planned end date.
        $old = DB::table('legislature_members')->where('id', $first)->sole();
        $this->assertSame(LegislatureMember::STATUS_VACATED, $old->status);
        $this->assertSame(LegislatureMember::REASON_WON_ANOTHER_SEAT, $old->vacancy_reason);
        $this->assertNotNull($old->vacated_at);
        $oldTerm = DB::table('terms')->where('id', $firstTerm)->sole();
        $this->assertSame(Term::STATUS_VACATED, $oldTerm->status);
        $this->assertStringStartsWith('2030-06-01', (string) $oldTerm->ends_on);

        // The new seat: the number and the end date of the seat it fills. One current seat.
        $current = DB::table('legislature_members')->where('legislature_id', $legislature)->where('user_id', $ann->id)
            ->whereIn('status', LegislatureMember::CURRENT_STATUSES)->get();
        $this->assertCount(1, $current);
        $this->assertSame(2, (int) $current[0]->seat_no);
        $this->assertStringStartsWith('2030-06-01', (string) $current[0]->term_ends_on);
        $this->assertSame($race, (string) $current[0]->elected_in_race_id);
        $this->assertStringStartsWith('2030-06-01', (string) DB::table('terms')->where('id', $current[0]->term_id)->value('ends_on'));

        // The special election's vacancy is filled. The first seat has its own vacancy, on the one path.
        $this->assertSame(Vacancy::STATUS_FILLED, DB::table('vacancies')->where('id', $vacancy)->value('status'));
        $opened = DB::table('vacancies')->where('seat_id', $first)->sole();
        $this->assertSame(Vacancy::STATUS_DECLARED, $opened->status);
        $this->assertSame('F-ELB-004', $opened->declared_via_form);
        Queue::assertPushed(RunCountbackJob::class, fn (RunCountbackJob $job) => $job->vacancyId === (string) $opened->id);
        $this->assertSame([[
            'user_id' => (string) $ann->id, 'ended_member_id' => $first, 'new_member_id' => (string) $current[0]->id, 'vacancy_id' => (string) $opened->id,
        ]], $result['first_seats_ended']);
        $declared = DB::table('audit_log')->where('event', 'vacancy.declared')->sole();
        $this->assertSame(LegislatureMember::REASON_WON_ANOTHER_SEAT, json_decode($declared->payload, true)['reason']);

        // The certified counts are not changed.
        $this->assertSame($countsBefore, [DB::table('tabulations')->get()->toJson(), DB::table('race_results')->get()->toJson()]);
    }

    public function test_a_winner_with_no_seat_ends_no_seat(): void
    {
        Queue::fake();
        $place = (string) Str::uuid();
        $legislature = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::random(4)]);
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active', 'term_ends_on' => '2030-06-01']);
        $cy = $this->person('Cy');
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'kind' => Election::KIND_SPECIAL,
            'status' => 'tabulating']);
        $race = (string) Str::uuid();
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_a',
            'seats' => 1, 'finalist_count' => 2, 'status' => 'tabulating']);
        $candidacy = (string) Str::uuid();
        DB::table('candidacies')->insert(['id' => $candidacy, 'election_id' => $election, 'race_id' => $race, 'user_id' => $cy->id,
            'status' => 'finalist', 'residency_attested_at' => now()]);
        $tabulation = (string) Str::uuid();
        DB::table('tabulations')->insert(['id' => $tabulation, 'race_id' => $race, 'kind' => 'initial', 'engine_version' => 'test', 'seats' => 1,
            'status' => 'complete', 'completed_at' => now(), 'record_hash' => str_repeat('b', 64)]);
        DB::table('race_results')->insert(['id' => (string) Str::uuid(), 'tabulation_id' => $tabulation, 'candidacy_id' => $candidacy,
            'round_elected' => 1, 'seat_no' => 1, 'vote_share_norm' => 1]);

        $result = app(CertificationService::class)->certify(Election::query()->findOrFail($election),
            (new ElectionCertification)->forceFill(['certified_at' => '2027-03-01 12:00:00']));

        $this->assertSame([], $result['first_seats_ended']);
        $this->assertSame(0, DB::table('vacancies')->count());
        Queue::assertNotPushed(RunCountbackJob::class);
        $this->assertSame(1, DB::table('legislature_members')->where('user_id', $cy->id)->count());
    }
}
