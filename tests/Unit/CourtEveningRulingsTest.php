<?php

namespace Tests\Unit;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Controllers\Judiciary\CaseController;
use App\Models\Advocate;
use App\Models\AuditEntry;
use App\Models\CaseAdvocateJoinder;
use App\Models\CaseParty;
use App\Models\CourtCase;
use App\Models\DoubleJeopardyClaim;
use App\Models\DoubleJeopardyClaimVote;
use App\Models\InstanceSettings;
use App\Models\JudgmentVote;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Jurisdiction;
use App\Models\Jury;
use App\Models\JuryMember;
use App\Models\JuryVote;
use App\Models\Opinion;
use App\Models\OpinionLawLink;
use App\Models\Panel;
use App\Models\PanelJudge;
use App\Models\PublicRecord;
use App\Models\User;
use App\Models\Verdict;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Judiciary\AppealPeriod;
use App\Services\Judiciary\CaseFilingService;
use App\Services\Judiciary\CaseService;
use App\Services\Judiciary\JudgmentVotes;
use App\Services\Judiciary\PanelService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The court rulings of the evening of 2026-12-19 (typed), on a private in-memory SQLite fixture.
 * The real handlers, the engine, CaseController and the court services run. No live world.
 *
 *   W-0982  the time to appeal a closed case is a setting: no limit, inside the limit, after it.
 *   W-0979  a double jeopardy claim: sustained, refused, a person with no standing refused,
 *           a claim that waits stops the vote on the verdict, and an acquittal is never vacated.
 *   W-0981  the three orders for a jury that does not agree.
 *   W-0980  a judge who leaves the court is replaced before a vote; with no other judge the
 *           panel does not vote.
 *   W-1008  (night) a double jeopardy claim is taken before the close, also after the verdict,
 *           on each kind of case that can punish a person; the panel decides.
 *   W-1009  (night) a barred appeal, or one that affirms, sets the first case to verdict stands.
 *   W-1007  (night) the three orders also cover a juror who has not voted after the time the
 *           judge set.
 *   W-1059  a jury with no time from the judge takes the default days of the setting.
 *   W-1058  a case whose appeal ended before the change reads "verdict stands" when it is read.
 */
final class CourtEveningRulingsTest extends TestCase
{
    use \Tests\Concerns\AchievementSchema;

    private string $original;

    private ConstitutionalEngine $engine;

    private CaseService $cases;

    private object $settings;

    private int $nextId = 5000;

    protected function setUp(): void
    {
        parent::setUp();
        $this->original = DB::getDefaultConnection();
        config([
            'database.connections.evening_fixture' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'cga.demo_session_capture' => false,
        ]);
        DB::setDefaultConnection('evening_fixture');
        $this->createAchievementTables();
        self::assertSame('sqlite', DB::connection()->getDriverName());

        $schema = DB::connection()->getSchemaBuilder();
        foreach ([CourtCase::class, Judiciary::class, Jurisdiction::class, JudicialSeat::class,
            Panel::class, PanelJudge::class, Verdict::class, Opinion::class, OpinionLawLink::class,
            CaseParty::class, PublicRecord::class, InstanceSettings::class, User::class, Advocate::class,
            CaseAdvocateJoinder::class, Jury::class, JuryMember::class, JuryVote::class, JudgmentVote::class,
            DoubleJeopardyClaim::class, DoubleJeopardyClaimVote::class] as $class) {
            $model = new $class;
            $schema->create($model->getTable(), function (Blueprint $t) use ($model) {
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
        $schema->create('case_filings', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->string('id')->nullable();
            foreach (['case_id', 'filing_form', 'filing_kind', 'filed_by_user_id', 'filed_by_role',
                'advocate_id', 'title', 'body', 'ruling', 'ruling_reason', 'accepted_at_state',
                'record_id', 'audit_seq'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('residency_confirmations', function (Blueprint $t) {
            $t->string('user_id');
            $t->string('jurisdiction_id');
            $t->boolean('is_active')->default(true);
        });

        InstanceSettings::create(['instance_name' => 'Evening fixture', 'instance_class' => 'production']);
        DB::table('jurisdictions')->insert(['id' => $this->id(1), 'name' => 'Court place']);
        Judiciary::create(['id' => $this->id(2), 'jurisdiction_id' => $this->id(1), 'court_name' => 'Trial court', 'type' => 'appointed', 'status' => 'appointed']);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturn((new AuditEntry)->forceFill(['seq' => 1]));

        // The time to appeal: the fixture answers the setting, so no place tree is read.
        $this->settings = new class extends SettingsResolver
        {
            public ?int $days = null;

            /** The default days for the vote of a jury in force for the place, or null (row W-1059). */
            public ?int $juryDays = null;

            public function resolve(string $jurisdictionId, string $column): mixed
            {
                return match ($column) {
                    AppealPeriod::SETTING => $this->days,
                    \App\Services\Judiciary\JuryVotes::DEFAULT_SETTING => $this->juryDays,
                    default => null,
                };
            }
        };

        $this->cases = new CaseService(new PublicRecordService($audit), $audit);
        $filings = new CaseFilingService(new PublicRecordService($audit), $audit);

        foreach ([CaseService::class => $this->cases, CaseFilingService::class => $filings,
            AuditService::class => $audit, SettingsResolver::class => $this->settings,
            RoleService::class => $this->createMock(RoleService::class)] as $class => $instance) {
            $this->app->instance($class, $instance);
        }

        $roleGate = $this->createMock(ResolvesRoles::class);
        // Every fixture actor holds the roles. The party check and the seat check are the gates under test.
        $roleGate->method('rolesFor')->willReturn(['R-03', 'R-21', 'R-19', 'R-20']);
        $this->engine = new ConstitutionalEngine($audit, new ConstitutionalValidator, $roleGate, $this->createMock(TrainingGateService::class));
    }

    protected function tearDown(): void
    {
        DB::purge('evening_fixture');
        DB::setDefaultConnection($this->original);
        parent::tearDown();
    }

    private function id(int $n): string
    {
        return sprintf('7e000000-0000-4000-8000-%012d', $n);
    }

    private function controller(): CaseController
    {
        return new CaseController($this->engine, $this->cases);
    }

    private function user(int $n): User
    {
        $u = (new User)->forceFill(['id' => $this->id($n), 'name' => 'Person '.$n, 'display_name' => 'Person '.$n]);
        $u->save();

        return $u;
    }

    private function judge(int $n): User
    {
        $u = $this->user($n);
        JudicialSeat::create(['id' => $this->id(9000 + $n), 'judiciary_id' => $this->id(2), 'user_id' => (string) $u->getKey(), 'seat_number' => $n, 'status' => 'seated']);

        return $u;
    }

    /** @param  list<User>  $parties */
    private function kase(string $status, string $kind, array $accused = [], array $more = []): CourtCase
    {
        $case = CourtCase::create(array_merge([
            'id' => $this->id($this->nextId++),
            'docket_no' => 'case-2026-'.$this->nextId,
            'judiciary_id' => $this->id(2),
            'jurisdiction_id' => $this->id(1),
            'kind' => $kind,
            'title' => 'State v. Fixture',
            'filed_via_form' => 'F-IND-017',
            'court_severity' => 'moderate',
            'status' => $status,
            'double_jeopardy_locked' => false,
        ], $more));
        foreach ($accused as $u) {
            CaseParty::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id, 'status' => CaseParty::STATUS_ACTIVE,
                'party_role' => $kind === CourtCase::KIND_CRIMINAL ? CaseParty::ROLE_ACCUSED : CaseParty::ROLE_PLAINTIFF,
                'party_type' => CaseParty::TYPE_INDIVIDUAL, 'party_user_id' => (string) $u->getKey()]);
        }

        return $case->refresh();
    }

    /** Seats a panel of the given judges on the case. The first judge presides. */
    private function panel(CourtCase $case, array $judges): Panel
    {
        $panel = Panel::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id, 'judiciary_id' => $this->id(2),
            'size' => count($judges), 'is_en_banc' => false, 'severity_basis' => 'moderate', 'draw_seed' => 'seed', 'status' => 'seated']);
        foreach ($judges as $i => $j) {
            $seat = JudicialSeat::query()->where('user_id', (string) $j->getKey())->firstOrFail();
            PanelJudge::create(['id' => $this->id($this->nextId++), 'panel_id' => (string) $panel->id, 'judicial_seat_id' => (string) $seat->id,
                'user_id' => (string) $j->getKey(), 'is_presiding' => $i === 0, 'screening_result' => 'cleared', 'status' => PanelJudge::STATUS_SEATED]);
        }
        $case->forceFill(['panel_id' => (string) $panel->id])->save();

        return $panel;
    }

    private function req(?User $actor, array $data = []): Request
    {
        $r = Request::create('/', 'POST', $data);
        $r->setUserResolver(fn () => $actor);

        return $r;
    }

    private function refused(callable $action): string
    {
        try {
            $action();
        } catch (ConstitutionalViolation $e) {
            self::assertNotSame('', $e->getMessage());

            return $e->getMessage();
        }
        self::fail('Expected a constitutional refusal.');
    }

    // ------------------------------------------------------------------ W-0982 the time to appeal

    private function closedCase(User $party, int $daysAgo): CourtCase
    {
        $case = $this->kase(CourtCase::STATUS_CLOSED, CourtCase::KIND_CIVIL, [$party], ['closed_at' => now()->subDays($daysAgo)]);
        Verdict::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id, 'decided_by' => 'panel', 'outcome' => 'liable', 'double_jeopardy_flag' => false]);

        return $case;
    }

    public function test_with_no_limit_a_case_closed_long_ago_is_appealed(): void
    {
        $party = $this->user(11);
        $case = $this->closedCase($party, 4000);

        self::assertNull(app(AppealPeriod::class)->lastDay($case), 'The default is no limit: there is no last day.');
        $this->controller()->appeal($this->req($party, ['grounds' => 'The ruling misread the law.']), $case);

        self::assertSame(CourtCase::STATUS_APPEALED, $case->fresh()->status);
        self::assertSame(1, CourtCase::query()->where('appeal_of_case_id', (string) $case->id)->count());
    }

    public function test_an_appeal_inside_the_period_opens(): void
    {
        $this->settings->days = 30;
        $party = $this->user(12);
        $case = $this->closedCase($party, 10);

        self::assertSame(now()->subDays(10)->addDays(30)->toDateString(), app(AppealPeriod::class)->lastDay($case)->toDateString());
        $this->controller()->appeal($this->req($party, ['grounds' => 'The ruling misread the law.']), $case);

        self::assertSame(CourtCase::STATUS_APPEALED, $case->fresh()->status);
    }

    public function test_an_appeal_after_the_period_is_refused_and_the_reason_names_the_value(): void
    {
        $this->settings->days = 30;
        $party = $this->user(13);
        $case = $this->closedCase($party, 40);

        $why = $this->refused(fn () => $this->controller()->appeal($this->req($party, ['grounds' => 'The ruling misread the law.']), $case));

        self::assertStringContainsString('30 days', $why, 'The reason names the appeal period in force.');
        self::assertStringContainsString(now()->subDays(10)->toDateString(), $why, 'The reason names the last day.');
        self::assertSame(CourtCase::STATUS_CLOSED, $case->fresh()->status, 'A refused appeal writes nothing.');
        self::assertSame(0, CourtCase::query()->where('appeal_of_case_id', (string) $case->id)->count());
    }

    public function test_zero_days_reads_as_no_limit(): void
    {
        $this->settings->days = 0;
        $case = $this->closedCase($this->user(14), 900);

        self::assertNull(app(AppealPeriod::class)->daysFor($case));
        self::assertFalse(app(AppealPeriod::class)->hasEnded($case));
    }

    // ------------------------------------------------------------------ W-0979 double jeopardy claim

    /** @return array{0: CourtCase, 1: User, 2: list<User>} */
    private function criminalWithPanel(string $status = CourtCase::STATUS_HEARD): array
    {
        $accused = $this->user(21);
        $judges = [$this->judge(31), $this->judge(32), $this->judge(33)];
        $case = $this->kase($status, CourtCase::KIND_CRIMINAL, [$accused]);
        $this->panel($case, $judges);

        return [$case->refresh(), $accused, $judges];
    }

    public function test_a_sustained_claim_ends_the_case_with_a_record(): void
    {
        [$case, $accused, $judges] = $this->criminalWithPanel();

        $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'The court acquitted me of this act in case 2025-7.']), $case);
        $claim = DoubleJeopardyClaim::query()->where('case_id', (string) $case->id)->firstOrFail();
        self::assertSame('pending', $claim->status);

        $this->controller()->doubleJeopardyVote($this->req($judges[0], ['decision' => 'sustain']), $case->fresh());
        $this->controller()->doubleJeopardyVote($this->req($judges[1], ['decision' => 'refuse']), $case->fresh());
        self::assertSame('pending', $claim->fresh()->status, 'The claim waits for every judge of the panel.');
        self::assertSame(CourtCase::STATUS_HEARD, $case->fresh()->status);
        $this->controller()->doubleJeopardyVote($this->req($judges[2], ['decision' => 'sustain']), $case->fresh());

        $claim->refresh();
        self::assertSame('sustained', $claim->status);
        self::assertSame(2, (int) $claim->votes_for);
        self::assertSame(1, (int) $claim->votes_against);
        self::assertSame(CourtCase::STATUS_DISMISSED, $case->fresh()->status, 'The barred case has ended.');
        self::assertTrue(PublicRecord::query()->where('title', 'like', '%Double jeopardy claim sustained%')->exists());
        self::assertTrue(PublicRecord::query()->where('title', 'like', 'Case ended, barred by double jeopardy%')->exists());
        self::assertSame(1, DB::table('case_filings')->where('filing_form', 'F-JDG-019')->count());
    }

    public function test_a_refused_claim_leaves_the_case_as_it_was(): void
    {
        [$case, $accused, $judges] = $this->criminalWithPanel();

        $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'I was tried for this act before.']), $case);
        foreach ($judges as $i => $judge) {
            $this->controller()->doubleJeopardyVote($this->req($judge, ['decision' => $i === 0 ? 'sustain' : 'refuse']), $case->fresh());
        }

        self::assertSame('refused', DoubleJeopardyClaim::query()->where('case_id', (string) $case->id)->value('status'));
        self::assertSame(CourtCase::STATUS_HEARD, $case->fresh()->status, 'A refused claim changes nothing in the case.');
        self::assertTrue(PublicRecord::query()->where('title', 'like', '%Double jeopardy claim refused%')->exists());
        // A judge votes once.
        $this->refused(fn () => $this->controller()->doubleJeopardyVote($this->req($judges[0], ['decision' => 'sustain']), $case->fresh()));
    }

    public function test_a_person_who_is_not_a_party_is_refused(): void
    {
        [$case] = $this->criminalWithPanel();
        $stranger = $this->user(22);

        $this->refused(fn () => $this->controller()->doubleJeopardyClaim($this->req($stranger, ['reason' => 'This is a second trial.']), $case));

        self::assertSame(0, DoubleJeopardyClaim::query()->count(), 'A refused claim writes nothing.');
        self::assertSame(CourtCase::STATUS_HEARD, $case->fresh()->status);
    }

    public function test_an_advocate_joined_to_the_case_files_the_claim(): void
    {
        [$case] = $this->criminalWithPanel();
        $counsel = $this->user(23);
        $advocate = Advocate::create(['id' => $this->id(8001), 'user_id' => (string) $counsel->getKey(), 'judiciary_id' => $this->id(2),
            'jurisdiction_id' => $this->id(1), 'status' => Advocate::STATUS_REGISTERED]);

        // Registered at the court, not joined to the case: refused.
        $this->refused(fn () => $this->controller()->doubleJeopardyClaim($this->req($counsel, ['reason' => 'This is a second trial.']), $case));

        $case->forceFill(['advocate_id' => (string) $advocate->id])->save();
        $this->controller()->doubleJeopardyClaim($this->req($counsel, ['reason' => 'This is a second trial.']), $case->fresh());

        $claim = DoubleJeopardyClaim::query()->firstOrFail();
        self::assertSame((string) $advocate->id, (string) $claim->advocate_id);
    }

    public function test_a_claim_that_waits_stops_the_vote_on_the_verdict(): void
    {
        [$case, $accused, $judges] = $this->criminalWithPanel(CourtCase::STATUS_DELIBERATION);
        $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'I was tried for this act before.']), $case);
        $seat = JudicialSeat::query()->where('user_id', (string) $judges[0]->getKey())->firstOrFail();

        $why = $this->refused(fn () => app(JudgmentVotes::class)->cast($case->fresh(), $seat, 'guilty'));

        self::assertStringContainsString('double jeopardy claim', $why);
        self::assertSame(0, JudgmentVote::query()->count());
    }

    public function test_the_appeal_of_an_acquittal_cannot_vacate_it(): void
    {
        $judge = $this->judge(41);
        $accused = $this->user(42);
        $original = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CRIMINAL, [$accused], ['double_jeopardy_locked' => true]);
        Verdict::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $original->id, 'decided_by' => 'panel',
            'outcome' => 'not_guilty', 'double_jeopardy_flag' => true]);
        $appeal = $this->kase(CourtCase::STATUS_DECIDED, CourtCase::KIND_CRIMINAL, [$accused], ['appeal_of_case_id' => (string) $original->id]);
        $panel = Panel::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $appeal->id, 'judiciary_id' => $this->id(2),
            'size' => 3, 'is_en_banc' => false, 'status' => 'seated']);
        $appeal->forceFill(['panel_id' => (string) $panel->id])->save();
        $opinion = fn (string $outcome) => $this->controller()->opinion($this->req($judge, [
            'kind' => 'majority', 'title' => 'Appellate opinion', 'body' => 'Reasoning on the appeal.', 'appeal_outcome' => $outcome,
        ]), $appeal->fresh());

        $why = $this->refused(fn () => $opinion('vacate'));
        self::assertStringContainsString('acquittal is final', $why);
        self::assertSame('not_guilty', Verdict::query()->where('case_id', (string) $original->id)->value('outcome'), 'The acquittal stands.');
        self::assertSame(0, Opinion::query()->count(), 'A refused ruling writes nothing.');

        $opinion('affirm');
        self::assertSame(1, Opinion::query()->count());
        self::assertTrue((bool) $original->fresh()->double_jeopardy_locked, 'Double jeopardy is never lifted.');
    }

    // ------------------------------------------------------------------ W-1008 a claim at any time before the close

    public function test_a_claim_is_filed_after_the_verdict_and_the_panel_votes_on_it(): void
    {
        [$case, $accused, $judges] = $this->criminalWithPanel(CourtCase::STATUS_DECIDED);
        Verdict::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id, 'decided_by' => 'panel', 'outcome' => 'guilty', 'double_jeopardy_flag' => true]);
        $case->forceFill(['double_jeopardy_locked' => true])->save();

        $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'The court judged this act in case 2025-7.']), $case->fresh());
        $claim = DoubleJeopardyClaim::query()->where('case_id', (string) $case->id)->firstOrFail();
        self::assertSame('pending', $claim->status, 'The code fixes no outcome: the claim waits for the panel.');

        // While the claim waits the case is not closed and not sentenced.
        $why = $this->refused(fn () => $this->cases->close($case->fresh()));
        self::assertStringContainsString('double jeopardy claim', $why);
        self::assertSame(CourtCase::STATUS_DECIDED, $case->fresh()->status);

        // The panel refuses it: the case goes on as it was, with its verdict.
        foreach ($judges as $judge) {
            $this->controller()->doubleJeopardyVote($this->req($judge, ['decision' => 'refuse']), $case->fresh());
        }
        self::assertSame('refused', $claim->fresh()->status);
        self::assertSame(CourtCase::STATUS_DECIDED, $case->fresh()->status);
        self::assertSame('guilty', Verdict::query()->where('case_id', (string) $case->id)->value('outcome'));

        // A second claim, and the panel sustains it: the case ends, and no verdict row is edited.
        $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'The earlier judgment is on the record of this court.']), $case->fresh());
        foreach ($judges as $judge) {
            $this->controller()->doubleJeopardyVote($this->req($judge, ['decision' => 'sustain']), $case->fresh());
        }
        self::assertSame(CourtCase::STATUS_DISMISSED, $case->fresh()->status);
        self::assertSame('guilty', Verdict::query()->where('case_id', (string) $case->id)->value('outcome'), 'The verdict row stays on file.');
        self::assertTrue(PublicRecord::query()->where('title', 'like', 'Case ended after its verdict, barred by double jeopardy%')->exists());
    }

    public function test_a_claim_on_a_closed_case_is_refused_with_a_plain_reason(): void
    {
        [$case, $accused] = $this->criminalWithPanel(CourtCase::STATUS_CLOSED);

        $why = $this->refused(fn () => $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'This is a second trial.']), $case));

        self::assertStringContainsString('before the case closes', $why);
        self::assertStringContainsString('closed', $why);
        self::assertSame(0, DoubleJeopardyClaim::query()->count(), 'A refused claim writes nothing.');
    }

    public function test_a_claim_is_taken_on_each_kind_of_case_that_can_punish_a_person(): void
    {
        foreach ([CourtCase::KIND_CIVIL, CourtCase::KIND_ADMINISTRATIVE, CourtCase::KIND_ORG_DISSOLUTION] as $i => $kind) {
            $party = $this->user(90 + $i);
            $case = $this->kase(CourtCase::STATUS_SENTENCED, $kind, [$party]);
            $this->controller()->doubleJeopardyClaim($this->req($party, ['reason' => 'A court judged this act before.']), $case);
            self::assertSame(1, DoubleJeopardyClaim::query()->where('case_id', (string) $case->id)->count(), $kind);
        }

        // A case that judges a law or an order takes no claim.
        foreach ([CourtCase::KIND_CONSTITUTIONAL, CourtCase::KIND_ORDER_REVIEW] as $i => $kind) {
            $party = $this->user(95 + $i);
            $case = $this->kase(CourtCase::STATUS_HEARD, $kind, [$party]);
            $why = $this->refused(fn () => $this->controller()->doubleJeopardyClaim($this->req($party, ['reason' => 'A court judged this before.']), $case));
            self::assertStringContainsString('penalty for a person', $why);
        }
    }

    // ------------------------------------------------------------------ W-1009 the verdict stands

    public function test_a_barred_appeal_sets_the_first_case_to_verdict_stands(): void
    {
        $accused = $this->user(101);
        $judges = [$this->judge(102), $this->judge(103), $this->judge(104)];
        $original = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CRIMINAL, [$accused], ['double_jeopardy_locked' => true]);
        Verdict::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $original->id, 'decided_by' => 'panel',
            'outcome' => 'not_guilty', 'double_jeopardy_flag' => true]);
        $appeal = $this->kase(CourtCase::STATUS_HEARD, CourtCase::KIND_CRIMINAL, [$accused], ['appeal_of_case_id' => (string) $original->id]);
        $this->panel($appeal, $judges);

        $this->controller()->doubleJeopardyClaim($this->req($accused, ['reason' => 'The court acquitted me. This appeal tries me again.']), $appeal->fresh());
        foreach ($judges as $judge) {
            $this->controller()->doubleJeopardyVote($this->req($judge, ['decision' => 'sustain']), $appeal->fresh());
        }

        self::assertSame(CourtCase::STATUS_DISMISSED, $appeal->fresh()->status, 'The barred appeal has ended.');
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $original->fresh()->status, 'The first case shows that its verdict stands, not appealed.');
        self::assertSame('Verdict stands', \App\Support\StatusWords::word(CourtCase::STATUS_VERDICT_STANDS));
        self::assertTrue(PublicRecord::query()->where('subject_id', (string) $original->id)
            ->where('title', 'like', 'Appeal ended, barred by double jeopardy; the verdict stands%')->exists(), 'The record keeps the line about the appeal.');
        self::assertSame('not_guilty', Verdict::query()->where('case_id', (string) $original->id)->value('outcome'));
        // The case page reads the new status.
        self::assertContains(CourtCase::STATUS_VERDICT_STANDS, CourtCase::TERMINAL_STATUSES);
    }

    public function test_an_appeal_that_affirms_sets_the_first_case_to_verdict_stands_and_another_result_does_not(): void
    {
        $judge = $this->judge(111);
        $party = $this->user(112);
        $make = function () use ($party): array {
            $original = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CIVIL, [$party]);
            Verdict::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $original->id, 'decided_by' => 'panel', 'outcome' => 'liable', 'double_jeopardy_flag' => false]);
            $appeal = $this->kase(CourtCase::STATUS_DECIDED, CourtCase::KIND_CIVIL, [$party], ['appeal_of_case_id' => (string) $original->id]);
            $panel = Panel::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $appeal->id, 'judiciary_id' => $this->id(2),
                'size' => 3, 'is_en_banc' => false, 'status' => 'seated']);
            $appeal->forceFill(['panel_id' => (string) $panel->id])->save();

            return [$original, $appeal];
        };
        $opinion = fn (CourtCase $appeal, string $outcome) => $this->controller()->opinion($this->req($judge, [
            'kind' => 'majority', 'title' => 'Appellate opinion', 'body' => 'Reasoning on the appeal.', 'appeal_outcome' => $outcome,
        ]), $appeal->fresh());

        [$original, $appeal] = $make();
        $opinion($appeal, 'affirm');
        self::assertSame(CourtCase::STATUS_CLOSED, $appeal->fresh()->status);
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $original->fresh()->status);
        self::assertTrue(PublicRecord::query()->where('subject_id', (string) $original->id)->where('title', 'like', 'Verdict affirmed%')->exists());

        [$reversed, $second] = $make();
        $opinion($second, 'reverse');
        self::assertSame(CourtCase::STATUS_APPEALED, $reversed->fresh()->status, 'A reversed verdict does not stand.');
    }

    // ------------------------------------------------------------------ W-0981 a jury that does not agree

    /**
     * A criminal jury case in deliberation with three seated jurors.
     *
     * @param  list<string>  $votes
     * @return array{0: CourtCase, 1: list<User>, 2: Jury}
     */
    private function juryCase(array $votes): array
    {
        [$case, , $judges] = $this->criminalWithPanel(CourtCase::STATUS_DELIBERATION);
        $jury = Jury::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id, 'pool_size' => 10,
            'eligible_jurisdiction_id' => $this->id(1), 'seats' => 3, 'alternates' => 0, 'draw_seed' => 'seed', 'status' => Jury::STATUS_DELIBERATING]);
        foreach ([51, 52, 53] as $i => $n) {
            $juror = $this->user($n);
            $member = JuryMember::create(['id' => $this->id($this->nextId++), 'jury_id' => (string) $jury->id, 'user_id' => (string) $juror->getKey(),
                'seat_kind' => JuryMember::SEAT_JUROR, 'seat_no' => $i + 1, 'screening_status' => JuryMember::SCREENING_EMPANELED]);
            if (isset($votes[$i])) {
                JuryVote::create(['id' => $this->id($this->nextId++), 'jury_id' => (string) $jury->id, 'case_id' => (string) $case->id,
                    'jury_member_id' => (string) $member->id, 'user_id' => (string) $juror->getKey(), 'outcome' => $votes[$i], 'voted_at' => now()]);
            }
        }
        $case->forceFill(['jury_id' => (string) $jury->id, 'jury_entitled' => true, 'jury_waived' => false])->save();

        return [$case->refresh(), $judges, $jury];
    }

    private function juryOrders(): \Illuminate\Support\Collection
    {
        return DB::table('case_filings')->where('filing_form', 'F-JDG-018')->get();
    }

    public function test_more_time_is_an_order_on_the_record_and_shows_only_the_count(): void
    {
        [$case, $judges] = $this->juryCase(['guilty', 'not_guilty']);

        $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'more_time']), $case);

        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status, 'The jury goes on.');
        $orders = $this->juryOrders();
        self::assertCount(1, $orders);
        self::assertStringContainsString('more time', (string) $orders[0]->title);
        self::assertStringContainsString('2 of 3 jurors had voted', (string) $orders[0]->title, 'The order states how many jurors voted.');
        self::assertStringNotContainsString('guilty', (string) $orders[0]->title.(string) $orders[0]->body, 'The order does not say how a juror voted.');
        self::assertSame(2, JuryVote::query()->count(), 'The votes stay as they were.');
    }

    public function test_a_new_jury_is_ordered_and_the_former_jurors_are_not_drawn_again(): void
    {
        [$case, $judges, $jury] = $this->juryCase(['guilty', 'not_guilty', 'guilty']);
        $former = JuryMember::query()->where('jury_id', (string) $jury->id)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        foreach ([...$former, $this->id(61), $this->id(62), $this->id(63)] as $resident) {
            DB::table('residency_confirmations')->insert(['user_id' => $resident, 'jurisdiction_id' => $this->id(1), 'is_active' => true]);
        }

        $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'new_jury']), $case);

        $case->refresh();
        self::assertSame(CourtCase::STATUS_JURY_EMPANELED, $case->status, 'The case returns to the seating of a jury.');
        self::assertNotSame((string) $jury->id, (string) $case->jury_id);
        self::assertNotNull(DB::table('juries')->where('id', (string) $jury->id)->value('deleted_at'), 'The first jury is discharged.');
        $new = JuryMember::query()->where('jury_id', (string) $case->jury_id)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        self::assertCount(3, $new);
        self::assertSame([], array_values(array_intersect($new, $former)), 'No juror of the first jury sits on the new jury.');
        self::assertStringContainsString('new jury', (string) $this->juryOrders()[0]->title);
    }

    public function test_the_trial_ends_with_a_record_that_the_jury_did_not_agree(): void
    {
        [$case, $judges] = $this->juryCase(['guilty', 'not_guilty']);

        $this->controller()->juryDisagreement($this->req($judges[1], ['action' => 'end']), $case);

        $case->refresh();
        self::assertSame(CourtCase::STATUS_DISMISSED, $case->status);
        self::assertFalse((bool) $case->double_jeopardy_locked, 'No verdict was given, so no verdict is locked.');
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
        self::assertTrue(PublicRecord::query()->where('title', 'like', 'Trial ended with no verdict, the jury did not agree%')->exists());
        self::assertStringContainsString('ends the trial', (string) $this->juryOrders()[0]->title);
    }

    public function test_the_orders_are_refused_while_the_jurors_agree_and_for_a_judge_off_the_panel(): void
    {
        [$case, $judges] = $this->juryCase(['guilty', 'guilty']);
        $this->refused(fn () => $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'end']), $case));

        JuryVote::query()->limit(1)->update(['outcome' => 'not_guilty']);
        $other = $this->judge(34);
        $this->refused(fn () => $this->controller()->juryDisagreement($this->req($other, ['action' => 'end']), $case->fresh()));

        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
        self::assertCount(0, $this->juryOrders());
    }

    // ------------------------------------------------------------------ W-1007 a juror who does not vote

    /**
     * A criminal jury case in deliberation with twelve seated jurors; the first `$voted` of them
     * voted guilty.
     *
     * @return array{0: CourtCase, 1: list<User>, 2: Jury}
     */
    private function twelveJurors(int $voted): array
    {
        [$case, , $judges] = $this->criminalWithPanel(CourtCase::STATUS_DELIBERATION);
        $jury = Jury::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $case->id, 'pool_size' => 40,
            'eligible_jurisdiction_id' => $this->id(1), 'seats' => 12, 'alternates' => 0, 'draw_seed' => 'seed', 'status' => Jury::STATUS_DELIBERATING]);
        for ($i = 0; $i < 12; $i++) {
            $juror = $this->user(600 + $i);
            $member = JuryMember::create(['id' => $this->id($this->nextId++), 'jury_id' => (string) $jury->id, 'user_id' => (string) $juror->getKey(),
                'seat_kind' => JuryMember::SEAT_JUROR, 'seat_no' => $i + 1, 'screening_status' => JuryMember::SCREENING_EMPANELED]);
            if ($i < $voted) {
                JuryVote::create(['id' => $this->id($this->nextId++), 'jury_id' => (string) $jury->id, 'case_id' => (string) $case->id,
                    'jury_member_id' => (string) $member->id, 'user_id' => (string) $juror->getKey(), 'outcome' => 'guilty', 'voted_at' => now()]);
            }
        }
        $case->forceFill(['jury_id' => (string) $jury->id, 'jury_entitled' => true, 'jury_waived' => false])->save();

        return [$case->refresh(), $judges, $jury];
    }

    public function test_after_the_time_a_juror_who_has_not_voted_opens_the_three_orders(): void
    {
        [$case, $judges, $jury] = $this->twelveJurors(11);
        $votes = app(\App\Services\Judiciary\JuryVotes::class);

        // No time is set: eleven equal votes and one silent juror are not a jury that disagrees.
        $why = $this->refused(fn () => $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'end']), $case));
        self::assertStringContainsString('set a time for the jury', $why);

        // The judge sets the time: three days.
        $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'more_time', 'jury_vote_days' => 3]), $case->fresh());
        self::assertSame(now()->addDays(3)->toDateString(), \Illuminate\Support\Carbon::parse($jury->fresh()->vote_due_at)->toDateString());
        self::assertStringContainsString('the court sets a time for the jury', (string) $this->juryOrders()[0]->title);

        // Before the time each order is refused, and the reason names the last day.
        foreach (['more_time', 'new_jury', 'end'] as $action) {
            $why = $this->refused(fn () => $this->controller()->juryDisagreement($this->req($judges[0], ['action' => $action]), $case->fresh()));
            self::assertStringContainsString(now()->addDays(3)->toDateString(), $why);
        }
        self::assertFalse($votes->count($jury->fresh())['not_agreed']);
        self::assertCount(1, $this->juryOrders());

        // The time passes.
        $this->travel(4)->days();
        $count = $votes->count($jury->fresh());
        self::assertFalse($count['split'], 'No two votes differ.');
        self::assertTrue($count['time_passed']);
        self::assertTrue($count['not_agreed'], 'A seated juror with no vote after the time: the jury counts as not in agreement.');

        // More time needs a new time.
        $this->refused(fn () => $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'more_time']), $case->fresh()));
        $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'more_time', 'jury_vote_days' => 2]), $case->fresh());
        self::assertFalse($votes->count($jury->fresh())['not_agreed'], 'The jury has a new time.');
        $order = $this->juryOrders()->last();
        self::assertStringContainsString('a juror has not voted by the time the court set', (string) $order->title);
        self::assertStringContainsString('11 of 12 jurors had voted', (string) $order->title);
        self::assertStringNotContainsString('guilty', (string) $order->title.(string) $order->body, 'The order does not say how a juror voted.');

        // The new time passes too: the judge ends the trial with no verdict.
        $this->travel(3)->days();
        $this->controller()->juryDisagreement($this->req($judges[1], ['action' => 'end']), $case->fresh());

        $case->refresh();
        self::assertSame(CourtCase::STATUS_DISMISSED, $case->status);
        self::assertSame(0, Verdict::query()->where('case_id', (string) $case->id)->count());
        self::assertFalse((bool) $case->double_jeopardy_locked);
        self::assertStringContainsString('ends the trial', (string) $this->juryOrders()->last()->title);
        self::assertCount(3, $this->juryOrders());
    }

    public function test_after_the_time_the_judge_orders_a_new_jury_for_a_silent_juror(): void
    {
        [$case, $judges, $jury] = $this->twelveJurors(11);
        $jury->forceFill(['vote_due_at' => now()->subDay()])->save();
        $former = JuryMember::query()->where('jury_id', (string) $jury->id)->pluck('user_id')->map(fn ($id) => (string) $id)->all();
        foreach ([...$former, ...array_map(fn (int $n) => $this->id(700 + $n), range(1, 12))] as $resident) {
            DB::table('residency_confirmations')->insert(['user_id' => $resident, 'jurisdiction_id' => $this->id(1), 'is_active' => true]);
        }

        $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'new_jury']), $case);

        $case->refresh();
        self::assertNotSame((string) $jury->id, (string) $case->jury_id);
        self::assertNull(Jury::query()->findOrFail((string) $case->jury_id)->vote_due_at, 'The new jury has no time until a judge sets one.');
        self::assertStringContainsString('a juror has not voted', (string) $this->juryOrders()[0]->title);
    }

    public function test_the_deliberation_order_sets_the_time_for_the_jury(): void
    {
        [$case, $judges, $jury] = $this->twelveJurors(0);
        $case->forceFill(['status' => CourtCase::STATUS_HEARD])->save();

        $this->controller()->deliberation($this->req($judges[0], ['jury_vote_days' => 5]), $case->fresh());

        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
        self::assertSame(now()->addDays(5)->toDateString(), \Illuminate\Support\Carbon::parse($jury->fresh()->vote_due_at)->toDateString());
        // A time that is not a whole number of days, one or more, is refused.
        $this->refused(fn () => \App\Services\Judiciary\JuryVotes::daysIn(['jury_vote_days' => 0]));
        $this->refused(fn () => \App\Services\Judiciary\JuryVotes::daysIn(['jury_vote_days' => '1.5']));
        self::assertNull(\App\Services\Judiciary\JuryVotes::daysIn([]));
    }

    // ------------------------------------------------------------------ W-1059 a jury with no time set

    public function test_a_jury_with_no_time_from_the_judge_takes_the_default_days_and_the_judge_files_an_order(): void
    {
        [$case, $judges, $jury] = $this->twelveJurors(11);
        $case->forceFill(['status' => CourtCase::STATUS_HEARD])->save();

        // The judge sets no time. The jury takes the default: seven days with no value in force.
        $this->controller()->deliberation($this->req($judges[0]), $case->fresh());
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
        self::assertSame(now()->addDays(7)->toDateString(), \Illuminate\Support\Carbon::parse($jury->fresh()->vote_due_at)->toDateString());
        $order = DB::table('case_filings')->where('filing_form', 'F-JDG-012')->where('case_id', (string) $case->id)->value('title');
        self::assertStringContainsString('the default time of this place', (string) $order);
        self::assertStringContainsString(now()->addDays(7)->toDateString(), (string) $order);

        // Before the default time the silent juror opens no order.
        $why = $this->refused(fn () => $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'end']), $case->fresh()));
        self::assertStringContainsString(now()->addDays(7)->toDateString(), $why);

        // The default time passes: eleven equal votes and one silent juror. The judge files an order.
        $this->travel(8)->days();
        self::assertTrue(app(\App\Services\Judiciary\JuryVotes::class)->count($jury->fresh())['not_agreed']);
        $this->controller()->juryDisagreement($this->req($judges[0], ['action' => 'end']), $case->fresh());
        self::assertSame(CourtCase::STATUS_DISMISSED, $case->fresh()->status);
    }

    public function test_the_default_days_of_a_jury_come_from_the_setting_and_the_judge_can_set_another_time(): void
    {
        $votes = app(\App\Services\Judiciary\JuryVotes::class);
        self::assertSame(7, $votes->defaultDays($this->id(1)));
        $this->settings->juryDays = 3;
        self::assertSame(3, $votes->defaultDays($this->id(1)));
        // A stored value outside the range reads as the nearest bound.
        $this->settings->juryDays = 0;
        self::assertSame(1, $votes->defaultDays($this->id(1)));
        $this->settings->juryDays = 3;

        [$case, $judges, $jury] = $this->twelveJurors(0);
        $case->forceFill(['status' => CourtCase::STATUS_HEARD])->save();
        $this->controller()->deliberation($this->req($judges[0]), $case->fresh());
        self::assertSame(now()->addDays(3)->toDateString(), \Illuminate\Support\Carbon::parse($jury->fresh()->vote_due_at)->toDateString());

        // A jury that has a time keeps it.
        self::assertNull($votes->setDefaultTime($jury->fresh(), $this->id(1)));

        // The time of the judge wins over the default: the same case, heard again, with no time on its jury.
        $case->fresh()->forceFill(['status' => CourtCase::STATUS_HEARD])->save();
        $jury->fresh()->forceFill(['vote_due_at' => null])->save();
        $this->controller()->deliberation($this->req($judges[0], ['jury_vote_days' => 5]), $case->fresh());
        self::assertSame(now()->addDays(5)->toDateString(), \Illuminate\Support\Carbon::parse($jury->fresh()->vote_due_at)->toDateString());
    }

    // ------------------------------------------------------------------ W-1058 an appeal that ended before the change

    public function test_a_case_whose_appeal_ended_before_the_change_reads_verdict_stands_on_the_list_the_page_and_the_assistant(): void
    {
        $party = $this->user(131);
        // The old state: the first case kept the status appealed; its appeal closed with an opinion that affirmed.
        $old = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CIVIL, [$party]);
        $appeal = $this->kase(CourtCase::STATUS_CLOSED, CourtCase::KIND_CIVIL, [$party], ['appeal_of_case_id' => (string) $old->id]);
        Opinion::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $appeal->id, 'kind' => 'majority', 'title' => 'Appellate opinion',
            'body' => 'Affirmed.', 'appeal_outcome' => 'affirm', 'published_at' => now()->subYear()]);
        // An appeal that still runs, an appeal that reversed, and an appeal that was barred.
        $running = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CIVIL, [$party]);
        $this->kase(CourtCase::STATUS_HEARD, CourtCase::KIND_CIVIL, [$party], ['appeal_of_case_id' => (string) $running->id]);
        $reversed = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CIVIL, [$party]);
        $second = $this->kase(CourtCase::STATUS_CLOSED, CourtCase::KIND_CIVIL, [$party], ['appeal_of_case_id' => (string) $reversed->id]);
        Opinion::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $second->id, 'kind' => 'majority', 'title' => 'Appellate opinion',
            'body' => 'Reversed.', 'appeal_outcome' => 'reverse', 'published_at' => now()->subYear()]);
        $barred = $this->kase(CourtCase::STATUS_APPEALED, CourtCase::KIND_CRIMINAL, [$party]);
        $third = $this->kase(CourtCase::STATUS_DISMISSED, CourtCase::KIND_CRIMINAL, [$party], ['appeal_of_case_id' => (string) $barred->id]);
        DoubleJeopardyClaim::create(['id' => $this->id($this->nextId++), 'case_id' => (string) $third->id, 'status' => DoubleJeopardyClaim::STATUS_SUSTAINED]);
        $before = DB::table('cases')->orderBy('id')->pluck('status', 'id')->all();

        // The one owner.
        $shown = \App\Services\Judiciary\CaseStanding::shown([
            (string) $old->id => 'appealed', (string) $running->id => 'appealed', (string) $reversed->id => 'appealed',
            (string) $barred->id => 'appealed', (string) $appeal->id => 'closed',
        ]);
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $shown[(string) $old->id]);
        self::assertSame(CourtCase::STATUS_APPEALED, $shown[(string) $running->id]);
        self::assertSame(CourtCase::STATUS_APPEALED, $shown[(string) $reversed->id]);
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $shown[(string) $barred->id]);
        self::assertSame(CourtCase::STATUS_CLOSED, $shown[(string) $appeal->id]);

        // The case page.
        $props = (new \ReflectionMethod(CaseController::class, 'caseProps'))->invoke($this->controller(), $old->fresh());
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $props['current_state']);
        self::assertSame(10, $props['current_stage']);
        $props = (new \ReflectionMethod(CaseController::class, 'caseProps'))->invoke($this->controller(), $running->fresh());
        self::assertSame(CourtCase::STATUS_APPEALED, $props['current_state']);

        // The list of cases of the court.
        $docket = new \App\Http\Controllers\Judiciary\DocketController($this->engine, $this->createMock(RoleService::class));
        $rows = (new \ReflectionMethod($docket, 'caseRows'))->invoke($docket, CourtCase::query()->whereIn('id', [(string) $old->id, (string) $running->id])->get());
        $states = array_column($rows, 'state', 'id');
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $states[(string) $old->id]);
        self::assertSame(CourtCase::STATUS_APPEALED, $states[(string) $running->id]);

        // The assistant.
        $answer = (new \App\Services\Assistant\Community\MyCases)->answer((string) $party->getKey());
        $said = array_column($answer['data']['cases'], 'status', 'id');
        self::assertSame(CourtCase::STATUS_VERDICT_STANDS, $said[(string) $old->id]);
        self::assertSame(CourtCase::STATUS_APPEALED, $said[(string) $running->id]);
        self::assertStringContainsString('the appeal ended and the verdict stands', $answer['text']);

        // No stored row was rewritten.
        self::assertSame($before, DB::table('cases')->orderBy('id')->pluck('status', 'id')->all());
    }

    public function test_a_full_jury_that_agrees_after_the_time_still_gives_its_verdict(): void
    {
        [$case, , $jury] = $this->twelveJurors(11);
        $jury->forceFill(['vote_due_at' => now()->subDay()])->save();
        $last = JuryMember::query()->where('jury_id', (string) $jury->id)->orderByDesc('seat_no')->get()
            ->first(fn (JuryMember $m) => ! JuryVote::query()->where('jury_member_id', (string) $m->id)->exists());
        $juror = User::query()->findOrFail((string) $last->user_id);

        $result = app(\App\Services\Judiciary\JuryVotes::class)->cast($last, $juror, 'guilty');

        self::assertTrue($result['decided'], 'The silent juror may still vote; twelve equal votes are the verdict.');
        self::assertSame(CourtCase::STATUS_DECIDED, $case->fresh()->status);
    }

    // ------------------------------------------------------------------ W-0980 the panel is odd

    public function test_a_judge_who_left_the_court_is_replaced_before_the_vote(): void
    {
        $judges = [$this->judge(71), $this->judge(72), $this->judge(73)];
        $spare = $this->judge(74);
        $case = $this->kase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CIVIL, [$this->user(75)]);
        $panel = $this->panel($case, $judges);
        // The presiding judge leaves the court in the middle of the case.
        JudicialSeat::query()->where('user_id', (string) $judges[0]->getKey())->update(['status' => JudicialSeat::STATUS_RETIRED]);
        $seat = JudicialSeat::query()->where('user_id', (string) $judges[1]->getKey())->firstOrFail();

        self::assertSame(1, app(PanelService::class)->standing($case->fresh())['open'], 'The page reads one open seat and writes nothing.');
        self::assertSame(3, PanelJudge::query()->where('status', PanelJudge::STATUS_SEATED)->count());

        app(JudgmentVotes::class)->cast($case->fresh(), $seat, 'liable');

        $rows = PanelJudge::query()->where('panel_id', (string) $panel->id)->get();
        self::assertSame(3, $rows->where('status', PanelJudge::STATUS_SEATED)->count(), 'The panel is full again: three, an odd number.');
        self::assertSame(1, $rows->where('status', PanelJudge::STATUS_REPLACED)->count());
        $spareSeat = JudicialSeat::query()->where('user_id', (string) $spare->getKey())->value('id');
        self::assertTrue($rows->where('status', PanelJudge::STATUS_SEATED)->contains('judicial_seat_id', (string) $spareSeat), 'The other judge of the court took the seat.');
        self::assertSame(1, $rows->where('status', PanelJudge::STATUS_SEATED)->filter(fn (PanelJudge $j) => (bool) $j->is_presiding)->count(), 'One judge presides.');
        self::assertSame(1, JudgmentVote::query()->count(), 'The vote was taken after the seat was filled.');
        self::assertSame(3, (int) $panel->fresh()->size);
    }

    public function test_with_no_other_judge_the_panel_does_not_vote(): void
    {
        $judges = [$this->judge(81), $this->judge(82), $this->judge(83)];
        $case = $this->kase(CourtCase::STATUS_DELIBERATION, CourtCase::KIND_CIVIL, [$this->user(85)]);
        $this->panel($case, $judges);
        JudicialSeat::query()->where('user_id', (string) $judges[2]->getKey())->update(['status' => JudicialSeat::STATUS_REMOVED]);
        $seat = JudicialSeat::query()->where('user_id', (string) $judges[0]->getKey())->firstOrFail();

        $why = $this->refused(fn () => app(JudgmentVotes::class)->cast($case->fresh(), $seat, 'liable'));

        self::assertStringContainsString('2 of 3 judges', $why, 'The reason is plain: two of three judges are seated.');
        self::assertSame(0, JudgmentVote::query()->count(), 'A panel of two never votes.');
        self::assertSame(CourtCase::STATUS_DELIBERATION, $case->fresh()->status);
    }
}
