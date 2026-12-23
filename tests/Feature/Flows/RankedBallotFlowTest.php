<?php

namespace Tests\Feature\Flows;

use App\Domain\Ballots\BallotBox;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\ElectionRace;
use App\Models\User;
use App\Services\Assistant\AssistantAccess;
use App\Services\Assistant\Locked\LockedAnswers;
use App\Services\AuditService;
use App\Services\ConstitutionalValidator;
use App\Services\Education\TrainingGateService;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\FlowValidator;
use App\Services\Flows\Practice\Rehearsal;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Lane GF3-B - the ranked-ballot flow (resources/flows/ranked-ballot.json).
 *
 *   - practice: the whole walk on the sample election. The person's sample ballot and the nine
 *     scripted sample ballots go through the real engine, the real F-IND-007 handler and the real
 *     ballot box; the sample count officer counts them with the real STV count (rounds, a surplus
 *     transfer). Nothing stays: every table, the audit chain head, no receipt. The check questions
 *     are graded and the finished practice records its completion;
 *   - SECRECY in a real run: the ranking goes with the act request only. The run keeps that the
 *     step was done and nothing of the choice (no candidacy id, no name, no receipt, no order); the
 *     ballot store holds the ranking; the receipt is answered once. A cast without its ranking is
 *     refused before anything is filed, so no rejection entry is written either;
 *   - real mode is honest about the gate: a person with no residency in the race's place sees no
 *     open race and the reason, the cast step is not on the path, and the flow offers practice.
 *
 * Runs on the sqlite fixture connection with the election tables made by hand (the columns the
 * ballot path reads, as AssistantBallotPathTest). The engine, the handler, the ballot box and the
 * count are the real ones; the validator and the training gate are stubbed, the audit append
 * writes a sqlite twin of audit_log, and the roles come from the residency rows.
 */
class RankedBallotFlowTest extends TestCase
{
    use \Tests\Feature\Flows\Concerns\PracticeTables;

    use Concerns\BaselineTables;

    private const FLOW = '/api/flows/ranked-ballot';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['flow_runs', 'flow_completions', 'ballots', 'ballot_envelopes', 'candidacies', 'election_races', 'elections',
            'legislature_district_jurisdictions', 'legislature_type_b_panel_jurisdictions', 'residency_confirmations', 'jurisdictions',
            'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->tables();
        // Lane GF2b: the tables the sample world writes are made from the baseline, with its NOT NULL
        // rules, check constraints and unique indexes (Concerns/BaselineTables), so a sample row
        // PostgreSQL would refuse is refused here too.
        $this->pgTables(['users', 'jurisdictions', 'residency_confirmations', 'elections', 'election_races', 'candidacies', 'ballot_envelopes', 'ballots']);
        // The run tables and the lesson tables of the practice path, from the one builder (Concerns/PracticeTables).
        $this->makePracticeTables();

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
        // A person with an active residency row is a resident and a voter (R-04), as the role derivation says.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }

                return DB::table('residency_confirmations')->where('user_id', $user->getKey())->where('is_active', true)->exists()
                    ? ['R-01', 'R-03', 'R-04'] : ['R-01'];
            }
        });
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        $this->dropPracticeTables();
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
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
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
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->integer('days_confirmed')->default(0);
            $t->boolean('voting_right_active')->default(false);
            $t->boolean('candidacy_right_active')->default(false);
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
            $t->timestampsTz();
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
            $t->string('voting_method')->nullable();
            $t->string('status')->default('scheduled');
            $t->string('trigger')->nullable();
            $t->text('ballot_key_wrapped')->nullable();
            $t->string('ballot_public_key', 64)->nullable();
            $t->string('constitutional_version')->nullable();
            $t->timestampTz('ranked_opens_at')->nullable();
            $t->timestampTz('ranked_closes_at')->nullable();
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
            $t->integer('finalist_count')->default(15);
            $t->string('electorate_type')->default('residents');
            $t->integer('quota')->nullable();
            $t->integer('total_valid_ballots')->nullable();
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
            $t->timestampTz('residency_attested_at')->nullable();
            $t->timestampTz('validated_at')->nullable();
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
            $t->unique(['race_id', 'user_id', 'kind']);
        });
        Schema::create('ballots', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable();
            $t->string('kind');
            $t->uuid('referendum_question_id')->nullable();
            $t->text('payload_encrypted');
            $t->string('salt');
            $t->string('ballot_hash');
            $t->timestampTz('cast_bucket')->nullable();
            $t->boolean('counted')->default(false);
        });
        Schema::dropIfExists('ballot_pool');
        (require base_path('database/migrations/2027_01_30_132000_ballot_pool.php'))->up();
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test',
            'password' => Hash::make('pw'), 'terms_accepted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function place(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name).'-'.Str::random(4), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function livesIn(User $u, string $place): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $place,
            'is_active' => true, 'depth' => 0, 'days_confirmed' => 30, 'confirmed_at' => now()]);
    }

    /** A real election in its ranked window with three finalists; the names are new for each test. */
    private function election(): array
    {
        $place = $this->place('Testville');
        $election = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'status' => 'ranked_open', 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seat_kind' => 'type_a', 'seats' => 5, 'finalist_count' => 3,
            'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        $names = [];
        foreach (['Zarah', 'Bram', 'Imre'] as $i => $first) {
            $name = $first.' Q'.Str::lower(Str::random(7));
            $who = $this->person($name);
            $id = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election, 'race_id' => $race, 'user_id' => $who->id, 'status' => 'finalist', 'residency_attested_at' => now(),
                'validated_at' => now()->subDays(3 - $i), 'created_at' => now(), 'updated_at' => now()]);
            $ids[] = $id;
            $names[] = $name;
        }

        return ['place' => $place, 'election' => $election, 'race' => $race, 'ids' => $ids, 'names' => $names];
    }

    /** @return array<string, int> the row count of every table but the runs */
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

    /** Walks the three teaching steps and the race step. Answers what the race screen read. */
    private function toRank(string $q): array
    {
        $this->next($q, 'what', 'lower');
        $this->next($q, 'lower', 'secret');
        $this->next($q, 'secret', 'race');
        $race = $this->getJson(self::FLOW.'/steps/race'.$q)->assertOk()->json();
        $this->assertTrue($race['open']);
        $this->putJson(self::FLOW.'/answer'.$q, ['step' => 'race', 'answer' => ['why' => 'open', 'race_id' => $race['race_id'],
            'election_id' => $race['election_id'], 'jurisdiction_id' => $race['jurisdiction_id']]])->assertOk();
        $this->next($q, 'race', 'rank');

        return $race;
    }

    public function test_the_flow_files_are_sound(): void
    {
        $this->app->instance(RehearsalScan::class, new RehearsalScan);
        foreach (['ranked-ballot', 'board-chair-vote'] as $id) {
            $this->assertSame([], app(FlowValidator::class)->validate(app(FlowRegistry::class)->get($id), $id.'.json'), $id);
        }
        // A sealed key read from the answers, and a hands-free sealed step, are refused.
        $def = app(FlowRegistry::class)->get('ranked-ballot');
        $bad = $def;
        $cast = array_search('cast', array_column($bad['steps'], 'id'), true);
        $bad['steps'][$cast]['act']['payload']['rankings'] = 'answers.race.race_id';
        $bad['steps'][$cast]['handsFree'] = true;
        $faults = implode("\n", app(FlowValidator::class)->validate($bad));
        $this->assertMatchesRegularExpression('/sealed/', $faults);
        $this->assertMatchesRegularExpression('/hands-free|handsFree/', $faults);
    }

    public function test_practice_walks_the_sample_election_through_the_real_ballot_path_and_count_and_leaves_nothing(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $q = '?mode=practice';

        $race = $this->toRank($q);
        $this->assertTrue($race['practice']);
        $this->assertSame('Sample town', $race['place']);
        $this->assertSame(2, $race['seats']);
        $this->assertSame(['Sample candidate A', 'Sample candidate B', 'Sample candidate C', 'Sample candidate D', 'Sample candidate E'],
            array_column($race['candidates'], 'name'));
        // The same ids on the next request: the rank screen reads the same race.
        $again = $this->getJson(self::FLOW.'/steps/rank'.$q)->assertOk()->json();
        $this->assertSame(array_column($race['candidates'], 'id'), array_column($again['candidates'], 'id'));
        $this->putJson(self::FLOW.'/answer'.$q, ['step' => 'rank', 'answer' => ['ready' => true]])->assertOk();
        $this->next($q, 'rank', 'cast');

        $before = $this->rows();
        $head = $this->chainHead();
        $ids = array_column($race['candidates'], 'id', 'name');
        $mine = [$ids['Sample candidate B'], $ids['Sample candidate A']];
        $res = $this->postJson(self::FLOW.'/acts/cast'.$q, ['sealed' => ['rankings' => $mine]])->assertOk()
            ->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true)->assertJsonPath('act.form', 'F-IND-007')
            ->assertJsonMissingPath('receipt')->assertJsonMissingPath('act.receipt')->assertJsonMissingPath('act.audit')->json();

        // Nine sample ballots went through the same gates, then the sample count officer counted.
        $others = $res['act']['others'];
        $this->assertCount(10, $others);
        foreach ($others as $o) {
            $this->assertSame('accepted', $o['status'], json_encode($o));
        }
        $count = $others[9]['count'];
        $this->assertSame('Sample count officer', $others[9]['by']);
        $this->assertSame(['seats' => 2, 'quota' => 4, 'total' => 10], ['seats' => $count['seats'], 'quota' => $count['quota'], 'total' => $count['total']]);
        $this->assertContains('Sample candidate A', $count['elected']);
        $this->assertCount(2, $count['elected']);
        $this->assertGreaterThan(1, count($count['rounds']));
        $kinds = array_column(array_filter(array_column($count['rounds'], 'transfer')), 'kind');
        $this->assertContains('surplus', $kinds, 'the count shows a surplus transfer');
        $this->assertSame('Sample candidate A', $count['rounds'][0]['who']);
        $this->assertSame('elect', $count['rounds'][0]['action']);

        // Nothing stays: every table, the chain head, the ballot store.
        $this->assertSame($before, $this->rows());
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('ballots')->count() + DB::table('ballot_pool')->count());
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $this->assertSame(1, DB::table('users')->count(), 'no sample person stays');
        $this->assertFalse(Rehearsal::open());
        // The practice run keeps no part of the sample ballot of the person either.
        $row = json_encode(DB::table('flow_runs')->where('mode', 'practice')->first());
        foreach ($mine as $id) {
            $this->assertStringNotContainsString($id, $row);
        }

        $this->next($q, 'cast', 'count');
        $this->next($q, 'count', 'check');
        $this->putJson(self::FLOW.'/answer'.$q, ['step' => 'check', 'answer' => ['values' => ['lower' => 'no', 'how-many' => 'any', 'kept' => 'voted', 'surplus' => 'move']]])
            ->assertOk()->assertJsonPath('answers.check.right', 4)->assertJsonPath('answers.check.passed', true);
        $this->next($q, 'check', null)->assertJsonPath('finished', true);
        $this->postJson(self::FLOW.'/finish'.$q)->assertOk()->assertJsonPath('completion.passed', true)
            ->assertJsonPath('completion.flow', 'ranked-ballot')->assertJsonPath('completion.of', 4);
        $this->assertSame(1, DB::table('flow_completions')->where('user_id', $ann->id)->count());
        $this->assertSame(1, DB::table('audit_log')->count(), 'only the genesis row');
    }

    public function test_a_real_cast_keeps_no_part_of_the_choice_in_the_run_and_the_ballot_store_holds_it(): void
    {
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $this->actingAs($ann);

        $race = $this->toRank('');
        $this->assertSame($e['race'], $race['race_id']);
        $this->assertSame($e['ids'], array_column($race['candidates'], 'id'));
        $this->putJson(self::FLOW.'/answer', ['step' => 'rank', 'answer' => ['ready' => true]])->assertOk();
        $this->next('', 'rank', 'cast');

        // Without the ranking the step is refused before anything is filed: no rejection entry.
        $head = $this->chainHead();
        $this->postJson(self::FLOW.'/acts/cast')->assertStatus(422);
        $this->postJson(self::FLOW.'/acts/cast', ['sealed' => ['rankings' => []]])->assertStatus(422);
        $this->assertSame($head, $this->chainHead());

        $order = [$e['ids'][2], $e['ids'][0]];
        $res = $this->postJson(self::FLOW.'/acts/cast', ['sealed' => ['rankings' => $order]])->assertOk()
            ->assertJsonPath('act.status', 'accepted')->assertJsonMissingPath('act.practice')->json();
        $receipt = (string) $res['receipt'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $receipt, 'the receipt is answered once');

        // The ballot store holds the ranking, under one envelope.
        $store = iterator_to_array(app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($e['race'])), false);
        $this->assertSame([$order], $store);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count());

        // THE SECRECY PROOF: the run keeps that the step was done, and no part of the choice.
        $row = DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->sole();
        $kept = json_encode($row);
        foreach (array_merge($e['ids'], $e['names'], [$receipt]) as $part) {
            $this->assertStringNotContainsString($part, $kept, 'the run holds a part of the ballot');
        }
        $acts = FlowRuns::decode($row->acts);
        $this->assertSame('accepted', $acts['cast']['status']);
        $this->assertSame([], array_diff(array_keys($acts['cast']), ['status', 'form', 'name', 'who', 'pass', 'at']), 'the act record holds only the outcome');
        $this->assertSame(['ready' => true], FlowRuns::decode($row->answers)['rank']);
        // The audit entry of the ballot names the race and the envelope, not the ranking (the ballot path's own rule).
        $audit = (string) DB::table('audit_log')->where('actor_user_id', $ann->id)->where('event', 'ballot.committed')->value('payload');
        $this->assertEqualsCanonicalizing(['envelope_id', 'race_id'], array_keys(json_decode($audit, true)));

        // The page reads the run back: the record, no receipt.
        $this->getJson(self::FLOW)->assertOk()->assertJsonPath('acts.cast.status', 'accepted')->assertJsonMissingPath('acts.cast.receipt');
        // The vote is done: the race step now says so, and a second cast is refused by the ballot path.
        $this->getJson(self::FLOW.'/steps/race')->assertOk()->assertJsonPath('open', false)->assertJsonPath('why', 'voted');
        $this->postJson(self::FLOW.'/acts/cast', ['sealed' => ['rankings' => $order]])->assertOk()->assertJsonPath('again', true);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count());
    }

    /**
     * Rulings voice-real-civic-act and spoken-ballot-readback (2026-12-19): a person with no screen
     * ranks a real ballot by voice. The order is read back to the person in a private turn only, a
     * clear yes casts it once, and the order is kept nowhere outside the ballot store.
     */
    public function test_a_real_ballot_is_ranked_read_back_in_private_and_cast_by_voice_with_no_screen(): void
    {
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $carry = null;
        $say = function (string $words) use ($ann, &$carry): array {
            $out = app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($ann, $words, $carry);
            $carry = $out['carry'];
            $this->assertSame('flow', $out['mode'], $words);
            $this->assertFalse($out['needs_screen'], $words.': '.$out['speech']);

            return $out;
        };
        $this->assertSame('what', $say('Start the ballot guide.')['step']);
        foreach (['lower', 'secret', 'race', 'rank'] as $at) {
            $this->assertSame($at, $say('next')['step']);
        }
        // The third name first, then the first name. The order is read back in a private turn.
        $back = $say('three then one');
        $this->assertSame(['rank', 'yes', true], [$back['step'], $back['wants'], $back['private']]);
        $this->assertStringContainsString($e['names'][2], $back['speech']);
        $kept = $say('yes');
        $this->assertSame(['cast', 'yes', true], [$kept['step'], $kept['wants'], $kept['private']], 'the read-back before the cast is private');
        $this->assertStringContainsString($e['names'][2], $kept['speech']);
        $this->assertStringContainsString($e['names'][0], $kept['speech']);
        $this->assertStringNotContainsString($e['names'][1], $kept['speech']);

        // Words that are not a clear yes cast nothing. A no casts nothing.
        foreach (['okay', 'next', 'no'] as $words) {
            $this->assertSame('cast', $say($words)['step'], $words);
        }
        $this->assertSame(0, DB::table('ballot_envelopes')->count());

        $done = $say('yes');
        $this->assertNotSame('cast', $done['step'], $done['speech']);
        $this->assertFalse($done['private']);
        $store = iterator_to_array(app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($e['race'])), false);
        $this->assertSame([[$e['ids'][2], $e['ids'][0]]], $store);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count());

        // The order is kept nowhere: not in the run, and the token holds it no more.
        $row = DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->sole();
        foreach (array_merge($e['ids'], $e['names']) as $part) {
            $this->assertStringNotContainsString($part, json_encode($row), 'the run holds a part of the ballot');
        }
        $state = \App\Services\Flows\Spoken\SpokenCarry::open((string) $ann->id, $carry);
        $this->assertSame([], (array) ($state['held'] ?? []));
        $this->assertSame([], (array) ($state['held_say'] ?? []));
        // The record of the ballot names the race and the envelope and nothing more: no ranking and no mark of the voice.
        $audit = (string) DB::table('audit_log')->where('actor_user_id', $ann->id)->where('event', 'ballot.committed')->value('payload');
        $this->assertEqualsCanonicalizing(['envelope_id', 'race_id'], array_keys(json_decode($audit, true)));
        // A ballot is cast once.
        $say('yes');
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count());
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    /**
     * Lane N1, W-0962 (rulings of 2026-12-19): a free sentence to the box opens the real ballot by voice.
     * The person ranks by voice, hears the private read-back and says yes. The ballot is cast once and the
     * order is kept nowhere. No words that name a guide are needed.
     */
    public function test_a_free_sentence_opens_the_real_ballot_by_voice_and_a_spoken_yes_casts_it_once(): void
    {
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $carry = null;
        $say = function (string $words) use ($ann, &$carry): array {
            $out = app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($ann, $words, $carry);
            $carry = $out['carry'];
            $this->assertSame('flow', $out['mode'], $words);
            $this->assertFalse($out['needs_screen'], $words.': '.$out['speech']);

            return $out;
        };
        $first = $say('I want to vote.');
        $this->assertSame(['ranked-ballot', 'what'], [$first['flow'], $first['step']]);
        $this->assertSame('real', DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->value('mode'), 'the guide runs for real, not as practice');
        foreach (['lower', 'secret', 'race', 'rank'] as $at) {
            $this->assertSame($at, $say('next')['step']);
        }
        $back = $say('three then one');
        $this->assertSame(['rank', 'yes', true], [$back['step'], $back['wants'], $back['private']]);
        $kept = $say('yes');
        $this->assertSame(['cast', 'yes', true], [$kept['step'], $kept['wants'], $kept['private']], 'the read-back before the cast is private');
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $done = $say('yes');
        $this->assertNotSame('cast', $done['step'], $done['speech']);
        $store = iterator_to_array(app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($e['race'])), false);
        $this->assertSame([[$e['ids'][2], $e['ids'][0]]], $store);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count(), 'the ballot is cast once');
        $row = DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->sole();
        foreach (array_merge($e['ids'], $e['names']) as $part) {
            $this->assertStringNotContainsString($part, json_encode($row), 'the run holds a part of the ballot');
        }
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    public function test_the_words_of_a_ballot_said_outside_the_guide_rank_read_back_and_cast_once(): void
    {
        // Lane V1 (W-0962): with the ballot page in front, or with no screen, "rank Ann first" opens the real ballot
        // guide at its ranking step. The order is held in the closed token only, and the cast step of the guide files it.
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $carry = null;
        $say = function (string $words) use ($ann, &$carry): array {
            $out = app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($ann, $words, $carry);
            $carry = $out['carry'];
            $this->assertSame('flow', $out['mode'], $words);

            return $out;
        };
        $back = $say('Rank '.$e['names'][2].' first, then '.$e['names'][0].'.');
        $this->assertSame(['ranked-ballot', 'rank', 'yes', true, true], [$back['flow'], $back['step'], $back['wants'], $back['private'], $back['sealed']], $back['speech']);
        $this->assertSame('real', DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->value('mode'));
        // One name with a place moves that name in the held order.
        $moved = $say('Rank '.$e['names'][0].' first.');
        $this->assertSame(['rank', 'yes', true], [$moved['step'], $moved['wants'], $moved['private']]);
        $read = $say('Read my ballot.');
        $this->assertSame(['rank', 'yes', true], [$read['step'], $read['wants'], $read['private']], 'the order is read back in a private turn');
        $this->assertLessThan(strpos($read['speech'], $e['names'][2]), strpos($read['speech'], $e['names'][0]), $read['speech']);
        $kept = $say('Cast my ballot.');
        $this->assertSame(['cast', 'yes', true], [$kept['step'], $kept['wants'], $kept['private']], 'the cast step of the guide reads it back and asks for the yes');
        $this->assertSame(0, DB::table('ballot_envelopes')->count(), 'nothing is cast before the yes to the read-back');
        $this->assertSame('cast', $say('okay')['step'], 'only a clear yes casts');
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $done = $say('yes');
        $this->assertNotSame('cast', $done['step'], $done['speech']);
        $store = iterator_to_array(app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($e['race'])), false);
        $this->assertSame([[$e['ids'][0], $e['ids'][2]]], $store);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count(), 'the ballot is cast once');
        $row = DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->sole();
        foreach (array_merge($e['ids'], $e['names']) as $part) {
            $this->assertStringNotContainsString($part, json_encode($row), 'the run holds a part of the ballot');
        }
        // The person has voted: no race is open, so the same words are no ballot now. They go on.
        $this->assertSame('pass', app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($ann, 'Rank '.$e['names'][1].' first.')['mode']);
        // "Read my ballot" with no order held says the ranking step and asks for the names.
        $bo = $this->person('Bo');
        $this->livesIn($bo, $e['place']);
        $none = app(\App\Services\Flows\Spoken\SpokenFlows::class)->turn($bo, 'Read my ballot.');
        $this->assertSame(['flow', 'rank', 'names'], [$none['mode'], $none['step'], $none['wants']], $none['speech']);
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    public function test_the_free_sentences_of_a_civic_act_open_its_real_guide_and_other_words_pass(): void
    {
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $flows = app(\App\Services\Flows\Spoken\SpokenFlows::class);
        foreach ([
            'Vote on the referendum.' => 'vote-referendum', 'I would like to vote on the measure' => 'vote-referendum', 'Let me approve the measure.' => 'vote-referendum',
            'I want to endorse a candidate.' => 'endorse-candidate', 'Endorse someone' => 'endorse-candidate', 'Open my endorsements' => 'endorse-candidate',
            'Vote in the election' => 'ranked-ballot', 'Cast my ballot.' => 'ranked-ballot', 'Bring up my ballot' => 'ranked-ballot',
        ] as $words => $flow) {
            $intent = \App\Services\Flows\Spoken\SpokenIntents::parse($words);
            $this->assertSame(['act', $flow, 'real'], [$intent['kind'] ?? null, $intent['flow'] ?? null, $intent['mode'] ?? null], $words);
        }
        // The words open the guide of the act for real, at its first step.
        $out = $flows->turn($ann, 'I want to vote on the referendum.');
        $this->assertSame(['flow', 'vote-referendum', 'what'], [$out['mode'], $out['flow'], $out['step']]);
        $this->assertSame('real', DB::table('flow_runs')->where('flow_id', 'vote-referendum')->value('mode'));
        $out = $flows->turn($ann, 'I want to endorse a candidate.');
        $this->assertSame(['flow', 'endorse-candidate', 'what'], [$out['mode'], $out['flow'], $out['step']]);
        $this->assertSame('real', DB::table('flow_runs')->where('flow_id', 'endorse-candidate')->value('mode'));

        // Words with the choices in them, and words for other things, are no act of this list: they go on to the assistant.
        foreach (['Cast my ballot: first Omar Diaz, second Ann Lee.', 'Vote yes on the referendum.', 'I want to add a task.', 'What is the vote count?', 'Endorse Omar Diaz.'] as $words) {
            $this->assertNotSame('act', \App\Services\Flows\Spoken\SpokenIntents::parse($words)['kind'] ?? null, $words);
            $this->assertSame('pass', $flows->turn($ann, $words)['mode'], $words);
        }
        // Lane V1 (W-0993): the room loop is served the sentences of each act with the guide each one opens.
        $served = \App\Services\Flows\Spoken\SpokenLexicon::for('en')->served();
        $this->assertSame(['vote-referendum', 'endorse-candidate', 'ranked-ballot'], array_column($served['acts'], 1));
        foreach (['i want to vote' => 'ranked-ballot', 'vote on the referendum' => 'vote-referendum', 'endorse a candidate' => 'endorse-candidate'] as $words => $flow) {
            $hit = array_values(array_filter($served['acts'], fn ($a) => preg_match('/'.$a[0].'/u', $words) === 1));
            $this->assertSame([$flow], array_column($hit, 1), $words);
        }
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    public function test_real_mode_says_why_when_no_race_is_open_for_the_person_and_never_files(): void
    {
        $e = $this->election();
        $cy = $this->person('Cy');
        $this->livesIn($cy, $this->place('Otherton'));
        $this->actingAs($cy);

        $this->next('', 'what', 'lower');
        $this->next('', 'lower', 'secret');
        $this->next('', 'secret', 'race');
        $this->getJson(self::FLOW.'/steps/race')->assertOk()->assertJsonPath('open', false)->assertJsonPath('why', 'none')
            ->assertJsonMissingPath('candidates');
        $this->putJson(self::FLOW.'/answer', ['step' => 'race', 'answer' => ['why' => 'none']])->assertOk();
        $this->next('', 'race', 'closed');
        // The cast step is not on this path: the gate is the footprint of the race, never weakened.
        $this->postJson(self::FLOW.'/acts/cast', ['sealed' => ['rankings' => [$e['ids'][0]]]])->assertStatus(409);
        $this->next('', 'closed', 'check');
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $this->assertSame(1, DB::table('audit_log')->where('event', '<>', 'election.ballot_key_generated')->count());

        // A person whose answer claims the race all the same meets the gate of the ballot path itself.
        $this->putJson(self::FLOW.'/answer', ['step' => 'race', 'answer' => ['why' => 'open', 'race_id' => $e['race'],
            'election_id' => $e['election'], 'jurisdiction_id' => $e['place']]])->assertOk();
        $this->putJson(self::FLOW.'/answer', ['step' => 'rank', 'answer' => ['ready' => true]])->assertOk();
        $this->postJson(self::FLOW.'/acts/cast', ['sealed' => ['rankings' => [$e['ids'][0]]]])->assertOk()
            ->assertJsonPath('act.status', 'refused')->assertJsonPath('act.who', ['R-04', 'R-24', 'R-25']);
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $this->assertSame(0, DB::table('ballots')->count() + DB::table('ballot_pool')->count());
    }

    public function test_several_open_races_add_a_which_race_step_and_the_cast_goes_to_the_chosen_race(): void
    {
        $a = $this->election();
        $b = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $a['place']);
        $this->livesIn($ann, $b['place']);
        $this->actingAs($ann);

        $this->next('', 'what', 'lower');
        $this->next('', 'lower', 'secret');
        $this->next('', 'secret', 'race');
        // Before the choice the race step names no race: it says how many are open.
        $this->getJson(self::FLOW.'/steps/race')->assertOk()->assertJsonPath('open', true)->assertJsonPath('many', true)
            ->assertJsonPath('count', 2)->assertJsonMissingPath('race_id')->assertJsonMissingPath('candidates');
        $this->putJson(self::FLOW.'/answer', ['step' => 'race', 'answer' => ['why' => 'open', 'many' => true]])->assertOk();
        $this->next('', 'race', 'which');

        $list = $this->getJson(self::FLOW.'/steps/which')->assertOk()->json('races');
        $this->assertEqualsCanonicalizing([$a['race'], $b['race']], array_column($list, 'race_id'));
        // The which step goes on only with a choice.
        $this->postJson(self::FLOW.'/next', ['from' => 'which'])->assertStatus(422);
        $this->putJson(self::FLOW.'/answer', ['step' => 'which', 'answer' => ['race_id' => $b['race'], 'election_id' => $b['election'],
            'jurisdiction_id' => $b['place']]])->assertOk();
        $this->next('', 'which', 'rank');

        // The rank screen reads the chosen race and its candidates.
        $rank = $this->getJson(self::FLOW.'/steps/rank')->assertOk()->assertJsonPath('race_id', $b['race'])->json();
        $this->assertSame($b['ids'], array_column($rank['candidates'], 'id'));
        $this->putJson(self::FLOW.'/answer', ['step' => 'rank', 'answer' => ['ready' => true]])->assertOk();
        $this->next('', 'rank', 'cast');
        $this->postJson(self::FLOW.'/acts/cast', ['sealed' => ['rankings' => [$b['ids'][1]]]])->assertOk()
            ->assertJsonPath('act.status', 'accepted');
        $this->assertSame(1, DB::table('ballot_envelopes')->where('race_id', $b['race'])->where('user_id', $ann->id)->count());
        $this->assertSame(0, DB::table('ballot_envelopes')->where('race_id', $a['race'])->count());

        // One race is left: the race step names it, and the which step is off the path.
        $this->getJson(self::FLOW.'/steps/race')->assertOk()->assertJsonPath('open', true)->assertJsonPath('many', false)
            ->assertJsonPath('race_id', $a['race']);
    }

    public function test_one_open_race_skips_the_which_race_step(): void
    {
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $this->actingAs($ann);

        $race = $this->toRank('');
        $this->assertFalse($race['many']);
        $this->assertSame($e['race'], $race['race_id']);
        $this->getJson(self::FLOW.'/steps/which')->assertStatus(409);
    }

    /**
     * Work row W-0962: the words of a ballot said in the drawer of the person's own ranked ballot page.
     * The answer carries the order that waits, for the page that sent the words; the answer text and the
     * run hold no part of it; a typed yes casts nothing; a clear spoken yes casts once through the cast
     * step of the guide (form F-IND-007, the form the Commit button files).
     */
    public function test_a_ranking_said_on_the_ranked_ballot_page_goes_back_to_that_page_and_a_spoken_yes_casts_once(): void
    {
        $e = $this->election();
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $typed = app(\App\Services\Flows\Spoken\TypedGuides::class);
        $screen = ['path' => '/elections/'.$e['election'].'/ranked-ballot', 'title' => 'Ranked ballot'];
        $guide = null;
        $say = function (string $words, bool $spoken = true) use ($typed, $ann, $screen, &$guide, $e): array {
            $out = $typed->turn($ann, $words, $guide, $screen, $spoken);
            $this->assertIsArray($out, $words);
            $guide = $out['guide'];
            $this->assertSame(\App\Services\Assistant\Voice\BallotPageVoice::TOOL, $out['tool'], $words);
            // No answer names a candidate or holds an id outside ballot_page.
            foreach (array_merge($e['ids'], $e['names']) as $part) {
                $this->assertStringNotContainsString($part, json_encode(array_diff_key($out, ['ballot_page' => true, 'guide' => true])), $words);
            }
            $this->assertArrayNotHasKey('open', $out, 'the guide page does not open over the ballot page');

            return $out;
        };

        // One ranking, said on the page. The page gets the same order the read-back of the guide says.
        $first = $say('Rank '.$e['names'][2].' first, then '.$e['names'][0].'.');
        $this->assertSame(['kind' => 'ranked', 'election' => $e['election'], 'race' => $e['race'], 'state' => 'ranking', 'order' => [$e['ids'][2], $e['ids'][0]]], $first['ballot_page']);
        $held = \App\Services\Flows\Spoken\SpokenCarry::open((string) $ann->id, $guide);
        $this->assertSame($first['ballot_page']['order'], $held['pending']['order'], 'the page order is the order the token holds for the read-back');
        $this->assertStringContainsString('Your ballot page shows the order now', $first['text']);

        // A spoken change: the page gets the new order.
        $moved = $say('Rank '.$e['names'][0].' first.');
        $this->assertSame([$e['ids'][0], $e['ids'][2]], $moved['ballot_page']['order']);
        // Words that were not understood take the waiting order off (as with no screen). The page shows that: it gets the empty order.
        $again = $say('Rank Nobodyatall first.');
        $this->assertSame(['ranking', []], [$again['ballot_page']['state'], $again['ballot_page']['order']]);
        $this->assertStringContainsString('was taken off', $again['text']);
        $this->assertSame([], (array) (\App\Services\Flows\Spoken\SpokenCarry::open((string) $ann->id, $guide)['pending']['order'] ?? []), 'the token holds no order either');
        // The same words with no order waiting change nothing on the page: a ranking made by hand stays.
        $none = $say('Rank Nobodyatall first.');
        $this->assertSame(['other', []], [$none['ballot_page']['state'], $none['ballot_page']['order']]);
        $this->assertStringContainsString('Nothing changed', $none['text']);
        $back = $say('Rank '.$e['names'][0].' first, then '.$e['names'][2].'.');
        $this->assertSame([$e['ids'][0], $e['ids'][2]], $back['ballot_page']['order']);

        // The order is in the answer and the closed token only: no table and no cache holds it.
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $run = DB::table('flow_runs')->where('flow_id', 'ranked-ballot')->sole();
        foreach (array_merge($e['ids'], $e['names']) as $part) {
            $this->assertStringNotContainsString($part, json_encode($run), 'the run holds a part of the ballot');
        }
        $this->assertNull(\Illuminate\Support\Facades\Cache::get('jarvis:act:'.$ann->id), 'nothing is sent to a room display');
        $this->assertNull(\Illuminate\Support\Facades\Cache::get(\App\Services\Assistant\Voice\PageVoice::DRAWER.$ann->id));
        $this->assertNull(\App\Services\Assistant\Voice\PageVoice::ballotInFront((string) $ann->id), 'the page of the request is forgotten after the turn');
        // The stored conversation keeps the fixed sentence in place of both lines of such a turn.
        $this->assertTrue(\App\Services\Assistant\TurnRedactor::isBallot('', \App\Services\Assistant\Voice\BallotPageVoice::TOOL));

        // "Cast my ballot": the page opens its review card with the order. Nothing is cast yet.
        $review = $say('Cast my ballot.');
        $this->assertSame(['review', [$e['ids'][0], $e['ids'][2]]], [$review['ballot_page']['state'], $review['ballot_page']['order']]);
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        // A typed yes casts nothing; "okay" by voice casts nothing.
        $hand = $say('yes', false);
        $this->assertStringContainsString('A typed yes casts nothing', $hand['text']);
        $this->assertSame('review', $hand['ballot_page']['state']);
        $this->assertSame('review', $say('okay')['ballot_page']['state']);
        $this->assertSame(0, DB::table('ballot_envelopes')->count());

        // A clear spoken yes casts it once, through the cast step of the guide. The page is told to read its state again.
        $done = $say('yes');
        $this->assertSame(['cast', []], [$done['ballot_page']['state'], $done['ballot_page']['order']]);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->where('race_id', $e['race'])->count());
        $store = iterator_to_array(app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($e['race'])), false);
        $this->assertSame([[$e['ids'][0], $e['ids'][2]]], $store, 'the ballot store holds the order that was shown and read back');
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-007')->where('rejected', false)->count(), 'one filing of the form the Commit button files');
        // The same words now cast nothing more: the person has voted.
        $guide = null;
        $this->assertNull($typed->turn($ann, 'Rank '.$e['names'][1].' first.', null, $screen, true));
        $this->assertSame(1, DB::table('ballot_envelopes')->count());

        // Other words on the ballot page are no ballot words: they go on. Another page gets nothing of this.
        $bo = $this->person('Bo');
        $this->livesIn($bo, $e['place']);
        $this->assertNull($typed->turn($bo, 'What is the weather?', null, $screen, true));
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    /**
     * Work row W-0962: "approve <name>" and "clear <name>" said in the drawer of the open ballot page. The
     * answer carries the mark for the page, which sets it through its own switch. Nothing is recorded here.
     */
    public function test_an_approval_said_on_the_open_ballot_page_goes_back_to_that_page_as_a_mark(): void
    {
        $e = $this->election();
        DB::table('elections')->where('id', $e['election'])->update(['status' => 'approval_open']);
        DB::table('candidacies')->where('election_id', $e['election'])->update(['status' => 'validated']);
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $typed = app(\App\Services\Flows\Spoken\TypedGuides::class);
        $screen = ['path' => '/elections/'.$e['election'].'/open-ballot'];

        $mark = $typed->turn($ann, 'Approve '.$e['names'][1].'.', null, $screen, true);
        $this->assertSame(['kind' => 'open', 'election' => $e['election'], 'race' => $e['race'], 'marks' => [['id' => $e['ids'][1], 'on' => true]]], $mark['ballot_page']);
        $this->assertSame(\App\Services\Assistant\Voice\BallotPageVoice::TOOL, $mark['tool']);
        $this->assertStringNotContainsString($e['names'][1], $mark['text']);
        $this->assertStringContainsString('marks your approval', $mark['text']);

        $clear = $typed->turn($ann, 'Take back my approval of '.$e['names'][1], null, $screen, false);
        $this->assertSame([['id' => $e['ids'][1], 'on' => false]], $clear['ballot_page']['marks']);
        $two = $typed->turn($ann, 'approve '.$e['names'][0].' and '.$e['names'][2], null, $screen, true);
        $this->assertSame([['id' => $e['ids'][0], 'on' => true], ['id' => $e['ids'][2], 'on' => true]], $two['ballot_page']['marks']);

        // Words that name nobody of the race are a control of the page or a question: they go on.
        $this->assertNull($typed->turn($ann, 'Clear filters', null, $screen, true));
        $this->assertNull($typed->turn($ann, 'What is an approval?', null, $screen, true));
        // The same words on another page are not the words of this page.
        $this->assertNull(app(\App\Services\Assistant\Voice\BallotPageVoice::class)->turn($ann, 'Approve '.$e['names'][1], null, ['path' => '/workspace/tasks'], true));
        // A person outside the race gets no mark.
        $out = $this->person('Out');
        $this->assertNull($typed->turn($out, 'Approve '.$e['names'][1], null, $screen, true));
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }
}
