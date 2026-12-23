<?php

namespace Tests\Feature\Flows;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Flows\Concerns\RefusalWords;
use Tests\Feature\Flows\Concerns\SpokenWalk;
use Tests\TestCase;

/**
 * Operator order 2026-12-23 (rows W-0498, W-0673, W-0527): the guides own-domain, reach-box and set-up-bundle.
 * Each is walked by the proof walks of its scenario and by voice, and practice keeps nothing. Then each
 * runs for real once through the services of its page: DomainAssets, PublicAccess, DirectPath, Bundles.
 * The tunnel token is in no run, no answer and no refusal. The help documents answer for each service.
 *
 * Runs on the sqlite fixture connection. No request leaves the test.
 */
class FlowSetupTest extends TestCase
{
    use \Tests\Feature\Flows\Concerns\PracticeTables;

    use RefusalWords, SpokenWalk;

    /** The flows this test walks end to end. FlowPracticeProofTest walks every other flow file. */
    public const WALKS = ['own-domain', 'reach-box', 'set-up-bundle'];

    private const MIGRATIONS = [
        '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
        '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
        '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
        '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table',
        '2026_12_17_140000_create_node_public_access', '2026_12_17_160000_create_node_measure_samples', '2026_12_18_100000_create_item_audiences', '2026_12_18_150000_create_addresses_and_credential_assets',
        '2026_12_18_170000_create_node_zone_and_relays', '2026_12_25_110000_create_node_bundle_requests', '2026_12_27_100000_create_relationship_roles', '2027_01_24_170000_node_bundle_requests_lease',
    ];

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['org_memberships', 'organizations', 'users', 'invites', 'instance_settings', 'federation_peers', 'node_zone', 'node_relays'] as $table) {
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
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->string('tree_name', 255)->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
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
        $this->dir = sys_get_temp_dir().'/flow-setup-test-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir.'/tls');
        config(['cga.broker.tls_path' => $this->dir.'/tls', 'cga.broker.credentials_path' => $this->dir.'/credentials.json', 'cga.own_domains.acme' => null]);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->assertRefusalsInPlainWords(); // lane Q2: the standing check of the words of a refusal
        FlowRuns::forget();
        File::deleteDirectory($this->dir);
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


    private function act(string $f, string $step, string $q = '', array $sealed = [])
    {
        return $this->postJson('/api/flows/'.$f.'/acts/'.$step.$q, $sealed === [] ? [] : ['sealed' => $sealed])->assertOk();
    }

    public function test_the_proof_walks_run_and_leave_nothing(): void
    {
        $ann = $this->person('Ann', true);
        $before = $this->rows();
        $lines = [];
        foreach (self::WALKS as $id) {
            array_push($lines, ...app(PracticeProver::class)->flow(app(FlowRegistry::class)->get($id), $ann));
        }
        $failed = array_values(array_filter($lines, fn ($l) => ! $l['ok']));
        $this->assertSame([], $failed, json_encode($failed, JSON_PRETTY_PRINT));
        $this->assertSame($before, $this->rows(), 'A proof walk leaves no row.');
        $this->assertSame(0, DB::table('flow_runs')->count());
    }

    public function test_the_guides_are_walked_by_voice_to_their_end_or_to_a_screen(): void
    {
        $ann = $this->person('Ann', true);
        $before = $this->rows();
        $walked = $this->walkFlowsByVoice($ann, self::WALKS);
        $this->assertSame($before, $this->rows());
        $ends = [];
        foreach ($walked as $id => $walks) {
            $ends[$id] = array_map(fn ($w) => $w['end'] === 'finished' ? 'finishes' : 'stops at '.$w['at'], $walks);
        }
        $this->assertSame([
            'own-domain' => ['stops at records', 'finishes'],
            'reach-box' => ['stops at make', 'stops at router', 'finishes'],
            // The spoken walk takes the first set of the list, Mail and calendar, both times. Its account needs a screen.
            'set-up-bundle' => ['stops at first', 'stops at first'],
        ], $ends);
    }

    public function test_a_real_domain_goes_on_the_list_shows_its_records_and_is_proved_by_the_lookup(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'own-domain';
        $this->next($f, '', 'what', 'owner');
        $owner = $this->getJson('/api/flows/'.$f.'/steps/owner')->assertOk()->json('items.0');
        $this->assertSame([(string) $ann->id, 'user', 'dm_owner_me'], [$owner['id'], $owner['keep']['type'], $owner['line']['key']]);
        $this->answer($f, '', 'owner', ['id' => $owner['id'], 'name' => $owner['name'], 'type' => 'user']);
        $this->next($f, '', 'owner', 'name');
        $this->answer($f, '', 'name', ['name' => 'Example.com']);
        $this->next($f, '', 'name', 'add');
        $this->act($f, 'add')->assertJsonPath('act.status', 'accepted');
        $this->assertSame(1, DB::table('credential_assets')->where('asset_type', 'domain')->count());
        $this->next($f, '', 'add', 'records');
        $r = $this->getJson('/api/flows/'.$f.'/steps/records')->assertOk()->assertJsonPath('domain', 'example.com')->assertJsonPath('records.0.about', 'proof')
            ->assertJsonPath('records.0.type', 'TXT')->assertJsonPath('lines.0.key', 'dm_web_none')->json('records.0');
        $this->assertStringEndsWith('.example.com', $r['host']);
        $this->assertSame(substr($r['host'], 0, -strlen('.example.com')), $r['short']);

        // The record is not there yet, then it is.
        $dns = new class implements \App\Services\Credentials\Domains\DnsTxtLookup
        {
            public array $values = [];

            public function txt(string $host): ?array
            {
                return $this->values;
            }
        };
        $this->app->instance(\App\Services\Credentials\Domains\DnsTxtLookup::class, $dns);
        $this->next($f, '', 'records', 'look');
        $this->act($f, 'look')->assertJsonPath('act.status', 'refused');
        $this->next($f, '', 'look', 'not-yet');
        $this->getJson('/api/flows/'.$f.'/steps/next')->assertJsonPath('lines.0.key', 'dm_next_wait');
        $this->postJson('/api/flows/'.$f.'/back', ['from' => 'not-yet']);
        $dns->values = [$r['value']];
        $this->act($f, 'look')->assertJsonPath('act.status', 'accepted');
        $this->getJson('/api/flows/'.$f.'/steps/next')->assertJsonPath('lines.1.key', 'dm_next_site')->assertJsonPath('lines.2.key', 'dm_next_mail');

        // A box with an address of its own asks for the web record too.
        DB::table('node_public_access')->insert(['id' => (string) Str::uuid(), 'method' => 'address', 'public_host' => '192.0.2.4', 'created_at' => now(), 'updated_at' => now()]);
        $site = collect($this->getJson('/api/flows/'.$f.'/steps/records')->json('records'))->firstWhere('about', 'site');
        $this->assertSame(['A', 'example.com', '192.0.2.4', '@'], [$site['type'], $site['host'], $site['value'], $site['short']]);
    }

    public function test_the_owner_makes_a_tunnel_the_token_stays_in_the_vault_and_another_person_is_refused(): void
    {
        $token = 'ey'.Str::random(150);
        $f = 'reach-box';
        $ann = $this->person('Ann', true);
        foreach ([[$ann, 'accepted'], [$this->person('Bo'), 'refused']] as [$who, $status]) {
            $this->actingAs($who);
            $this->next($f, '', 'what', 'state');
            $this->getJson('/api/flows/'.$f.'/steps/state')->assertOk()->assertJsonPath('may_act', $status === 'accepted');
            $this->next($f, '', 'state', 'way');
            $this->answer($f, '', 'way', ['value' => 'tunnel']);
            $this->next($f, '', 'way', 'host');
            $this->answer($f, '', 'host', ['host' => 'box.example.com']);
            $this->next($f, '', 'host', 'make');
            $this->next($f, '', 'make', 'token');
            $said = $this->act($f, 'token', '', ['token' => $token])->assertJsonPath('act.status', $status);
            $this->assertStringNotContainsString($token, $said->getContent());
            $this->assertStringNotContainsString($token, (string) json_encode(DB::table('flow_runs')->get()));
        }
        $row = DB::table('node_public_access')->get();
        $this->assertSame([1, 'tunnel', 'box.example.com'], [$row->count(), $row[0]->method, $row[0]->public_host]);
        $this->assertStringNotContainsString($token, (string) json_encode(DB::table('user_secrets')->get()), 'the vault holds it sealed');
        $ways = collect(app(\App\Services\Flows\Box\ReachGuide::class)->ways())->pluck('state', 'id')->all();
        $this->assertSame(['tunnel' => 'set', 'direct' => 'off', 'name' => 'off'], $ways);
        $this->actingAs($ann)->get('/node/reach')->assertOk()->assertInertia(fn ($p) => $p->component('Node/Reach')->has('ways', 3)->where('ways.0.state', 'set')->etc());
    }

    public function test_the_run_about_one_set_shows_that_set_and_its_service_with_the_way_back(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);
        $f = 'set-up-bundle';
        $q = '?subject='.rawurlencode('bundle:mail_calendar');
        $this->next($f, $q, 'what', 'pick');
        $items = $this->getJson('/api/flows/'.$f.'/steps/pick'.$q)->assertOk()->json('items');
        $this->assertSame(['mail_calendar'], array_column($items, 'id'));
        $this->answer($f, $q, 'pick', ['id' => 'mail_calendar', 'name' => $items[0]['name']] + $items[0]['keep']);
        $this->next($f, $q, 'pick', 'add');
        $this->act($f, 'add', $q)->assertJsonPath('act.status', 'accepted');
        $this->assertSame(1, DB::table('node_bundles')->count());
        $this->next($f, $q, 'add', 'first');
        $s = collect($this->getJson('/api/flows/'.$f.'/steps/first'.$q)->assertOk()->json('services'))->keyBy('id');
        $this->assertSame('/help/setup/google', $s['google']['help']);
        $this->assertNull($s['google']['video'], 'no video address is set');
        $this->assertStringStartsWith('https://', $s['google']['console']);
        $this->assertStringContainsString('back='.rawurlencode('/flows/set-up-bundle?subject=bundle:mail_calendar'), $s['google']['page']);
        // Without a subject every set is offered.
        $this->assertGreaterThan(5, count($this->getJson('/api/flows/'.$f.'/steps/pick')->json('items')));
    }

    public function test_the_help_documents_answer_for_each_service_and_for_no_other(): void
    {
        $this->get('/help/setup/google')->assertRedirect();
        $this->actingAs($this->person('Ann'));
        foreach (['google', 'microsoft', 'tunnel', 'cloudflare', 'texts', 'model', 'youtube_key'] as $id) {
            $this->get('/help/setup/'.$id)->assertOk()->assertInertia(fn ($p) => $p->component('Help/Setup')->where('service', $id)->where('help.video', null)->etc());
            $this->assertFileExists(base_path("docs/guides/setup/$id.md"));
        }
        $this->get('/help/setup/nothing')->assertNotFound();
    }
}
