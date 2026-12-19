<?php

namespace Tests\Unit;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Controllers\Judiciary\CaseController;
use App\Models\AuditEntry;
use App\Models\CaseFiling;
use App\Models\CourtCase;
use App\Models\InstanceSettings;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Jurisdiction;
use App\Models\Panel;
use App\Models\PanelJudge;
use App\Models\PublicRecord;
use App\Models\User;
use App\Models\Verdict;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Judiciary\CaseFilingService;
use App\Services\Judiciary\CaseService;
use App\Services\PublicRecordService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * IO-1 case-lifecycle controls (operator ruling 2026-09-13). The real
 * handlers, controller, engine and CaseService drive paneled → heard →
 * deliberation → decided on a private in-memory SQLite fixture. No live world.
 */
final class CaseLifecycleControlsTest extends TestCase
{
    private string $original;

    private ConstitutionalEngine $engine;

    private CaseService $cases;

    /** Captures DB::transactionLevel() at each public-record publish. */
    private PublicRecordService $records;

    private array $publishLevels = [];

    private int $nextId = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config([
            'database.connections.case_controls_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cga.demo_session_capture' => false,
        ]);
        DB::setDefaultConnection('case_controls_fixture');
        self::assertSame('sqlite', DB::connection()->getDriverName());
        self::assertSame(':memory:', DB::connection()->getDatabaseName());

        // Generic tables: fillable + id/timestamps/deleted_at, all text/nullable.
        foreach ([CourtCase::class, Judiciary::class, Jurisdiction::class, JudicialSeat::class,
            Panel::class, PanelJudge::class, Verdict::class, \App\Models\JudgmentVote::class, \App\Models\DoubleJeopardyClaim::class, PublicRecord::class,
            InstanceSettings::class, User::class] as $class) {
            $model = new $class;
            DB::connection()->getSchemaBuilder()->create($model->getTable(), function (Blueprint $t) use ($model) {
                if ($model instanceof PublicRecord) {
                    $t->bigIncrements('seq');
                }
                foreach (array_unique([...$model->getFillable(), 'id', 'created_at', 'updated_at', 'deleted_at']) as $column) {
                    if ($column === 'id') {
                        $t->string('id')->unique();
                    } else {
                        $t->text($column)->nullable();
                    }
                }
            });
        }
        // The append-only docket: seq is the autoincrement PK, id is a uuid.
        DB::connection()->getSchemaBuilder()->create('case_filings', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->string('id')->nullable();
            foreach (['case_id', 'filing_form', 'filing_kind', 'filed_by_user_id', 'filed_by_role',
                'advocate_id', 'title', 'body', 'ruling', 'ruling_reason', 'accepted_at_state',
                'record_id', 'audit_seq'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamp('created_at')->nullable();
        });

        InstanceSettings::create(['instance_name' => 'Case controls fixture', 'instance_class' => 'production']);
        DB::table('jurisdictions')->insert(['id' => $this->id(1), 'name' => 'Court place']);
        Judiciary::create(['id' => $this->id(2), 'jurisdiction_id' => $this->id(1), 'court_name' => 'Civic court', 'type' => 'appointed', 'status' => 'appointed']);
        Judiciary::create(['id' => $this->id(3), 'jurisdiction_id' => $this->id(1), 'court_name' => 'Other court', 'type' => 'appointed', 'status' => 'appointed']);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturn((new AuditEntry)->forceFill(['seq' => 1]));

        $levels = &$this->publishLevels;
        $this->records = new class($audit, $levels) extends PublicRecordService {
            public function __construct(AuditService $audit, private array &$levels)
            {
                parent::__construct($audit);
            }

            public function publish(string $kind, string $title, ?string $body = null, array $attrs = []): PublicRecord
            {
                $this->levels[] = DB::transactionLevel();

                return parent::publish($kind, $title, $body, $attrs);
            }
        };

        $this->cases = new CaseService($this->records, $audit);
        $filings = new CaseFilingService($this->records, $audit);

        foreach ([CaseService::class => $this->cases, CaseFilingService::class => $filings,
            PublicRecordService::class => $this->records, AuditService::class => $audit] as $class => $instance) {
            $this->app->instance($class, $instance);
        }

        $roleGate = $this->createMock(ResolvesRoles::class);
        $roleGate->method('rolesFor')->willReturn(['R-19', 'R-20']);
        $this->engine = new ConstitutionalEngine($audit, new ConstitutionalValidator, $roleGate, $this->createMock(TrainingGateService::class));
    }

    protected function tearDown(): void
    {
        DB::purge('case_controls_fixture');
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    private function id(int $n): string
    {
        return sprintf('7a000000-0000-4000-8000-%012d', $n);
    }

    private function controller(): CaseController
    {
        return new CaseController($this->engine, $this->cases);
    }

    /** A seated judge of the given court. */
    private function judge(int $n, string $judiciaryId): User
    {
        $user = (new User)->forceFill(['id' => $this->id($n), 'name' => 'Judge '.$n, 'display_name' => 'Judge '.$n]);
        $user->save();
        JudicialSeat::create(['id' => $this->id(1000 + $n), 'judiciary_id' => $judiciaryId, 'user_id' => (string) $user->getKey(), 'seat_number' => $n, 'status' => 'seated']);

        return $user;
    }

    /**
     * A case with a panel and the given users seated on it.
     *
     * @param  list<User>  $panelists
     */
    private function makeCase(string $status, string $kind, int $panelSize, array $panelists): CourtCase
    {
        $case = CourtCase::create([
            'id' => $this->id($this->nextId++),
            'docket_no' => 'case-2026-'.($this->nextId),
            'judiciary_id' => $this->id(2),
            'jurisdiction_id' => $this->id(1),
            'kind' => $kind,
            'title' => 'State v. Fixture',
            'filed_via_form' => 'F-IND-017',
            'court_severity' => 'serious',
            'jury_entitled' => $kind === CourtCase::KIND_CRIMINAL,
            'status' => $status,
        ]);

        if ($panelists !== []) {
            $panel = Panel::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id,
                'judiciary_id' => $this->id(2), 'size' => $panelSize, 'is_en_banc' => false, 'status' => 'seated']);
            $case->forceFill(['panel_id' => (string) $panel->id])->save();
            foreach ($panelists as $user) {
                PanelJudge::create(['id' => $this->id($this->nextId++), 'panel_id' => (string) $panel->id,
                    'judicial_seat_id' => $this->id(1000 + (int) substr((string) $user->getKey(), -3)),
                    'user_id' => (string) $user->getKey(), 'status' => PanelJudge::STATUS_SEATED, 'screening_result' => PanelJudge::SCREENING_CLEARED]);
            }
        }

        return $case->refresh();
    }

    private function req(User $actor, array $data): Request
    {
        $r = Request::create('/', 'POST', $data);
        $r->setUserResolver(fn () => $actor);

        return $r;
    }

    private function refused(callable $action): void
    {
        try {
            $action();
            self::fail('Expected a constitutional refusal.');
        } catch (ConstitutionalViolation $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    // -------------------------------------------------------------------------

    public function test_panel_judges_drive_hearing_deliberation_and_each_records_a_vote(): void
    {
        // Operator ruling 2026-12-19: each judge of the panel records a vote; the app counts.
        $judges = [$this->judge(11, $this->id(2)), $this->judge(12, $this->id(2)), $this->judge(13, $this->id(2))];
        $case = $this->makeCase(CourtCase::STATUS_PANELED, CourtCase::KIND_CRIMINAL, 3, $judges);
        $controller = $this->controller();

        $controller->hearing($this->req($judges[0], []), $case->fresh());
        self::assertSame(CourtCase::STATUS_HEARD, $case->fresh()->status);

        $controller->deliberation($this->req($judges[0], []), $case->fresh());
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);

        $this->publishLevels = [];
        $controller->verdict($this->req($judges[0], ['outcome' => 'guilty', 'summary' => 'Guilty on all counts.']), $case->fresh());
        // A typed count is ignored: one vote of three decides nothing.
        $controller->verdict($this->req($judges[1], ['outcome' => 'guilty', 'panel_vote_for' => 3, 'panel_vote_against' => 0]), $case->fresh());
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
        // A judge votes once.
        $this->refused(fn () => $controller->verdict($this->req($judges[1], ['outcome' => 'not_guilty']), $case->fresh()));
        $controller->verdict($this->req($judges[2], ['outcome' => 'not_guilty']), $case->fresh());

        $case->refresh();
        self::assertSame(CourtCase::STATUS_DECIDED, $case->status);
        self::assertTrue((bool) $case->double_jeopardy_locked, 'A criminal verdict locks double jeopardy (Art. II §8).');
        $verdict = Verdict::query()->where('case_id', (string) $case->id)->firstOrFail();
        self::assertSame(['guilty', 2, 1], [$verdict->outcome, (int) $verdict->panel_vote_for, (int) $verdict->panel_vote_against]);
        self::assertSame('Guilty on all counts.', $verdict->summary);
        self::assertTrue((bool) $verdict->double_jeopardy_flag);
        self::assertSame(3, \App\Models\JudgmentVote::query()->where('case_id', (string) $case->id)->count());
        // The verdict write ran inside a transaction (the case-row lock frame).
        self::assertGreaterThanOrEqual(1, (int) end($this->publishLevels));
    }

    public function test_non_judge_and_judge_of_another_court_are_refused_with_no_write(): void
    {
        $outsider = (new User)->forceFill(['id' => $this->id(20), 'name' => 'Citizen', 'display_name' => 'Citizen']);
        $outsider->save();
        $otherCourtJudge = $this->judge(21, $this->id(3)); // seated on a DIFFERENT court
        $panelJudge = $this->judge(22, $this->id(2));
        $case = $this->makeCase(CourtCase::STATUS_PANELED, CourtCase::KIND_CRIMINAL, 3, [$panelJudge]);
        $controller = $this->controller();

        $this->refused(fn () => $controller->hearing($this->req($outsider, []), $case->fresh()));
        $this->refused(fn () => $controller->hearing($this->req($otherCourtJudge, []), $case->fresh()));
        self::assertSame(CourtCase::STATUS_PANELED, $case->fresh()->status, 'A refused advance writes nothing.');
        self::assertSame(0, CaseFiling::query()->where('case_id', (string) $case->id)->count());
    }

    public function test_a_seated_judge_not_on_the_panel_cannot_vote_on_the_judgment(): void
    {
        $panel = [$this->judge(31, $this->id(2)), $this->judge(33, $this->id(2)), $this->judge(34, $this->id(2))];
        $offPanel = $this->judge(32, $this->id(2)); // seated on the court, NOT on this panel
        $case = $this->makeCase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CRIMINAL, 3, $panel);
        $controller = $this->controller();

        $this->refused(fn () => $controller->verdict($this->req($offPanel, ['outcome' => 'guilty']), $case->fresh()));
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
        self::assertSame(0, \App\Models\JudgmentVote::query()->count());
    }

    public function test_second_hearing_order_and_a_vote_after_the_judgment_are_refused_by_the_state_machine(): void
    {
        $judges = [$this->judge(41, $this->id(2)), $this->judge(42, $this->id(2)), $this->judge(43, $this->id(2))];
        $case = $this->makeCase(CourtCase::STATUS_HEARD, CourtCase::KIND_CRIMINAL, 3, $judges);
        $controller = $this->controller();

        // heard → heard is not a legal edge.
        $this->refused(fn () => $controller->hearing($this->req($judges[0], []), $case->fresh()));

        $controller->deliberation($this->req($judges[0], []), $case->fresh());
        // One guilty, two not guilty: the majority carries not guilty.
        $controller->verdict($this->req($judges[0], ['outcome' => 'guilty']), $case->fresh());
        $controller->verdict($this->req($judges[1], ['outcome' => 'not_guilty']), $case->fresh());
        $controller->verdict($this->req($judges[2], ['outcome' => 'not_guilty']), $case->fresh());
        self::assertSame(CourtCase::STATUS_DECIDED, $case->fresh()->status);
        $verdict = Verdict::query()->where('case_id', (string) $case->id)->firstOrFail();
        self::assertSame(['not_guilty', 1, 2], [$verdict->outcome, (int) $verdict->panel_vote_for, (int) $verdict->panel_vote_against]);

        // The case is decided: no further vote is taken.
        $this->refused(fn () => $controller->verdict($this->req($judges[0], ['outcome' => 'not_guilty']), $case->fresh()));
        self::assertSame(1, Verdict::query()->where('case_id', (string) $case->id)->count());
    }

    public function test_a_panel_that_is_not_full_takes_no_vote_and_an_unlawful_outcome_is_refused(): void
    {
        $judge = $this->judge(51, $this->id(2));
        // The panel has three seats and one seated judge.
        $case = $this->makeCase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CRIMINAL, 3, [$judge]);
        $this->refused(fn () => $this->controller()->verdict($this->req($judge, ['outcome' => 'guilty']), $case->fresh()));
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);

        $full = [$this->judge(61, $this->id(2)), $this->judge(62, $this->id(2)), $this->judge(63, $this->id(2))];
        $case = $this->makeCase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CRIMINAL, 3, $full);
        // A criminal case is guilty or not guilty.
        $this->refused(fn () => $this->controller()->verdict($this->req($full[0], ['outcome' => 'liable']), $case->fresh()));
        self::assertSame(0, \App\Models\JudgmentVote::query()->count());
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
    }

    public function test_the_service_still_refuses_a_count_that_does_not_sum_or_does_not_carry(): void
    {
        // CaseService::recordVerdict keeps its own rules for the count the app gives it.
        $judge = $this->judge(64, $this->id(2));
        $case = $this->makeCase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CRIMINAL, 3, [$judge]);

        $this->refused(fn () => $this->cases->recordVerdict($case->fresh(), [
            'decided_by' => 'panel', 'outcome' => 'guilty', 'panel_vote_for' => 2, 'panel_vote_against' => 0,
        ]));
        // 1 for, 2 against: the majority is negative; a guilty outcome contradicts it.
        $this->refused(fn () => $this->cases->recordVerdict($case->fresh(), [
            'decided_by' => 'panel', 'outcome' => 'guilty', 'panel_vote_for' => 1, 'panel_vote_against' => 2,
        ]));
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
    }

    public function test_jury_verdict_without_unanimity_is_refused(): void
    {
        $judge = $this->judge(71, $this->id(2));
        $case = $this->makeCase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CRIMINAL, 3, [$judge]);
        // The jury sat (markJuryEmpaneled is the live path; the fixture sets the
        // fact directly), so decided_by=jury is lawful for this case.
        $case->forceFill(['jury_id' => $this->id(7900)])->save();

        // The judges of the panel do not vote on a case its jury decides (ruling 2026-12-19).
        $this->refused(fn () => $this->controller()->verdict($this->req($judge, ['outcome' => 'guilty']), $case->fresh()));

        $this->refused(fn () => $this->cases->recordVerdict($case->fresh(), [
            'decided_by' => 'jury', 'outcome' => 'guilty', 'jury_unanimous' => false,
        ]));

        // A unanimous jury verdict is recorded.
        $this->cases->recordVerdict($case->fresh(), [
            'decided_by' => 'jury', 'outcome' => 'not_guilty', 'jury_unanimous' => true,
        ]);
        self::assertSame(CourtCase::STATUS_DECIDED, $case->fresh()->status);
        self::assertSame('not_guilty', Verdict::query()->where('case_id', (string) $case->id)->firstOrFail()->outcome);
    }

    public function test_jury_verdict_on_a_case_with_no_jury_is_refused(): void
    {
        // A criminal case can reach deliberation with the jury waived, and a
        // civil case never seats a jury; a jury verdict must not be recordable
        // on either — a null jury_id proves no jury sat. Without this guard the
        // panel majority math is bypassable and a jury unanimity is fabricated.
        $judge = $this->judge(72, $this->id(2));
        $case = $this->makeCase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CRIMINAL, 3, [$judge]);
        self::assertNull($case->jury_id, 'This case never empaneled a jury.');

        $this->refused(fn () => $this->cases->recordVerdict($case->fresh(), [
            'decided_by' => 'jury', 'outcome' => 'guilty', 'jury_unanimous' => true,
        ]));
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
    }

    public function test_dismissal_works_from_filed_and_from_accepted_and_is_refused_later(): void
    {
        $judge = $this->judge(81, $this->id(2));
        $controller = $this->controller();

        $filed = $this->makeCase(CourtCase::STATUS_FILED, CourtCase::KIND_CIVIL, 3, []);
        $controller->dismissal($this->req($judge, ['reason' => 'Not justiciable.']), $filed->fresh());
        self::assertSame(CourtCase::STATUS_DISMISSED, $filed->fresh()->status);

        $accepted = $this->makeCase(CourtCase::STATUS_ACCEPTED, CourtCase::KIND_CIVIL, 3, []);
        $controller->dismissal($this->req($judge, ['reason' => 'Withdrawn by the parties.']), $accepted->fresh());
        self::assertSame(CourtCase::STATUS_DISMISSED, $accepted->fresh()->status);

        // A dismissal without a reason is refused.
        $another = $this->makeCase(CourtCase::STATUS_FILED, CourtCase::KIND_CIVIL, 3, []);
        $this->refused(fn () => $controller->dismissal($this->req($judge, ['reason' => '']), $another->fresh()));

        // A paneled case is past the dismissal window.
        $paneled = $this->makeCase(CourtCase::STATUS_PANELED, CourtCase::KIND_CIVIL, 3, [$judge]);
        $this->refused(fn () => $controller->dismissal($this->req($judge, ['reason' => 'Too late.']), $paneled->fresh()));
    }

    public function test_ruling_appends_a_follow_up_filing_with_ruling_and_reason(): void
    {
        $judge = $this->judge(91, $this->id(2));
        $case = $this->makeCase(CourtCase::STATUS_HEARD, CourtCase::KIND_CRIMINAL, 3, [$judge]);

        // Ruling 2026-12-19: a ruling names a motion or evidence filing of the case. None exists.
        $this->refused(fn () => $this->controller()->ruling($this->req($judge, [
            'filing_kind' => 'motion', 'ruling' => 'granted', 'ruling_reason' => 'The motion is well founded.',
        ]), $case->fresh()));
        self::assertSame(0, CaseFiling::query()->where('case_id', (string) $case->id)->count());

        $motion = $this->id(9100);
        DB::table('case_filings')->insert(['id' => $motion, 'case_id' => (string) $case->id, 'filing_form' => 'F-ADV-002', 'filing_kind' => 'motion', 'title' => 'Motion to compel']);
        // A filing of another case is not a filing of this case.
        $this->refused(fn () => $this->controller()->ruling($this->req($judge, [
            'filing_kind' => 'motion', 'ruling' => 'granted', 'ruling_reason' => 'x', 'references_filing_id' => $this->id(9999),
        ]), $case->fresh()));

        $this->controller()->ruling($this->req($judge, [
            'filing_kind' => 'motion', 'ruling' => 'granted', 'ruling_reason' => 'The motion is well founded.', 'references_filing_id' => $motion,
        ]), $case->fresh());

        $filing = CaseFiling::query()->where('case_id', (string) $case->id)->where('filing_kind', 'motion')->whereNotNull('ruling')->firstOrFail();
        self::assertSame('granted', $filing->ruling);
        self::assertSame('The motion is well founded.', $filing->ruling_reason);
        self::assertSame('F-JDG-014', $filing->filing_form);
        self::assertSame('Ruling on filing '.$motion, $filing->body);

        // An unknown ruling value is refused.
        $this->refused(fn () => $this->controller()->ruling($this->req($judge, [
            'filing_kind' => 'motion', 'ruling' => 'maybe', 'ruling_reason' => 'x',
        ]), $case->fresh()));
    }

    public function test_a_judge_of_the_court_who_is_not_on_the_panel_files_no_order_and_no_ruling(): void
    {
        // Operator ruling 2026-12-19 (rubric court-order-panel-seat).
        $panelJudge = $this->judge(95, $this->id(2));
        $offPanel = $this->judge(96, $this->id(2)); // seated on the court, NOT on this panel
        // Ruling 2026-12-19 (panel-odd): an open seat of a panel is filled from the other judges of
        // the court. So the panel of this fixture is full: three judges for a panel of three.
        $full = [$panelJudge, $this->judge(97, $this->id(2)), $this->judge(98, $this->id(2))];
        $controller = $this->controller();
        $refusedWithCitation = function (callable $action): void {
            try {
                $action();
                self::fail('Expected a constitutional refusal.');
            } catch (ConstitutionalViolation $e) {
                self::assertStringContainsString('panel of THIS case (Art. IV §4)', $e->getMessage());
            }
        };

        // F-JDG-011: the hearing order.
        $case = $this->makeCase(CourtCase::STATUS_PANELED, CourtCase::KIND_CIVIL, 3, $full);
        $refusedWithCitation(fn () => $controller->hearing($this->req($offPanel, []), $case->fresh()));
        self::assertSame(CourtCase::STATUS_PANELED, $case->fresh()->status);
        $controller->hearing($this->req($panelJudge, []), $case->fresh());
        self::assertSame(CourtCase::STATUS_HEARD, $case->fresh()->status);

        // F-JDG-014: the ruling on a motion of the case.
        DB::table('case_filings')->insert(['id' => $this->id(9500), 'case_id' => (string) $case->id, 'filing_form' => 'F-ADV-002', 'filing_kind' => 'motion', 'title' => 'Motion']);
        $ruling = ['filing_kind' => 'motion', 'ruling' => 'denied', 'ruling_reason' => 'No ground.', 'references_filing_id' => $this->id(9500)];
        $refusedWithCitation(fn () => $controller->ruling($this->req($offPanel, $ruling), $case->fresh()));
        self::assertSame(0, CaseFiling::query()->where('case_id', (string) $case->id)->whereNotNull('ruling')->count());
        $controller->ruling($this->req($panelJudge, $ruling), $case->fresh());
        self::assertSame(1, CaseFiling::query()->where('case_id', (string) $case->id)->whereNotNull('ruling')->count());

        // F-JDG-012: the deliberation order.
        $refusedWithCitation(fn () => $controller->deliberation($this->req($offPanel, []), $case->fresh()));
        self::assertSame(CourtCase::STATUS_HEARD, $case->fresh()->status);
        $controller->deliberation($this->req($panelJudge, []), $case->fresh());
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);

        // The path that starts a case is unchanged: a seated judge of the court dismisses a filed case.
        $filed = $this->makeCase(CourtCase::STATUS_FILED, CourtCase::KIND_CIVIL, 3, []);
        $controller->dismissal($this->req($offPanel, ['reason' => 'Not justiciable.']), $filed->fresh());
        self::assertSame(CourtCase::STATUS_DISMISSED, $filed->fresh()->status);
    }
}
