<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\Contracts\BallotBoxDelegate;
use App\Domain\Forms\FormRegistry;
use App\Domain\Forms\Handlers\BallotSubmission;
use App\Domain\Forms\Handlers\CandidacyRegistration;
use App\Http\Controllers\Legislature\SettingsController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\ChamberVote;
use App\Models\ElectionRace;
use App\Models\Law;
use App\Models\LegislatureMember;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ClockService;
use App\Services\EnactmentService;
use App\Services\Legislature\ChamberActService;
use App\Services\Legislature\CommitteeService;
use App\Services\Legislature\ElectionBoardTransitionService;
use App\Services\Powers\AgeOfMajority;
use App\Services\Powers\MilitaryAllocations;
use App\Services\Powers\MinorMarks;
use App\Services\Powers\ReservedPowerActs;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * powers-age lane (W-0715, W-0716): the registry of joint and reserved powers, the war act, the
 * military allocation bounded by the term, and the age of majority with the household minor mark.
 *
 * Runs on the sqlite fixture connection. The tables are made by hand with the columns these paths
 * read. The form engine, the handlers, the power registry, the allocation sweep and the minor
 * marks are the real ones. The audit chain needs PostgreSQL, so its append writes one plain row.
 * The chamber vote engine needs PostgreSQL too, so its open() records the vote type and the
 * thresholds are checked with its own pure lane functions. Enactment returns a law id.
 */
class PowersAndAgeOfMajorityTest extends TestCase
{
    use \Tests\Feature\Concerns\TrainingGateTables;

    /** @var list<array{type: string, votable: string}> the votes the fake chamber engine opened */
    public static array $opened = [];

    private string $root;

    private string $region;

    private string $town;

    protected function setUp(): void
    {
        parent::setUp();
        self::$opened = [];
        $this->tables();

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function __construct() {}

            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        // Roles are derived from facts: a residency gives R-03 and R-04, a current seat gives R-09.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }
                $roles = ['R-01'];
                if (DB::table('residency_confirmations')->where('user_id', $user->getKey())->where('is_active', true)->exists()) {
                    array_push($roles, 'R-03', 'R-04');
                }
                if (DB::table('legislature_members')->where('user_id', $user->getKey())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->exists()) {
                    $roles[] = 'R-09';
                }

                return $roles;
            }
        });
        $this->app->instance(ChamberVoteService::class, new class extends ChamberVoteService
        {
            public function __construct() {}

            public function open(string $bodyType, string $bodyId, string $voteType, ?Model $votable = null, ?string $stage = null, ?\App\Models\LegislatureSession $session = null, ?LegislatureMember $opener = null, ?string $basisOverride = null, ?\DateTimeInterface $closesAt = null): ChamberVote
            {
                PowersAndAgeOfMajorityTest::$opened[] = ['type' => $voteType, 'votable' => (string) $votable?->getKey()];

                return (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'votable_id' => (string) $votable?->getKey()]);
            }
        });
        $this->app->instance(EnactmentService::class, new class extends EnactmentService
        {
            public function __construct() {}

            public function enactDirect(\App\Models\Legislature $legislature, string $kind, string $title, string $text, ChamberVote $vote): Law
            {
                if ($vote->outcome !== ChamberVote::OUTCOME_ADOPTED) {
                    throw new ConstitutionalViolation('Direct adoption requires an adopted chamber vote.', 'Art. II §2');
                }

                return (new Law)->forceFill(['id' => (string) Str::uuid()]);
            }
        });
        $this->app->instance(AchievementService::class, new class extends AchievementService
        {
            public function __construct() {}

            public function awardSelf(User $filer, string $awardKey): bool
            {
                return false;
            }
        });
        $this->app->instance(RoleService::class, $this->createMock(RoleService::class));
        $this->app->bind(BallotBoxDelegate::class, fn () => new class implements BallotBoxDelegate
        {
            public function commit(?User $actor, ElectionRace $race, array $rankings): array
            {
                return ['race_id' => (string) $race->id, 'cast' => true];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->withoutVite();

        // A small tree: the top place, a region with places inside, and a town with none.
        $this->root = $this->place('Earthland', null);
        $this->region = $this->place('Northreach', $this->root);
        $this->town = $this->place('Millbrook', $this->region);
        DB::table('currencies')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->root, 'name' => 'Root', 'code' => 'RTC', 'precision' => 2, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function tables(): void
    {
        foreach (['military_allocations', 'war_declarations', 'household_link_invites', 'household_members', 'households', 'approvals', 'ballot_envelopes',
            'candidacies', 'election_races', 'elections', 'legislature_district_jurisdictions', 'legislature_type_b_panel_jurisdictions', 'residency_confirmations',
            'appropriations', 'budget_lines', 'budgets', 'currencies', 'laws', 'setting_changes', 'constitutional_settings', 'chamber_vote_proposals',
            'legislature_members', 'legislatures', 'jurisdictions', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->makeTrainingGateTables(); // the engine asks the training gate for every gated form
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test node', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->uuid('parent_id')->nullable();
            $t->integer('adm_level')->default(2);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->date('term_starts_on')->nullable();
            $t->date('term_ends_on')->nullable();
            $t->integer('type_a_seats')->default(5);
            $t->integer('type_b_seats')->default(0);
            $t->uuid('speaker_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('seat_type')->default('a');
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('chamber_vote_proposals', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('proposal_kind');
            $t->uuid('vote_id')->nullable();
            $t->text('payload')->nullable();
            $t->uuid('proposed_by_member_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampTz('decided_at')->nullable();
            $t->string('result_type')->nullable();
            $t->uuid('result_id')->nullable();
            $t->timestampsTz();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->unique();
            $t->integer('election_interval_months')->nullable();
            $t->uuid('last_amended_by_act_id')->nullable();
            $t->timestampTz('last_amended_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('setting_changes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->string('setting_key');
            $t->text('old_value')->nullable();
            $t->text('new_value')->nullable();
            $t->uuid('law_id')->nullable();
            $t->timestampTz('applied_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        Schema::create('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->string('act_number')->nullable();
            $t->uuid('enacting_bill_id')->nullable();
            $t->timestampTz('effective_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('currencies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('name')->nullable();
            $t->string('code')->nullable();
            $t->integer('precision')->default(6);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('budgets', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('legislature_id')->nullable();
            $t->uuid('currency_id');
            $t->string('fiscal_label');
            $t->decimal('total', 24, 6)->default(0);
            $t->string('status')->default('draft');
            $t->uuid('enacting_act_id')->nullable();
            $t->timestamp('enacted_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('budget_lines', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('budget_id');
            $t->string('line');
            $t->decimal('amount', 24, 6);
            $t->uuid('department_id')->nullable();
            $t->uuid('appropriation_id')->nullable();
            $t->timestamps();
        });
        Schema::create('appropriations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('law_id');
            $t->uuid('jurisdiction_id');
            $t->uuid('executive_id')->nullable();
            $t->string('line');
            $t->decimal('amount', 18, 2);
            $t->decimal('remaining', 18, 2);
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
        });
        Schema::create('legislature_district_jurisdictions', function ($t) {
            $t->uuid('district_id');
            $t->uuid('jurisdiction_id');
        });
        Schema::create('legislature_type_b_panel_jurisdictions', function ($t) {
            $t->uuid('panel_id');
            $t->uuid('jurisdiction_id');
        });
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->uuid('legislature_id')->nullable();
            $t->string('kind')->default('general');
            $t->string('status')->default('scheduled');
            $t->string('constitutional_version')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('election_races', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id')->index();
            $t->uuid('district_id')->nullable();
            $t->uuid('type_b_panel_id')->nullable();
            $t->uuid('jurisdiction_id');
            $t->string('seat_kind')->default('type_a');
            $t->integer('seats')->default(5);
            $t->string('electorate_type')->default('residents');
            $t->string('status')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('candidacies', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('race_id')->nullable()->index();
            $t->uuid('user_id');
            $t->string('status');
            $t->text('platform_statement')->nullable();
            $t->text('position_tags')->nullable();
            $t->timestampTz('residency_attested_at')->nullable();
            $t->timestampTz('validated_at')->nullable();
            $t->uuid('validated_by_member_id')->nullable();
            $t->string('rejection_reason')->nullable();
            $t->timestampTz('withdrawn_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('ballot_envelopes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable();
            $t->uuid('user_id');
            $t->string('kind');
            $t->uuid('referendum_question_id')->nullable();
            $t->timestampTz('committed_at')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        foreach (['2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor',
            '2026_12_15_110000_household_relationship_roles_and_link_invites', '2027_01_04_140000_create_powers_and_age_of_majority'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function place(string $name, ?string $parent): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'parent_id' => $parent, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function livesIn(User $u, string $place): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $place, 'is_active' => true, 'depth' => 0, 'confirmed_at' => now()]);
    }

    /** A chamber of a place with one serving member. Returns [legislature id, member user]. */
    private function chamber(string $place, ?string $termEndsOn = null): array
    {
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active', 'term_starts_on' => now()->subYear()->toDateString(),
            'term_ends_on' => $termEndsOn ?? now()->addYears(4)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $member = $this->person('Member '.Str::random(5));
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $member->id, 'seat_type' => 'a', 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);

        return [$legislature, $member];
    }

    private function engine(): ConstitutionalEngine
    {
        return app(ConstitutionalEngine::class);
    }

    /** The adoption dispatch of the chamber engine, with the services it does not use here mocked. */
    private function acts(): ChamberActService
    {
        return new ChamberActService(app(ChamberVoteService::class), app(EnactmentService::class), $this->createMock(PublicRecordService::class),
            $this->createMock(CommitteeService::class), $this->createMock(ElectionBoardTransitionService::class), app(SettingsResolver::class),
            $this->createMock(ClockService::class), app(RoleService::class));
    }

    /** Close an opened proposal vote with an outcome through the real adoption dispatch. */
    private function close(string $proposalId, string $outcome): void
    {
        $voteId = (string) DB::table('chamber_vote_proposals')->where('id', $proposalId)->value('vote_id');
        $vote = (new ChamberVote)->forceFill(['id' => $voteId, 'votable_id' => $proposalId, 'outcome' => $outcome]);
        $this->acts()->resolveProposalVote($vote, $outcome);
    }

    // ── W-0715: the powers page ─────────────────────────────────────────────

    public function test_the_powers_page_lists_each_power_with_its_levels_and_the_answer_for_this_place(): void
    {
        $this->get('/jurisdictions/northreach/powers')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Jurisdictions/Powers')
            ->where('place.name', 'Northreach')
            ->where('features.has_constituents', true)
            ->where('features.is_root', false)
            ->where('age_of_majority.value', 18)
            ->where('powers', function ($powers) {
                $rows = collect($powers)->keyBy('key');
                // Every level the registry names appears, and each row says why.
                $this->assertEqualsCanonicalizing(['every', 'encompassing', 'most_encompassing'], $rows->pluck('levels')->unique()->values()->all());
                $this->assertSame(['encompassing', true, 'has_constituents'], [$rows['war_declaration']['levels'], $rows['war_declaration']['may_use'], $rows['war_declaration']['reason']]);
                $this->assertSame(['most_encompassing', false, 'has_parent'], [$rows['currency']['levels'], $rows['currency']['may_use'], $rows['currency']['reason']]);
                $this->assertSame(['every', true, 'every_place'], [$rows['taxes_and_fees']['levels'], $rows['taxes_and_fees']['may_use'], $rows['taxes_and_fees']['reason']]);
                $this->assertSame('F-LEG-045', $rows['war_declaration']['form']);
                $this->assertSame('F-LEG-046', $rows['military_allocation']['form']);
                $this->assertSame('F-LEG-047', $rows['age_of_majority']['form']);
                foreach ($rows as $row) {
                    $this->assertNotSame('', $row['description']);
                }

                return true;
            }));

        // A place with no places inside may use the joint powers only.
        $this->get('/jurisdictions/millbrook/powers')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Jurisdictions/Powers')
            ->where('features.has_constituents', false)
            ->where('powers', function ($powers) {
                foreach ($powers as $row) {
                    $this->assertSame($row['levels'] === 'every', $row['may_use'], $row['key']);
                }
                $this->assertSame('no_constituents', collect($powers)->firstWhere('key', 'war_declaration')['reason']);

                return true;
            }));

        // The top place may use the currency power.
        $this->get('/jurisdictions/earthland/powers')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('powers', fn ($powers) => collect($powers)->firstWhere('key', 'currency')['may_use'] === true));
    }

    // ── W-0715: the war act ─────────────────────────────────────────────────

    public function test_a_war_declaration_is_refused_below_the_encompassing_level(): void
    {
        [$legislature, $member] = $this->chamber($this->town);

        try {
            $this->engine()->file('F-LEG-045', $member, ['legislature_id' => $legislature, 'title' => 'War', 'statement' => 'A test statement.']);
            $this->fail('A place with no places inside declared war.');
        } catch (ConstitutionalViolation $violation) {
            $this->assertStringContainsString('Art. V §5', $violation->citation);
        }

        $this->assertSame(0, DB::table('chamber_vote_proposals')->count(), 'No vote opens below the level.');
        $this->assertSame([], self::$opened);
        $this->assertTrue(DB::table('audit_log')->where('ref', 'F-LEG-045')->where('rejected', true)->exists(), 'The refusal is on the audit log.');
    }

    public function test_a_war_declaration_needs_a_supermajority_of_all_serving_members_in_each_chamber(): void
    {
        [$legislature, $member] = $this->chamber($this->region);

        $filed = $this->engine()->file('F-LEG-045', $member, ['legislature_id' => $legislature, 'title' => 'Declaration', 'statement' => 'A test statement.']);
        $proposalId = (string) $filed->recorded['proposal_id'];

        // The vote opens under the supermajority vote type, one lane per chamber.
        $this->assertSame([['type' => 'committee_create', 'votable' => $proposalId]], self::$opened);
        $config = ChamberVoteService::voteTypeConfig(ReservedPowerActs::VOTE_TYPES[ReservedPowerActs::KIND_WAR]);
        $this->assertSame(ChamberVote::BASIS_SUPERMAJORITY, $config['basis']);
        $this->assertSame('serving', $config['denominator']);
        $this->assertSame('per_kind', $config['bicameral']);

        // Nine serving members: six yes is two thirds of all serving. Five is not, even with every member present.
        $lane = ChamberVoteService::laneThresholds(9, $config['basis']);
        $this->assertSame(6, $lane['required_yes']);
        $passes = ChamberVoteService::laneResult(9, $lane['quorum_required'], $lane['required_yes'], 9, 6, 3);
        $fails = ChamberVoteService::laneResult(9, $lane['quorum_required'], $lane['required_yes'], 9, 5, 4);
        $this->assertSame(ChamberVote::OUTCOME_ADOPTED, ChamberVoteService::voteOutcome([$passes, $passes]));
        $this->assertNotSame(ChamberVote::OUTCOME_ADOPTED, ChamberVoteService::voteOutcome([$passes, $fails]), 'Both chambers must agree.');

        // A failed vote declares nothing.
        $this->close($proposalId, ChamberVote::OUTCOME_FAILED);
        $this->assertSame('rejected', DB::table('chamber_vote_proposals')->where('id', $proposalId)->value('status'));
        $this->assertSame(0, DB::table('war_declarations')->count());

        // An adopted vote records the declaration under an act.
        $second = $this->engine()->file('F-LEG-045', $member, ['legislature_id' => $legislature, 'title' => 'Declaration two', 'statement' => 'A test statement.']);
        $this->close((string) $second->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $row = DB::table('war_declarations')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->region, (string) $row->jurisdiction_id);
        $this->assertNotNull($row->law_id);
        $this->assertSame('war_declarations', DB::table('chamber_vote_proposals')->where('id', $second->recorded['proposal_id'])->value('result_type'));
    }

    // ── W-0715: the military allocation ─────────────────────────────────────

    public function test_an_allocation_past_the_term_end_is_refused_and_one_inside_it_ends_on_time(): void
    {
        [$legislature, $member] = $this->chamber($this->region, now()->addDays(30)->toDateString());

        try {
            $this->engine()->file('F-LEG-046', $member, ['legislature_id' => $legislature, 'purpose' => 'Reserve supplies', 'amount' => '1000.00', 'ends_on' => now()->addDays(31)->toDateString()]);
            $this->fail('An allocation ran past the end of the term.');
        } catch (ConstitutionalViolation $violation) {
            $this->assertSame('Art. V §5', $violation->citation);
        }
        $this->assertSame(0, DB::table('budgets')->count());
        $this->assertSame(0, DB::table('military_allocations')->count());

        // Below the encompassing level the act is refused as well.
        [$townLegislature, $townMember] = $this->chamber($this->town, now()->addDays(30)->toDateString());
        $this->expectViolation(fn () => $this->engine()->file('F-LEG-046', $townMember, ['legislature_id' => $townLegislature, 'purpose' => 'Reserve supplies', 'amount' => '10.00', 'ends_on' => now()->addDays(5)->toDateString()]));

        // Inside the term: a budget line is drafted and the allocation records its last day.
        $filed = $this->engine()->file('F-LEG-046', $member, ['legislature_id' => $legislature, 'purpose' => 'Reserve supplies', 'amount' => '1000.00', 'ends_on' => now()->addDays(10)->toDateString()]);
        $allocation = DB::table('military_allocations')->where('id', $filed->recorded['allocation_id'])->first();
        $this->assertSame('open', $allocation->status);
        $line = DB::table('budget_lines')->where('id', $allocation->budget_line_id)->first();
        $this->assertSame('Reserve supplies', $line->line);

        // The budget is enacted (F-LEG-039): the line becomes an active appropriation.
        $appropriation = (string) Str::uuid();
        DB::table('appropriations')->insert(['id' => $appropriation, 'law_id' => (string) Str::uuid(), 'jurisdiction_id' => $this->region, 'line' => 'Reserve supplies',
            'amount' => '1000.00', 'remaining' => '1000.00', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('budget_lines')->where('id', $line->id)->update(['appropriation_id' => $appropriation]);

        // On its last day it is still open. The day after, the scheduled sweep ends it and lapses the money.
        $sweep = app(MilitaryAllocations::class);
        $this->assertSame(['ended' => 0, 'lapsed' => 0], $sweep->endDue(now()->addDays(10)->setTime(23, 0)));
        $this->assertSame('active', DB::table('appropriations')->where('id', $appropriation)->value('status'));
        $this->travelTo(now()->addDays(11)->startOfDay()->addMinute());
        $this->artisan('powers:end-allocations')->assertExitCode(0);
        $this->assertSame('ended', DB::table('military_allocations')->where('id', $allocation->id)->value('status'));
        $this->assertSame('lapsed', DB::table('appropriations')->where('id', $appropriation)->value('status'));
        $this->assertTrue(DB::table('audit_log')->where('event', 'military_allocation.ended')->where('ref', 'F-LEG-046')->exists());
    }

    public function test_the_allocation_sweep_is_on_the_scheduler_and_stops_when_the_world_is_frozen(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) ($e->command ?? ''), 'powers:end-allocations'));
        $this->assertNotNull($event, 'powers:end-allocations is scheduled.');
        $this->assertSame('* * * * *', $event->expression);
        config(['cga.clocks_frozen' => false]);
        $this->assertTrue($event->filtersPass($this->app));
        config(['cga.clocks_frozen' => true]);
        $this->assertFalse($event->filtersPass($this->app));
    }

    // ── W-0716: the age of majority ─────────────────────────────────────────

    public function test_the_age_of_majority_shows_on_the_register_with_its_default(): void
    {
        $register = (new \ReflectionClass(SettingsController::class))->newInstanceWithoutConstructor()->register($this->town);
        $row = collect($register)->firstWhere('key', AgeOfMajority::KEY);

        $this->assertNotNull($row, 'The age of majority is on the register.');
        $this->assertSame(18, $row['value']);
        // Lane age-and-article (ruling 2026-12-14): no fixed bound, so the register shows no range.
        $this->assertNull($row['bounds']);
        $this->assertSame(AgeOfMajority::CITATION, $row['basis']);
        $this->assertNull($row['inherited_from']);
        $this->assertSame(18, app(AgeOfMajority::class)->forJurisdiction($this->town));
    }

    public function test_an_act_changes_the_age_and_only_a_value_that_is_not_whole_years_is_refused(): void
    {
        [$legislature, $member] = $this->chamber($this->region);

        // Lane age-and-article (ruling 2026-12-14): only the technical check stands. A value that is
        // not a whole number of years, a negative value and a value the column cannot hold are refused.
        foreach ([-1, '-1', '17.5', 'abc', '', 40000, '99999999999999999999'] as $outside) {
            $this->expectViolation(fn () => $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => $outside]));
        }
        // Only an encompassing jurisdiction sets it.
        [$townLegislature, $townMember] = $this->chamber($this->town);
        $this->expectViolation(fn () => $this->engine()->file('F-LEG-047', $townMember, ['legislature_id' => $townLegislature, 'value' => 17]));
        $this->assertSame([], self::$opened);

        // A whole number of years: a vote opens, and nothing changes until it is adopted.
        $filed = $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => 17]);
        $this->assertSame([['type' => 'procedural_motion', 'votable' => (string) $filed->recorded['proposal_id']]], self::$opened);
        $this->assertSame(18, app(AgeOfMajority::class)->forJurisdiction($this->town));

        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        app(SettingsResolver::class)->flush();
        $ages = app(AgeOfMajority::class);
        $this->assertSame(17, $ages->forJurisdiction($this->region));
        $this->assertSame(17, $ages->forJurisdiction($this->town), 'A place inside takes the nearest value in its chain.');
        $this->assertSame(18, $ages->forJurisdiction($this->root));
        $change = DB::table('setting_changes')->where('setting_key', AgeOfMajority::KEY)->first();
        $this->assertSame($this->region, (string) $change->jurisdiction_id);
        $this->assertSame('17', (string) json_decode((string) $change->new_value));

        $register = (new \ReflectionClass(SettingsController::class))->newInstanceWithoutConstructor()->register($this->town);
        $row = collect($register)->firstWhere('key', AgeOfMajority::KEY);
        $this->assertSame(17, (int) $row['value']);
        $this->assertSame(['jurisdiction_name' => 'Northreach'], $row['inherited_from']);
    }

    public function test_the_minor_mark_follows_the_setting(): void
    {
        $head = $this->person('Head');
        $young = $this->person('Young');
        $this->livesIn($head, $this->town);
        $this->livesIn($young, $this->town);
        $household = (string) Str::uuid();
        DB::table('households')->insert(['id' => $household, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$head, 'head'], [$young, 'adult']] as [$who, $role]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $who->id, 'role' => $role,
                'status' => 'active', 'is_minor' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        $row = fn () => DB::table('household_members')->where('user_id', $young->id)->first();
        $marks = app(MinorMarks::class);

        // Seventeen and a half under the default of 18: a minor, so the child rules apply.
        $born = now()->subYears(17)->subMonths(6)->toDateString();
        $this->assertSame('Only the head of the household sets the birth date of another member.', $marks->setBirthDate($young->id, $household, $head->id, '1990-01-01'));
        $this->assertNull($marks->setBirthDate($head->id, $household, $young->id, $born));
        $this->assertSame(['child', 1], [$row()->role, (int) $row()->is_minor]);
        // A minor cannot end the mark by entering an earlier date of their own.
        $this->assertSame('The head of the household sets the birth date of a minor.', $marks->setBirthDate($young->id, $household, $young->id, '1990-01-01'));
        $this->assertSame(['child', 1], [$row()->role, (int) $row()->is_minor]);

        // The region lowers the age to 17 by an act. The mark follows.
        [$legislature, $member] = $this->chamber($this->region);
        $filed = $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => 17]);
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame(['adult', 0], [$row()->role, (int) $row()->is_minor]);

        // A head who would be a minor is refused, and a person with no birth date keeps the mark set by hand.
        $this->assertSame('A minor cannot be the head of a household. Make another member the head first.',
            app(MinorMarks::class)->setBirthDate($head->id, $household, $head->id, now()->subYears(12)->toDateString()));
        $this->assertTrue(MinorMarks::isMinor(now()->subYears(17)->toDateString(), 18));
        $this->assertFalse(MinorMarks::isMinor(now()->subYears(18)->toDateString(), 18), 'A person comes of age on the birthday.');
    }

    public function test_voting_and_candidacy_ignore_the_age(): void
    {
        // A resident of ten, marked a minor in a household, with the age of majority set high, at 30.
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->root, 'age_of_majority' => 30, 'created_at' => now(), 'updated_at' => now()]);
        $head = $this->person('Parent');
        $child = $this->person('Child');
        $this->livesIn($head, $this->town);
        $this->livesIn($child, $this->town);
        $household = (string) Str::uuid();
        DB::table('households')->insert(['id' => $household, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $head->id, 'role' => 'head', 'status' => 'active', 'is_minor' => false, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $child->id, 'role' => 'child', 'status' => 'active', 'is_minor' => true,
            'birth_date' => now()->subYears(10)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(30, app(AgeOfMajority::class)->forUser($child->id));

        // Candidacy: accepted.
        $approval = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $approval, 'jurisdiction_id' => $this->town, 'status' => 'approval_open', 'created_at' => now(), 'updated_at' => now()]);
        $stood = $this->engine()->file('F-IND-011', $child, ['election_id' => $approval, 'residency_attested' => true]);
        $this->assertTrue(DB::table('candidacies')->where('id', $stood->recorded['candidacy_id'])->where('user_id', $child->id)->exists());

        // Voting: accepted.
        $ranked = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $ranked, 'jurisdiction_id' => $this->town, 'status' => 'ranked_open', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $ranked, 'jurisdiction_id' => $this->town, 'seats' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $candidacy = (string) Str::uuid();
        DB::table('candidacies')->insert(['id' => $candidacy, 'election_id' => $ranked, 'race_id' => $race, 'user_id' => $head->id, 'status' => 'finalist', 'created_at' => now(), 'updated_at' => now()]);
        $cast = $this->engine()->file('F-IND-007', $child, ['race_id' => $race, 'rankings' => [$candidacy]]);
        $this->assertTrue($cast->recorded['cast']);

        // Neither form reads the age, the birth date or the minor mark.
        foreach ([CandidacyRegistration::class, BallotSubmission::class] as $class) {
            $source = (string) file_get_contents((new \ReflectionClass($class))->getFileName());
            foreach (['age_of_majority', 'AgeOfMajority', 'birth_date', 'is_minor', 'MinorMarks'] as $needle) {
                $this->assertStringNotContainsString($needle, $source, "$class reads $needle.");
            }
        }
    }

    /** Lane age-and-article (W-0716, ruling 2026-12-14): there is no fixed lower or upper bound. */
    public function test_the_age_has_no_fixed_bound_and_the_seated_government_sets_it(): void
    {
        [$legislature, $member] = $this->chamber($this->region);

        // Values the old bound of 16 to 21 refused now open a vote, and an adopted vote applies them.
        foreach ([12, 15, 22, 25] as $years) {
            $filed = $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => $years]);
            $this->assertSame($years, $filed->recorded['proposed_value']);
        }
        $this->assertCount(4, self::$opened);
        $this->assertSame(18, app(AgeOfMajority::class)->forJurisdiction($this->region), 'The default is 18 until an act is adopted.');

        $filed = $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => '25']);
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        app(SettingsResolver::class)->flush();
        $this->assertSame(25, app(AgeOfMajority::class)->forJurisdiction($this->region));

        // The pure check: only whole years from 0 to the column limit pass.
        $this->assertSame(0, AgeOfMajority::assertInBounds(0));
        $this->assertSame(AgeOfMajority::MAX, AgeOfMajority::assertInBounds((string) AgeOfMajority::MAX));
        $this->expectViolation(fn () => AgeOfMajority::assertInBounds(AgeOfMajority::MAX + 1));

        // The page states the default and that an act of the place changes it, with no range.
        $page = (string) file_get_contents(resource_path('js/Pages/Jurisdictions/Powers.vue'));
        $this->assertStringContainsString('aaa_age_rule', $page);
        $this->assertStringNotContainsString('pwa_age_bounds', $page);
        $en = json_decode((string) file_get_contents(resource_path('js/i18n/locales/en/c_personal.json')), true);
        $this->assertStringContainsString('The default age is {years}.', $en['aaa_age_rule']);
        $this->assertStringContainsString('no lowest or highest age', $en['aaa_age_rule']);
    }

    public function test_the_three_acts_are_registered_forms_for_a_serving_member(): void
    {
        foreach (['F-LEG-045' => 'Declaration of War', 'F-LEG-046' => 'Military Resource Allocation', 'F-LEG-047' => 'Age of Consent and Majority Act'] as $id => $name) {
            $this->assertSame($name, FormRegistry::meta($id)['name']);
            $this->assertSame(['R-09'], FormRegistry::meta($id)['roles']);
            $this->assertNotNull(FormRegistry::handlerFor($id));
        }
    }

    private function expectViolation(callable $file): void
    {
        try {
            $file();
        } catch (ConstitutionalViolation) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('The filing was accepted.');
    }
}
