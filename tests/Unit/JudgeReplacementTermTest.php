<?php

namespace Tests\Unit;

use App\Models\{Appointment, AuditEntry, ChamberVote, JudicialNomination, JudicialSeat, Judiciary, Legislature, PublicRecord, Term, User};
use App\Services\{AchievementService, AuditService, ChamberVoteService, CivilAppointmentService, ClockService, PublicRecordService, RoleService, SettingsResolver};
use App\Services\Judiciary\JudicialSeatService;
use App\Support\RestOfTerm;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Operator ruling 2026-12-19, night (rubric replacement-term, work row W-1004): "The replacement
 * serves the rest of the term, never a new full term. Uniform for judges, governors and boards."
 *
 * The judge. The REAL JudicialSeatService seats and reopens on disposable SQLite; the vote
 * service, the clock, the record and the roles are doubles. The governor is in
 * CgcGovernorWorkflowTest, the board member in BoardOwnerElectionSeatingTest, the closed account
 * in AccountCloseExportTest.
 */
final class JudgeReplacementTermTest extends TestCase
{
    private string $original;

    private JudicialSeatService $seats;

    /** @var list<string> the body of each public record entry, in order */
    private array $published = [];

    /** @var list<array{string, string}> the term and the day each expiry clock was set for */
    private array $armed = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.judge_term_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cga.demo_session_capture' => false]);
        DB::setDefaultConnection('judge_term_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach ([Appointment::class, ChamberVote::class, JudicialNomination::class, JudicialSeat::class, Judiciary::class,
            Legislature::class, Term::class, User::class] as $class) {
            $model = new $class;
            DB::connection()->getSchemaBuilder()->create($model->getTable(), function (Blueprint $t) use ($model) {
                foreach (array_unique([...$model->getFillable(), 'id', 'created_at', 'updated_at', 'deleted_at']) as $column) {
                    $column === 'id' ? $t->string('id')->unique() : $t->text($column)->nullable();
                }
            });
        }

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturn((new AuditEntry)->forceFill(['seq' => 1]));
        $records = $this->createMock(PublicRecordService::class);
        $records->method('publish')->willReturnCallback(function (...$args) {
            $this->published[] = (string) ($args[2] ?? '');

            return (new PublicRecord)->forceFill(['id' => $this->id(900)]);
        });
        $settings = $this->createMock(SettingsResolver::class);
        $settings->method('resolveInt')->willReturnCallback(fn ($place, $key, $fallback) => $key === 'judicial_appointment_years' ? 10 : $fallback);
        $clocks = $this->createMock(ClockService::class);
        $clocks->method('arm')->willReturnCallback(function (...$args) {
            $this->armed[] = [(string) $args[3], $args[4]->toDateString()];

            return new \App\Models\ClockTimer;
        });
        $achievements = $this->createMock(AchievementService::class);
        $this->app->instance(AchievementService::class, $achievements);
        $this->seats = new JudicialSeatService($this->createMock(ChamberVoteService::class), new CivilAppointmentService($clocks),
            $records, $audit, $settings, $clocks, $this->createMock(RoleService::class));

        Legislature::create(['id' => $this->id(3), 'jurisdiction_id' => $this->id(2), 'status' => 'active']);
        Judiciary::create(['id' => $this->id(4), 'jurisdiction_id' => $this->id(2), 'type' => Judiciary::TYPE_APPOINTED,
            'status' => Judiciary::STATUS_APPOINTED, 'source_legislature_id' => $this->id(3), 'judge_count' => 5]);
        JudicialSeat::create(['id' => $this->id(10), 'judiciary_id' => $this->id(4), 'seat_number' => 1,
            'seat_class' => JudicialSeat::CLASS_COMMITTEE_NOMINATED, 'status' => JudicialSeat::STATUS_VACANT]);
        foreach ([101, 102, 103] as $n) {
            (new User)->forceFill(['id' => $this->id($n), 'name' => 'Judge '.$n])->save();
        }
    }

    protected function tearDown(): void
    {
        DB::purge('judge_term_fixture');
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    public function test_the_replacement_of_a_judge_who_left_ends_on_the_end_date_of_the_term_that_was_cut_short(): void
    {
        $this->travelTo(now()->setDate(2027, 2, 1)->setTime(12, 0));
        $first = $this->consentAndSeat($this->id(10), 101, 1);
        $cut = Term::findOrFail($first['term_id']);
        self::assertSame('2037-02-01', $cut->ends_on->toDateString(), 'the first judge has the full ten years');
        // Work row W-1057: the record of a full term names its years.
        self::assertStringContainsString('(judicial appointment, 10 years: ', end($this->published));

        // The judge is removed three years later: the writes of OversightService (the seat closes,
        // the term moves its status and keeps its end date), then the real reopening of the seat.
        $this->travelTo(now()->setDate(2030, 2, 1)->setTime(12, 0));
        $cut->forceFill(['status' => Term::STATUS_REMOVED])->save();
        $closed = JudicialSeat::findOrFail($this->id(10));
        $closed->forceFill(['status' => JudicialSeat::STATUS_REMOVED, 'user_id' => null, 'term_id' => null])->save();
        $open = $this->seats->reopenSeat(Judiciary::findOrFail($this->id(4)), $closed);
        self::assertSame('2037-02-01', $open->rest_of_term_ends_on->toDateString());
        self::assertSame(JudicialSeat::CLASS_COMMITTEE_NOMINATED, $open->seat_class);

        // The replacement is seated in 2030 and serves to 2037, never to 2040.
        $second = $this->consentAndSeat((string) $open->id, 102, 2);
        $term = Term::findOrFail($second['term_id']);
        self::assertSame('2030-02-01', $term->starts_on->toDateString());
        self::assertSame('2037-02-01', $term->ends_on->toDateString());
        // Work row W-1057: the record of the replacement says the rest of the term and its end date, and no number of years.
        self::assertStringContainsString('(judicial appointment, the rest of the term, to 2037-02-01: ', end($this->published));
        self::assertStringNotContainsString('years', end($this->published));
        $seat = JudicialSeat::findOrFail($open->id);
        self::assertSame('2037-02-01', $seat->term_ends_on->toDateString());
        self::assertNull($seat->rest_of_term_ends_on);
        self::assertSame([(string) $term->id, '2037-02-01'], end($this->armed), 'the expiry clock is set for the first end date');
        self::assertSame('2037-02-01', $cut->refresh()->ends_on->toDateString(), 'the end date of the cut term did not move');

        // That term runs to its end: the seat that reopens carries nothing, and the next judge has a full term.
        $this->travelTo(now()->setDate(2037, 2, 1)->setTime(1, 0));
        $this->seats->expireJudicialTerm($term);
        self::assertSame(JudicialSeat::STATUS_TERM_ENDED, $seat->refresh()->status);
        $next = JudicialSeat::where('status', JudicialSeat::STATUS_VACANT)->sole();
        self::assertNull($next->rest_of_term_ends_on);
        $third = $this->consentAndSeat((string) $next->id, 103, 3);
        self::assertSame('2047-02-01', Term::findOrFail($third['term_id'])->ends_on->toDateString());
    }

    public function test_the_removal_of_a_judge_reopens_the_seat_through_the_one_owner_of_the_rule(): void
    {
        $root = dirname(__DIR__, 2);
        // Removal by the legislature reopens the appointed seat through reopenSeat, which carries the date.
        self::assertStringContainsString('->reopenSeat($judiciary, $seat)', (string) file_get_contents($root.'/app/Services/Legislature/OversightService.php'));
        $service = (string) file_get_contents($root.'/app/Services/Judiciary/JudicialSeatService.php');
        self::assertStringContainsString("'rest_of_term_ends_on' => \\App\\Support\\RestOfTerm::carry(\$closed->term_ends_on)", $service);
        // Both seatings (one judge, the whole bench) read the carried date.
        self::assertSame(2, substr_count($service, 'RestOfTerm::end($starts, $seat->rest_of_term_ends_on,'));

        // The rule itself: a date ahead is carried; the last day and a past day are not.
        $today = \Carbon\CarbonImmutable::parse('2030-02-01', 'UTC');
        self::assertSame('2037-02-01', RestOfTerm::carry('2037-02-01', $today));
        self::assertNull(RestOfTerm::carry('2030-02-01', $today));
        self::assertNull(RestOfTerm::carry('2029-12-31', $today));
        self::assertNull(RestOfTerm::carry(null, $today));
        self::assertSame('2040-02-01', RestOfTerm::end($today, null, $today->addYears(10))->toDateString());
        self::assertSame('2037-02-01', RestOfTerm::end($today, '2037-02-01', $today->addYears(10))->toDateString());
    }

    /** A nomination on the seat with its adopted consent vote, then the real seating. */
    private function consentAndSeat(string $seatId, int $nominee, int $n): array
    {
        $appointment = $this->id(200 + $n);
        $vote = $this->id(300 + $n);
        Appointment::create(['id' => $appointment, 'appointable_type' => 'judicial_seats', 'appointable_id' => $seatId,
            'nominee_user_id' => $this->id($nominee), 'nominated_via_form' => 'F-LEG-021', 'consent_vote_id' => $vote,
            'status' => Appointment::STATUS_NOMINATED]);
        JudicialSeat::whereKey($seatId)->update(['appointment_id' => $appointment, 'status' => JudicialSeat::STATUS_NOMINATED]);
        JudicialNomination::create(['id' => $this->id(400 + $n), 'judiciary_id' => $this->id(4), 'seat_id' => $seatId,
            'nominee_user_id' => $this->id($nominee), 'appointment_id' => $appointment, 'status' => JudicialNomination::STATUS_NOMINATED]);
        (new ChamberVote)->forceFill(['id' => $vote, 'votable_type' => 'appointment_consent', 'votable_id' => $appointment,
            'vote_type' => JudicialSeatService::CONSENT_VOTE_TYPE, 'vote_method' => ChamberVote::METHOD_YES_NO,
            'threshold_basis' => ChamberVote::BASIS_MAJORITY, 'stage' => ChamberVote::STAGE_FLOOR,
            'body_type' => ChamberVote::BODY_LEGISLATURE, 'body_id' => $this->id(3), 'legislature_id' => $this->id(3),
            'jurisdiction_id' => $this->id(2), 'status' => ChamberVote::STATUS_CLOSED, 'outcome' => ChamberVote::OUTCOME_ADOPTED])->save();

        return DB::transaction(fn () => $this->seats->seat(Appointment::findOrFail($appointment)));
    }

    private function id(int $n): string
    {
        return sprintf('60000000-0000-4000-8000-%012d', $n);
    }
}
