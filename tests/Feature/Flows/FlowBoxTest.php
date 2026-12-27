<?php

namespace Tests\Feature\Flows;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\CheckNewestBackupsJob;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\Assistant\Voice\VoiceChoice;
use App\Services\AuditService;
use App\Services\Backup\BackupRequests;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Links\NodeConnect;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\RefusalWords;
use Tests\Feature\Flows\Concerns\SpokenWalk;
use Tests\TestCase;

/**
 * Lane GF11 - the guides for the owner of a box (resources/flows/add-person.json, back-up-box.json,
 * join-mesh.json, connect-account.json, voice-setup.json).
 *
 * One test per guide. Each walks practice end to end through the flow API, as the page does, and
 * counts every table before and after: practice keeps nothing. Then the guide runs for real once
 * through the service its page uses (RelationshipBook, BackupRequests, NodeConnect, ConnectionCheck,
 * VoiceChoice and SpeechStyle). Where the page needs the owner of the box, a person who is not the
 * owner is refused with the reason.
 *
 * Runs on the sqlite fixture connection with the tables of the migrations the five jobs use.
 */
class FlowBoxTest extends TestCase
{
    use \Tests\Feature\Flows\Concerns\PracticeTables;

    use RefusalWords, SpokenWalk;

    /** The flows this test walks end to end. FlowPracticeProofTest walks every other flow file. */
    public const WALKS = ['add-person', 'back-up-box', 'connect-account', 'join-mesh', 'leave-mesh', 'map-data', 'mesh-status', 'voice-setup'];

    private const MIGRATIONS = [
        '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
        '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
        '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor',
        '2026_12_14_170000_create_backup_delivery_tables', '2027_02_02_130000_create_backup_plans', '2026_12_15_110000_household_relationship_roles_and_link_invites',
        '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences',
        '2026_12_25_150000_create_node_connections', '2026_12_27_100000_create_relationship_roles',
        '2027_01_09_120000_create_baseline_fetches', '2027_01_23_200000_baseline_fetches_source_url', '2027_02_02_110000_create_map_bundle_settings',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['users', 'invites', 'instance_settings', 'federation_peers'] as $table) {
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
            $t->string('locale')->default('en');
            $t->uuid('invited_by_user_id')->nullable();
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('invites', function ($t) {
            $t->uuid('id')->primary();
            $t->string('handle', 40)->unique();
            $t->boolean('is_custom')->default(false);
            $t->uuid('inviter_user_id')->nullable();
            $t->string('kind', 32);
            $t->text('destination');
            $t->string('label', 160)->nullable();
            $t->integer('max_uses')->nullable();
            $t->integer('uses')->default(0);
            $t->timestampTz('expires_at')->nullable();
            $t->timestampTz('revoked_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (self::MIGRATIONS as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The run tables and the lesson tables of the practice path, from the one builder (Concerns/PracticeTables).
        $this->makePracticeTables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Sample box of the test', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'created_at' => now(), 'updated_at' => now()]);
        config(['cga.federation_self_url' => 'https://elm.example.test', 'cga.registration' => 'open']);
        FlowRuns::forget();
        $this->app->instance(FlowRegistry::class, new FlowRegistry(resource_path('flows')));
        $this->app->instance(Scenarios::class, new Scenarios(resource_path('flows/scenarios')));
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        config(['assistant.endpoint' => null, 'assistant.model' => null]);
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Http::preventStrayRequests();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->assertRefusalsInPlainWords(); // lane Q2: the standing check of the words of a refusal
        FlowRuns::forget();
        parent::tearDown();
    }

    private function person(string $name, bool $owner = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => strtolower($name).'@example.test', 'password' => Hash::make('pw'),
            'is_operator' => $owner, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, int> every table and its row count, but the run tables of the flow page */
    private function rows(): array
    {
        $out = [];
        foreach (DB::select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $t) {
            if (! in_array($t->name, ['flow_runs', 'flow_completions'], true)) {
                $out[$t->name] = DB::table($t->name)->count();
            }
        }

        return $out;
    }

    private function next(string $flow, string $q, string $from, ?string $at)
    {
        $r = $this->postJson('/api/flows/'.$flow.'/next'.$q, ['from' => $from])->assertOk();
        if ($at !== null) {
            $r->assertJsonPath('at', $at);
        }

        return $r;
    }

    private function answer(string $flow, string $q, string $step, array $answer): void
    {
        $this->putJson('/api/flows/'.$flow.'/answer'.$q, ['step' => $step, 'answer' => $answer])->assertOk();
    }

    /** Answers the check with its right answers, finishes, and reads the completion. */
    private function finishPractice(string $flow, string $from, array $values): void
    {
        $q = '?mode=practice';
        $this->next($flow, $q, $from, 'check');
        $this->putJson('/api/flows/'.$flow.'/answer'.$q, ['step' => 'check', 'answer' => ['values' => $values]])
            ->assertOk()->assertJsonPath('answers.check.passed', true);
        $this->next($flow, $q, 'check', null)->assertJsonPath('finished', true);
        $this->postJson('/api/flows/'.$flow.'/finish'.$q)->assertOk()->assertJsonPath('completion.passed', true)->assertJsonPath('completion.flow', $flow);
    }

    public function test_add_person_practice_makes_an_invite_and_leaves_nothing_then_real_mode_makes_the_invite_link(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'add-person';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'box');
        $this->assertStringContainsString('Anyone who reaches this box', (string) $this->getJson('/api/flows/'.$f.'/steps/box'.$q)->assertOk()->json('words'));
        $this->next($f, $q, 'box', 'sees');
        $this->next($f, $q, 'sees', 'private');
        $this->next($f, $q, 'private', 'who');
        $this->answer($f, $q, 'who', ['name' => 'Sample Friend', 'email' => 'sample.friend@example.com']);
        $this->next($f, $q, 'who', 'invite');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/invite'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true);
        $this->assertSame($before, $this->rows(), 'the practice invite leaves nothing: no link, no invite');
        $this->next($f, $q, 'invite', 'handover');
        $read = $this->getJson('/api/flows/'.$f.'/steps/handover'.$q)->assertOk()->json();
        $this->assertTrue($read['done'], 'the practice invite is replayed for the hand-over read');
        $this->assertSame('/node/people', $read['page'], 'practice is the owner job: the People page adds a person');
        $this->assertStringContainsString('Sample Friend', $read['words']);
        $this->assertStringNotContainsString('/i/', json_encode($read), 'the hand-over never gives the link');
        $this->assertSame($before, $this->rows());
        $this->finishPractice($f, 'handover', ['password' => 'them', 'notes' => 'no', 'send' => 'me']);
        $this->assertSame(0, DB::table('relationship_invites')->count());
        $this->assertSame(0, DB::table('invites')->count());

        // Real mode: the same call as the Relationships page makes the one-time link.
        $this->next($f, '', 'what', 'box');
        $this->next($f, '', 'box', 'sees');
        $this->next($f, '', 'sees', 'private');
        $this->next($f, '', 'private', 'who');
        $this->answer($f, '', 'who', ['name' => 'Bo', 'email' => 'Bo@Example.test']);
        $this->next($f, '', 'who', 'invite');
        $this->postJson('/api/flows/'.$f.'/acts/invite')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame(['Bo', 'bo@example.test', 'pending'], array_values((array) DB::table('relationship_invites')->first(['name', 'email', 'status'])));
        $this->assertSame(1, DB::table('invites')->count());
        $this->next($f, '', 'invite', 'handover');
        $this->getJson('/api/flows/'.$f.'/steps/handover')->assertOk()->assertJsonPath('done', true);
        // The page shows the link to the person who made it.
        $this->getJson('/settings/relationships/data')->assertOk()->assertJsonPath('links.0.name', 'Bo');
    }

    public function test_back_up_box_practice_starts_a_backup_and_a_check_and_keeps_nothing_then_the_owner_starts_them_and_another_person_is_refused(): void
    {
        Queue::fake();
        $owner = $this->person('Ann', true);
        $this->actingAs($owner);
        $f = 'back-up-box';
        $q = '?mode=practice';
        $this->next($f, $q, 'holds', 'left-out');
        $this->next($f, $q, 'left-out', 'where');
        $where = $this->getJson('/api/flows/'.$f.'/steps/where'.$q)->assertOk()->json();
        $this->assertTrue($where['may_act']);
        $this->assertStringContainsString('This is practice. Nothing starts.', $where['words']);
        $this->next($f, $q, 'where', 'second');
        $this->answer($f, $q, 'second', ['value' => 'later']);
        $this->next($f, $q, 'second', 'often');
        $before = $this->rows();
        $this->answer($f, $q, 'often', ['value' => 'weekly']);
        $this->next($f, $q, 'often', 'plan');
        $this->postJson('/api/flows/'.$f.'/acts/plan'.$q)->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->next($f, $q, 'plan', 'make');
        $this->postJson('/api/flows/'.$f.'/acts/make'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.practice', true);
        $this->next($f, $q, 'make', 'made');
        $this->next($f, $q, 'made', 'verify');
        $this->postJson('/api/flows/'.$f.'/acts/verify'.$q)->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame($before, $this->rows(), 'practice keeps nothing');
        Queue::assertNothingPushed();
        $this->next($f, $q, 'verify', 'result');
        $this->next($f, $q, 'result', 'restore');
        $this->finishPractice($f, 'restore', ['keys' => 'page', 'map' => 'no', 'restore' => 'new']);

        // Real mode: the owner starts a backup and a check, through the calls of the admin action and the Backups page.
        $this->next($f, '', 'holds', 'left-out');
        $this->next($f, '', 'left-out', 'where');
        $this->next($f, '', 'where', 'second');
        $this->answer($f, '', 'second', ['value' => 'later']);
        $this->next($f, '', 'second', 'often');
        $this->answer($f, '', 'often', ['value' => 'daily']);
        $this->next($f, '', 'often', 'plan');
        $this->postJson('/api/flows/'.$f.'/acts/plan')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame(['daily', true], [app(\App\Services\Backup\BackupPlans::class)->get('database')['every'], app(\App\Services\Backup\BackupPlans::class)->get('database')['enabled']]);
        $this->next($f, '', 'plan', 'make');
        $this->postJson('/api/flows/'.$f.'/acts/make')->assertOk()->assertJsonPath('act.status', 'accepted');
        Queue::assertPushed(QueuedCommand::class);
        $this->next($f, '', 'make', 'made');
        $this->next($f, '', 'made', 'verify');
        $this->postJson('/api/flows/'.$f.'/acts/verify')->assertOk()->assertJsonPath('act.status', 'accepted');
        Queue::assertPushed(CheckNewestBackupsJob::class);

        // A person who is not the owner: the card says why, the act is refused with the reason, the page refuses too.
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = collect($this->getJson('/api/flows?surface=node.backups')->assertOk()->json('flows'))->firstWhere('id', $f);
        $this->assertFalse($card['may_act']);
        $this->assertSame('owner', $card['why']);
        $this->next($f, '', 'holds', 'left-out');
        $this->next($f, '', 'left-out', 'where');
        $this->next($f, '', 'where', 'second');
        $this->answer($f, '', 'second', ['value' => 'later']);
        $this->next($f, '', 'second', 'often');
        $this->answer($f, '', 'often', ['value' => 'monthly']);
        $this->next($f, '', 'often', 'plan');
        $this->postJson('/api/flows/'.$f.'/acts/plan')->assertOk()->assertJsonPath('act.status', 'refused')->assertJsonPath('act.reason', BackupRequests::NOT_OWNER_PLAN);
        $this->next($f, '', 'plan', 'make');
        $this->postJson('/api/flows/'.$f.'/acts/make')->assertOk()->assertJsonPath('act.status', 'refused')->assertJsonPath('act.reason', BackupRequests::NOT_OWNER_MAKE);
        $this->next($f, '', 'make', 'not-made');
        $this->postJson('/node/backups/check')->assertStatus(403);
    }

    public function test_join_mesh_practice_confirms_a_sample_request_and_keeps_nothing_then_the_owner_confirms_a_real_request_and_another_person_is_refused(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $owner = $this->person('Ann', true);
        $this->actingAs($owner);
        $f = 'join-mesh';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'shared');
        $this->next($f, $q, 'shared', 'state');
        $this->next($f, $q, 'state', 'allow');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/allow'.$q)->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->next($f, $q, 'allow', 'side');
        $this->answer($f, $q, 'side', ['value' => 'answer']);
        $this->next($f, $q, 'side', 'digits');
        $digits = $this->getJson('/api/flows/'.$f.'/steps/digits'.$q)->assertOk()->json();
        $this->assertSame('Sample box', $digits['box']);
        $this->assertMatchesRegularExpression('/^\d{4}( \d{4}){5}$/', $digits['digits']);
        $this->answer($f, $q, 'digits', ['id' => $digits['id']]);
        $this->next($f, $q, 'digits', 'match');
        $this->answer($f, $q, 'match', ['value' => 'same']);
        $this->next($f, $q, 'match', 'confirm');
        $this->postJson('/api/flows/'.$f.'/acts/confirm'.$q)->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame($before, $this->rows(), 'practice keeps nothing: no key, no request, no known box');
        $this->assertNull(DB::table('instance_settings')->value('public_key'));
        $this->next($f, $q, 'confirm', 'after');
        $this->next($f, $q, 'after', 'end');
        $this->finishPractice($f, 'end', ['numbers' => 'call', 'both' => 'both', 'private' => 'no']);

        // Real mode: links go on, a request from another box waits, and the owner confirms it with NodeConnect.
        $this->next($f, '', 'what', 'shared');
        $this->next($f, '', 'shared', 'state');
        $this->next($f, '', 'state', 'allow');
        $this->postJson('/api/flows/'.$f.'/acts/allow')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertTrue((bool) DB::table('instance_settings')->value('federation_enabled'));
        $theirs = sodium_bin2base64(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()), SODIUM_BASE64_VARIANT_ORIGINAL);
        $id = (string) Str::uuid();
        DB::table('node_connections')->insert(['id' => $id, 'wire_id' => (string) Str::uuid(), 'direction' => 'incoming', 'peer_server_id' => (string) Str::uuid(),
            'peer_name' => 'Oak box', 'peer_url' => 'https://oak.example.test', 'peer_public_key' => $theirs,
            'fingerprint' => NodeConnect::fingerprint(app(InstanceIdentityService::class)->publicKey(), $theirs), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->next($f, '', 'allow', 'side');
        $this->answer($f, '', 'side', ['value' => 'answer']);
        $this->next($f, '', 'side', 'digits');
        $this->getJson('/api/flows/'.$f.'/steps/digits')->assertOk()->assertJsonPath('id', $id)->assertJsonPath('box', 'Oak box');
        $this->answer($f, '', 'digits', ['id' => $id]);
        $this->next($f, '', 'digits', 'match');
        $this->answer($f, '', 'match', ['value' => 'same']);
        $this->next($f, '', 'match', 'confirm');
        $this->postJson('/api/flows/'.$f.'/acts/confirm')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertNotNull(DB::table('node_connections')->where('id', $id)->value('confirmed_here_at'));

        // A person who is not the owner is refused with the words of NodeConnect.
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $card = collect($this->getJson('/api/flows?surface=node.sharing')->assertOk()->json('flows'))->firstWhere('id', $f);
        $this->assertSame([false, 'owner'], [$card['may_act'], $card['why']]);
        $this->next($f, '', 'what', 'shared');
        $this->next($f, '', 'shared', 'state');
        $this->next($f, '', 'state', 'allow');
        $this->postJson('/api/flows/'.$f.'/acts/allow')->assertOk()->assertJsonPath('act.status', 'refused')
            ->assertJsonPath('act.reason', 'Only the owner of this box can do this.');
        $this->next($f, '', 'allow', 'after');
    }

    public function test_connect_account_practice_hands_over_and_tests_and_keeps_nothing_then_real_mode_checks_through_the_shared_service(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'connect-account';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'reads');
        $this->next($f, $q, 'reads', 'which');
        $this->answer($f, $q, 'which', ['value' => 'google']);
        $this->next($f, $q, 'which', 'handover');
        $read = $this->getJson('/api/flows/'.$f.'/steps/handover'.$q)->assertOk()->json();
        $this->assertSame(['/connections/services/google/setup', false], [$read['page'], $read['done']]);
        $this->next($f, $q, 'handover', 'test');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/test'.$q)->assertOk()->assertJsonPath('act.status', 'refused');
        $this->assertSame($before, $this->rows());
        $this->next($f, $q, 'test', 'not-yet');
        $this->next($f, $q, 'not-yet', 'stop');
        $this->finishPractice($f, 'stop', ['password' => 'provider', 'sends' => 'no', 'stop' => 'page']);

        // Real mode: a saved Microsoft connection with no sign-in yet. The check is ConnectionCheck, the call of the Test button.
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'provider' => 'microsoft', 'config' => json_encode(['client_id' => 'sample-client']),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->next($f, '', 'what', 'reads');
        $this->next($f, '', 'reads', 'which');
        $this->answer($f, '', 'which', ['value' => 'microsoft']);
        $this->next($f, '', 'which', 'handover');
        $this->getJson('/api/flows/'.$f.'/steps/handover')->assertOk()->assertJsonPath('done', true);
        $this->next($f, '', 'handover', 'test');
        $this->postJson('/api/flows/'.$f.'/acts/test')->assertOk()->assertJsonPath('act.status', 'refused');
        $row = DB::table('user_integrations')->where('user_id', $ann->id)->first();
        $this->assertSame('failed', $row->last_status);
        $this->assertNotNull($row->last_checked_at);
        $this->assertStringNotContainsString('client', (string) json_encode($this->getJson('/api/flows/'.$f.'/steps/handover')->json()), 'the read shows no setting of the connection');
    }

    public function test_voice_setup_practice_saves_nothing_then_real_mode_saves_the_answers_and_the_voice(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'voice-setup';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'how');
        $this->answer($f, $q, 'how', ['value' => 'quiet']);
        $this->next($f, $q, 'how', 'length');
        $this->answer($f, $q, 'length', ['value' => 'full']);
        $this->next($f, $q, 'length', 'voice');
        $voices = $this->getJson('/api/flows/'.$f.'/steps/voice'.$q)->assertOk()->json('items');
        $this->assertSame('en_US-ljspeech-high', $voices[0]['id']);
        $this->answer($f, $q, 'voice', ['voice' => 'en_GB-northern_english_male-medium']);
        $this->next($f, $q, 'voice', 'save');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/save'.$q)->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame($before, $this->rows());
        $this->assertSame(0, DB::table('node_choices')->count());
        $this->next($f, $q, 'save', 'sound');
        $this->answer($f, $q, 'sound', ['speaker' => 'heard', 'mic' => 'heard']);
        $this->next($f, $q, 'sound', 'wake');
        $this->assertStringContainsString('hey jarvis', (string) $this->getJson('/api/flows/'.$f.'/steps/wake'.$q)->json('words'));
        $this->next($f, $q, 'wake', 'off');
        $this->finishPractice($f, 'off', ['wake' => 'word', 'quiet' => 'words', 'off' => 'page']);

        // Real mode: the two choices the Voice page reads (VoiceChoice), and the person's own voice (SpeechStyle).
        $this->next($f, '', 'what', 'how');
        $this->answer($f, '', 'how', ['value' => 'quiet']);
        $this->next($f, '', 'how', 'length');
        $this->answer($f, '', 'length', ['value' => 'full']);
        $this->next($f, '', 'length', 'voice');
        $this->answer($f, '', 'voice', ['voice' => 'en_GB-northern_english_male-medium']);
        $this->next($f, '', 'voice', 'save');
        $this->postJson('/api/flows/'.$f.'/acts/save')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame(['short' => false, 'read_aloud' => false], app(VoiceChoice::class)->get((string) $ann->id));
        $this->assertSame('en_GB-northern_english_male-medium', json_decode((string) DB::table('node_choices')->where('user_id', $ann->id)->where('key', 'voice')->value('value'), true)['speech_voice']);
    }

    /** Operator ruling 2026-12-19 (rubric end-box-link): the owner ends a link with another box at any time. */
    public function test_leave_mesh_practice_ends_a_sample_link_and_keeps_nothing_then_the_owner_ends_a_real_link_and_another_person_is_refused(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $owner = $this->person('Ann', true);
        $this->actingAs($owner);
        $f = 'leave-mesh';
        $q = '?mode=practice';
        $this->next($f, $q, 'what', 'lose');
        $this->next($f, $q, 'lose', 'back');
        $this->next($f, $q, 'back', 'state');
        $this->getJson('/api/flows/'.$f.'/steps/state'.$q)->assertOk()->assertJsonPath('may_act', true)
            ->assertJsonPath('words', 'This box is linked with Sample box.');
        $this->next($f, $q, 'state', 'box');
        $this->answer($f, $q, 'box', ['box' => 'sample box']);
        $this->next($f, $q, 'box', 'end');
        $before = $this->rows();
        $this->postJson('/api/flows/'.$f.'/acts/end'.$q)->assertOk()->assertJsonPath('act.status', 'accepted')
            ->assertJsonPath('act.words', 'The link with Sample box has ended. Sharing over it stopped. This box keeps its own data.');
        $this->assertSame($before, $this->rows(), 'practice keeps nothing: no link, no record of an end');
        $this->assertSame(0, DB::table('peer_links')->count());
        $this->next($f, $q, 'end', 'after');
        $this->finishPractice($f, 'after', ['who' => 'nobody', 'data' => 'keeps', 'place' => 'back']);

        // Real mode: this box has one link with Oak box. A name with no link is refused. The owner ends the link.
        $link = (string) Str::uuid();
        $wire = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => $link, 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming',
            'kind' => 'community', 'target_label' => 'This box', 'requester_name' => 'Oak box', 'peer_server_id' => (string) Str::uuid(),
            'peer_name' => 'Oak box', 'scopes' => json_encode(['members']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->next($f, '', 'what', 'lose');
        $this->next($f, '', 'lose', 'back');
        $this->next($f, '', 'back', 'state');
        $this->getJson('/api/flows/'.$f.'/steps/state')->assertOk()->assertJsonPath('words', 'This box is linked with Oak box.');
        $this->next($f, '', 'state', 'box');
        $this->answer($f, '', 'box', ['box' => 'Elm box']);
        $this->next($f, '', 'box', 'end');
        $this->postJson('/api/flows/'.$f.'/acts/end')->assertOk()->assertJsonPath('act.status', 'refused');
        $this->assertSame('active', DB::table('peer_links')->where('id', $link)->value('status'));
        $this->answer($f, '', 'box', ['box' => 'Oak box']);
        $this->postJson('/api/flows/'.$f.'/acts/end')->assertOk()->assertJsonPath('act.status', 'accepted')->assertJsonPath('act.ended', true);
        $ended = DB::table('peer_links')->where('id', $link)->first();
        $this->assertSame(['ended', 'target', (string) $owner->id, 'end'], [$ended->status, $ended->ended_side, $ended->ended_by_user_id, $ended->owed],
            'The link stopped here in this step. The other box is told again until it has the message.');
        $this->assertSame(['ended'], DB::table('join_link_events')->where('wire_id', $wire)->pluck('event')->all());
        $this->getJson('/api/flows/'.$f.'/steps/after')->assertOk()->assertJsonPath('words', 'This box has no link with another box now.');

        // A person who is not the owner is refused, and the link stays.
        DB::table('peer_links')->where('id', $link)->update(['status' => 'active', 'owed' => null]);
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $this->next($f, '', 'what', 'lose');
        $this->next($f, '', 'lose', 'back');
        $this->next($f, '', 'back', 'state');
        $this->getJson('/api/flows/'.$f.'/steps/state')->assertOk()->assertJsonPath('may_act', false);
        $this->next($f, '', 'state', 'box');
        $this->answer($f, '', 'box', ['box' => 'Oak box']);
        $this->next($f, '', 'box', 'end');
        $this->postJson('/api/flows/'.$f.'/acts/end')->assertOk()->assertJsonPath('act.status', 'refused')
            ->assertJsonPath('act.reason', 'Only the owner of this box ends its links with other boxes.');
        $this->assertSame('active', DB::table('peer_links')->where('id', $link)->value('status'));
    }

    public function test_the_proof_walks_of_the_five_scenarios_run_and_leave_nothing(): void
    {
        $ann = $this->person('Ann');
        $prover = app(PracticeProver::class);
        $before = $this->rows();
        $lines = [];
        foreach (self::WALKS as $id) {
            array_push($lines, ...$prover->flow(app(FlowRegistry::class)->get($id), $ann));
        }
        $failed = array_values(array_filter($lines, fn ($l) => ! $l['ok']));
        $this->assertSame([], $failed, json_encode($failed, JSON_PRETTY_PRINT));
        $this->assertSame($before, $this->rows(), 'A proof walk leaves no row.');
        $this->assertSame(0, DB::table('flow_runs')->count());
    }

    /**
     * The five guides walked BY VOICE with the same proof walks (Concerns\SpokenWalk). A hand-over to
     * a page needs a screen: the walk stops there, and the runner opens the flow on the person's screen.
     */
    public function test_the_box_guides_are_walked_by_voice_to_their_end_or_to_a_screen(): void
    {
        $ann = $this->person('Ann');
        $before = $this->rows();
        $walked = $this->walkFlowsByVoice($ann, self::WALKS);
        fwrite(STDERR, "\n".$this->voiceTable($walked)."\n");
        $this->assertSame($before, $this->rows(), 'a practice by voice leaves no row beside its run and its completion');
        $ends = [];
        foreach ($walked as $id => $walks) {
            $ends[$id] = array_map(fn ($w) => $w['end'] === 'finished' ? 'finishes' : 'stops at '.$w['at'], $walks);
        }
        $this->assertSame([
            'add-person' => ['stops at handover', 'finishes'],
            'back-up-box' => ['finishes', 'stops at target'],
            'connect-account' => ['stops at handover', 'stops at handover'],
            'join-mesh' => ['finishes', 'finishes', 'finishes'],
            'leave-mesh' => ['finishes', 'finishes'],
            'map-data' => ['finishes', 'finishes'],
            'mesh-status' => ['finishes', 'finishes'],
            'voice-setup' => ['finishes', 'finishes'],
        ], $ends);
    }

    /**
     * Lane P1: the People page adds a person. The owner's page calls RelationshipBook::invite, the
     * call of the add-person guide; the guide's hand-over reads the row the page made and points to
     * the People page. A person who is not the owner is refused with the reason.
     */
    public function test_the_people_page_adds_a_person_with_the_call_of_the_guide_and_refuses_a_person_who_is_not_the_owner(): void
    {
        $owner = $this->person('Ann', true);
        $this->actingAs($owner);
        $made = $this->postJson('/node/people/invite', ['name' => 'Bo', 'email' => 'Bo@Example.test'])->assertOk()->json('invites');
        $this->assertCount(1, $made);
        $this->assertSame(['Bo', 'bo@example.test'], [$made[0]['name'], $made[0]['email']]);
        $this->assertStringContainsString('/i/', $made[0]['url'], 'the owner copies the link from the page');
        $this->assertSame(['Bo', 'bo@example.test', 'pending'], array_values((array) DB::table('relationship_invites')->first(['name', 'email', 'status'])));
        $this->assertSame(1, DB::table('invites')->count());
        // The same service refuses a second link for the same email, in its own words.
        $this->postJson('/node/people/invite', ['name' => 'Bo', 'email' => 'bo@example.test'])->assertStatus(422)
            ->assertJsonPath('message', 'That person already has an invite link from you. Cancel it to make a new one.');
        $this->postJson('/node/people/invite', ['name' => 'Bo', 'email' => ''])->assertStatus(422)->assertJsonPath('message', 'Enter a working email address.');

        // The guide writes through the same call: its link shows on the People page beside the page's own.
        $f = 'add-person';
        $this->next($f, '', 'what', 'box');
        $this->next($f, '', 'box', 'sees');
        $this->next($f, '', 'sees', 'private');
        $this->next($f, '', 'private', 'who');
        $this->answer($f, '', 'who', ['name' => 'Cy', 'email' => 'cy@example.test']);
        $this->next($f, '', 'who', 'invite');
        $this->postJson('/api/flows/'.$f.'/acts/invite')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->next($f, '', 'invite', 'handover');
        $read = $this->getJson('/api/flows/'.$f.'/steps/handover')->assertOk()->json();
        $this->assertSame('/node/people', $read['page'], 'the owner is handed over to the People page');
        $this->assertTrue($read['done']);
        $this->assertStringContainsString('the People page', $read['words']);
        $this->assertSame(2, DB::table('relationship_invites')->count());

        // A person who is not the owner: refused with the reason, nothing written.
        $dana = $this->person('Dana');
        $this->actingAs($dana);
        $this->postJson('/node/people/invite', ['name' => 'Di', 'email' => 'di@example.test'])->assertForbidden()
            ->assertJsonPath('message', \App\Http\Controllers\Node\PeopleController::NOT_OWNER);
        $this->deleteJson('/node/people/invites/'.$made[0]['id'])->assertForbidden();
        $this->assertSame(2, DB::table('relationship_invites')->count());

        // The owner cancels the open link. It stops working at once.
        $this->actingAs($owner);
        $left = $this->deleteJson('/node/people/invites/'.$made[0]['id'])->assertOk()->json('invites');
        $this->assertSame(['Cy'], array_column($left, 'name'), 'the link the guide made shows on the page');
        $this->assertSame('cancelled', DB::table('relationship_invites')->where('email', 'bo@example.test')->value('status'));
        $this->deleteJson('/node/people/invites/'.$made[0]['id'])->assertStatus(422)->assertJsonPath('message', 'That invite link is not open.');
    }

    /**
     * Lane P1: Back up now on the Backups page. The page, the guide and the admin action call
     * BackupRequests::make, which writes the request row the page shows: waiting, running, then done
     * with its size or failed with the reason. A person who is not the owner sees the state, no
     * reason text, and is refused with the reason.
     */
    public function test_the_backups_page_backs_up_now_with_the_call_of_the_guide_and_shows_the_state(): void
    {
        Queue::fake();
        $owner = $this->person('Ann', true);
        $this->actingAs($owner);
        $this->getJson('/node/backups/data')->assertOk()->assertJsonPath('make.last', null)->assertJsonPath('make.last_good', null);
        $this->postJson('/node/backups/make')->assertOk()->assertJsonPath('make.last.status', 'waiting');
        Queue::assertPushed(QueuedCommand::class);
        $id = (string) DB::table('backup_events')->where('action', 'make')->value('id');
        $this->assertNotSame('', $id);

        // The command marks the same row: running, then done with its size.
        $requests = app(BackupRequests::class);
        $this->assertSame($id, $requests->running($id));
        $this->getJson('/node/backups/data')->assertOk()->assertJsonPath('make.last.status', 'running');
        $requests->finished($id, '20261219T100000Z', 4096, []);
        $this->getJson('/node/backups/data')->assertOk()->assertJsonPath('make.last.status', 'done')
            ->assertJsonPath('make.last_good.backup', '20261219T100000Z')->assertJsonPath('make.last_good.bytes', 4096);

        // The guide writes through the same call: a second request row.
        $f = 'back-up-box';
        $this->next($f, '', 'holds', 'left-out');
        $this->next($f, '', 'left-out', 'where');
        $this->next($f, '', 'where', 'second');
        $this->answer($f, '', 'second', ['value' => 'later']);
        $this->next($f, '', 'second', 'often');
        $this->answer($f, '', 'often', ['value' => 'keep']);
        $this->next($f, '', 'often', 'make');
        $this->postJson('/api/flows/'.$f.'/acts/make')->assertOk()->assertJsonPath('act.status', 'accepted');
        $this->assertSame(2, DB::table('backup_events')->where('action', 'make')->count());

        // A failure: the owner reads the reason; the last good backup stays.
        $second = (string) DB::table('backup_events')->where('action', 'make')->where('status', 'waiting')->value('id');
        $requests->finished($requests->running($second), '20261219T110000Z', 0, ['The file people.csv does not match its hash.']);
        $this->getJson('/node/backups/data')->assertOk()->assertJsonPath('make.last.status', 'failed')
            ->assertJsonPath('make.last.detail', 'The file people.csv does not match its hash.')->assertJsonPath('make.last_good.backup', '20261219T100000Z');

        // A person who is not the owner: the state, no reason text, and a refusal with the reason.
        $this->actingAs($this->person('Dana'));
        $this->getJson('/node/backups/data')->assertOk()->assertJsonPath('can_manage', false)
            ->assertJsonPath('make.last.status', 'failed')->assertJsonPath('make.last.detail', null);
        $this->postJson('/node/backups/make')->assertForbidden()->assertJsonPath('message', BackupRequests::NOT_OWNER_MAKE);
        $this->postJson('/node/backups/check')->assertForbidden()->assertJsonPath('message', BackupRequests::NOT_OWNER_CHECK);
        $this->assertSame(2, DB::table('backup_events')->where('action', 'make')->count());
    }
}
