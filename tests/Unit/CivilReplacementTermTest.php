<?php

namespace Tests\Unit;

use App\Models\{AdminOffice, Appointment, AuditEntry, ChamberVote, Department, ElectionBoard, ElectionBoardMember, Legislature, PublicRecord, Term, User};
use App\Services\{AuditService, ChamberVoteService, CivilAppointmentService, ClockService, EnactmentService, PublicRecordService, RoleService, SettingsResolver};
use App\Services\Executive\BoardGovernorService;
use App\Services\Legislature\{ChamberActService, CommitteeService, ElectionBoardTransitionService};
use App\Support\RestOfTerm;
use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Work row W-1056 (operator ruling 2026-12-19, night, rubric replacement-term): "The replacement
 * serves the rest of the term, never a new full term." The rule "has to be uniform".
 *
 * The three civil seatings that have no seat row: an election board member, an admin office staff
 * member and a department civil officer. The REAL ChamberActService and BoardGovernorService seat
 * on disposable SQLite; the clock, the record and the roles are doubles.
 */
final class CivilReplacementTermTest extends TestCase
{
    private string $original;

    private ChamberActService $acts;

    private BoardGovernorService $governors;

    /** @var list<string> the body of each public record entry, in order */
    private array $published = [];

    /** @var list<array{string, string}> the term and the day each expiry clock was set for */
    private array $armed = [];

    private int $next = 500;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config(['database.connections.civil_term_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cga.demo_session_capture' => false]);
        DB::setDefaultConnection('civil_term_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());
        foreach ([AdminOffice::class, Appointment::class, Department::class, ElectionBoard::class, ElectionBoardMember::class,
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
        $settings->method('resolveInt')->willReturnCallback(fn ($place, $key, $fallback) => $key === 'civil_appointment_years' ? 10 : $fallback);
        $clocks = $this->createMock(ClockService::class);
        $clocks->method('arm')->willReturnCallback(function (...$args) {
            $this->armed[] = [(string) $args[3], $args[4]->toDateString()];

            return new \App\Models\ClockTimer;
        });
        $roles = $this->createMock(RoleService::class);
        $votes = $this->createMock(ChamberVoteService::class);
        $civil = new CivilAppointmentService($clocks);
        $this->app->instance(CivilAppointmentService::class, $civil);
        $this->governors = new BoardGovernorService($votes, $civil, $records, $audit, $settings, $clocks, $roles);
        $this->app->instance(BoardGovernorService::class, $this->governors);
        $this->acts = new ChamberActService($votes, $this->createMock(EnactmentService::class), $records, $this->createMock(CommitteeService::class),
            $this->createMock(ElectionBoardTransitionService::class), $settings, $clocks, $roles);

        Legislature::create(['id' => $this->id(3), 'jurisdiction_id' => $this->id(2), 'status' => 'active']);
        ElectionBoard::create(['id' => $this->id(10), 'jurisdiction_id' => $this->id(2), 'legislature_id' => $this->id(3), 'status' => 'forming']);
        AdminOffice::create(['id' => $this->id(11), 'legislature_id' => $this->id(3), 'status' => AdminOffice::STATUS_CREATED]);
        Department::create(['id' => $this->id(12), 'jurisdiction_id' => $this->id(2), 'name' => 'Water', 'status' => 'active']);
        foreach ([101, 102, 103, 104] as $n) {
            (new User)->forceFill(['id' => $this->id($n), 'name' => 'Officer '.$n])->save();
        }
    }

    protected function tearDown(): void
    {
        DB::purge('civil_term_fixture');
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    /** @return array<string, array{0: string, 1: int, 2: string}> the body type, the id of the body, the office kind */
    public static function seatings(): array
    {
        return [
            'an election board member' => ['election_boards', 10, 'election_board_member'],
            'an admin office staff member' => ['admin_offices', 11, 'admin_staff'],
            'a department civil officer' => ['departments', 12, 'civil_officer'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('seatings')]
    public function test_the_replacement_ends_on_the_end_date_of_the_term_that_was_cut_short(string $type, int $body, string $kind): void
    {
        $this->travelTo(now()->setDate(2027, 2, 1)->setTime(12, 0));
        $first = $this->seat($type, $body, 101);
        self::assertSame($kind, $first->office_kind);
        self::assertSame('2037-02-01', $first->ends_on->toDateString(), 'the first holder has the full ten years');
        self::assertNull($first->replaces_term_id);
        self::assertStringContainsString('(civil appointment, 10 years: ', end($this->published));
        // A second holder seated beside the first has a full term too: no term was cut short.
        $beside = $this->seat($type, $body, 104);
        self::assertSame('2037-02-01', $beside->ends_on->toDateString());

        // The first holder leaves three years later: the term moves its status and keeps its end date.
        $this->travelTo(now()->setDate(2030, 2, 1)->setTime(12, 0));
        $first->forceFill(['status' => Term::STATUS_VACATED])->save();

        // The replacement is seated in 2030 and serves to 2037, never to 2040.
        $second = $this->seat($type, $body, 102);
        self::assertSame('2030-02-01', $second->starts_on->toDateString());
        self::assertSame('2037-02-01', $second->ends_on->toDateString());
        self::assertSame((string) $first->id, (string) $second->replaces_term_id);
        self::assertSame([(string) $second->id, '2037-02-01'], end($this->armed), 'the expiry clock is set for the first end date');
        self::assertStringContainsString('(civil appointment, the rest of the term, to 2037-02-01: ', end($this->published));
        self::assertStringNotContainsString('years', end($this->published));
        self::assertSame('2037-02-01', $first->refresh()->ends_on->toDateString(), 'the end date of the cut term did not move');

        // One cut term gives one replacement: the next person seated has a full term.
        $extra = $this->seat($type, $body, 103);
        self::assertSame('2040-02-01', $extra->ends_on->toDateString());
        self::assertNull($extra->replaces_term_id);

        // A term that ran to its end is not carried: the next holder has a full term.
        $this->travelTo(now()->setDate(2037, 2, 2)->setTime(12, 0));
        $second->forceFill(['status' => Term::STATUS_COMPLETED])->save();
        $beside->forceFill(['status' => Term::STATUS_COMPLETED])->save();
        $after = $this->seat($type, $body, 101);
        self::assertSame('2047-02-02', $after->ends_on->toDateString());
        self::assertNull($after->replaces_term_id);
    }

    public function test_each_of_the_three_seatings_reads_the_carried_date_through_the_one_owner(): void
    {
        $root = dirname(__DIR__, 2);
        $acts = (string) file_get_contents($root.'/app/Services/Legislature/ChamberActService.php');
        $governors = (string) file_get_contents($root.'/app/Services/Executive/BoardGovernorService.php');
        self::assertSame(2, substr_count($acts, '\App\Support\RestOfTerm::openIn('));
        self::assertSame(2, substr_count($acts, "\\App\\Support\\RestOfTerm::end(\$starts, \$cut['ends_on'] ?? null, \$full)"));
        self::assertSame(1, substr_count($governors, '\App\Support\RestOfTerm::openIn('));
        self::assertSame(1, substr_count($governors, "\\App\\Support\\RestOfTerm::end(\$starts, \$cut['ends_on'] ?? null, \$full)"));
        // No seating of a civil appointment sets the end at the start plus the full years with no read of the cut term.
        self::assertStringNotContainsString('$ends = $starts->addYears($years);', $acts);
        self::assertStringNotContainsString('$ends = $starts->addYears($years);', $governors);

        // The earliest cut term is taken first; a term of another body is not read.
        $today = CarbonImmutable::parse('2030-02-01', 'UTC');
        foreach ([[1, '2036-01-01', Term::STATUS_REMOVED], [2, '2034-01-01', Term::STATUS_VACATED], [3, '2029-01-01', Term::STATUS_VACATED], [4, '2033-01-01', Term::STATUS_ACTIVE]] as [$n, $ends, $status]) {
            Term::create(['id' => $this->id(700 + $n), 'office_kind' => 'admin_staff', 'office_type' => 'appointments', 'office_id' => $this->id(800 + $n),
                'holder_user_id' => $this->id(101), 'jurisdiction_id' => $this->id(2), 'term_class' => Term::CLASS_CIVIL_APPOINTMENT,
                'starts_on' => '2026-01-01', 'ends_on' => $ends, 'status' => $status]);
        }
        $ids = [$this->id(801), $this->id(802), $this->id(803), $this->id(804)];
        self::assertSame(['term_id' => $this->id(702), 'ends_on' => '2034-01-01'], RestOfTerm::openIn('admin_staff', 'appointments', $ids, $today));
        self::assertSame(['term_id' => $this->id(701), 'ends_on' => '2036-01-01'], RestOfTerm::openIn('admin_staff', 'appointments', [$this->id(801), $this->id(803)], $today));
        self::assertNull(RestOfTerm::openIn('admin_staff', 'appointments', [$this->id(803), $this->id(804)], $today));
        self::assertNull(RestOfTerm::openIn('civil_officer', 'appointments', $ids, $today));
        self::assertSame('10 years', RestOfTerm::length($today->addYears(10), $today->addYears(10), 10));
        self::assertSame('the rest of the term, to 2034-01-01', RestOfTerm::length(CarbonImmutable::parse('2034-01-01', 'UTC'), $today->addYears(10), 10));
    }

    /** A consented appointment to the body, then the real seating. Returns the term it opened. */
    private function seat(string $type, int $body, int $nominee): Term
    {
        $id = $this->id($this->next++);
        Appointment::create(['id' => $id, 'appointable_type' => $type, 'appointable_id' => $this->id($body),
            'nominee_user_id' => $this->id($nominee), 'status' => Appointment::STATUS_NOMINATED]);
        $vote = (new ChamberVote)->forceFill(['id' => $this->id($this->next++), 'votable_type' => 'appointment_consent', 'votable_id' => $id]);
        DB::transaction(fn () => $this->acts->resolveConsentVote($vote, ChamberVote::OUTCOME_ADOPTED));

        return Term::query()->where('source_appointment_id', $id)->sole();
    }

    private function id(int $n): string
    {
        return sprintf('61000000-0000-4000-8000-%012d', $n);
    }
}
