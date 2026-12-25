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
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenWords;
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
 * Rows W-1106, W-1107, W-0750, W-1046, W-1104, W-1105, W-0543, W-0606: the guides whose one missing part is
 * a key or a sign-in of the person. Each is walked by the proof walks of its scenario and by voice, and
 * practice keeps nothing and calls no service. The real reads and the real test of each guide are in
 * the test of its feature: OrgDiscordRolesTest, SiteSearchServicesTest, PaymentRefundsAndStopsTest,
 * RoomBroadcastTest and OAuthAccountConnectionTest.
 *
 * Runs on the sqlite fixture connection. No request leaves the test.
 */
class FlowKeysTest extends TestCase
{
    use \Tests\Feature\Flows\Concerns\PracticeTables;

    use RefusalWords, SpokenWalk;

    /** The flows this test walks end to end. FlowPracticeProofTest walks every other flow file. */
    public const WALKS = ['bring-posts', 'discord-roles', 'discord-rooms', 'first-broadcast', 'move-site', 'open-accounts', 'open-profile', 'phone-assistant', 'promote-post', 'second-account', 'site-search', 'take-payments', 'toolkit-printing'];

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
        // The page of each step is on a screen, so a spoken walk stops at the first one and says so.
        $this->assertSame([
            'bring-posts' => ['stops at ask'],
            'discord-roles' => ['stops at bot'],
            'discord-rooms' => ['stops at bot'],
            'first-broadcast' => ['stops at key', 'stops at key'],
            'move-site' => ['stops at file', 'stops at arrive'],
            // W-1114: the open profile is switched on by voice from the first step to the last.
            'open-accounts' => ['stops at costs'],
            'open-profile' => ['finishes', 'finishes'],
            // W-0622: no step of this guide needs a screen, so both walks finish by voice.
            'phone-assistant' => ['finishes', 'finishes'],
            'promote-post' => ['stops at account'],
            'second-account' => ['stops at second', 'stops at second'],
            'site-search' => ['stops at mark'],
            'take-payments' => ['stops at provider', 'stops at provider', 'stops at provider', 'stops at provider'],
            'toolkit-printing' => ['stops at account'],
        ], $ends);
    }

    public function test_every_guide_opens_by_its_phrase_and_has_its_place_on_a_page(): void
    {
        $flows = app(SpokenFlows::class)->spokenFlows();
        foreach (['bring my posts home' => 'bring-posts', 'promote a post' => 'promote-post', 'open my profile' => 'open-profile', 'move in from Discord' => 'discord-rooms', 'link levels to Discord roles' => 'discord-roles', 'set up the search figures' => 'site-search', 'take payments' => 'take-payments', 'set up donations' => 'take-payments', 'set up the phone assistant' => 'phone-assistant',
            'broadcast my room' => 'first-broadcast', 'add a second account' => 'second-account', 'set up toolkit printing' => 'toolkit-printing', 'move my site' => 'move-site', 'bring in a moved site' => 'move-site', 'show our accounts to everybody' => 'open-accounts'] as $phrase => $id) {
            $this->assertSame(['one', [$id]], SpokenIntents::resolve($phrase, $flows, app(SpokenWords::class)), $phrase);
        }
        $this->actingAs($this->person('Ann'));
        foreach (['me.post-archive' => 'bring-posts', 'me.ads' => 'promote-post', 'me.open-profile' => 'open-profile', 'organization.discord' => 'discord-rooms', 'organization.groups-rooms' => 'discord-rooms', 'organizations.discord-roles' => 'discord-roles', 'sites.search' => 'site-search', 'connections.payments' => 'take-payments', 'outside.phone' => 'phone-assistant', 'broadcasts.send' => 'first-broadcast', 'connections.services' => 'second-account', 'sites.toolkits' => 'toolkit-printing', 'sites.move' => 'move-site', 'settings.sites' => 'move-site', 'organizations.open-accounts' => 'open-accounts'] as $surface => $id) {
            $this->assertContains($id, array_column($this->getJson('/api/flows?surface='.$surface)->assertOk()->json('flows') ?? [], 'id'), $surface);
        }
    }
}
