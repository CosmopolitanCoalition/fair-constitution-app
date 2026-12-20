<?php

namespace Tests\Feature\Flows\Concerns;

use App\Models\Law;
use App\Models\User;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane GF14: what the five role flow tests share (FileCaseFlowTest, BudgetActFlowTest,
 * NominateJudgeFlowTest, DepartmentReportFlowTest, ScheduleElectionFlowTest) and the proof test of
 * the lane (RoleFlowsProofTest).
 *
 *   ROLE_FLOW_TABLES  the baseline tables the five flows and their sample worlds write or read,
 *                     beside the more-flow tables (MoreFlowSupport::MORE_TABLES).
 *   bootRole()   the civic fixture with those tables and their foreign keys; the three money tables
 *                of the migrations after the baseline (currencies, budgets, budget_lines; their
 *                migrations hold PostgreSQL statements), the table of the type B panels, the
 *                Postgres lock functions as no-ops, the published training of the tracks that gate
 *                the forms, and the enactment service writing a real law row for an adopted budget.
 *   realCourtOf(), realBench(), realBoard()  real rows for the real-mode tests.
 */
trait RoleFlowSupport
{
    use MoreFlowSupport;

    protected const ROLE_FLOW_TABLES = [
        'cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'judicial_nominations', 'appropriations', 'department_reports',
        'matrix_identities', 'social_profiles',
        // Work rows W-0889, W-0890: the question of a sitting.
        'motions', 'bills', 'bill_versions',
        // Work row W-0874: the constitutional challenge path of file-case, its finding and its remedy.
        'constitutional_challenges', 'constitutional_findings', 'remedy_recommendations', 'finding_offending_laws',
        // Work row W-0881: the committee path of nominate-judge (a committee vote is cast in an open meeting).
        'committee_meetings',
        // Work row W-0888: a union process and the answers of the constituent chambers.
        'union_processes', 'multi_jurisdiction_votes', 'constituent_consents',
    ];

    protected function bootRole(): void
    {
        $this->bootCivic(array_merge(self::MORE_TABLES, self::ROLE_FLOW_TABLES), foreignKeys: true);
        foreach (['budget_lines', 'budgets', 'currencies', 'legislature_type_b_panel_jurisdictions'] as $t) {
            Schema::dropIfExists($t);
        }
        // Work row W-0881: the two columns of the committee path (migration 2026_09_13_150000 adds them
        // in a loop over PHP values, which the baseline reading does not carry).
        foreach (['judicial_committee_id', 'judicial_committee_vote_id'] as $column) {
            if (! Schema::hasColumn('judiciaries', $column)) {
                Schema::table('judiciaries', fn ($t) => $t->uuid($column)->nullable());
            }
        }
        // The money tables as their migrations make them (2026_07_25_000002 and _000030), without the
        // PostgreSQL statements.
        Schema::create('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('name', 64);
            $t->string('code', 8);
            $t->string('symbol', 8);
            $t->smallInteger('precision')->default(2);
            $t->string('unit_kind', 24)->default('abstract');
            $t->text('worth_basis')->nullable();
            $t->text('subdivisions')->nullable();
            $t->uuid('created_by_act_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('budgets', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('currency_id');
            $t->string('fiscal_label', 64);
            $t->decimal('total', 24, 6)->default(0);
            $t->string('status', 16)->default('draft');
            $t->uuid('enacting_act_id')->nullable();
            $t->timestampTz('enacted_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->foreign('currency_id')->references('id')->on('currencies');
        });
        Schema::create('budget_lines', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('budget_id');
            $t->string('line', 160);
            $t->decimal('amount', 24, 6);
            $t->uuid('department_id')->nullable();
            $t->uuid('appropriation_id')->nullable();
            $t->timestampsTz();
            $t->foreign('budget_id')->references('id')->on('budgets')->cascadeOnDelete();
        });
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        // Work row W-0874: the columns a later migration gives the laws of a finding.
        (require base_path('database/migrations/2027_01_04_120000_court_chain_multi_law_findings.php'))->up();
        \App\Services\Flows\Offers\OfferFacts::reset();
        ExoFlowSupport::pgLocks();
        $this->mock(\App\Services\AchievementService::class, function ($m) {
            $m->shouldReceive('awardSelf')->andReturn(false);
            $m->shouldReceive('awardSubject')->andReturn(false);
            $m->shouldReceive('awardState')->andReturn(false);
        });
        // An adopted budget writes its act (EnactmentService numbers a law under a Postgres lock).
        $this->mock(\App\Services\EnactmentService::class, function ($m) {
            $m->shouldReceive('enact')->andReturnUsing(fn () => (new Law)->forceFill(['id' => (string) Str::uuid()]));
            // Work row W-0886: a remedy of a court writes a law version. This path is plain and runs as it is.
            $m->shouldReceive('amendLaw')->andReturnUsing(fn (...$a) => app()->build(\App\Services\EnactmentService::class)->amendLaw(...$a));
            $m->shouldReceive('enactDirect')->andReturnUsing(function ($legislature, string $kind, string $title) {
                $id = (string) Str::uuid();
                DB::table('laws')->insert(['id' => $id, 'jurisdiction_id' => $legislature->jurisdiction_id, 'legislature_id' => $legislature->id,
                    'act_number' => 'Act '.Str::random(6), 'title' => $title, 'kind' => $kind, 'scale' => json_encode([$legislature->jurisdiction_id]),
                    'origin' => 'bill', 'status' => 'in_force', 'current_version_no' => 1, 'effective_at' => now(), 'enacted_at' => now(),
                    'created_at' => now(), 'updated_at' => now()]);

                return Law::query()->findOrFail($id);
            });
        });
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        Cache::flush();
        foreach (['F-LEG-004', 'F-BOG-002', 'F-ELB-001'] as $form) {
            $this->publishTraining($form);
        }
    }

    /** The flow file and its scenario are sound, its audience is the guide's, and every line key has its words in c_flow_roles. */
    protected function assertSoundFlow(string $flow, array $who, array $keys): void
    {
        $def = app(FlowRegistry::class)->get($flow);
        $this->assertSame([], app(FlowValidator::class)->validate($def));
        $scenario = app(Scenarios::class)->get((string) $def['practice']);
        $this->assertSame([], app(Scenarios::class)->validate($scenario, $def, app(RehearsalScan::class)));
        $this->assertSame($who, $def['audience']);
        $catalogue = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_flow_roles.json')), true);
        foreach ($keys as $key) {
            $this->assertIsString($catalogue[$key] ?? null, 'c_flow_roles.'.$key);
        }
    }

    /** The answers of a flow's practice walk, as its scenario's first proof walk gives them (reads resolved by the caller). */
    protected function proofAnswers(string $flow): array
    {
        $def = app(FlowRegistry::class)->get($flow);
        $scenario = app(Scenarios::class)->get((string) $def['practice']);

        return (array) ($scenario['prove'][0]['answers'] ?? []);
    }

    /** A real appointed court in a real place. */
    protected function realCourtOf(string $place, string $name = 'Riverton Court', ?string $source = null, ?string $mode = null): string
    {
        $court = (string) Str::uuid();
        DB::table('judiciaries')->insert(['id' => $court, 'jurisdiction_id' => $place, 'court_name' => $name, 'type' => 'appointed',
            'min_judges' => 5, 'judge_count' => 5, 'term_years' => 10, 'status' => 'appointed', 'nomination_mode' => $mode,
            'source_legislature_id' => $source, 'created_at' => now(), 'updated_at' => now()]);

        return $court;
    }

    /**
     * A real region court with one vacant seat of a real town below it. The town's chamber holds
     * $members. Returns the court, the town chamber and the region.
     *
     * @param  list<User>  $members
     * @return array{string, string, string}
     */
    protected function realBench(array $members): array
    {
        $region = $this->realPlace('Riverland');
        [$regionChamber] = $this->realChamber([$this->person('Rae'), $this->person('Rex'), $this->person('Rue')], $region);
        $town = $this->realPlace('Riverton');
        DB::table('jurisdictions')->where('id', $town)->update(['parent_id' => $region]);
        [$townChamber] = $this->realChamber($members, $town);
        $court = $this->realCourtOf($region, 'Riverland Court', $regionChamber, 'constituent');
        DB::table('judicial_seats')->insert(['id' => (string) Str::uuid(), 'judiciary_id' => $court, 'seat_number' => 1, 'status' => 'vacant',
            'seat_class' => 'constituent_nominated', 'nominating_jurisdiction_id' => $town, 'created_at' => now(), 'updated_at' => now()]);

        return [$court, $townChamber, $region];
    }

    /**
     * A real active election board of a real place with a scheduled general election. $seated holds a
     * seat on the board. Returns the board and the election.
     *
     * @return array{string, string}
     */
    protected function realBoard(?User $seated): array
    {
        $place = $this->realPlace('Riverton');
        [$legislature] = $this->realChamber([$this->person('Lee')], $place);
        $board = (string) Str::uuid();
        DB::table('election_boards')->insert(['id' => $board, 'jurisdiction_id' => $place, 'legislature_id' => $legislature, 'is_bootstrap' => false,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        if ($seated !== null) {
            DB::table('election_board_members')->insert(['id' => (string) Str::uuid(), 'election_board_id' => $board, 'user_id' => $seated->id,
                'status' => 'seated', 'term_starts_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'kind' => 'general', 'status' => 'scheduled',
            'election_board_id' => $board, 'legislature_id' => $legislature, 'created_at' => now(), 'updated_at' => now()]);

        return [$board, $election];
    }
}
