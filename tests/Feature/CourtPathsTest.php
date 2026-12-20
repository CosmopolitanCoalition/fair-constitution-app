<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Presenters\CourtPathPresenter;
use App\Jobs\Organizations\RecomputeWorkerHeadcountJob;
use App\Models\AuditEntry;
use App\Models\CaseFiling;
use App\Models\CaseParty;
use App\Models\ChamberVote;
use App\Models\ChamberVoteProposal;
use App\Models\CourtCase;
use App\Models\ExecutiveOrder;
use App\Models\Judiciary;
use App\Models\Law;
use App\Models\Opinion;
use App\Models\Organization;
use App\Models\User;
use App\Models\Verdict;
use App\Services\AchievementService;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\EnactmentService;
use App\Services\Judiciary\CourtDissolutionService;
use App\Services\Legislature\ChamberActService;
use App\Services\Organizations\OrgOwnershipService;
use App\Services\Organizations\OrgRegistryService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The three court paths of lane court-paths, on the sqlite fixture connection, through the real
 * form engine, the real case and opinion handlers, the real case services, the real organization
 * registry and the real public record service:
 *
 *   W-0684  a resident challenges an issued executive order; the panel strikes or upholds it;
 *   W-0685  a resident asks the court to dissolve an organization; only the panel orders it;
 *   W-0687  the legislature that created a court dissolves it by the creation act's vote.
 *
 * The doubles, and why:
 *   The audit log. Its insert is PostgreSQL SQL. The double records each event name.
 *   The role lookup. The real lookup reads about thirty tables. The double reads the three facts
 *   these forms need (residency, a current legislature seat, a seated judge seat).
 *   The training gate. The training tables are not part of this test.
 *   The chamber vote opener and the enactment. Both use PostgreSQL locks. The vote double
 *   records the vote type it was asked to open; the enactment double writes the law row.
 */
class CourtPathsTest extends TestCase
{
    private string $town;

    private string $courtId;

    private string $creatingLegislature;

    private string $otherLegislature;

    private string $orderId;

    private string $orgId;

    private string $termId;

    /** @var array<string, User> */
    private array $people = [];

    /** @var array<string, string> judge key => seat id */
    private array $seats = [];

    /** @var list<string> the event name of every audit entry, in order */
    private array $events = [];

    /** @var list<string> the vote types the chamber vote double was asked to open */
    private array $openedVoteTypes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);

        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->table('jurisdictions', ['name', 'slug', 'adm_level']);
        $this->table('residency_confirmations', ['user_id', 'jurisdiction_id', 'is_active', 'depth', 'confirmed_at']);
        $this->table('instance_settings', ['instance_name', 'map_mode', 'time_mode', 'setup_step_completed', 'instance_class', 'mirror_of_server_id']);
        Schema::dropIfExists('public_records');
        Schema::create('public_records', function ($t) {
            $t->bigIncrements('seq');
            foreach (['id', 'kind', 'title', 'body', 'actor_user_id', 'actor_display', 'jurisdiction_id', 'legislature_id', 'via_form', 'via_workflow', 'via_clock',
                'subject_type', 'subject_id', 'translations', 'supersedes_record_id', 'source_server_id'] as $column) {
                $t->text($column)->nullable();
            }
            $t->integer('audit_seq')->nullable();
            $t->timestampTz('published_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });

        // The court, its seats, its cases and their docket, panels, verdicts and opinions.
        $this->table('judiciaries', (new Judiciary)->getFillable());
        $this->table('judicial_seats', (new \App\Models\JudicialSeat)->getFillable());
        $this->table('terms', (new \App\Models\Term)->getFillable());
        $this->table('cases', (new CourtCase)->getFillable());
        $this->table('case_parties', (new CaseParty)->getFillable());
        $this->table('case_filings', array_merge(['id'], (new CaseFiling)->getFillable()), 'seq');
        $this->table('panels', (new \App\Models\Panel)->getFillable());
        $this->table('panel_judges', (new \App\Models\PanelJudge)->getFillable());
        $this->table('verdicts', (new Verdict)->getFillable());
        // Row W-1008: a case closes only when no double jeopardy claim waits, so the close reads this table.
        $this->table('double_jeopardy_claims', (new \App\Models\DoubleJeopardyClaim)->getFillable());
        $this->table('opinions', (new Opinion)->getFillable());
        $this->table('opinion_law_links', (new \App\Models\OpinionLawLink)->getFillable());

        // The executive and its orders.
        $this->table('executives', (new \App\Models\Executive)->getFillable());
        $this->table('executive_orders', (new ExecutiveOrder)->getFillable());

        // The legislature, its members, its act proposals and its laws.
        $this->table('legislatures', (new \App\Models\Legislature)->getFillable());
        $this->table('legislature_members', (new \App\Models\LegislatureMember)->getFillable());
        $this->table('chamber_vote_proposals', (new ChamberVoteProposal)->getFillable());
        $this->table('laws', (new Law)->getFillable());

        // The organization and what its dissolution ends.
        $this->table('organizations', (new Organization)->getFillable());
        foreach (['org_contracts', 'org_memberships', 'org_workers', 'org_ownership_stakes', 'org_document_packages'] as $table) {
            $this->table($table, ['organization_id', 'employer_type', 'employer_id', 'status', 'end_reason', 'ended_at']);
        }
        $this->table('boards', ['status']);

        // The lane's own migration adds the review, dissolution and court columns.
        (require base_path('database/migrations/2027_01_04_110000_court_paths.php'))->up();

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(function (...$args) {
            $this->events[] = (string) $args[1];

            return (new AuditEntry)->forceFill(['seq' => count($this->events)]);
        });
        $this->app->instance(AuditService::class, $audit);
        $this->app->instance(AchievementService::class, $this->createMock(AchievementService::class));
        $records = new PublicRecordService($audit);
        $this->app->instance(PublicRecordService::class, $records);
        $this->app->instance(OrgRegistryService::class, new OrgRegistryService($records, app(RoleService::class), app(OrgOwnershipService::class)));
        $this->app->instance(ConstitutionalEngine::class, new ConstitutionalEngine($audit, new ConstitutionalValidator, new CourtPathRoles, $this->createMock(TrainingGateService::class)));

        $votes = $this->createMock(ChamberVoteService::class);
        $votes->method('open')->willReturnCallback(function (...$args) {
            $this->openedVoteTypes[] = (string) $args[2];

            return (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'vote_type' => (string) $args[2]]);
        });
        $this->app->instance(ChamberVoteService::class, $votes);

        $enactments = $this->createMock(EnactmentService::class);
        $enactments->method('enactDirect')->willReturnCallback(function (...$args) {
            $law = new Law;
            $law->forceFill([
                'id' => (string) Str::uuid(),
                'jurisdiction_id' => (string) $args[0]->jurisdiction_id,
                'legislature_id' => (string) $args[0]->id,
                'act_number' => 'Act 2027-7',
                'title' => (string) $args[2],
                'kind' => (string) $args[1],
                'status' => 'in_force',
                'enacted_at' => now(),
            ])->save();

            return $law;
        });
        $this->app->instance(EnactmentService::class, $enactments);

        Bus::fake([RecomputeWorkerHeadcountJob::class]);

        $this->seedPlace();
    }

    // =========================================================================
    // W-0684: court review of an issued executive order
    // =========================================================================

    public function test_a_resident_challenges_an_order_and_the_panel_strikes_it(): void
    {
        // A person who is not a resident cannot file.
        $this->assertStringContainsString('requires role', $this->refused(fn () => $this->fileCase('visitor', CourtCase::KIND_ORDER_REVIEW, ['executive_order_id' => $this->orderId])));
        $this->assertSame(ExecutiveOrder::STATUS_ISSUED, ExecutiveOrder::query()->find($this->orderId)->status);

        $case = $this->fileCase('ann', CourtCase::KIND_ORDER_REVIEW, ['executive_order_id' => $this->orderId]);

        // The order shows under review with the case link and stays in force.
        $order = ExecutiveOrder::query()->find($this->orderId);
        $this->assertSame(ExecutiveOrder::STATUS_UNDER_REVIEW, $order->status);
        $this->assertSame((string) $case->id, (string) $order->judicial_review_case_id);
        $this->assertTrue($order->inForce());
        $this->assertContains('order.under_review', $this->events);
        $this->assertSame('executive_orders', CaseParty::query()->where('case_id', $case->id)->where('party_role', CaseParty::ROLE_RESPONDENT)->value('party_ref_type'));

        $row = app(CourtPathPresenter::class)->orderReviews(collect([$order]), $this->town)[$this->orderId];
        $this->assertSame('under_review', $row['status']);
        $this->assertTrue($row['in_force']);
        $this->assertSame('/cases/'.$case->id, $row['case']['href']);
        $this->assertNull($row['file'], 'An order under review takes no second challenge.');

        // A second challenge of the same order is refused while the first is open.
        $this->assertSame('This order already has an open court review.', $this->refused(fn () => $this->fileCase('ann', CourtCase::KIND_ORDER_REVIEW, ['executive_order_id' => $this->orderId])));

        $this->seatPanel($case);
        $this->recordVerdict($case, Verdict::OUTCOME_FOR_PETITIONER);

        // A judge of the court who is not on this panel cannot decide it. Nothing changes.
        $this->assertStringContainsString('panel', $this->refused(fn () => $this->opinion('judge4', $case)));
        $this->assertSame(ExecutiveOrder::STATUS_UNDER_REVIEW, ExecutiveOrder::query()->find($this->orderId)->status);
        $this->assertSame(CourtCase::STATUS_DECIDED, CourtCase::query()->find($case->id)->status);
        $this->assertContains('opinion.filed.rejected', $this->events);

        // A resident who is not a judge cannot file the opinion.
        $this->assertStringContainsString('requires role', $this->refused(fn () => $this->opinion('ann', $case)));

        // The panel's majority opinion strikes the order from this time and keeps its history.
        $this->opinion('judge1', $case);
        $order = ExecutiveOrder::query()->find($this->orderId);
        $this->assertSame(ExecutiveOrder::STATUS_STRUCK, $order->status);
        $this->assertSame('struck', $order->review_outcome);
        $this->assertNotNull($order->struck_at);
        $this->assertFalse($order->inForce());
        $this->assertSame('Curfew order', $order->title, 'The order text stays on the record.');
        $this->assertNotNull($order->issued_at);
        $this->assertSame((string) $case->id, (string) $order->judicial_review_case_id);
        $this->assertSame(CourtCase::STATUS_CLOSED, CourtCase::query()->find($case->id)->status);
        $this->assertContains('order.struck', $this->events);
        $this->assertTrue(DB::table('public_records')->where('via_form', 'F-JDG-003')->where('subject_id', $this->orderId)->exists());

        $row = app(CourtPathPresenter::class)->orderReviews(collect([$order]), $this->town)[$this->orderId];
        $this->assertSame(now()->toDateString(), $row['struck_at']);
        $this->assertFalse($row['in_force']);
        $this->assertSame('/cases/'.$case->id, $row['case']['href']);

        $subject = app(CourtPathPresenter::class)->caseSubject(CourtCase::query()->find($case->id));
        $this->assertSame('executive_order', $subject['type']);
        $this->assertSame(now()->toDateString(), $subject['struck_at']);
    }

    public function test_the_panel_may_suspend_an_order_and_a_finding_for_the_order_returns_it_to_issued(): void
    {
        $case = $this->fileCase('ann', CourtCase::KIND_ORDER_REVIEW, ['executive_order_id' => $this->orderId]);
        $this->seatPanel($case);

        // Only a granted motion, by a judge on the panel, suspends the order.
        $this->assertStringContainsString('panel', $this->refused(fn () => $this->ruling('judge4', $case, CaseFiling::RULING_GRANTED, 'suspend')));
        $this->assertSame('The order changes only when the court grants a motion.', $this->refused(fn () => $this->ruling('judge1', $case, CaseFiling::RULING_DENIED, 'suspend')));
        $this->assertTrue(ExecutiveOrder::query()->find($this->orderId)->inForce());

        $this->ruling('judge1', $case, CaseFiling::RULING_GRANTED, 'suspend');
        $order = ExecutiveOrder::query()->find($this->orderId);
        $this->assertNotNull($order->suspended_at);
        $this->assertFalse($order->inForce());
        $this->assertContains('order.suspended', $this->events);

        $this->recordVerdict($case, Verdict::OUTCOME_FOR_RESPONDENT);

        // The opinion cannot state a finding the panel's verdict did not reach.
        $this->assertSame('The opinion\'s finding must match the panel\'s verdict.', $this->refused(fn () => $this->opinion('judge2', $case, ['finding' => 'against_order'])));

        $this->opinion('judge2', $case);
        $order = ExecutiveOrder::query()->find($this->orderId);
        $this->assertSame(ExecutiveOrder::STATUS_ISSUED, $order->status);
        $this->assertSame('upheld', $order->review_outcome);
        $this->assertNull($order->suspended_at);
        $this->assertNull($order->struck_at);
        $this->assertTrue($order->inForce());
        $this->assertContains('order.upheld', $this->events);
    }

    // =========================================================================
    // W-0685: court-ordered dissolution of an organization
    // =========================================================================

    public function test_only_the_panel_orders_an_organization_dissolved_through_the_voluntary_closing_steps(): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $this->orgId, 'status' => 'active']);
        // The organization's board, which the dissolution closes.
        $boardId = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $boardId, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organizations')->where('id', $this->orgId)->update(['board_id' => $boardId]);

        $presenter = app(CourtPathPresenter::class);
        $filing = $presenter->orgFiling(Organization::query()->find($this->orgId));
        $this->assertSame('/judiciaries/'.$this->courtId.'/cases', $filing['url']);
        $this->assertSame(CourtCase::KIND_ORG_DISSOLUTION, $filing['kind']);

        $this->assertStringContainsString('requires role', $this->refused(fn () => $this->fileCase('visitor', CourtCase::KIND_ORG_DISSOLUTION, ['organization_id' => $this->orgId])));

        $case = $this->fileCase('ann', CourtCase::KIND_ORG_DISSOLUTION, ['organization_id' => $this->orgId]);
        $this->assertSame(Organization::STATUS_ACTIVE, Organization::query()->find($this->orgId)->status, 'Filing a case does not dissolve anything.');

        $this->seatPanel($case);
        $this->recordVerdict($case, Verdict::OUTCOME_FOR_PETITIONER);

        $this->assertStringContainsString('panel', $this->refused(fn () => $this->opinion('judge4', $case)));
        $this->assertSame(Organization::STATUS_ACTIVE, Organization::query()->find($this->orgId)->status);

        $this->opinion('judge3', $case);

        $org = Organization::query()->find($this->orgId);
        $this->assertSame(Organization::STATUS_DISSOLVED, $org->status);
        $this->assertSame((string) $case->id, (string) $org->getAttribute('dissolved_by_case_id'));
        $this->assertNotNull($org->dissolved_at);
        $this->assertTrue((bool) $org->ip_is_public_domain, 'The public domain grant of a common-good corporation stays.');
        // The same closing steps as the voluntary path: the membership ends, the headcount job queues.
        $this->assertSame('ended', DB::table('org_memberships')->where('organization_id', $this->orgId)->value('status'));
        $this->assertSame(\App\Models\Board::STATUS_DISSOLVED, DB::table('boards')->where('id', $boardId)->value('status'), 'The board closes.');
        Bus::assertDispatched(RecomputeWorkerHeadcountJob::class);
        $this->assertTrue(DB::table('public_records')->where('title', 'Organization dissolved by court order: River Mill')->exists());
        $this->assertContains('organization.dissolved', $this->events);

        $kinds = $presenter->dissolutionKinds(collect([$org]));
        $this->assertSame('judicial', $kinds[$this->orgId]['kind']);
        $this->assertSame('/cases/'.$case->id, $kinds[$this->orgId]['case']['href']);
        $this->assertNull($presenter->orgFiling($org));

        $this->assertSame('This organization is already dissolved.', $this->refused(fn () => $this->fileCase('ann', CourtCase::KIND_ORG_DISSOLUTION, ['organization_id' => $this->orgId])));
    }

    // =========================================================================
    // W-0687: the legislature dissolves the court it created
    // =========================================================================

    public function test_the_creating_legislature_dissolves_its_court_by_the_creation_vote(): void
    {
        $openCase = $this->fileCase('ann', CourtCase::KIND_CIVIL, []);

        // A resident who holds no seat cannot file the act.
        $this->assertStringContainsString('requires role', $this->refused(fn () => $this->dissolutionAct('ann', $this->creatingLegislature, 'No longer needed.')));
        // A member of another chamber of the same place cannot dissolve a court it did not create.
        $this->assertSame('Only the legislature that created this court can dissolve it.', $this->refused(fn () => $this->dissolutionAct('member2', $this->otherLegislature, 'No longer needed.')));
        // A member files under the wrong legislature: refused.
        $this->assertStringContainsString('currently serving member', $this->refused(fn () => $this->dissolutionAct('member1', $this->otherLegislature, 'No longer needed.')));
        $this->assertSame('A dissolution act states why the court is dissolved.', $this->refused(fn () => $this->dissolutionAct('member1', $this->creatingLegislature, '  ')));
        $this->assertContains('judiciary.dissolution_filed.rejected', $this->events);
        $this->assertSame([], $this->openedVoteTypes);

        $result = $this->dissolutionAct('member1', $this->creatingLegislature, 'The court is merged into the regional court.');
        $proposal = ChamberVoteProposal::query()->findOrFail($result['proposal_id']);
        $this->assertSame(ChamberVoteProposal::KIND_JUDICIARY_DISSOLUTION, $proposal->proposal_kind);
        $this->assertSame($this->courtId, (string) $proposal->payload['judiciary_id']);
        $this->assertSame([CourtDissolutionService::VOTE_TYPE], $this->openedVoteTypes, 'The act opens under the creation act\'s vote type.');
        $this->assertSame('judiciary_create', CourtDissolutionService::VOTE_TYPE);
        $this->assertContains('judiciary.dissolution_filed', $this->events);

        $this->assertSame('A proposal to dissolve this court is already open.', $this->refused(fn () => $this->dissolutionAct('member1', $this->creatingLegislature, 'Again.')));

        // Adoption (the chamber vote dispatch calls this in the closing cast's transaction).
        $vote = (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'outcome' => ChamberVote::OUTCOME_ADOPTED, 'vote_type' => 'judiciary_create']);
        $this->assertSame(['judiciaries', $this->courtId], app(CourtDissolutionService::class)->applyDissolution($proposal, $vote));

        $court = Judiciary::query()->find($this->courtId);
        $this->assertSame(Judiciary::STATUS_DISSOLVED, $court->status);
        $this->assertNotNull($court->getAttribute('dissolved_at'));
        $this->assertNotNull($court->getAttribute('dissolution_law_id'));
        $this->assertSame($this->courtId, (string) Law::query()->find($court->getAttribute('dissolution_law_id'))->scope_judiciary_id);
        $today = now()->toDateString();
        foreach ($this->seats as $seatId) {
            $seat = DB::table('judicial_seats')->where('id', $seatId)->first();
            $this->assertSame('term_ended', $seat->status);
            $this->assertSame($today, substr((string) $seat->term_ends_on, 0, 10));
        }
        $term = DB::table('terms')->where('id', $this->termId)->first();
        $this->assertSame('vacated', $term->status);
        $this->assertSame('2036-01-01', substr((string) $term->ends_on, 0, 10), 'CLK-10: the expiry written at creation is unchanged; the seat carries the date of the early end.');
        $this->assertContains('judiciary.dissolved', $this->events);
        $this->assertSame(CourtCase::STATUS_FILED, CourtCase::query()->find($openCase->id)->status, 'Open cases are listed, not moved or closed.');

        // The court page facts.
        $page = app(CourtPathPresenter::class)->courtDissolution($court);
        $this->assertSame($today, $page['dissolved_on']);
        $this->assertSame('Act 2027-7', $page['act']['act_number']);
        $this->assertCount(4, $page['judges']);
        $this->assertSame($today, $page['judges'][0]['term_ended_on']);
        $this->assertSame(['/cases/'.$openCase->id], array_column($page['open_cases'], 'href'));

        // A dissolved court refuses new filings with a plain sentence.
        $this->assertSame('This court was dissolved. It takes no new cases.', $this->refused(fn () => $this->fileCase('ann', CourtCase::KIND_CIVIL, [])));
        $this->assertContains('case.filed.rejected', $this->events);
        $this->assertSame('This court is already dissolved.', $this->refused(fn () => $this->dissolutionAct('member1', $this->creatingLegislature, 'Again.')));
    }

    /**
     * W-0687, the vote path: the closing of the chamber vote (ChamberActService::resolveProposalVote,
     * the call the vote close makes) applies the dissolution. A failed vote changes nothing.
     */
    public function test_the_chamber_vote_close_applies_the_dissolution_and_a_failed_vote_changes_nothing(): void
    {
        $acts = app(ChamberActService::class);
        $close = function (string $proposalId, string $outcome) use ($acts): void {
            $vote = (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'votable_id' => $proposalId,
                'vote_type' => CourtDissolutionService::VOTE_TYPE, 'outcome' => $outcome]);
            $acts->resolveProposalVote($vote, $outcome);
        };

        // The chamber does not adopt the first act: the proposal closes rejected and the court stays.
        $first = $this->dissolutionAct('member1', $this->creatingLegislature, 'Merged into the regional court.');
        $close((string) $first['proposal_id'], ChamberVote::OUTCOME_FAILED);
        $this->assertSame(ChamberVoteProposal::STATUS_REJECTED, ChamberVoteProposal::query()->find($first['proposal_id'])->status);
        $this->assertNotSame(Judiciary::STATUS_DISSOLVED, Judiciary::query()->find($this->courtId)->status);
        foreach ($this->seats as $seatId) {
            $this->assertSame('seated', DB::table('judicial_seats')->where('id', $seatId)->value('status'));
        }
        $this->fileCase('ann', CourtCase::KIND_CIVIL, []);

        // A second act, adopted: the court is dissolved through the vote close itself.
        $second = $this->dissolutionAct('member1', $this->creatingLegislature, 'Merged into the regional court.');
        $close((string) $second['proposal_id'], ChamberVote::OUTCOME_ADOPTED);

        $proposal = ChamberVoteProposal::query()->find($second['proposal_id']);
        $this->assertSame(ChamberVoteProposal::STATUS_ADOPTED, $proposal->status);
        $this->assertSame('judiciaries', (string) $proposal->result_type);
        $this->assertSame($this->courtId, (string) $proposal->result_id);
        $this->assertSame(Judiciary::STATUS_DISSOLVED, Judiciary::query()->find($this->courtId)->status);
        foreach ($this->seats as $seatId) {
            $this->assertSame('term_ended', DB::table('judicial_seats')->where('id', $seatId)->value('status'));
        }
        $this->assertSame('This court was dissolved. It takes no new cases.', $this->refused(fn () => $this->fileCase('ann', CourtCase::KIND_CIVIL, [])));

        // A second close of the same vote writes nothing more.
        $close((string) $second['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame(1, Law::query()->where('scope_judiciary_id', $this->courtId)->count());
    }

    // =========================================================================
    // Fixture
    // =========================================================================

    /** A plain fixture table: uuid key (or a bigint seq key), text columns, timestamps. */
    private function table(string $name, array $columns, string $key = 'id'): void
    {
        Schema::dropIfExists($name);
        Schema::create($name, function ($t) use ($columns, $key) {
            if ($key === 'seq') {
                $t->bigIncrements('seq');
            } else {
                $t->uuid('id')->primary();
            }
            foreach (array_unique($columns) as $column) {
                if ($column !== $key && ! ($key === 'id' && $column === 'id')) {
                    $t->text($column)->nullable();
                }
            }
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    private function seedPlace(): void
    {
        $this->town = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $this->town, 'name' => 'Elm Town', 'slug' => 'elm-town', 'adm_level' => 3]);

        foreach (['ann' => true, 'visitor' => false, 'judge1' => true, 'judge2' => true, 'judge3' => true, 'judge4' => true, 'member1' => true, 'member2' => true] as $key => $resident) {
            $id = (string) Str::uuid();
            DB::table('users')->insert(['id' => $id, 'name' => ucfirst($key), 'email' => $key.'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);
            if ($resident) {
                DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $id, 'jurisdiction_id' => $this->town, 'is_active' => true, 'depth' => 0, 'confirmed_at' => now()]);
            }
            $this->people[$key] = User::query()->findOrFail($id);
        }

        $this->creatingLegislature = (string) Str::uuid();
        $this->otherLegislature = (string) Str::uuid();
        DB::table('legislatures')->insert([
            ['id' => $this->creatingLegislature, 'jurisdiction_id' => $this->town, 'status' => 'active'],
            ['id' => $this->otherLegislature, 'jurisdiction_id' => $this->town, 'status' => 'active'],
        ]);
        DB::table('legislature_members')->insert([
            ['id' => (string) Str::uuid(), 'legislature_id' => $this->creatingLegislature, 'user_id' => $this->people['member1']->id, 'status' => 'seated'],
            ['id' => (string) Str::uuid(), 'legislature_id' => $this->otherLegislature, 'user_id' => $this->people['member2']->id, 'status' => 'seated'],
        ]);

        $this->courtId = (string) Str::uuid();
        DB::table('judiciaries')->insert(['id' => $this->courtId, 'jurisdiction_id' => $this->town, 'court_name' => 'Elm Town Court', 'status' => Judiciary::STATUS_APPOINTED, 'source_legislature_id' => $this->creatingLegislature]);

        $this->termId = (string) Str::uuid();
        DB::table('terms')->insert(['id' => $this->termId, 'office_kind' => 'judicial_seat', 'holder_user_id' => $this->people['judge1']->id, 'jurisdiction_id' => $this->town, 'starts_on' => '2026-01-01', 'ends_on' => '2036-01-01', 'status' => 'active']);
        foreach (['judge1', 'judge2', 'judge3', 'judge4'] as $n => $key) {
            $seatId = (string) Str::uuid();
            DB::table('judicial_seats')->insert(['id' => $seatId, 'judiciary_id' => $this->courtId, 'user_id' => $this->people[$key]->id, 'seat_number' => $n + 1, 'status' => 'seated',
                'term_id' => $key === 'judge1' ? $this->termId : null, 'term_starts_on' => '2026-01-01', 'term_ends_on' => '2036-01-01']);
            $this->seats[$key] = $seatId;
        }

        $executive = (string) Str::uuid();
        DB::table('executives')->insert(['id' => $executive, 'jurisdiction_id' => $this->town, 'status' => 'active']);
        $this->orderId = (string) Str::uuid();
        DB::table('executive_orders')->insert(['id' => $this->orderId, 'executive_id' => $executive, 'order_no' => 'EO-2027-1', 'title' => 'Curfew order', 'body' => 'Shops close at ten.', 'status' => ExecutiveOrder::STATUS_ISSUED, 'issued_at' => now()]);

        $this->orgId = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $this->orgId, 'name' => 'River Mill', 'slug' => 'river-mill', 'jurisdiction_id' => $this->town, 'status' => Organization::STATUS_ACTIVE, 'is_active' => true, 'is_cgc' => true, 'ip_is_public_domain' => true]);
    }

    private function fileCase(string $who, string $kind, array $subject): CourtCase
    {
        $result = app(ConstitutionalEngine::class)->file('F-IND-017', $this->people[$who], [
            'judiciary_id' => $this->courtId,
            'jurisdiction_id' => $this->town,
            'kind' => $kind,
            'title' => 'A case about '.$kind,
            'statement_of_claim' => 'The claim.',
        ] + $subject);

        return CourtCase::query()->findOrFail((string) $result->recorded['case_id']);
    }

    private function seatPanel(CourtCase $case): void
    {
        $panel = (string) Str::uuid();
        DB::table('panels')->insert(['id' => $panel, 'case_id' => $case->id, 'judiciary_id' => $this->courtId, 'size' => 3, 'status' => 'seated']);
        foreach (['judge1', 'judge2', 'judge3'] as $key) {
            DB::table('panel_judges')->insert(['id' => (string) Str::uuid(), 'panel_id' => $panel, 'judicial_seat_id' => $this->seats[$key], 'user_id' => $this->people[$key]->id, 'status' => 'seated']);
        }
        DB::table('cases')->where('id', $case->id)->update(['panel_id' => $panel, 'status' => CourtCase::STATUS_HEARD]);
    }

    /** The verdict is an existing route (not a form); the fixture records the panel's decision. */
    private function recordVerdict(CourtCase $case, string $outcome): void
    {
        DB::table('verdicts')->insert(['id' => (string) Str::uuid(), 'case_id' => $case->id, 'decided_by' => 'panel', 'outcome' => $outcome, 'panel_vote_for' => 2, 'panel_vote_against' => 1, 'decided_at' => now()]);
        DB::table('cases')->where('id', $case->id)->update(['status' => CourtCase::STATUS_DECIDED, 'decided_at' => now()]);
    }

    private function opinion(string $who, CourtCase $case, array $extra = []): void
    {
        app(ConstitutionalEngine::class)->file('F-JDG-003', $this->people[$who], [
            'case_id' => (string) $case->id,
            'kind' => Opinion::KIND_MAJORITY,
            'title' => 'Opinion of the court',
            'body' => 'The reasons.',
        ] + $extra);
    }

    private function ruling(string $who, CourtCase $case, string $ruling, string $effect): void
    {
        // Ruling 2026-12-19: a ruling names a motion of the case. The fixture files one motion.
        if (! DB::table('case_filings')->where('case_id', (string) $case->id)->where('filing_kind', 'motion')->whereNull('ruling')->exists()) {
            DB::table('case_filings')->insert(['id' => (string) Str::uuid(), 'case_id' => (string) $case->id, 'filing_form' => 'F-ADV-002',
                'filing_kind' => 'motion', 'title' => 'Motion about the order', 'created_at' => now()]);
        }
        app(ConstitutionalEngine::class)->file('F-JDG-014', $this->people[$who], [
            'case_id' => (string) $case->id,
            'filing_kind' => 'motion',
            'ruling' => $ruling,
            'ruling_reason' => 'The order would cause harm before the case is decided.',
            'order_effect' => $effect,
        ]);
    }

    /** @return array<string, mixed> */
    private function dissolutionAct(string $who, string $legislatureId, string $reason): array
    {
        return app(ConstitutionalEngine::class)->file('F-LEG-044', $this->people[$who], [
            'legislature_id' => $legislatureId,
            'reason_text' => $reason,
        ])->recorded;
    }

    /** Run a filing that must be refused, and return the refusal sentence. */
    private function refused(callable $filing): string
    {
        try {
            $filing();
        } catch (ConstitutionalViolation $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('The filing was expected to be refused.');
    }
}

/**
 * Roles from three facts: a confirmed residency gives R-03, a current legislature seat gives
 * R-09, a seated judge seat gives R-19.
 */
class CourtPathRoles implements ResolvesRoles
{
    public function rolesFor(?User $user): array
    {
        if ($user === null) {
            return [];
        }
        $id = (string) $user->getKey();
        $roles = ['R-01'];
        if (DB::table('residency_confirmations')->where('user_id', $id)->where('is_active', true)->exists()) {
            $roles[] = 'R-03';
        }
        if (DB::table('legislature_members')->where('user_id', $id)->whereIn('status', ['elected', 'seated'])->exists()) {
            $roles[] = 'R-09';
        }
        if (DB::table('judicial_seats')->where('user_id', $id)->where('status', 'seated')->exists()) {
            $roles[] = 'R-19';
        }

        return $roles;
    }
}
