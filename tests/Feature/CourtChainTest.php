<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Bill;
use App\Models\CaseParty;
use App\Models\ClockTimer;
use App\Models\ConstitutionalChallenge;
use App\Models\ConstitutionalFinding;
use App\Models\CourtCase;
use App\Models\FindingOffendingLaw;
use App\Models\InstanceSettings;
use App\Models\JudicialSeat;
use App\Models\Judiciary;
use App\Models\Jurisdiction;
use App\Models\Law;
use App\Models\LawVersion;
use App\Models\Opinion;
use App\Models\OpinionLawLink;
use App\Models\Panel;
use App\Models\PanelJudge;
use App\Models\PublicRecord;
use App\Models\RemedyRecommendation;
use App\Models\User;
use App\Models\Verdict;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Judiciary\ConstitutionalChallengeService;
use App\Services\Judiciary\CourtChain;
use App\Services\Judiciary\MultiLawFindings;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Court chain lane (W-0688, W-0707), on the sqlite fixture connection.
 *
 *   - A finding that names two laws arms two veto windows and two remedy
 *     windows, and each law is resolved on its own path.
 *   - A finding that names one law runs exactly as before.
 *   - A child court names the court of its nearest ancestor with a seated court.
 *   - An appeal opens in that parent court and links both cases.
 *   - With no seated court above, the same court hears the appeal en banc
 *     (operator ruling appeals-workflow-rules = B, 2026-09-13).
 *   - The courts:link-parents command stops and resumes by its saved place.
 */
class CourtChainTest extends TestCase
{
    use \Tests\Concerns\AchievementSchema;

    private ConstitutionalEngine $engine;

    private int $next = 100;

    /** Columns the court chain migration adds; the fixture leaves them out so the migration adds them. */
    private const ADDED_BY_MIGRATION = [
        'finding_offending_laws' => ['status', 'resolution_path', 'resolution_ref_type', 'resolution_ref_id', 'resolved_at'],
        'remedy_recommendations' => ['law_id'],
        'bills' => ['targets_finding_law_id'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cga.demo_session_capture' => false]);
        Schema::dropIfExists('users');

        foreach ([User::class, Jurisdiction::class, Judiciary::class, JudicialSeat::class, Law::class, LawVersion::class,
            ConstitutionalChallenge::class, ConstitutionalFinding::class, RemedyRecommendation::class, FindingOffendingLaw::class,
            ClockTimer::class, Bill::class, CourtCase::class, CaseParty::class, Panel::class, PanelJudge::class, Verdict::class,
            Opinion::class, OpinionLawLink::class, PublicRecord::class, InstanceSettings::class, \App\Models\DoubleJeopardyClaim::class] as $class) {
            $this->tableFor(new $class);
        }
        Schema::dropIfExists('clocks');
        Schema::dropIfExists('case_filings');
        Schema::dropIfExists('court_chain_cursors');
        Schema::create('clocks', function (Blueprint $t) {
            $t->string('id')->primary();
            foreach (['name', 'type', 'default_value', 'amendable', 'fires_workflow', 'basis', 'created_at', 'updated_at'] as $c) {
                $t->text($c)->nullable();
            }
        });
        Schema::create('case_filings', function (Blueprint $t) {
            $t->bigIncrements('seq');
            $t->string('id')->nullable();
            foreach (['case_id', 'filing_form', 'filing_kind', 'filed_by_user_id', 'filed_by_role', 'advocate_id', 'title', 'body',
                'ruling', 'ruling_reason', 'accepted_at_state', 'record_id', 'audit_seq'] as $c) {
                $t->text($c)->nullable();
            }
            $t->timestamp('created_at')->nullable();
        });

        (require base_path('database/migrations/2027_01_04_120000_court_chain_multi_law_findings.php'))->up();

        $this->createAchievementTables();
        DB::table('clocks')->insert([['id' => 'CLK-11', 'name' => 'Judicial veto window'], ['id' => 'CLK-12', 'name' => 'Legislative remedy timeframe']]);
        InstanceSettings::create(['instance_name' => 'Court chain fixture', 'instance_class' => 'production']);

        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturn((new AuditEntry)->forceFill(['seq' => 1]));
        $this->app->instance(AuditService::class, $audit);

        $roles = $this->createMock(ResolvesRoles::class);
        $roles->method('rolesFor')->willReturn(['R-03', 'R-09', 'R-19', 'R-20', 'R-21']);
        $this->engine = new ConstitutionalEngine($audit, new ConstitutionalValidator, $roles, $this->createMock(TrainingGateService::class));

        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    /** A text-column table from a model's fillable list (the sqlite fixture pattern). */
    private function tableFor(object $model): void
    {
        $table = $model->getTable();
        $skip = self::ADDED_BY_MIGRATION[$table] ?? [];
        Schema::dropIfExists($table);
        Schema::create($table, function (Blueprint $t) use ($model, $skip) {
            if ($model instanceof PublicRecord) {
                $t->bigIncrements('seq');
            }
            foreach (array_unique([...$model->getFillable(), 'id', 'created_at', 'updated_at', 'deleted_at']) as $column) {
                if (in_array($column, $skip, true)) {
                    continue;
                }
                $column === 'id' ? $t->string('id')->unique() : $t->text($column)->nullable();
            }
        });
    }

    private function uid(): string
    {
        return sprintf('7d000000-0000-4000-8000-%012d', $this->next++);
    }

    private function person(): User
    {
        $id = $this->uid();
        $u = (new User)->forceFill(['id' => $id, 'name' => 'Person', 'display_name' => 'Person', 'email' => 'p'.substr($id, -6).'@example.test']);
        $u->save();

        return $u;
    }

    private function place(?string $parentId): string
    {
        $id = $this->uid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => 'Place '.$this->next, 'parent_id' => $parentId]);

        return $id;
    }

    private function court(string $jurisdictionId, string $status = Judiciary::STATUS_APPOINTED, ?string $parentCourt = null): Judiciary
    {
        return Judiciary::create(['id' => $this->uid(), 'jurisdiction_id' => $jurisdictionId, 'court_name' => 'Court '.$this->next,
            'type' => 'appointed', 'status' => $status, 'parent_judiciary_id' => $parentCourt]);
    }

    private function seatJudge(Judiciary $court): User
    {
        $judge = $this->person();
        JudicialSeat::create(['id' => $this->uid(), 'judiciary_id' => (string) $court->id, 'user_id' => (string) $judge->id, 'seat_number' => 1, 'status' => 'seated']);

        return $judge;
    }

    private function law(string $jurisdictionId, string $act): Law
    {
        $law = Law::create(['jurisdiction_id' => $jurisdictionId, 'act_number' => $act, 'title' => 'Act '.$act, 'kind' => 'ordinary',
            'status' => Law::STATUS_IN_FORCE, 'current_version_no' => 1, 'origin' => 'bill']);
        LawVersion::create(['law_id' => (string) $law->id, 'version_no' => 1, 'text' => 'Original text of '.$act, 'text_hash' => hash('sha256', $act),
            'source' => LawVersion::SOURCE_ENACTMENT, 'created_at' => now()]);

        return $law;
    }

    /** @return array{court:Judiciary, judge:User, a:Law, b:Law, challenge:ConstitutionalChallenge} */
    private function scene(): array
    {
        $place = $this->place(null);
        $court = $this->court($place);
        $judge = $this->seatJudge($court);
        $a = $this->law($place, '2027-1');
        $b = $this->law($place, '2027-2');
        $challenge = ConstitutionalChallenge::create([
            'jurisdiction_id' => $place, 'judiciary_id' => (string) $court->id, 'challenged_law_id' => (string) $a->id,
            'challenged_version_no' => 1, 'filed_by_user_id' => (string) $this->person()->id, 'claim_text' => 'These laws conflict.',
            'claimed_basis' => ConstitutionalChallenge::BASIS_CONSTITUTION, 'status' => ConstitutionalChallenge::STATUS_UNDER_REVIEW,
        ]);

        return compact('court', 'judge', 'a', 'b', 'challenge');
    }

    private function armed(string $clock, string $challengeId): array
    {
        return ClockTimer::query()->where('clock_id', $clock)->where('subject_id', $challengeId)->where('state', ClockTimer::STATE_ARMED)->get()->all();
    }

    // -------------------------------------------------------------------------
    // W-0688
    // -------------------------------------------------------------------------

    public function test_a_finding_with_two_laws_arms_two_windows_each_and_each_law_is_resolved_alone(): void
    {
        ['judge' => $judge, 'a' => $a, 'b' => $b, 'challenge' => $challenge] = $this->scene();

        $this->engine->file('F-JDG-004', $judge, [
            'challenge_id' => (string) $challenge->id, 'finds_contradiction' => true,
            'offending_law_ids' => [(string) $a->id, (string) $b->id], 'opinion_text' => 'Both acts contradict Art. I.',
        ]);
        $finding = ConstitutionalFinding::query()->where('challenge_id', $challenge->id)->firstOrFail();
        $rows = FindingOffendingLaw::query()->where('finding_id', $finding->id)->orderBy('id')->get();
        self::assertCount(2, $rows, 'One row per named law.');
        self::assertEqualsCanonicalizing([(string) $a->id, (string) $b->id], $rows->pluck('law_id')->map(fn ($v) => (string) $v)->all());
        self::assertSame(ConstitutionalChallenge::STATUS_FINDING_ISSUED, $challenge->fresh()->status);

        // One filing recommends a remedy for each law, with different windows.
        $this->engine->file('F-JDG-005', $judge, ['challenge_id' => (string) $challenge->id, 'remedies' => [
            ['law_id' => (string) $a->id, 'remedy_kind' => 'modify', 'recommended_text' => 'Corrected text.', 'rationale_text' => 'Removes the conflict.', 'remedy_timeframe_days' => 10, 'veto_window_days' => 5],
            ['law_id' => (string) $b->id, 'remedy_kind' => 'remove', 'rationale_text' => 'Cannot be saved.', 'remedy_timeframe_days' => 30, 'veto_window_days' => 20],
        ]]);
        self::assertSame(ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN, $challenge->fresh()->status);
        self::assertSame(2, RemedyRecommendation::query()->where('challenge_id', $challenge->id)->count());
        $veto = $this->armed('CLK-11', (string) $challenge->id);
        $remedy = $this->armed('CLK-12', (string) $challenge->id);
        self::assertCount(2, $veto, 'Two veto windows.');
        self::assertCount(2, $remedy, 'Two remedy windows.');
        self::assertCount(2, array_unique(array_map(fn ($t) => $t->payload['finding_law_id'], $veto)), 'Each veto window names its own law.');

        $rowA = FindingOffendingLaw::query()->where('finding_id', $finding->id)->where('law_id', $a->id)->firstOrFail();
        $rowB = FindingOffendingLaw::query()->where('finding_id', $finding->id)->where('law_id', $b->id)->firstOrFail();

        // After 11 days only law A's windows have both closed.
        $this->travel(11)->days();
        try {
            $this->engine->file('F-JDG-006', $judge, ['challenge_id' => (string) $challenge->id, 'finding_law_id' => (string) $rowB->id]);
            self::fail('Law B windows are still open.');
        } catch (ConstitutionalViolation) {
        }
        $this->engine->file('F-JDG-006', $judge, ['challenge_id' => (string) $challenge->id, 'finding_law_id' => (string) $rowA->id]);

        self::assertSame(2, (int) $a->fresh()->current_version_no, 'Law A gets the court text as version 2.');
        self::assertSame(LawVersion::SOURCE_JUDICIAL_REMEDY, LawVersion::query()->where('law_id', $a->id)->where('version_no', 2)->value('source'));
        self::assertSame(1, (int) $b->fresh()->current_version_no, 'Law B is untouched.');
        self::assertSame(MultiLawFindings::LAW_REMEDIED, $rowA->fresh()->status);
        self::assertSame(MultiLawFindings::LAW_WINDOW_OPEN, $rowB->fresh()->status);
        self::assertSame(ConstitutionalChallenge::STATUS_LEGISLATIVE_WINDOW_OPEN, $challenge->fresh()->status, 'The challenge waits for law B.');
        self::assertCount(1, $this->armed('CLK-11', (string) $challenge->id), 'Only law B keeps a veto window.');

        // Law B is fixed by the legislature inside its own remedy window.
        $cure = $this->law((string) $challenge->jurisdiction_id, '2027-3');
        $bill = (new Bill)->forceFill(['id' => $this->uid(), 'targets_challenge_id' => (string) $challenge->id, 'targets_finding_law_id' => (string) $rowB->id]);
        app(ConstitutionalChallengeService::class)->onRemedialEnactment($bill, $cure);

        self::assertSame(MultiLawFindings::LAW_AMENDED, $rowB->fresh()->status);
        $closed = $challenge->fresh();
        self::assertSame(ConstitutionalChallenge::STATUS_CLOSED, $closed->status, 'Every named law is resolved.');
        self::assertSame(ConstitutionalChallenge::PATH_LEGISLATIVE_AMENDMENT, $closed->resolution_path);
        self::assertCount(0, $this->armed('CLK-11', (string) $challenge->id));
        self::assertCount(0, $this->armed('CLK-12', (string) $challenge->id));

        // The finding page lists both laws with their states.
        $states = app(MultiLawFindings::class)->lawStates($finding->fresh());
        self::assertCount(2, $states);
        self::assertEqualsCanonicalizing([MultiLawFindings::LAW_REMEDIED, MultiLawFindings::LAW_AMENDED], array_column($states, 'state'));
    }

    public function test_a_one_law_finding_runs_as_before(): void
    {
        ['judge' => $judge, 'a' => $a, 'challenge' => $challenge] = $this->scene();

        // A list with one law is the one-law path.
        $this->engine->file('F-JDG-004', $judge, [
            'challenge_id' => (string) $challenge->id, 'finds_contradiction' => true,
            'offending_law_ids' => [(string) $a->id], 'opinion_text' => 'The act contradicts Art. I.',
        ]);
        self::assertSame(0, FindingOffendingLaw::query()->count(), 'A one-law finding writes no rows.');
        self::assertFalse(app(MultiLawFindings::class)->isMultiLawChallenge($challenge->fresh()));

        $this->engine->file('F-JDG-005', $judge, ['challenge_id' => (string) $challenge->id, 'remedy_kind' => 'modify',
            'recommended_text' => 'Corrected text.', 'rationale_text' => 'Removes the conflict.', 'remedy_timeframe_days' => 10, 'veto_window_days' => 5]);
        $rec = RemedyRecommendation::query()->where('challenge_id', $challenge->id)->firstOrFail();
        self::assertNull($rec->law_id, 'The one-law recommendation names no law_id.');
        self::assertSame((string) $rec->id, (string) $challenge->fresh()->remedy_id);
        $veto = $this->armed('CLK-11', (string) $challenge->id);
        self::assertCount(1, $veto);
        self::assertCount(1, $this->armed('CLK-12', (string) $challenge->id));
        self::assertArrayNotHasKey('finding_law_id', $veto[0]->payload);

        $this->travel(11)->days();
        $this->engine->file('F-JDG-006', $judge, ['challenge_id' => (string) $challenge->id]);
        self::assertSame(2, (int) $a->fresh()->current_version_no);
        $closed = $challenge->fresh();
        self::assertSame(ConstitutionalChallenge::STATUS_CLOSED, $closed->status);
        self::assertSame(ConstitutionalChallenge::PATH_JUDICIAL_REMEDY, $closed->resolution_path);
    }

    // -------------------------------------------------------------------------
    // W-0707
    // -------------------------------------------------------------------------

    public function test_a_child_court_names_the_court_of_its_nearest_seated_ancestor(): void
    {
        $root = $this->place(null);
        $middle = $this->place($root);
        $leaf = $this->place($middle);
        $top = $this->court($root);
        $child = $this->court($leaf, Judiciary::STATUS_CREATING);
        $chain = new CourtChain;

        // The creation act of a court (F-LEG-017 adopted) makes this same link call.
        $creation = (string) file_get_contents(app_path('Services/Judiciary/JudiciaryFormationService.php'));
        self::assertStringContainsString('$chain->link($judiciary);', $creation, 'A new court is linked when the creation act is adopted.');

        self::assertTrue($chain->link($child));
        self::assertSame((string) $top->id, (string) $child->fresh()->parent_judiciary_id, 'The middle place has no court, so the link skips it.');

        // A court is seated in the middle place: the child now names it.
        $mid = $this->court($middle);
        (new CourtChain)->onCourtSeated($mid);
        self::assertSame((string) $top->id, (string) $mid->fresh()->parent_judiciary_id);
        self::assertSame((string) $mid->id, (string) $child->fresh()->parent_judiciary_id);

        // The middle court is dissolved: the child goes back to the top court.
        $mid->forceFill(['status' => Judiciary::STATUS_DISSOLVED])->save();
        (new CourtChain)->onCourtDissolved($mid);
        self::assertSame((string) $top->id, (string) $child->fresh()->parent_judiciary_id);

        // The page block reads where appeals go and where they come from.
        $props = (new CourtChain)->pageProps($top->fresh());
        self::assertNull($props['goes_to']);
        self::assertContains((string) $child->id, array_column($props['comes_from'], 'id'));
        self::assertSame((string) $top->id, (new CourtChain)->pageProps($child->fresh())['goes_to']['id']);
    }

    /** A decided case in $court with $appellant as plaintiff. */
    private function decidedCase(Judiciary $court, User $appellant): CourtCase
    {
        $case = CourtCase::create(['id' => $this->uid(), 'docket_no' => 'case-2027-'.$this->next, 'judiciary_id' => (string) $court->id,
            'jurisdiction_id' => (string) $court->jurisdiction_id, 'kind' => CourtCase::KIND_CIVIL, 'title' => 'A v. B',
            'filed_via_form' => 'F-IND-017', 'court_severity' => 'serious', 'status' => CourtCase::STATUS_DECIDED, 'double_jeopardy_locked' => false]);
        Verdict::create(['id' => $this->uid(), 'case_id' => (string) $case->id, 'decided_by' => 'panel', 'outcome' => 'liable', 'double_jeopardy_flag' => false]);
        CaseParty::create(['id' => $this->uid(), 'case_id' => (string) $case->id, 'status' => CaseParty::STATUS_ACTIVE,
            'party_role' => CaseParty::ROLE_PLAINTIFF, 'party_type' => CaseParty::TYPE_INDIVIDUAL, 'party_user_id' => (string) $appellant->id]);

        return $case;
    }

    public function test_an_appeal_opens_in_the_parent_court_and_links_both_cases(): void
    {
        $root = $this->place(null);
        $leaf = $this->place($root);
        $top = $this->court($root);
        // The child court has no stored link yet; the appeal finds the parent by walking up.
        $child = $this->court($leaf);
        $appellant = $this->person();
        $original = $this->decidedCase($child, $appellant);

        $result = $this->engine->file('F-IND-027', $appellant, ['case_id' => (string) $original->id, 'grounds' => 'The ruling misread the statute.']);

        $appeal = CourtCase::query()->where('appeal_of_case_id', (string) $original->id)->firstOrFail();
        self::assertSame((string) $top->id, (string) $appeal->judiciary_id, 'The parent court hears the appeal.');
        self::assertSame(CourtCase::STATUS_APPEALED, $original->fresh()->status);
        self::assertFalse((bool) $result->recorded['en_banc']);
        self::assertSame((string) $top->id, (string) $child->fresh()->parent_judiciary_id, 'The link is stored on the way.');
    }

    public function test_with_no_seated_court_above_the_same_court_hears_the_appeal_en_banc(): void
    {
        $root = $this->place(null);
        $leaf = $this->place($root);
        $this->court($root, Judiciary::STATUS_CREATING); // not seated: it cannot hear an appeal
        $child = $this->court($leaf);
        $appellant = $this->person();
        $original = $this->decidedCase($child, $appellant);

        $result = $this->engine->file('F-IND-027', $appellant, ['case_id' => (string) $original->id, 'grounds' => 'Clear error.']);

        $appeal = CourtCase::query()->where('appeal_of_case_id', (string) $original->id)->firstOrFail();
        self::assertSame((string) $child->id, (string) $appeal->judiciary_id);
        self::assertTrue((bool) $result->recorded['en_banc']);
        self::assertStringContainsString('No seated court is above this one', (string) $result->recorded['heard_by']);
    }

    public function test_the_link_command_stops_and_resumes_by_its_saved_place(): void
    {
        $root = $this->place(null);
        $top = $this->court($root);
        $children = [];
        for ($i = 0; $i < 5; $i++) {
            $children[] = $this->court($this->place($root));
        }

        $this->artisan('courts:link-parents', ['--chunk' => 2, '--max-chunks' => 1])->assertExitCode(0);
        $saved = DB::table('court_chain_cursors')->where('key', 'link_parents')->first();
        self::assertNotNull($saved->cursor, 'The place is saved after the first chunk.');
        self::assertSame(2, (int) $saved->scanned);
        $linkedAfterOne = Judiciary::query()->where('parent_judiciary_id', (string) $top->id)->count();
        self::assertLessThan(5, $linkedAfterOne, 'One chunk does not finish the pass.');

        $this->artisan('courts:link-parents', ['--chunk' => 2, '--max-chunks' => 1])->assertExitCode(0);
        self::assertSame(4, (int) DB::table('court_chain_cursors')->where('key', 'link_parents')->value('scanned'), 'The second run continues after the first.');

        $this->artisan('courts:link-parents', ['--chunk' => 2])->assertExitCode(0);
        foreach ($children as $c) {
            self::assertSame((string) $top->id, (string) $c->fresh()->parent_judiciary_id);
        }
        self::assertNull($top->fresh()->parent_judiciary_id);
        self::assertNull(DB::table('court_chain_cursors')->where('key', 'link_parents')->value('cursor'), 'A finished pass clears the place.');
    }
}
