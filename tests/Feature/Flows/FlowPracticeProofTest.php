<?php

namespace Tests\Feature\Flows;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\BoardChairElection;
use App\Models\User;
use App\Services\Flows\FlowActs;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\CivicFlowFixture;
use Tests\TestCase;

/**
 * Lane GF2b: the proof of practice.
 *
 *   - the bench tables carry the rules of the baseline: a second seat with the same number on a
 *     board, a value a check refuses, a second active residency of a person in a place, and an
 *     update of an append-only table are refused here as PostgreSQL refuses them;
 *   - every practice flow of the box is walked end to end by the same walker the command
 *     `flows:prove-practice` runs on a box (Practice/PracticeProver), on tables with those rules
 *     and with the foreign keys between them: every read, every act, every scripted move passes,
 *     every act step and every move is reached, and nothing stays;
 *   - the command proves the rehearsal first and refuses to walk when it does not hold.
 *
 * The F-ORG-010 handler is a stub (the chair vote service needs PostgreSQL); the command on a box
 * runs the real one.
 */
class FlowPracticeProofTest extends TestCase
{
    use CivicFlowFixture;

    protected function setUp(): void
    {
        parent::setUp();
        // Work row W-1085: the practice of become-resident waits here. The default confirms a declared home at once, and
        // that confirmation reads the places above with PostgreSQL only (BecomeResidentLiveTest proves it on a box).
        config(['cga.residency_verification' => 'owner']);
        Schema::dropIfExists('personal_tasks');
        $this->bootCivic([
            'legislature_sessions', 'session_attendance', 'bills', 'bill_versions', 'motions', 'chamber_votes', 'chamber_vote_tallies', 'vote_casts',
            'matrix_identities', 'social_profiles', // work rows W-0889, W-0891: the floor of a sitting and of a court room
            'cases', 'case_parties', 'case_filings', 'panels', 'panel_judges', 'verdicts',
            'election_races', 'ballot_envelopes', 'ballots', 'legislature_district_jurisdictions',
            // Lane GF5-B: the window of a residency claim (ResidencyService::thresholdDays).
            'constitutional_settings',
            'clock_timers', 'committee_meetings', 'committee_reports', 'petitions', 'petition_signatures', // lane GF5-A
            // Lane GF6-B: the executive, election board, organization and bill flows.
            'laws', 'law_versions', 'executive_orders', 'departments', 'emergency_powers', 'tabulations', 'tabulation_rounds', 'race_results',
            'election_audits', 'election_certifications', 'vacancies', 'legislature_district_maps', 'legislature_districts',
            'org_ownership_stakes', 'org_contracts', 'org_document_packages', 'referendum_questions',
        ], foreignKeys: true);
        // A table a migration after the baseline makes: the two columns the race footprint reads.
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        \Tests\Feature\Flows\Concerns\ExoFlowSupport::pgLocks(); // lane GF6-B: the order number lock on sqlite
        Schema::create('personal_tasks', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->nullable();
            $t->uuid('project_id')->nullable();
            $t->string('title');
            $t->string('status')->default('open');
            $t->integer('priority')->default(3);
            $t->timestampTz('due_at')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        $this->app->instance(BoardChairElection::class, new class implements FormHandler
        {
            public function module(): string
            {
                return 'organizations';
            }

            public function event(): string
            {
                return 'board.chair.participation';
            }

            public function requiredRoles(): array
            {
                return ['R-01'];
            }

            public function systemOnly(): bool
            {
                return false;
            }

            public function handle(?User $actor, array $payload): array
            {
                return ['action' => $payload['action'] ?? null];
            }
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('personal_tasks');
        Schema::dropIfExists('legislature_type_b_panel_jurisdictions');
        $this->dropCivic();
        parent::tearDown();
    }

    private function refused(\Closure $write, string $what): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The bench table did not refuse '.$what.'.');
    }

    public function test_the_bench_tables_carry_the_rules_of_the_baseline(): void
    {
        $this->assertContains('board_seats_one_seat_no', self::$carried['board_seats']['unique']);
        $this->assertContains('boards_one_per_body', self::$carried['boards']['unique']);
        $this->assertContains('boards_owner_seats_check', self::$carried['boards']['checks']);
        $this->assertContains('board_seats_seat_class_check', self::$carried['board_seats']['checks']);
        $this->assertContains('vote_casts_caster_xor', self::$carried['vote_casts']['checks']);
        $this->assertContains('election_races_seats_check', self::$carried['election_races']['checks']);
        // The rules a box holds today, not the ones of the baseline day: the migrations after it are read too.
        $this->assertContains('election_races_type_b_unit_unique', self::$carried['election_races']['unique']);
        $this->assertContains('legislatures_live_jurisdiction_uq', self::$carried['legislatures']['unique']);
        $this->assertContains('case_filings_filing_form_check', self::$carried['case_filings']['checks']);
        DB::table('election_races')->where('id', 'none')->whereNull('type_b_panel_id')->count(); // the column a later migration adds
        $this->assertContains('residency_confirmations_user_jur_active_unique', self::$carried['residency_confirmations']['unique']);
        $this->assertContains('legislature_members_one_current', self::$carried['legislature_members']['unique']);
        $this->assertContains('jurisdictions_slug_unique', self::$carried['jurisdictions']['unique']);
        $this->assertNotEmpty(self::$carried['public_records']['triggers']);
        $this->assertNotEmpty(self::$carried['case_filings']['triggers']);
        $this->assertNotEmpty(self::$carried['board_seats']['foreign']);

        // The rule that failed on a box (board_seats_one_seat_no): one seat number once on a board, whatever the side.
        $ann = $this->person('Ann');
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Testville', 'slug' => 'testville', 'created_at' => now(), 'updated_at' => now()]);
        $org = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => 'organizations', 'boardable_id' => $org, 'owner_seats' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $seat = fn (string $class, int $no) => ['id' => (string) Str::uuid(), 'board_id' => $board, 'seat_class' => $class, 'seat_no' => $no,
            'holder_user_id' => $ann->id, 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()];
        DB::table('board_seats')->insert($seat('owner_elected', 1));
        $this->refused(fn () => DB::table('board_seats')->insert($seat('worker_elected', 1)), 'a second seat 1 on one board');
        $this->refused(fn () => DB::table('board_seats')->insert($seat('sample_class', 2)), 'a seat class the check does not allow');
        $this->refused(fn () => DB::table('board_seats')->insert(['board_id' => (string) Str::uuid()] + $seat('owner_elected', 3)), 'a seat on a board that does not exist');
        $this->refused(fn () => DB::table('boards')->insert(['id' => (string) Str::uuid(), 'boardable_type' => 'organizations', 'boardable_id' => (string) Str::uuid(),
            'owner_seats' => 0, 'created_at' => now(), 'updated_at' => now()]), 'a board with no owner seat');
        $this->refused(fn () => DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'testville', 'created_at' => now(), 'updated_at' => now()]), 'a second place with one slug');
        $this->refused(fn () => DB::table('jurisdictions')->insert(['id' => (string) Str::uuid(), 'name' => 'No slug', 'created_at' => now(), 'updated_at' => now()]), 'a place with no slug');
        $live = fn () => ['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $place, 'days_confirmed' => 30, 'confirmed_at' => now(), 'is_active' => true];
        DB::table('residency_confirmations')->insert($live());
        $this->refused(fn () => DB::table('residency_confirmations')->insert($live()), 'a second active residency of a person in a place');
        $this->refused(fn () => DB::table('audit_log')->where('event', 'genesis')->update(['event' => 'changed']), 'an update of the audit chain');

        // A PostgreSQL rule sqlite cannot read is left out and listed, never half carried.
        $this->assertNull(self::lite("((slug)::text ~ '^[a-z]+$'::text)", ['slug']));
        $this->assertSame("((\"status\") IN ('a', 'b'))", self::lite("((status)::text = ANY ((ARRAY['a'::character varying, 'b'::character varying])::text[]))", ['status']));
        $this->assertSame('("is_chair" AND (("status") = \'seated\') AND ("deleted_at" IS NULL))',
            self::lite("(is_chair AND ((status)::text = 'seated'::text) AND (deleted_at IS NULL))", ['is_chair', 'status', 'deleted_at']));
        $this->assertNull(self::lite('(other_column > 0)', ['status']));
    }

    public function test_every_practice_flow_walks_end_to_end_on_tables_with_the_rules_and_nothing_stays(): void
    {
        $ann = $this->person('Ann');
        // Lane GF10: the person practising has a real home (an active claim and its residency), as on
        // a box in use. Every world and act runs over that state (the one-per-person rules hold).
        $home = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $home, 'name' => 'Real town', 'slug' => 'real-town', 'created_at' => now(), 'updated_at' => now()]);
        $claim = (string) Str::uuid();
        DB::table('residency_claims')->insert(['id' => $claim, 'user_id' => $ann->id, 'jurisdiction_id' => $home, 'status' => 'active',
            'declared_at' => now()->subYear(), 'ping_consent_at' => now()->subYear(), 'verified_at' => now()->subYear(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $home, 'claim_id' => $claim,
            'days_confirmed' => 30, 'confirmed_at' => now()->subYear(), 'is_active' => true]);
        $this->publishTraining('F-LEG-004');
        foreach (['F-JDG-011', 'F-ADV-002'] as $form) {
            $track = config('cga.education.gated_forms')[$form] ?? null;
            if ($track !== null && ! DB::table('education_tracks')->where('key', $track)->exists()) {
                $this->publishTraining($form);
            }
        }
        $prover = app(PracticeProver::class);
        $this->assertSame([], $prover->guard());
        // Every flow file is walked by one test: the flows below here, the home flows by FlowHomeTest
        // (their tables come from migrations this fixture does not run). A flow with no practice mode has no walk.
        $walked = ['add-task', 'advocate-first-case', 'become-resident', 'bluetooth-speaker', 'board-chair-vote', 'certify-election', 'chamber-vote', 'committee-meeting', 'court-hearing', 'executive-order', 'propose-bill', 'ranked-ballot', 'sign-petition', 'speaker-session', 'stand-for-office', 'start-organization'];
        // Work row W-1028: every flow file has a practice mode. The first start and the meeting-transcript
        // guide are walked by TourGateFlowsTest (the first start shows its screens as samples and the node
        // makes no answer real in practice; the caption table comes from a migration this fixture does not run).
        $noPractice = [];
        $all = array_keys(app(FlowRegistry::class)->all());
        $this->assertSame([], array_values(array_diff($all, $walked, FlowHomeTest::WALKS, CourtRoomFlowsProofTest::WALKS, MoreFlowsProofTest::WALKS, OrgFlowsProofTest::WALKS, FlowBoxTest::WALKS, FlowSetupTest::WALKS, FlowKeysTest::WALKS, RoleFlowsProofTest::WALKS, TourGateFlowsTest::WALKS, $noPractice)), 'A flow file no test walks.');
        $this->assertSame([], array_values(array_intersect($walked, FlowHomeTest::WALKS)));
        $this->assertSame(array_values(array_diff($all, $noPractice)), array_keys($prover->practiceFlows()));
        $flows = array_intersect_key($prover->practiceFlows(), array_flip($walked));
        $this->assertSame($walked, array_keys($flows));

        $before = $this->everything();
        $head = $this->chainHead();
        $lines = [];
        foreach ($flows as $def) {
            $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)), $def['id']);
            array_push($lines, ...$prover->flow($def, $ann));
        }
        $failed = array_values(array_filter($lines, fn ($l) => ! $l['ok']));
        $this->assertSame([], $failed, json_encode(['failed' => $failed, 'reported' => $this->reported], JSON_PRETTY_PRINT));

        // Every act and every scripted move of every flow ran (the walker says so when one did not), in each walk it is on.
        $acts = array_values(array_filter($lines, fn ($l) => $l['kind'] === 'act'));
        $this->assertCount(48, $acts); // lane display 2 (a speaker and a headset are paired), W-0894 1 (the founder names a helper), W-0889 1 (the Speaker recognizes a hand), W-0891 1 (the judge calls a person to the stand), W-0885 3 (the registration, the case for the client and the brief of the advocate), W-0878 1 (the amendment of the bill), W-0876 1 (the audit of the certified election), W-0862 1 (the two-chamber cast), W-0863 1 (the acceptance that forms the panel), lane GF6-B 6 (an order, a candidacy decision and a certification, a founding and its board, a bill), 11, lane GF5-B 6 (two declarations of a home, two candidacies, a motion and evidence), lane GF5-A 13 (speaker-session 6, committee-meeting 6, sign-petition 1)
        $this->assertContains('accepted, 10 scripted moves', array_column($acts, 'note')); // the nine sample ballots and the count
        $this->assertSame($before, $this->everything(), 'A proof walk leaves no row.');
        $this->assertSame($head, $this->chainHead(), 'A proof walk leaves no audit entry.');
        $this->assertSame(0, DB::table('flow_runs')->count(), 'A proof walk keeps its run in memory.');
        $this->assertSame(0, DB::table('flow_completions')->count());
        $this->assertSame($before['users'][0], $prover->counts(['users', 'no_such_table'], 5)['users']);
        $this->assertNull($prover->counts(['no_such_table'], 5)['no_such_table']);
    }

    public function test_the_command_proves_the_rehearsal_first_and_refuses_to_walk_without_it(): void
    {
        $this->person('Ann');
        $this->publishTraining('F-LEG-004');
        $this->artisan('flows:prove-practice', ['--flow' => ['add-task', 'chamber-vote']])
            ->expectsOutputToContain('GUARD  the rehearsal holds')
            ->expectsOutputToContain('the audit chain head is unchanged')
            ->expectsOutputToContain('Practice is proven on this database')
            ->assertExitCode(0);

        // A rehearsal that opens no transaction and holds nothing: the guard sees it and nothing is walked.
        $builds = Scenarios::$builds;
        $this->app->bind(Rehearsal::class, fn () => new class
        {
            public function run(\Closure $fn): array
            {
                return ['value' => $fn(), 'held' => []];
            }
        });
        $this->artisan('flows:prove-practice')
            ->expectsOutputToContain('The rehearsal guard is not active. Nothing was walked.')
            ->assertExitCode(1);
        $this->assertSame($builds, Scenarios::$builds);
        $this->assertSame(0, DB::table('jurisdictions')->where('slug', 'like', 'sample-%')->count(), 'The guard left no sample row.');
    }

    /** Lane T1: `tour:prove` plays the grand tour headless: the coverage, the flows in the order of the tour, the chain head. */
    public function test_the_tour_command_plays_the_flows_in_the_order_of_the_tour_and_the_chain_head_is_unchanged(): void
    {
        $this->person('Ann');
        $this->publishTraining('F-LEG-004');
        $head = $this->chainHead();
        $plan = app(\App\Services\Flows\Tour\FlowTour::class);
        $walks = count($plan->walks(app(FlowRegistry::class)->get('chamber-vote'))) + count($plan->walks(app(FlowRegistry::class)->get('add-task')));
        $this->artisan('tour:prove', ['--flow' => ['chamber-vote', 'add-task']])
            ->expectsOutputToContain('GUARD  the rehearsal holds')
            ->expectsOutputToContain('TOUR   13 chapters hold every flow file once; the tour plays '.count(app(FlowRegistry::class)->all()).' flows in '.count(app(\App\Services\Flows\Tour\FlowTour::class)->stops()).' walks')
            ->expectsOutputToContain('== chapter household')
            ->expectsOutputToContain('== chapter legislator')
            ->expectsOutputToContain('the audit chain head is unchanged')
            ->expectsOutputToContain('steps walked in '.$walks.' walks; 2 of 2 flows covered')
            ->expectsOutputToContain('TOUR   every flow file is played.')
            ->expectsOutputToContain('page families:')
            ->expectsOutputToContain('TOUR   audit chain head unchanged')
            ->expectsOutputToContain('Practice is proven on this database')
            ->assertExitCode(0);
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('flow_runs')->count(), 'The headless tour keeps its runs in memory.');

        // The walker of the tour: every walk of the flow (work row W-1029), one line per step, every one passed.
        $prover = app(PracticeProver::class);
        $lines = $prover->tour(app(FlowRegistry::class)->get('chamber-vote'), User::query()->firstOrFail());
        $this->assertSame([], array_values(array_filter($lines, fn ($l) => ! $l['ok'])));
        $this->assertSame(array_column($plan->walks(app(FlowRegistry::class)->get('chamber-vote')), 'name'), array_values(array_unique(array_column($lines, 'walk'))));
        $this->assertGreaterThan(1, count(array_unique(array_column($lines, 'walk'))), 'more than the first walk');
        $this->assertSame($head, $this->chainHead());
    }

    public function test_the_tables_the_command_counts_exist_in_the_baseline_and_leave_the_ballot_tables_alone(): void
    {
        $baseline = (string) file_get_contents(base_path('database/schema/pgsql-schema.sql'));
        foreach (PracticeProver::TABLES as $table) {
            if (in_array($table, ['personal_tasks', 'flow_runs', 'flow_completions', 'routines', 'routine_runs', 'device_pairings', 'personal_calendars',
                'personal_events', 'households', 'household_members', 'household_homes', 'household_link_invites', 'assistant_refusals', 'sign_in_tries',
                'resident_agreements', 'resident_agreement_signers', 'clauses', 'redlines',
                'relationship_invites', 'join_requests', 'node_connections', 'user_integrations', 'node_choices', 'backup_events', 'currencies', 'budgets', 'budget_lines',
                'body_meetings', 'body_motions', 'body_motion_votes', 'body_cases', 'org_restructures', 'org_restructure_consents', 'published_rankings',
                'node_bundles', 'node_public_access', 'credential_assets', 'map_bundle_settings', 'map_choices', 'atlas_people_optins'], true)) {
                continue; // made by later migrations
            }
            $this->assertStringContainsString('CREATE TABLE public.'.$table.' (', $baseline, $table);
        }
        $this->assertNotContains('ballots', PracticeProver::TABLES);
        $this->assertNotContains('ballot_pool', PracticeProver::TABLES);
        $this->assertNotContains('ballot_envelopes', PracticeProver::TABLES);
        $this->assertFalse(FlowActs::SERVICES['tasks.read']['sample_only'] ?? false, 'A read of the real list is never kept.');
    }
}
