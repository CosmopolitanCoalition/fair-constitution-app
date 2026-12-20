<?php

namespace Tests\Feature\Flows;

use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Handlers\BoardChairElection;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\Organization;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Flows\Civic\BoardFlow;
use App\Services\Flows\FlowHolder;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Lane GF3-B - the board-chair-vote flow (resources/flows/board-chair-vote.json).
 *
 *   - practice: the whole walk on the sample board. The board screen reads who sits on the board
 *     and the Art. III section 6 worker-side math with the thresholds in force; the person opens the
 *     joint chair ballot, ranks and casts; the five sample members cast after; nothing stays. The
 *     sample board is at parity (work row W-0864): 2,000 workers, three owner and three worker seats. The
 *     F-ORG-010 handler is a stub here (the chair vote service needs PostgreSQL); the engine, the
 *     sample world and the rehearsal are the real ones. The check questions are graded and the
 *     finished practice records its completion;
 *   - real mode is honest about the gate: a person with no seat on a board reads why, the act steps
 *     are not on the path, and a filing that names the board all the same is refused by the real
 *     F-ORG-010 handler with its reason ("Only a currently seated member ...");
 *   - both act steps of the flow are never hands-free.
 */
class BoardChairFlowTest extends TestCase
{
    use Concerns\BaselineTables;

    private const FLOW = '/api/flows/board-chair-vote';

    /** What the stub handler was asked, in order. */
    public static array $did = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['flow_runs', 'flow_completions', 'vote_casts', 'chamber_votes', 'board_seats', 'boards', 'organizations', 'jurisdictions',
            'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->tables();
        // Lane GF2b: the tables the sample world writes are made from the baseline, with its NOT NULL
        // rules, check constraints and unique indexes (Concerns/BaselineTables), so a sample row
        // PostgreSQL would refuse is refused here too.
        $this->pgTables(['users', 'jurisdictions', 'organizations', 'boards', 'board_seats']);
        (require base_path('database/migrations/2027_01_13_100000_create_flow_runs_table.php'))->up();
        (require base_path('database/migrations/2027_01_13_110000_create_flow_completions_table.php'))->up();
        FlowRuns::forget();

        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        $this->mock(AssistantAccess::class, fn (MockInterface $m) => $m->shouldReceive('households')->andReturn([]));
        $this->mock(LockedAnswers::class, fn (MockInterface $m) => $m->shouldReceive('filter')->andReturnNull());
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null,
                ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $prev = (string) DB::table('audit_log')->orderByDesc('seq')->value('hash');
                $canonical = AuditService::canonicalJson($payload);
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'ref' => $ref, 'actor_user_id' => $actorId,
                    'payload' => $canonical, 'prev_hash' => $prev, 'hash' => AuditService::chainHash($prev, $canonical),
                    'rejected' => $rejected, 'blocked_reason' => $blockedReason, 'created_at' => now()]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->mock(ConstitutionalValidator::class, fn (MockInterface $m) => $m->shouldReceive('check')->andReturnNull());
        $this->mock(TrainingGateService::class, fn (MockInterface $m) => $m->shouldReceive('assertMayAct')->andReturnNull());
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                return $user === null ? [] : ['R-01'];
            }
        });
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        self::$did = [];
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('flow_runs');
        Schema::dropIfExists('flow_completions');
        FlowRuns::forget();
        parent::tearDown();
    }

    private function tables(): void
    {
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->string('timezone')->default('UTC');
            $t->string('locale')->default('en');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->text('payload');
            $t->string('prev_hash', 64);
            $t->string('hash', 64);
            $t->boolean('rejected')->default(false);
            $t->text('blocked_reason')->nullable();
            $t->timestampTz('created_at')->nullable();
        });
        DB::table('audit_log')->insert(['id' => (string) Str::uuid(), 'module' => 'system', 'event' => 'genesis', 'payload' => '{}',
            'prev_hash' => str_repeat('0', 64), 'hash' => hash('sha256', 'genesis'), 'created_at' => now()]);
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('mirror_of_server_id')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Test box', 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->uuid('parent_id')->nullable();
            $t->integer('adm_level')->default(2);
            $t->boolean('is_active')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type');
            $t->string('name');
            $t->string('slug')->nullable();
            $t->integer('worker_count')->default(0);
            $t->boolean('is_active')->default(true);
            $t->boolean('is_registered')->default(false);
            $t->string('status')->default('active');
            $t->uuid('board_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('boards', function ($t) {
            $t->uuid('id')->primary();
            $t->string('boardable_type');
            $t->uuid('boardable_id');
            $t->integer('owner_seats')->default(0);
            $t->integer('worker_seats')->default(0);
            $t->integer('worker_headcount')->default(0);
            $t->boolean('composition_valid')->default(true);
            $t->string('status')->default('active');
            $t->uuid('chair_seat_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('board_seats', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('board_id');
            $t->string('seat_class');
            $t->integer('seat_no')->default(1);
            $t->uuid('holder_user_id')->nullable();
            $t->boolean('is_chair')->default(false);
            $t->string('status');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('chamber_votes', function ($t) {
            $t->uuid('id')->primary();
            $t->string('body_type');
            $t->uuid('body_id');
            $t->string('vote_type');
            $t->string('status');
            $t->string('outcome')->nullable();
            $t->integer('serving_snapshot')->nullable();
            $t->text('rcv_record')->nullable();
            $t->timestampTz('opened_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('vote_casts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('vote_id');
            $t->uuid('board_seat_id')->nullable();
            $t->timestampsTz();
        });
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test',
            'password' => Hash::make('pw'), 'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A real organization with an active board and one seated owner member. */
    private function organization(User $member): array
    {
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Testville', 'slug' => 'testville-'.Str::lower(Str::random(6)), 'created_at' => now(), 'updated_at' => now()]);
        $org = (string) Str::uuid();
        $board = (string) Str::uuid();
        DB::table('boards')->insert(['id' => $board, 'boardable_type' => Board::BOARDABLE_ORGANIZATIONS, 'boardable_id' => $org, 'owner_seats' => 1,
            'worker_seats' => 0, 'worker_headcount' => 40, 'status' => Board::STATUS_ACTIVE, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('organizations')->insert(['id' => $org, 'jurisdiction_id' => $place, 'type' => 'business', 'name' => 'Test works', 'slug' => 'test-works-'.Str::lower(Str::random(6)),
            'status' => Organization::STATUS_ACTIVE, 'board_id' => $board, 'created_at' => now(), 'updated_at' => now()]);
        $seat = (string) Str::uuid();
        DB::table('board_seats')->insert(['id' => $seat, 'board_id' => $board, 'seat_class' => BoardSeat::CLASS_OWNER_ELECTED, 'seat_no' => 1,
            'holder_user_id' => $member->id, 'status' => BoardSeat::STATUS_SEATED, 'created_at' => now(), 'updated_at' => now()]);

        return ['org' => $org, 'board' => $board, 'seat' => $seat];
    }

    /** @return array<string, int> the row count of every table */
    private function rows(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $t) {
            $out[$t->name] = DB::table($t->name)->count();
        }

        return $out;
    }

    private function chainHead(): array
    {
        $h = DB::table('audit_log')->orderByDesc('seq')->first();

        return [(int) $h->seq, (string) $h->hash];
    }

    private function next(string $q, string $from, ?string $at)
    {
        $r = $this->postJson(self::FLOW.'/next'.$q, ['from' => $from])->assertOk();
        if ($at !== null) {
            $r->assertJsonPath('at', $at);
        }

        return $r;
    }

    /** A stub F-ORG-010 handler: it records what it was asked and changes nothing. */
    private function stubHandler(): void
    {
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
                BoardChairFlowTest::$did[] = [$payload['action'] ?? null, $payload['rankings'] ?? null, Rehearsal::open()];

                return ['action' => $payload['action'] ?? null];
            }
        });
    }

    public function test_the_act_steps_are_never_hands_free(): void
    {
        $def = app(FlowRegistry::class)->get('board-chair-vote');
        foreach ($def['steps'] as $s) {
            if ($s['kind'] === 'act') {
                $this->assertFalse($s['handsFree'] ?? null, $s['id']);
            }
        }
    }

    public function test_practice_walks_the_sample_board_and_leaves_nothing(): void
    {
        $this->stubHandler();
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $q = '?mode=practice';

        $this->next($q, 'what', 'public');
        $this->next($q, 'public', 'board');
        $board = $this->getJson(self::FLOW.'/steps/board'.$q)->assertOk()->json();
        $this->assertTrue($board['practice']);
        $this->assertTrue($board['open']);
        $this->assertFalse($board['vote_open']);
        $this->assertSame('Sample workshop', $board['organization']);
        // The worker side, from the real thresholds and the Art. III section 6 math (work row W-0864):
        // 2,000 workers, 3 owner seats -> 3 worker seats, parity. No next worker seat exists.
        $this->assertSame([2000, 100, 2000, 3, 3], [$board['workers'], $board['first_worker_seat_at'], $board['parity_at'],
            $board['worker_seats_by_rule'], $board['owner_seats']]);
        // The snapshot column is CoDeterminationService's alone; the step does not echo it.
        $this->assertArrayNotHasKey('worker_seats', $board);
        $this->assertNull($board['next_worker_seat_at']);
        $this->assertSame('worker', $board['my_side']);
        $members = collect($board['members']);
        $this->assertCount(6, $members);
        $this->assertSame(3, $members->where('side', 'owner')->count());
        $this->assertSame(3, $members->where('side', 'worker')->count(), 'the worker side equals the owner side');
        $this->assertSame('Ann', $members->firstWhere('mine', true)['name']);

        $this->putJson(self::FLOW.'/answer'.$q, ['step' => 'board', 'answer' => ['why' => 'open', 'organization_id' => $board['organization_id'], 'vote_open' => false]])->assertOk();
        $this->next($q, 'board', 'open-ballot');
        $before = $this->rows();
        $head = $this->chainHead();

        $this->postJson(self::FLOW.'/acts/open-ballot'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')
            ->assertJsonPath('act.practice', true)->assertJsonPath('act.service', 'board.open');
        $this->next($q, 'open-ballot', 'rank');
        $seen = $this->getJson(self::FLOW.'/steps/rank'.$q)->assertOk()->json('members');
        $this->assertSame(array_column($board['members'], 'id'), array_column($seen, 'id'), 'the same seat ids on every request');
        $pick = [$seen[0]['id'], $seen[3]['id']];
        $this->putJson(self::FLOW.'/answer'.$q, ['step' => 'rank', 'answer' => ['rankings' => $pick, 'names' => [$seen[0]['name'], $seen[3]['name']]]])->assertOk();
        $this->next($q, 'rank', 'cast');

        self::$did = [];
        $others = $this->postJson(self::FLOW.'/acts/cast'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')
            ->assertJsonPath('act.practice', true)->json('act.others');
        $this->assertSame(['Sample owner member 1', 'Sample owner member 2', 'Sample owner member 3', 'Sample worker member', 'Sample worker member 3'], array_column($others, 'by'));
        $this->assertSame(['accepted'], array_values(array_unique(array_column($others, 'status'))));

        // The cast request replayed the person's open, filed the person's cast, then the five sample casts; all inside the rehearsal.
        $this->assertSame([['open', null, true], ['cast', $pick, true]], array_slice(self::$did, 0, 2));
        $this->assertCount(7, self::$did);
        $this->assertSame(['cast'], array_values(array_unique(array_column(array_slice(self::$did, 1), 0))));
        $this->assertSame([true], array_values(array_unique(array_column(self::$did, 2))));

        $this->assertSame($before, $this->rows(), 'nothing stays');
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(0, DB::table('organizations')->count());

        $this->next($q, 'cast', 'result');
        $this->getJson(self::FLOW.'/steps/result'.$q)->assertOk()->assertJsonPath('practice', true)->assertJsonPath('state', 'none');
        $this->next($q, 'result', 'check');
        $this->putJson(self::FLOW.'/answer'.$q, ['step' => 'check', 'answer' => ['values' => ['who' => 'all', 'few' => 'none', 'parity' => 'equal', 'public' => 'public']]])
            ->assertOk()->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->next($q, 'check', null)->assertJsonPath('finished', true);
        $this->postJson(self::FLOW.'/finish'.$q)->assertOk()->assertJsonPath('completion.passed', true)->assertJsonPath('completion.flow', 'board-chair-vote');
        $this->assertSame(1, DB::table('audit_log')->count(), 'only the genesis row');
    }

    public function test_a_person_with_no_seat_is_told_why_and_the_real_handler_refuses_a_filing_with_its_reason(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $o = $this->organization($ann);

        // A seated member reads the real board.
        $this->actingAs($ann);
        $this->next('', 'what', 'public');
        $this->next('', 'public', 'board');
        $this->getJson(self::FLOW.'/steps/board')->assertOk()->assertJsonPath('open', true)->assertJsonPath('vote_open', false)
            ->assertJsonPath('worker_seats_by_rule', 0)->assertJsonPath('next_worker_seat_at', 100)->assertJsonMissingPath('practice');

        // Bo sits on no board: the flow says so and offers nothing to file.
        $this->actingAs($bo);
        $this->next('', 'what', 'public');
        $this->next('', 'public', 'board');
        $this->getJson(self::FLOW.'/steps/board')->assertOk()->assertJsonPath('open', false)->assertJsonPath('why', 'none')
            ->assertJsonMissingPath('members');
        $this->putJson(self::FLOW.'/answer', ['step' => 'board', 'answer' => ['why' => 'none']])->assertOk();
        $this->next('', 'board', 'closed');
        $this->postJson(self::FLOW.'/acts/open-ballot')->assertStatus(409);
        $this->postJson(self::FLOW.'/acts/cast')->assertStatus(409);

        // An answer that names the board all the same meets the real F-ORG-010 handler, which refuses with its reason.
        $this->putJson(self::FLOW.'/answer', ['step' => 'board', 'answer' => ['why' => 'open', 'organization_id' => $o['org'], 'vote_open' => false]])->assertOk();
        $this->postJson(self::FLOW.'/acts/open-ballot')->assertOk()->assertJsonPath('act.status', 'refused')
            ->assertJsonPath('act.service', 'board.open')->assertJsonPath('act.form', 'F-ORG-010')
            ->assertJsonPath('act.reason', 'Only a currently seated member of this board may participate.')
            ->assertJsonPath('act.who', ['R-01']);
        // The same refusal through the service directly, for a cast.
        $r = app(BoardFlow::class)->run('board.cast', FlowHolder::person($bo), ['organization_id' => $o['org'], 'rankings' => [$o['seat']]]);
        $this->assertSame(['refused', 'Only a currently seated member of this board may participate.'], [$r['status'], $r['reason']]);
        $this->assertSame(0, DB::table('chamber_votes')->count());
        $this->assertSame(0, DB::table('vote_casts')->count());
    }
}
