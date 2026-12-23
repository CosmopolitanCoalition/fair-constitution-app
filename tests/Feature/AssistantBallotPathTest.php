<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Domain\Forms\FormRegistry;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\Board;
use App\Models\BoardSeat;
use App\Models\ChamberVote;
use App\Models\ChamberVoteTally;
use App\Models\ElectionRace;
use App\Models\Organization;
use App\Models\PublicRecord;
use App\Models\User;
use App\Models\VoteCast;
use App\Services\Assistant\Approvals;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\BallotSeal;
use App\Services\Assistant\BallotTools;
use App\Services\Assistant\FormCoverage;
use App\Services\Assistant\TurnRedactor;
use App\Services\AuditService;
use App\Services\Organizations\OrgBoardService;
use App\Services\SettingsResolver;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0602 - the ballot path of the assistant.
 *
 * The person tells the assistant a ranking. A ballot card shows the race and the ranking. On
 * approval the ballot is cast through the path the ballot page uses, as the person, once.
 * The ranking is kept only under a seal on the card, and the seal is destroyed when the card is
 * approved, refused, replaced or past its time. No store and no log line keeps the order.
 *
 * Runs on the sqlite fixture connection. The election tables are made by hand with the columns
 * the ballot path reads. The form engine, the ballot handler and the ballot box are the real
 * ones. The audit chain needs PostgreSQL, so its append is replaced by one that writes a plain
 * row, and the role derivation is replaced by one that reads the residency rows of the fixture.
 */
class AssistantBallotPathTest extends TestCase
{
    /** The log file of this test class. Every log line of a test lands here. */
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = sys_get_temp_dir().'/fc-ballot-path-'.getmypid().'.log';
        @unlink($this->log);
        config(['logging.channels.testing.path' => $this->log, 'assistant.endpoint' => null, 'assistant.model' => null]);
        // A log channel opened before this point would keep its old file. It is opened again on the next line written.
        Log::forgetChannel('testing');
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }

        foreach (['vote_casts', 'chamber_vote_tallies', 'chamber_votes', 'board_seats', 'boards', 'organizations', 'public_records', 'approvals', 'ballots', 'ballot_envelopes', 'candidacies', 'election_races', 'elections', 'legislature_district_jurisdictions',
            'legislature_type_b_panel_jurisdictions', 'residency_confirmations', 'jurisdictions', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_13_100000_conversation_role_usage_summary', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_100000_create_assistant_memories',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_22_100000_one_conversation_turns', '2026_12_22_110000_create_continue_records',
            '2026_12_22_120000_create_person_change_feed', '2026_12_22_140000_create_personal_drafts', '2026_12_23_160000_assistant_approvals_carry_a_seal'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->electionTables();

        // The audit chain is a PostgreSQL statement. Here an append writes one plain row, so a test can read what was recorded.
        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected, 'blocked_reason' => $blockedReason]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        // Roles are derived from facts. Here a person with an active residency row is a resident and a voter.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }

                return DB::table('residency_confirmations')->where('user_id', $user->getKey())->where('is_active', true)->exists() ? ['R-01', 'R-03', 'R-04'] : ['R-01'];
            }
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        @unlink($this->log);
        parent::tearDown();
    }

    /** The election tables, with the columns the ballot path and the open ballot path read. */
    private function electionTables(): void
    {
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
            $t->text('blocked_reason')->nullable();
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
            $t->text('ballot_key_wrapped')->nullable();
            $t->string('ballot_public_key', 64)->nullable();
            $t->string('constitutional_version')->nullable();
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
        Schema::create('approvals', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('candidacy_id');
            $t->uuid('user_id');
            $t->timestampTz('created_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
        });
    }

    private function person(string $name): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A place. Returns its id. */
    private function place(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function livesIn(User $u, string $place): void
    {
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'jurisdiction_id' => $place, 'is_active' => true, 'depth' => 0, 'confirmed_at' => now()]);
    }

    /**
     * One election in a place with one at-large race and three people standing. The names are
     * made new for each test, so a name found in a store or a log comes from this test.
     *
     * @return array{place: string, election: string, race: string, ids: list<string>, names: list<string>}
     */
    private function election(string $status, string $candidateStatus = 'finalist'): array
    {
        $place = $this->place('Testville');
        $election = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        if ($status === 'ranked_open') {
            app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        }
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $place, 'seats' => 5, 'created_at' => now(), 'updated_at' => now()]);
        $ids = [];
        $names = [];
        foreach (['Zarah', 'Bram', 'Imre'] as $i => $first) {
            $name = $first.' Q'.Str::lower(Str::random(7));
            $who = $this->person($name);
            $id = (string) Str::uuid();
            DB::table('candidacies')->insert(['id' => $id, 'election_id' => $election, 'race_id' => $race, 'user_id' => $who->id, 'status' => $candidateStatus,
                'validated_at' => now()->subDays(3 - $i), 'created_at' => now(), 'updated_at' => now()]);
            $ids[] = $id;
            $names[] = $name;
        }

        return ['place' => $place, 'election' => $election, 'race' => $race, 'ids' => $ids, 'names' => $names];
    }

    /** One typed turn in the drawer. */
    private function say(User $u, string $words)
    {
        return $this->actingAs($u)->postJson('/node/assistant/chat', ['message' => $words, 'channel' => 'typed', 'device' => ['id' => 'b-desk1', 'kind' => 'desktop']]);
    }

    /** The ballot card row of a person that waits. With none waiting, the row made last. */
    private function card(User $u): ?object
    {
        $rows = fn () => DB::table('assistant_approvals')->where('user_id', $u->id)->whereIn('tool', BallotSeal::TOOLS);

        return $rows()->where('status', 'pending')->first() ?? $rows()->orderByDesc('created_at')->first();
    }

    /** Everything the node keeps outside the ballot store, and the log file of the test, as one text. */
    private function kept(): string
    {
        $out = [];
        foreach (['assistant_messages', 'assistant_conversations', 'assistant_approvals', 'assistant_refusals', 'assistant_memories', 'personal_drafts',
            'person_change_feed', 'continue_records', 'personal_notes', 'personal_tasks', 'audit_log', 'jobs', 'cache'] as $table) {
            if (Schema::hasTable($table)) {
                $out[$table] = DB::table($table)->get()->all();
            }
        }

        return json_encode($out).(is_file($this->log) ? (string) file_get_contents($this->log) : '');
    }

    /** No candidacy id and no name of a person standing is in the text. */
    private function assertNoChoiceIn(string $text, array $e, string $where): void
    {
        foreach (array_merge($e['ids'], $e['names']) as $part) {
            $this->assertStringNotContainsStringIgnoringCase($part, $text, "{$where} holds a part of the ballot.");
        }
    }

    /** The decrypted rankings of a race, as the count reads them. */
    private function ballotStore(string $raceId): array
    {
        return iterator_to_array(app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($raceId)), false);
    }

    public function test_a_ranking_cast_through_the_tool_equals_one_cast_on_the_page_and_nothing_else_keeps_the_order(): void
    {
        $e = $this->election('ranked_open');
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $this->livesIn($ann, $e['place']);
        $this->livesIn($bo, $e['place']);
        $order = [$e['ids'][2], $e['ids'][0], $e['ids'][1]];
        Log::info('ballot path test: this line shows the log file is the one searched');

        // Ann states the ranking in words. The assistant makes a card and casts nothing.
        $reply = $this->say($ann, "Cast my ballot: first {$e['names'][2]}, second {$e['names'][0]}, third {$e['names'][1]}.")->assertOk()->assertJsonPath('tool', BallotTools::CAST);
        $this->assertNoChoiceIn((string) $reply->json('text'), $e, 'The answer');
        $this->assertSame(0, DB::table('ballot_envelopes')->count(), 'Nothing is cast before the card is approved.');
        $card = $this->card($ann);
        $this->assertSame(['pending', 'ballot', 'high'], [$card->status, $card->kind, $card->risk]);
        $this->assertSame(['card' => $card->id], json_decode((string) $card->tool_args, true));
        // W-0763: the waiting card leaves no row that joins Ann to the ranking. The seal is in the cache only.
        $seal = BallotSeal::held((string) $card->id);
        $this->assertNotNull($seal);
        $this->assertNull($card->sealed, 'The card row holds no seal.');
        $this->assertSame($order, BallotSeal::open((string) $card->id, (string) $ann->id, $seal)['choices']);
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table'") as $table) {
            $rows = json_encode(DB::table($table->name)->get()->all());
            $this->assertStringNotContainsString(substr($seal, 0, 40), str_replace('\\/', '/', (string) $rows), "The table {$table->name} holds the seal.");
        }
        $this->assertStringContainsString('Testville', (string) $card->title, 'The request names the race.');
        $this->assertNoChoiceIn($this->kept(), $e, 'A store, while the card waits,');

        // The card on Ann's own screen shows the race and the full ranking in order.
        $shown = $this->actingAs($ann)->postJson('/assistant-ballot-cards')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('cards');
        $this->assertCount(1, $shown);
        $this->assertSame('ranked', $shown[0]['kind']);
        $this->assertStringContainsString('Testville', $shown[0]['race']['label']);
        $this->assertSame($order, array_column($shown[0]['choices'], 'id'));
        $this->assertSame([$e['names'][2], $e['names'][0], $e['names'][1]], array_column($shown[0]['choices'], 'name'));
        // Another person sees no card of Ann and cannot approve it.
        $this->actingAs($bo)->postJson('/assistant-ballot-cards')->assertOk()->assertJsonCount(0, 'cards');
        $this->actingAs($bo)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertStatus(409);
        $this->assertNotNull(BallotSeal::held((string) $card->id));

        // Ann approves. The ballot is cast once, and the answer says only that.
        $done = $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('text', BallotTools::CAST_DONE)->json();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $done['receipt']['hash']);
        $this->assertFingerprintAlone($done);
        $after = $this->card($ann);
        $this->assertSame(['approved', null, BallotTools::CAST_DONE], [$after->status, BallotSeal::held((string) $card->id), $after->result], 'The seal is destroyed when the card is approved.');
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertStatus(409);

        // Bo casts the same ranking on the ballot page.
        $this->actingAs($bo)->post("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => $order])->assertRedirect();

        // The ballot store holds two ballots with the same ranking, and one envelope for each person.
        $this->assertSame([$order, $order], $this->ballotStore($e['race']));
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->where('race_id', $e['race'])->count());
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $bo->id)->where('race_id', $e['race'])->count());
        // The record of the tool's ballot is the record of the page's ballot: who took part, and nothing of the ranking.
        $recorded = fn (User $u) => array_keys(json_decode((string) DB::table('audit_log')->where('actor_user_id', $u->id)->where('event', 'ballot.committed')->value('payload'), true));
        $this->assertSame(['race_id', 'envelope_id'], $recorded($ann));
        $this->assertSame($recorded($bo), $recorded($ann));

        // No conversation row, approval row, draft, feed row, memory, note, audit row or log line holds the order.
        $kept = $this->kept();
        $this->assertStringContainsString('this line shows the log file is the one searched', $kept);
        $this->assertNoChoiceIn($kept, $e, 'A store or the log, after the ballot was cast,');
        $turns = DB::table('assistant_messages')->where('user_id', $ann->id)->orderBy('seq')->pluck('body')->all();
        $this->assertNotEmpty($turns);
        $this->assertSame([TurnRedactor::BALLOT], array_values(array_unique($turns)), 'Every stored turn of a ballot is the fixed sentence.');
    }

    public function test_the_person_can_set_the_order_on_the_card_and_that_order_is_cast(): void
    {
        $e = $this->election('ranked_open');
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);

        $this->say($ann, "Cast my ballot: first {$e['names'][0]}, second {$e['names'][1]}.")->assertOk();
        $card = $this->card($ann);
        $shown = $this->actingAs($ann)->postJson('/assistant-ballot-cards')->json('cards.0');
        $this->assertSame([$e['ids'][0], $e['ids'][1]], array_column($shown['choices'], 'id'));
        $this->assertSame([$e['ids'][2]], array_column($shown['others'], 'id'), 'The card offers the names that are not chosen yet.');

        // A value that is not an id of a candidacy is refused before anything is taken.
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve", ['rankings' => ['not-an-id']])->assertStatus(422);
        $this->assertNotNull(BallotSeal::held((string) $card->id));

        $picked = [$e['ids'][2], $e['ids'][1], $e['ids'][0]];
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve", ['rankings' => $picked])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame([$picked], $this->ballotStore($e['race']));
        $this->assertNoChoiceIn($this->kept(), $e, 'A store');
    }

    /**
     * Work row W-0525 beside W-0602: the dry run of the tools page never carries a ballot. Asked with
     * a ranking, the ballot tool is not run, no card and no seal is made, nothing is cast and no
     * store or log line keeps the ranking.
     */
    public function test_a_dry_run_of_the_ballot_tool_casts_nothing_makes_no_card_and_keeps_no_ranking(): void
    {
        $e = $this->election('ranked_open');
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        Log::info('ballot path test: this line shows the log file is the one searched');

        foreach ([['race' => $e['race'], 'first' => $e['names'][2], 'second' => $e['names'][0]], ['choices' => $e['ids'][1]], []] as $values) {
            $dry = $this->actingAs($ann)->postJson('/settings/tools/dry', ['id' => BallotTools::CAST, 'values' => $values])->assertOk()->json('dry');
            $this->assertSame('would_change', $dry['outcome'], 'The ballot tool is never run by a dry run.');
        }
        $this->assertSame(0, DB::table('assistant_approvals')->count(), 'No card is made.');
        $this->assertSame(0, DB::table('ballot_envelopes')->count(), 'Nothing is cast.');
        $this->assertSame([], $this->ballotStore($e['race']));
        $kept = $this->kept();
        $this->assertStringContainsString('this line shows the log file is the one searched', $kept);
        $this->assertNoChoiceIn($kept, $e, 'A store or the log, after a dry run of the ballot tool,');
    }

    public function test_a_second_cast_is_refused_as_the_page_refuses_it(): void
    {
        $e = $this->election('ranked_open');
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $this->livesIn($ann, $e['place']);
        $this->livesIn($bo, $e['place']);
        $words = "Cast my ballot: first {$e['names'][1]}, second {$e['names'][0]}.";

        // Ann casts through the card. A second request makes no card, and the page refuses a second ballot too.
        $this->say($ann, $words)->assertOk();
        $this->actingAs($ann)->postJson('/assistant-ballot-cards/'.$this->card($ann)->id.'/approve')->assertOk()->assertJsonPath('ok', true);
        $again = $this->say($ann, $words)->assertOk()->json('text');
        $this->assertStringContainsString('already cast', $again);
        $this->assertSame(1, DB::table('assistant_approvals')->where('user_id', $ann->id)->count(), 'No second card is made.');
        $page = $this->actingAs($ann)->postJson("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => [$e['ids'][0]]])->assertStatus(422)->json('message');
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->count());

        // Bo makes a card, then casts on the page. Approving the card afterwards meets the same refusal of the ballot path.
        $this->say($bo, $words)->assertOk();
        $card = $this->card($bo);
        $this->actingAs($bo)->post("/elections/{$e['election']}/races/{$e['race']}/ballots", ['rankings' => [$e['ids'][2]]])->assertRedirect();
        $late = $this->actingAs($bo)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertOk()->assertJsonPath('ok', false)->assertJsonPath('receipt', null)->json('text');
        $this->assertSame('Nothing was cast. '.BallotTools::safe((string) $page), $late, 'The card gives the refusal the page gives.');
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $bo->id)->count());
        $this->assertNull(BallotSeal::held((string) $card->id), 'A refused cast still destroys the seal.');
        $this->assertCount(2, $this->ballotStore($e['race']));
        $this->assertNoChoiceIn($this->kept(), $e, 'A store or the log');
    }

    public function test_a_person_with_no_right_to_vote_in_the_race_is_refused_by_the_gate_of_the_ballot_path(): void
    {
        $e = $this->election('ranked_open');
        $cy = $this->person('Cy');
        $dee = $this->person('Dee');
        // Cy lives in another place. Dee has no confirmed place at all.
        $this->livesIn($cy, $this->place('Otherton'));
        $words = "Cast my ballot: first {$e['names'][0]}.";

        // The tool finds no race open to either of them, and makes no card.
        foreach ([$cy, $dee] as $who) {
            $this->assertStringContainsString('No race is open', (string) $this->say($who, $words)->assertOk()->json('text'));
            $this->assertNull($this->card($who));
        }

        // A card that names the race all the same (for example one made before the person moved) is refused by the ballot path itself.
        foreach ([[$cy, 'ballot.committed.rejected'], [$dee, 'ballot.committed.rejected']] as [$who, $event]) {
            $made = app(Approvals::class)->create($who->id, ['kind' => 'ballot', 'risk' => 'high', 'title' => 'Cast your ballot', 'minutes' => 10]);
            DB::table('assistant_approvals')->where('id', $made->id)->update(['tool' => BallotTools::CAST, 'tool_args' => json_encode(['card' => $made->id])]);
            BallotSeal::keep((string) $made->id, (string) $who->id, ['election_id' => $e['election'], 'race_id' => $e['race'], 'choices' => [$e['ids'][0]]], now()->addMinutes(10));
            $text = $this->actingAs($who)->postJson("/assistant-ballot-cards/{$made->id}/approve")->assertOk()->assertJsonPath('ok', false)->json('text');
            $this->assertStringStartsWith('Nothing was cast.', $text);
            $this->assertSame(1, DB::table('audit_log')->where('actor_user_id', $who->id)->where('event', $event)->where('rejected', true)->count(), 'The ballot path recorded its own refusal.');
            $this->assertNull(BallotSeal::held((string) $made->id));
        }
        $this->assertSame(0, DB::table('ballot_envelopes')->count());
        $this->assertSame(0, DB::table('ballots')->count() + DB::table('ballot_pool')->count());
        $this->assertNoChoiceIn($this->kept(), $e, 'A store or the log');
    }

    public function test_the_seal_opens_only_for_its_card_and_person_and_is_destroyed_when_the_card_is_refused_replaced_or_late(): void
    {
        $e = $this->election('ranked_open');
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $this->livesIn($ann, $e['place']);
        $words = "Cast my ballot: first {$e['names'][0]}, second {$e['names'][2]}.";

        // The seal is closed text. It opens for this card and this person, and for no other.
        $this->say($ann, $words)->assertOk();
        $first = $this->card($ann);
        $firstSeal = (string) BallotSeal::held((string) $first->id);
        $this->assertNull($first->sealed, 'W-0763: the row holds no seal.');
        $this->assertNoChoiceIn($firstSeal, $e, 'The seal');
        $this->assertSame([$e['ids'][0], $e['ids'][2]], BallotSeal::open((string) $first->id, (string) $ann->id, $firstSeal)['choices']);
        $this->assertNull(BallotSeal::open((string) Str::uuid(), (string) $ann->id, $firstSeal));
        $this->assertNull(BallotSeal::open((string) $first->id, (string) $bo->id, $firstSeal));
        // Two rankings of different lengths make seals of the same length.
        $this->assertSame(strlen(BallotSeal::seal('a', 'b', ['choices' => [$e['ids'][0]]])), strlen(BallotSeal::seal('a', 'b', ['choices' => $e['ids']])));

        // Replaced: a new request closes the card before it and destroys that seal.
        $this->say($ann, $words)->assertOk();
        $second = $this->card($ann);
        $this->assertNotSame($first->id, $second->id);
        $old = DB::table('assistant_approvals')->where('id', $first->id)->first();
        $this->assertSame(['rejected', 'replaced', null], [$old->status, $old->decided_via, BallotSeal::held((string) $first->id)]);

        // Refused on the card.
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$second->id}/refuse")->assertOk()->assertJsonPath('ok', true)->assertJsonCount(0, 'cards');
        $refused = DB::table('assistant_approvals')->where('id', $second->id)->first();
        $this->assertSame(['rejected', null], [$refused->status, BallotSeal::held((string) $second->id)]);
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$second->id}/approve")->assertStatus(409);

        // Late: after ten minutes the sweep destroys the seal, and the card cannot be approved.
        $this->say($ann, $words)->assertOk();
        $third = $this->card($ann);
        $this->travel(11)->minutes();
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$third->id}/approve")->assertStatus(409);
        $this->assertNull(BallotSeal::held((string) $third->id), 'A late card loses its seal the moment it is asked for.');
        $this->travelBack();
        $this->say($ann, $words)->assertOk();
        $fourth = $this->card($ann);
        $this->travel(11)->minutes();
        $this->artisan('assistant:ballot-cards-sweep')->assertSuccessful();
        $late = DB::table('assistant_approvals')->where('id', $fourth->id)->first();
        $this->assertSame(['expired', null], [$late->status, BallotSeal::held((string) $fourth->id)]);
        $this->travelBack();

        // A yes given on the general approval card, which shows no choices, destroys the seal and casts nothing.
        $this->say($ann, $words)->assertOk();
        $fifth = $this->card($ann);
        $this->assertSame('That one is high risk. Approve it on the screen.', app(Approvals::class)->spoken((string) $ann->id, 'approve'), 'The room voice does not approve a ballot.');
        $ran = $this->actingAs($ann)->postJson('/workspace/overlay/decide', ['id' => $fifth->id, 'approve' => true])->assertOk()->json('ran');
        $this->assertSame(BallotTools::ELSEWHERE, $ran);
        $this->assertNull(BallotSeal::held((string) $fifth->id));

        // A no given there destroys the seal too.
        $this->say($ann, $words)->assertOk();
        $sixth = $this->card($ann);
        $this->actingAs($ann)->postJson('/workspace/overlay/decide', ['id' => $sixth->id, 'approve' => false])->assertOk();
        $this->assertNull(BallotSeal::held((string) $sixth->id));

        // The room voice state is held two minutes in the cache. Heard words that state a ballot choice are not held there.
        app(Approvals::class)->setPresence((string) $ann->id, 'thinking', $words, null);
        $this->assertSame(TurnRedactor::BALLOT, app(Approvals::class)->presence((string) $ann->id)['heard']);

        $this->assertSame(0, DB::table('ballot_envelopes')->count(), 'No card of this test cast a ballot.');
        $this->assertSame(0, DB::table('assistant_approvals')->whereNotNull('sealed')->count(), 'No seal is left.');
        $this->assertNoChoiceIn($this->kept(), $e, 'A store or the log');
    }

    public function test_the_open_ballot_tool_records_approvals_through_the_gate_and_the_service_of_the_page(): void
    {
        $e = $this->election('approval_open', 'validated');
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $cy = $this->person('Cy');
        $this->livesIn($ann, $e['place']);
        $this->livesIn($bo, $e['place']);
        $this->livesIn($cy, $this->place('Otherton'));
        $chosen = [$e['ids'][0], $e['ids'][2]];
        $mine = fn (User $u) => DB::table('approvals')->where('user_id', $u->id)->whereNull('revoked_at')->orderBy('candidacy_id')->pluck('candidacy_id')->all();

        // The ranked tool has nothing to do in this phase.
        $this->assertStringContainsString('No race is open', (string) $this->say($ann, "Cast my ballot: first {$e['names'][0]}.")->json('text'));

        $reply = $this->say($ann, "On the open ballot approve {$e['names'][0]} and {$e['names'][2]}.")->assertOk()->assertJsonPath('tool', BallotTools::APPROVE);
        $this->assertNoChoiceIn((string) $reply->json('text'), $e, 'The answer');
        $this->assertSame([], $mine($ann), 'Nothing is recorded before the card is approved.');
        $card = $this->card($ann);
        $shown = $this->actingAs($ann)->postJson('/assistant-ballot-cards')->json('cards.0');
        $this->assertSame(['approval', $chosen], [$shown['kind'], array_column($shown['choices'], 'id')]);
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertOk()->assertJsonPath('ok', true)->assertJsonPath('text', BallotTools::APPROVE_DONE)->assertJsonPath('receipt', null);
        $this->assertNull(BallotSeal::held((string) $card->id));

        // Bo approves the same two people on the open ballot page. The two records match.
        foreach ($chosen as $id) {
            $this->actingAs($bo)->post("/elections/{$e['election']}/approvals", ['candidacy_id' => $id])->assertRedirect();
        }
        $sorted = $chosen;
        sort($sorted);
        $this->assertSame($sorted, $mine($ann));
        $this->assertSame($mine($bo), $mine($ann));

        // A person outside the race is refused by the gate of the page, for a card that names the race all the same.
        $made = app(Approvals::class)->create($cy->id, ['kind' => 'ballot', 'risk' => 'high', 'title' => 'Approve on the open ballot', 'minutes' => 10]);
        DB::table('assistant_approvals')->where('id', $made->id)->update(['tool' => BallotTools::APPROVE, 'tool_args' => json_encode(['card' => $made->id])]);
            BallotSeal::keep((string) $made->id, (string) $cy->id, ['election_id' => $e['election'], 'race_id' => $e['race'], 'choices' => $chosen], now()->addMinutes(10));
        $this->actingAs($cy)->postJson("/assistant-ballot-cards/{$made->id}/approve")->assertOk()->assertJsonPath('ok', false);
        $this->assertSame([], $mine($cy));

        // An approval is secret: no audit row names a person standing, and no store keeps the choice.
        $this->assertSame(0, DB::table('audit_log')->where('module', 'elections')->count());
        $this->assertNoChoiceIn($this->kept(), $e, 'A store or the log');
    }

    /**
     * Work row W-0962: "approve <name>" said in the drawer of the person's own open ballot page. The answer of the turn
     * carries the mark for that page, and the page sets it with the request a tap on the switch makes. The conversation,
     * the audit log and the log file keep no part of the choice.
     */
    public function test_an_approval_said_on_the_open_ballot_page_is_marked_by_that_page_and_the_conversation_keeps_no_choice(): void
    {
        $e = $this->election('approval_open', 'validated');
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);
        $page = fn (string $words, string $channel = 'spoken') => $this->actingAs($ann)->postJson('/node/assistant/chat', ['message' => $words, 'channel' => $channel,
            'device' => ['id' => 'b-phone1', 'kind' => 'phone'], 'screen' => ['path' => "/elections/{$e['election']}/open-ballot", 'title' => 'Open ballot']]);
        $mine = fn () => DB::table('approvals')->where('user_id', $ann->id)->whereNull('revoked_at')->pluck('candidacy_id')->all();

        $reply = $page("Approve {$e['names'][1]}.")->assertOk()->assertJsonPath('tool', \App\Services\Assistant\Voice\BallotPageVoice::TOOL)
            ->assertJsonPath('ballot_page.kind', 'open')->assertJsonPath('ballot_page.election', $e['election'])->assertJsonPath('ballot_page.race', $e['race'])
            ->assertJsonPath('ballot_page.marks', [['id' => $e['ids'][1], 'on' => true]]);
        $this->assertNoChoiceIn((string) $reply->json('text'), $e, 'The answer text');
        $this->assertSame([], $mine(), 'The node records nothing in the turn: the page sets the mark.');
        $this->assertNull($this->card($ann), 'No card: the mark is set on the page in front.');

        // The page sets the mark with the request of its switch (resources/js/Pages/Elections/OpenBallot.vue, toggleApprove).
        $this->actingAs($ann)->post("/elections/{$e['election']}/approvals", ['candidacy_id' => $reply->json('ballot_page.marks.0.id')])->assertRedirect();
        $this->assertSame([$e['ids'][1]], $mine());

        // "Clear <name>" typed in the same drawer: the mark to clear, and the request of the switch clears it.
        $clear = $page("clear {$e['names'][1]}", 'typed')->assertOk()->assertJsonPath('ballot_page.marks', [['id' => $e['ids'][1], 'on' => false]]);
        $this->assertNoChoiceIn((string) $clear->json('text'), $e, 'The answer text');
        $this->actingAs($ann)->delete("/elections/{$e['election']}/approvals/{$e['ids'][1]}")->assertRedirect();
        $this->assertSame([], $mine());

        // Both turns are in the one conversation as the fixed sentence. No store and no log holds a name or an id.
        $lines = DB::table('assistant_messages')->where('user_id', $ann->id)->pluck('body')->all();
        $this->assertCount(4, $lines);
        $this->assertSame([TurnRedactor::BALLOT], array_values(array_unique($lines)));
        $this->assertSame(0, DB::table('audit_log')->where('module', 'elections')->count());
        $this->assertNoChoiceIn($this->kept(), $e, 'A store or the log');
        \App\Services\Flows\Spoken\SpokenLexicon::forget();
    }

    /** The referendum table with the columns the vote path reads, and one question on an open ballot of a place. */
    private function openQuestion(string $place): array
    {
        Schema::dropIfExists('referendum_questions');
        Schema::create('referendum_questions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->uuid('election_id')->nullable();
            $t->string('origin')->default('delegation');
            $t->text('question');
            $t->text('law_text')->nullable();
            $t->string('act_type')->default('ordinary');
            $t->string('threshold')->default('majority');
            $t->string('status')->default('queued');
            $t->integer('yes_count')->nullable();
            $t->integer('no_count')->nullable();
            $t->integer('eligible_population')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $election = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'status' => 'ranked_open', 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Domain\Ballots\BallotBox::class)->ensureElectionKey(\App\Models\Election::query()->findOrFail($election)); // the opening step makes the key pair (W-0762)
        $question = (string) Str::uuid();
        DB::table('referendum_questions')->insert(['id' => $question, 'jurisdiction_id' => $place, 'election_id' => $election,
            'question' => 'Shall the library open on Sundays?', 'law_text' => 'The library opens on Sundays.', 'status' => 'scheduled',
            'created_at' => now(), 'updated_at' => now()]);

        return ['election' => $election, 'question' => $question];
    }

    /**
     * Operator ruling 2026-12-19 (rubric `voice-ballot-kinds`): the assistant carries a referendum
     * ballot as it carries an election ballot, once the person confirms. Same card, same seal,
     * same cast path (form F-IND-008 through the engine), and it reads only the person's own questions.
     */
    public function test_a_referendum_ballot_goes_through_the_card_the_seal_and_the_path_of_the_page(): void
    {
        $county = $this->place('Lake County');
        $town = $this->place('Riverton');
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        // Ann lives in the town. The residency sweep gave her a row for the county around it too.
        $this->livesIn($ann, $town);
        $this->livesIn($ann, $county);
        $this->livesIn($bo, $this->place('Far Town'));
        $q = $this->openQuestion($county);

        // Bo is outside the place. The tool reads no question for Bo and makes no card.
        $none = $this->say($bo, 'Vote yes on the referendum.')->assertOk()->assertJsonPath('tool', BallotTools::REFERENDUM);
        $this->assertStringContainsString('No referendum question is open', (string) $none->json('text'));
        $this->assertStringNotContainsString('library', (string) $none->json('text'), 'A question of a place the person is not in is not read to them.');
        $this->assertNull($this->card($bo));

        // Ann says yes. The assistant makes a card and casts nothing.
        $reply = $this->say($ann, 'Vote yes on the referendum.')->assertOk()->assertJsonPath('tool', BallotTools::REFERENDUM);
        $this->assertStringNotContainsStringIgnoringCase('yes', (string) $reply->json('text'), 'The answer does not repeat the choice.');
        $this->assertSame(0, DB::table('ballot_envelopes')->count(), 'Nothing is cast before the card is approved.');
        $card = $this->card($ann);
        $this->assertSame(['pending', 'ballot', 'high', BallotTools::REFERENDUM], [$card->status, $card->kind, $card->risk, $card->tool]);
        $this->assertSame(['card' => $card->id], json_decode((string) $card->tool_args, true));
        $this->assertStringContainsString('Lake County', (string) $card->title);
        $cardSeal = BallotSeal::held((string) $card->id);
        $this->assertNull($card->sealed, 'W-0763: the row holds no seal.');
        $this->assertStringNotContainsString($q['question'], (string) $cardSeal);
        $this->assertSame(['question_id' => $q['question'], 'choice' => 'yes'], BallotSeal::open((string) $card->id, (string) $ann->id, $cardSeal));
        $this->assertNull(BallotSeal::open((string) $card->id, (string) $bo->id, $cardSeal));
        $turns = DB::table('assistant_messages')->where('user_id', $ann->id)->pluck('body')->all();
        $this->assertSame([TurnRedactor::BALLOT], array_values(array_unique($turns)), 'Every stored turn of a referendum ballot is the fixed sentence.');

        // The card on Ann's own screen shows the question and the choice. Bo sees none and cannot approve it.
        $shown = $this->actingAs($ann)->postJson('/assistant-ballot-cards')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('cards');
        $this->assertCount(1, $shown);
        $this->assertSame(['referendum', 'yes', 'Shall the library open on Sundays?', 'Lake County'],
            [$shown[0]['kind'], $shown[0]['choice'], $shown[0]['race']['label'], $shown[0]['place']]);
        $this->actingAs($bo)->postJson('/assistant-ballot-cards')->assertOk()->assertJsonCount(0, 'cards');
        $this->actingAs($bo)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertStatus(409);
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve", ['choice' => 'maybe'])->assertStatus(422);
        $this->assertNotNull(BallotSeal::held((string) $card->id));

        // Ann changes the choice on the card and approves. The ballot is cast once, as Ann, with the choice of the card.
        $done = $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve", ['choice' => 'no'])->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('text', BallotTools::REFERENDUM_DONE)->json();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $done['receipt']['hash']);
        $this->assertFingerprintAlone($done);
        $after = $this->card($ann);
        $this->assertSame(['approved', null, BallotTools::REFERENDUM_DONE], [$after->status, BallotSeal::held((string) $card->id), $after->result]);
        $this->actingAs($ann)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertStatus(409);
        $this->assertSame(1, DB::table('ballot_envelopes')->where('user_id', $ann->id)->where('kind', 'referendum')->where('referendum_question_id', $q['question'])->count());
        $question = \App\Models\ReferendumQuestion::query()->findOrFail($q['question']);
        $this->assertSame(['no'], iterator_to_array(app(BallotBox::class)->decryptReferendumForCount($question), false));
        // The record is the record of the page: who took part, and nothing of the choice.
        $recorded = json_decode((string) DB::table('audit_log')->where('actor_user_id', $ann->id)->where('event', 'referendum.ballot_committed')->value('payload'), true);
        $this->assertSame(['referendum_question_id', 'envelope_id'], array_keys($recorded));
        $this->assertSame(0, DB::table('assistant_approvals')->whereNotNull('sealed')->count(), 'No seal is left.');

        // Ann has voted. The tool reads no open question for her now.
        $again = $this->say($ann, 'Vote no on the referendum.')->assertOk();
        $this->assertStringContainsString('No referendum question is open', (string) $again->json('text'));

        // A card planted for Bo is refused by the gate of the vote path, and its seal is destroyed.
        $made = app(Approvals::class)->create($bo->id, ['kind' => 'ballot', 'risk' => 'high', 'title' => 'Cast your referendum ballot', 'minutes' => 10]);
        DB::table('assistant_approvals')->where('id', $made->id)->update(['tool' => BallotTools::REFERENDUM, 'tool_args' => json_encode(['card' => $made->id])]);
            BallotSeal::keep((string) $made->id, (string) $bo->id, ['question_id' => $q['question'], 'choice' => 'yes'], now()->addMinutes(10));
        $late = $this->actingAs($bo)->postJson("/assistant-ballot-cards/{$made->id}/approve")->assertOk()->assertJsonPath('ok', false)->json('text');
        $this->assertStringStartsWith('Nothing was cast.', (string) $late);
        $this->assertNull(BallotSeal::held((string) $made->id));
        $this->assertSame(0, DB::table('ballot_envelopes')->where('user_id', $bo->id)->count());

        // The tool is registered the way the election ballot tool is.
        $this->assertTrue(AssistantTools::has(BallotTools::REFERENDUM));
        $this->assertContains(BallotTools::REFERENDUM, BallotSeal::TOOLS);
        $row = array_column(FormCoverage::rows(), null, 'id')['F-IND-008'];
        $this->assertSame(['own', BallotTools::REFERENDUM], [$row['via'], $row['tool']]);
        $this->assertSame('yes', BallotTools::yesOrNo('', 'vote yes on the referendum'));
        $this->assertNull(BallotTools::yesOrNo('', 'yes or no on the referendum'));
        $this->assertSame('no', BallotTools::yesOrNo('No', 'anything'));
    }

    /**
     * Lane N1, W-0962 (operator, 2026-12-19: "the assistant would just be able to bring up your ballot"):
     * asked to vote, to vote on a referendum or to endorse, in a free sentence, the assistant opens the
     * person's own page for that act, the page used by hand. No card is made and nothing is cast.
     */
    public function test_asked_to_vote_or_to_endorse_in_a_free_sentence_the_assistant_opens_the_persons_own_page(): void
    {
        $e = $this->election('ranked_open');
        $ann = $this->person('Ann');
        $this->livesIn($ann, $e['place']);

        // An election ballot.
        $reply = $this->say($ann, 'I want to vote.')->assertOk()->assertJsonPath('tool', BallotTools::CAST)
            ->assertJsonPath('page.link', '/elections/ranked-ballot')->assertJsonPath('page.title', 'Your ballot');
        $this->assertStringContainsString('Your ballot for', (string) $reply->json('text'));
        $this->assertStringContainsString('your ballot page: /elections/ranked-ballot', (string) $reply->json('text'));
        $this->assertStringContainsString('start the ballot guide', (string) $reply->json('text'), 'The answer says how to do it by voice with no screen.');
        $this->assertNull($this->card($ann), 'Opening the ballot makes no card.');
        $this->say($ann, 'Bring up my ballot.')->assertOk()->assertJsonPath('tool', BallotTools::CAST)->assertJsonPath('page.link', '/elections/ranked-ballot');

        // A referendum ballot: it is on the same ballot page.
        $q = $this->openQuestion($e['place']);
        $reply = $this->say($ann, 'I want to vote on the referendum.')->assertOk()->assertJsonPath('tool', BallotTools::REFERENDUM)
            ->assertJsonPath('page.link', '/elections/ranked-ballot');
        $this->assertStringContainsString('The question is:', (string) $reply->json('text'));
        $this->assertNull($this->card($ann));

        // An endorsement: the assistant asks for the candidate and names the page where the person picks one.
        $reply = $this->say($ann, 'I want to endorse a candidate.')->assertOk()->assertJsonPath('tool', 'frm_file_form')
            ->assertJsonPath('page.link', '/flows/endorse-candidate');
        $this->assertStringContainsString('Candidate you endorse', (string) $reply->json('text'));
        $this->assertSame(0, DB::table('assistant_approvals')->where('user_id', $ann->id)->count(), 'No card waits.');
        $this->assertSame(0, DB::table('ballot_envelopes')->count(), 'Nothing was cast.');

        // A card made from spoken names still names the page.
        $this->say($ann, "Cast my ballot: first {$e['names'][2]}, second {$e['names'][0]}.")->assertOk()->assertJsonPath('page.link', '/elections/ranked-ballot');
        $this->assertNotNull($this->card($ann));
    }

    /**
     * A board with three seated members and one chair ballot open on it. The real services of the
     * board vote run on tables made from the model columns.
     *
     * @return array{org: string, vote: string, seats: list<string>, names: list<string>, people: list<User>}
     */
    private function boardWithOpenChairBallot(string $orgName): array
    {
        foreach ([Organization::class, Board::class, BoardSeat::class, ChamberVote::class, ChamberVoteTally::class, VoteCast::class, PublicRecord::class] as $class) {
            $model = new $class;
            if (Schema::hasTable($model->getTable())) {
                continue;
            }
            Schema::create($model->getTable(), function ($t) use ($model) {
                if ($model instanceof PublicRecord) {
                    $t->bigIncrements('seq');
                }
                foreach (array_unique(array_merge($model->getFillable(), ['id', 'created_at', 'updated_at', 'deleted_at'])) as $column) {
                    match ($column) {
                        'is_tiebreak' => $t->boolean($column)->default(false),
                        'id' => $t->string('id')->unique(),
                        default => $t->text($column)->nullable(),
                    };
                }
            });
        }
        $settings = $this->createMock(SettingsResolver::class);
        $settings->method('resolveInt')->willReturnCallback(fn ($place, $key, $fallback = null) => $fallback);
        $this->app->instance(SettingsResolver::class, $settings);
        $org = (string) Str::uuid();
        $board = (string) Str::uuid();
        $place = $this->place('Testville');
        Organization::query()->forceCreate(['id' => $org, 'name' => $orgName, 'status' => 'active', 'jurisdiction_id' => $place, 'board_id' => $board]);
        Board::query()->forceCreate(['id' => $board, 'boardable_type' => 'organizations', 'boardable_id' => $org, 'status' => 'forming',
            'composition_valid' => false, 'owner_seats' => 3, 'worker_seats' => 0]);
        [$seats, $names, $people] = [[], [], []];
        foreach (['Zarah', 'Bram', 'Imre'] as $n => $first) {
            $people[$n] = $this->person($names[$n] = $first.' Q'.Str::lower(Str::random(7)));
            $seats[$n] = (string) Str::uuid();
            BoardSeat::query()->forceCreate(['id' => $seats[$n], 'board_id' => $board, 'seat_class' => 'owner_elected', 'seat_no' => $n + 1,
                'holder_user_id' => $people[$n]->id, 'status' => 'seated', 'is_chair' => false]);
        }
        $vote = app(OrgBoardService::class)->openChairElection(Board::query()->findOrFail($board));

        return ['org' => $org, 'vote' => (string) $vote->id, 'seats' => $seats, 'names' => $names, 'people' => $people];
    }

    /**
     * Work row W-0911: a board chair ballot (F-ORG-010) goes through the ballot card as an election
     * ballot does. Same card, same seal, one cast. The one difference is said before the cast: a
     * board vote is public.
     */
    public function test_a_board_chair_ballot_goes_through_the_card_the_seal_and_the_path_of_the_board_page(): void
    {
        $outsider = $this->person('Ann');
        $b = $this->boardWithOpenChairBallot('Riverton Bakery');
        [$zarah, $bram] = $b['people'];
        $e = ['ids' => $b['seats'], 'names' => $b['names']];

        // A person with no seat gets no card and reads no name of the board.
        $none = $this->say($outsider, "Cast my board chair ballot: first {$b['names'][1]}.")->assertOk()->assertJsonPath('tool', BallotTools::BOARD_CHAIR);
        $this->assertStringContainsString('No board chair ballot is open for a seat of yours', (string) $none->json('text'));
        $this->assertStringNotContainsString('Riverton Bakery', (string) $none->json('text'));
        $this->assertNull($this->card($outsider));

        // Asked with no names, the answer opens the page of the act and says that the vote is public.
        $open = $this->say($zarah, 'Open my board chair ballot.')->assertOk()->assertJsonPath('page.link', '/flows/board-chair-vote');
        $this->assertStringContainsString(BallotTools::BOARD_CHAIR_PUBLIC, (string) $open->json('text'));
        $this->assertNull($this->card($zarah));

        // With names, a card waits and nothing is cast. The ranking is in the seal only.
        $reply = $this->say($zarah, "Cast my board chair ballot: first {$b['names'][2]}, second {$b['names'][1]}.")->assertOk();
        $this->assertNoChoiceIn((string) $reply->json('text'), ['ids' => $e['ids'], 'names' => [$b['names'][1], $b['names'][2]]], 'The answer');
        $this->assertStringContainsString(BallotTools::BOARD_CHAIR_PUBLIC, (string) $reply->json('text'));
        $card = $this->card($zarah);
        $this->assertSame(['pending', 'ballot', 'high', BallotTools::BOARD_CHAIR, null], [$card->status, $card->kind, $card->risk, $card->tool, $card->sealed]);
        $this->assertSame(0, VoteCast::query()->count(), 'Nothing is cast before the card is approved.');
        $this->assertSame([$b['seats'][2], $b['seats'][1]], BallotSeal::open((string) $card->id, (string) $zarah->id, BallotSeal::held((string) $card->id))['choices']);
        $this->assertNoChoiceIn($this->kept(), $e, 'A store, while the card waits,');

        // The card on her own screen shows the board, the order and the member not ranked. Bram sees no card of hers.
        $shown = $this->actingAs($zarah)->postJson('/assistant-ballot-cards')->assertOk()->json('cards');
        $this->assertCount(1, $shown);
        $this->assertSame(['board_chair', 'Riverton Bakery'], [$shown[0]['kind'], $shown[0]['race']['label']]);
        $this->assertSame([$b['names'][2], $b['names'][1]], array_column($shown[0]['choices'], 'name'));
        $this->assertSame([$b['seats'][0]], array_column($shown[0]['others'], 'id'));
        $this->actingAs($bram)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertStatus(409);

        // She changes the order on the card and approves. The ballot is cast once, from her seat, through F-ORG-010.
        $picked = [$b['seats'][1], $b['seats'][2], $b['seats'][0]];
        $this->actingAs($zarah)->postJson("/assistant-ballot-cards/{$card->id}/approve", ['rankings' => $picked])->assertOk()
            ->assertJsonPath('ok', true)->assertJsonPath('text', BallotTools::BOARD_CHAIR_DONE);
        $cast = VoteCast::query()->sole();
        $this->assertSame([$b['seats'][0], $b['vote'], 'F-ORG-010', $picked], [(string) $cast->board_seat_id, (string) $cast->vote_id, $cast->cast_via_form, $cast->rankings]);
        $this->assertNull(BallotSeal::held((string) $card->id));
        $this->actingAs($zarah)->postJson("/assistant-ballot-cards/{$card->id}/approve")->assertStatus(409);
        $again = $this->say($zarah, "Cast my board chair ballot: first {$b['names'][1]}.")->assertOk();
        $this->assertStringContainsString('already cast', (string) $again->json('text'));
        $turns = DB::table('assistant_messages')->where('user_id', $zarah->id)->pluck('body')->all();
        $this->assertSame([TurnRedactor::BALLOT], array_values(array_unique($turns)), 'Every stored turn of the ballot is the fixed sentence.');

        // A card planted for a person with no seat is refused by the form, and its seal is destroyed.
        $made = app(Approvals::class)->create($outsider->id, ['kind' => 'ballot', 'risk' => 'high', 'title' => 'Cast your board chair ballot', 'minutes' => 10]);
        DB::table('assistant_approvals')->where('id', $made->id)->update(['tool' => BallotTools::BOARD_CHAIR, 'tool_args' => json_encode(['card' => $made->id])]);
        BallotSeal::keep((string) $made->id, (string) $outsider->id, ['organization_id' => $b['org'], 'seat_id' => $b['seats'][1], 'vote_id' => $b['vote'], 'choices' => [$b['seats'][1]]], now()->addMinutes(10));
        $late = $this->actingAs($outsider)->postJson("/assistant-ballot-cards/{$made->id}/approve")->assertOk()->assertJsonPath('ok', false)->json('text');
        $this->assertStringContainsString('Only a currently seated member', (string) $late);
        $this->assertNull(BallotSeal::held((string) $made->id));
        $this->assertSame(1, VoteCast::query()->count());

        // The form has its own tool, and the refusal lines speak of the general form tool only.
        $row = array_column(FormCoverage::rows(), null, 'id')['F-ORG-010'];
        $this->assertSame(['own', BallotTools::BOARD_CHAIR], [$row['via'], $row['tool']]);
        foreach (['F-IND-007' => 'cast my ballot', 'F-IND-008' => 'cast my referendum ballot', 'F-ORG-010' => 'cast my board chair ballot'] as $form => $words) {
            $line = (string) \App\Services\Assistant\Forms\FormFields::refusal($form);
            $this->assertStringStartsWith('The general form tool does not file', $line);
            $this->assertStringContainsString('its own card: say "'.$words.'"', $line);
        }
    }

    public function test_names_are_read_in_the_order_they_are_said(): void
    {
        $people = [['id' => 'a', 'name' => 'Ann Lee'], ['id' => 'b', 'name' => 'Ann Lee Jones'], ['id' => 'c', 'name' => 'Omar Diaz'], ['id' => 'd', 'name' => 'Rank Ballot']];

        $this->assertSame(['c', 'a'], BallotTools::inOrder('Cast my ballot: first Omar Diaz, second Ann Lee.', $people));
        $this->assertSame(['b', 'a'], BallotTools::inOrder('ann lee jones then ann lee', $people), 'A longer name is not read as the shorter name inside it.');
        $this->assertSame(['c', 'b'], BallotTools::inOrder('rank my ballot: Diaz, then Jones', $people), 'One word of a name counts when no other person has it.');
        $this->assertSame([], BallotTools::inOrder('cast my ballot', $people), 'The words of the request are not names.');
        $this->assertSame('Rankings may only reference finalist or validated (write-in) candidacies of this race;',
            BallotTools::safe('Rankings may only reference finalist or validated (write-in) candidacies of this race; offending ids: '.Str::uuid().', '.Str::uuid().'.'));
    }

    public function test_every_form_is_listed_with_its_tool_and_the_list_of_forms_with_no_tool_is_pinned(): void
    {
        $rows = FormCoverage::rows();
        $this->assertSame(array_keys(FormRegistry::FORMS), array_column($rows, 'id'), 'Every form of the registry is listed once, in registry order.');
        $byId = array_column($rows, null, 'id');
        $this->assertSame(['via' => 'own', 'tool' => BallotTools::CAST], ['via' => $byId['F-IND-007']['via'], 'tool' => $byId['F-IND-007']['tool']], 'The ranked ballot is filed by the ballot card and by no general tool.');
        $this->assertTrue(AssistantTools::has(BallotTools::CAST));
        foreach ($rows as $row) {
            $this->assertContains($row['via'], ['own', 'general', 'none']);
            $this->assertSame($row['via'] === 'none', $row['tool'] === null, $row['id']);
        }

        // The pinned file is what the desk reads. It changes only through the command, which asks for a note.
        $pin = FormCoverage::pinned();
        $this->assertIsArray($pin, FormCoverage::PIN.' is present and is JSON.');
        $state = FormCoverage::state();
        $this->assertNotSame('', trim((string) ($pin['notes'][$state] ?? '')), 'The pinned list carries a note.');
        $this->assertSame($pin['with_no_tool'][$state] ?? null, FormCoverage::withNoTool(),
            'The list of forms with no assistant tool changed. Run: php artisan assistant:tool-coverage --write --note="why it changed"');
        $this->assertSame(count(FormRegistry::FORMS), $pin['total_forms']);

        // The command refuses to write without a note.
        $this->artisan('assistant:tool-coverage', ['--write' => true])->assertFailed();
        $this->artisan('assistant:tool-coverage')->assertSuccessful();
        $this->assertSame($pin, FormCoverage::pinned(), 'A run without a note leaves the pinned file as it was.');
    }

    /** Ruling ballot-receipt-on-card (W-0758): the answer holds the fingerprint and no other number of the ballot. */
    private function assertFingerprintAlone(array $done): void
    {
        $this->assertSame(['hash'], array_keys($done['receipt']));
        $this->assertSame(1, preg_match_all('/[0-9a-f]{64}/', (string) json_encode($done)), 'The answer holds one long number, the fingerprint.');
        $this->assertStringNotContainsString('receipt.salt', (string) file_get_contents(resource_path('js/Components/Assistant/BallotCards.vue')));
    }
}
