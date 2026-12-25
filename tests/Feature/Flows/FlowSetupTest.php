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
    public const WALKS = ['own-domain', 'manage-domain', 'box-certificates', 'reach-box', 'set-up-bundle', 'own-mail', 'home-names', 'close-box', 'private-network', 'own-device', 'signing-program', 'chat-bridges', 'link-outside-chat'];

    private const MIGRATIONS = [
        '2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
        '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
        '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_12_230000_credential_types', '2026_12_13_120000_create_households',
        '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_16_120000_create_assistant_tool_switches', '2026_12_17_110000_create_node_bundles_table',
        '2026_12_17_140000_create_node_public_access', '2026_12_17_160000_create_node_measure_samples', '2026_12_18_100000_create_item_audiences', '2026_12_18_150000_create_addresses_and_credential_assets',
        '2026_12_18_170000_create_node_zone_and_relays', '2026_12_25_110000_create_node_bundle_requests', '2026_12_27_100000_create_relationship_roles', '2027_01_24_170000_node_bundle_requests_lease',
        '2027_02_03_100000_create_node_firewall', '2027_02_04_100000_create_private_network', '2027_02_05_100000_private_network_ways', '2027_02_06_100000_private_network_devices',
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
            $t->text('infra_overrides')->nullable();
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
            // Wave Q: every act of the two guides is done by voice. Only the DNS key needs a screen, because it is a secret.
            'manage-domain' => ['finishes', 'finishes', 'finishes', 'finishes', 'finishes'],
            'box-certificates' => ['finishes', 'finishes', 'finishes', 'stops at key-make', 'finishes', 'finishes', 'finishes'],
            // Row W-0539: with a stored DNS key the box makes the tunnel, so no screen is needed.
            'reach-box' => ['stops at make', 'stops at router', 'finishes', 'finishes'],
            // The spoken walk takes the first set of the list, Mail and calendar, both times. Its account needs a screen.
            'set-up-bundle' => ['stops at first', 'stops at first'],
            // Rows W-0501, W-0673: long values to copy need a screen. A box that carries the mail of another one has none.
            'own-mail' => ['stops at records', 'stops at records', 'stops at records', 'stops at records', 'finishes'],
            'home-names' => ['stops at entries'],
            // Row W-1112: the whole guide is done by voice.
            'close-box' => ['finishes'],
            // The two ports and the name of a meeting point are read on a screen.
            'private-network' => ['finishes', 'stops at ports', 'finishes'],
            // The code of a device is a secret, so it is on a screen only.
            'own-device' => ['stops at code', 'stops at code'],
            // Row W-1115: the address to copy into DocuSeal, or the two values of the tunnel, need a screen.
            'signing-program' => ['stops at open', 'stops at records'],
            // W-1118: the hash of the Telegram app needs a screen.
            'chat-bridges' => ['finishes', 'stops at app'],
            // W-1118: a phone reads a code from the screen, so the link needs a screen.
            'link-outside-chat' => ['stops at link'],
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

    /** A proved domain of the person, made through DomainAssets with a lookup that finds the record. */
    private function provedDomain(User $by, string $name): string
    {
        $assets = app(\App\Services\Credentials\DomainAssets::class);
        $this->assertNull($assets->add($by, 'user', (string) $by->id, $name));
        $row = collect($assets->list($by))->firstWhere('name', $name);
        $this->app->instance(\App\Services\Credentials\Domains\DnsTxtLookup::class, new class($row['record']['value']) implements \App\Services\Credentials\Domains\DnsTxtLookup
        {
            public function __construct(public string $value) {}

            public function txt(string $host): ?array
            {
                return [$this->value];
            }
        });
        $this->assertTrue($assets->verify($by, (string) $row['id'])['ok']);

        return (string) $row['id'];
    }

    private function trustedBox(string $name): string
    {
        $id = (string) Str::uuid();
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $id, 'name' => $name, 'url' => 'https://'.strtolower($name).'.example.test',
            'public_key' => base64_encode(random_bytes(32)), 'status' => 'trust_established', 'metadata' => json_encode(['reach' => ['name' => $name]]),
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Walks manage-domain to the act of one job and returns the act answer. */
    private function manage(string $job, ?string $domainId, ?string $box)
    {
        $f = 'manage-domain';
        $this->postJson('/api/flows/'.$f.'/restart')->assertOk();
        $this->next($f, '', 'what', 'job');
        $this->answer($f, '', 'job', ['value' => $job]);
        $this->next($f, '', 'job', 'domain');
        $items = collect($this->getJson('/api/flows/'.$f.'/steps/domain')->assertOk()->json('items'));
        if ($domainId === null || $items->firstWhere('id', $domainId) === null) {
            return $items;
        }
        $this->answer($f, '', 'domain', ['id' => $domainId, 'name' => $items->firstWhere('id', $domainId)['name']]);
        if ($job === 'remove') {
            $this->next($f, '', 'domain', 'warn');
            $this->next($f, '', 'warn', 'remove');

            return $this->act($f, 'remove');
        }
        $this->next($f, '', 'domain', 'box');
        $boxes = collect($this->getJson('/api/flows/'.$f.'/steps/box')->assertOk()->json('items'));
        if ($box === null || $boxes->firstWhere('id', $box) === null) {
            return $boxes;
        }
        $this->answer($f, '', 'box', ['id' => $box, 'name' => $boxes->firstWhere('id', $box)['name']]);
        $this->next($f, '', 'box', $job);

        return $this->act($f, $job);
    }

    public function test_a_holder_lets_a_trusted_box_host_a_domain_stops_it_sets_a_short_name_and_removes_the_domain_and_another_person_cannot(): void
    {
        $ann = $this->person('Ann');
        $bo = $this->person('Bo');
        $domain = $this->provedDomain($ann, 'example.com');
        $box = $this->trustedBox('Birch');
        $f = 'manage-domain';

        // Another person sees no domain to change, and each act with the id of the domain is refused in the words of the page.
        $this->actingAs($bo);
        $this->assertCount(0, $this->manage('host', $domain, $box));
        $guide = app(\App\Services\Flows\Box\DomainGuide::class);
        $holder = \App\Services\Flows\FlowHolder::person($bo);
        foreach (['domain.host' => ['domain_id' => $domain, 'box' => $box], 'domain.unhost' => ['domain_id' => $domain, 'box' => $box], 'domain.remove' => ['domain_id' => $domain]] as $service => $payload) {
            $this->assertSame(['refused', 'This domain is not yours.'], array_values(array_intersect_key($guide->run($service, $holder, $payload), ['status' => 1, 'reason' => 1])));
        }
        $this->assertSame('refused', $guide->run('domain.alias', $holder, ['owner_type' => 'user', 'owner_id' => (string) $ann->id, 'alias' => 'bo'])['status']);
        $this->assertSame(0, DB::table('credential_grants')->count());

        // The holder: the trusted box is offered, it gets the one use "host", and it is then offered for the stop.
        $this->actingAs($ann);
        $this->manage('host', $domain, $box)->assertJsonPath('act.status', 'accepted');
        $grant = DB::table('credential_grants')->where('credential_id', $domain)->first();
        $this->assertSame(['node', $box, '["host"]', null], [$grant->grantee_type, $grant->grantee_id, $grant->uses, $grant->revoked_at]);
        $this->getJson('/api/flows/'.$f.'/steps/after')->assertJsonPath('lines.0.key', 'md_after_boxes')->assertJsonPath('lines.0.args.n', 1);
        $this->assertCount(0, $this->manage('host', $domain, $box), 'a box that hosts the domain is not offered again');
        $this->manage('stop', $domain, $box)->assertJsonPath('act.status', 'accepted');
        $this->assertNotNull(DB::table('credential_grants')->where('id', $grant->id)->value('revoked_at'));
        $this->getJson('/api/flows/'.$f.'/steps/after')->assertJsonPath('lines.0.key', 'md_after_here');

        // The short name of the holder.
        $this->postJson('/api/flows/'.$f.'/restart')->assertOk();
        $this->next($f, '', 'what', 'job');
        $this->answer($f, '', 'job', ['value' => 'alias']);
        $this->next($f, '', 'job', 'owner');
        $owner = $this->getJson('/api/flows/'.$f.'/steps/owner')->assertOk()->json('items.0');
        $this->answer($f, '', 'owner', ['id' => $owner['id'], 'name' => $owner['name'], 'type' => 'user']);
        $this->next($f, '', 'owner', 'alias');
        $this->answer($f, '', 'alias', ['alias' => 'ann-home']);
        $this->next($f, '', 'alias', 'set-alias');
        $this->act($f, 'set-alias')->assertJsonPath('act.status', 'accepted');
        $this->assertSame('ann-home', DB::table('address_ids')->where('owner_type', 'user')->where('owner_id', (string) $ann->id)->value('alias'));

        // The domain goes off the box with its rows.
        $this->manage('remove', $domain, null)->assertJsonPath('act.status', 'accepted');
        $this->assertSame([0, 0], [DB::table('credential_assets')->count(), DB::table('credential_grants')->count()]);
        $this->getJson('/api/flows/'.$f.'/steps/after')->assertJsonPath('lines.0.key', 'md_after_gone');
    }

    public function test_the_owner_sets_the_certificate_service_in_the_guide_and_on_the_page_and_the_dns_key_stays_sealed(): void
    {
        $key = 'k'.Str::random(39);
        $f = 'box-certificates';
        $ann = $this->person('Ann', true);
        $bo = $this->person('Bo');
        $service = app(\App\Services\Credentials\Domains\CertificateServiceSettings::class);
        $this->assertSame(['off', 'none', false], [$service->state()['authority'], $service->state()['from'], $service->state()['key']]);

        foreach ([[$bo, 'refused'], [$ann, 'accepted']] as [$who, $status]) {
            $this->actingAs($who);
            $this->postJson('/api/flows/'.$f.'/restart')->assertOk();
            $this->next($f, '', 'what', 'state');
            $this->getJson('/api/flows/'.$f.'/steps/state')->assertOk()->assertJsonPath('may_act', $status === 'accepted');
            $this->next($f, '', 'state', 'job');
            $this->answer($f, '', 'job', ['value' => 'service']);
            $this->next($f, '', 'job', 'authority');
            $this->answer($f, '', 'authority', ['value' => 'test']);
            $this->next($f, '', 'authority', 'contact');
            $this->answer($f, '', 'contact', ['email' => 'owner@example.org', 'zone' => 'Example.org']);
            $this->next($f, '', 'contact', 'save');
            $this->act($f, 'save')->assertJsonPath('act.status', $status);
        }
        // The saved choice is what every reader of the settings sees: the issuer of own domains and the broker of the box's own name.
        $this->assertSame(['test', 'owner@example.org', 'example.org', 'page'], array_values(array_intersect_key($service->state(), ['authority' => 1, 'email' => 1, 'zone' => 1, 'from' => 1])));
        $this->assertSame(['lego', 'owner@example.org', 'example.org', '', 'lego', true], [config('cga.own_domains.acme.provider'), config('cga.own_domains.acme.email'),
            config('cga.own_domains.acme.delegate_zone'), config('cga.own_domains.acme.server'), config('cga.broker.acme.provider'), config('cga.broker.acme.staging')]);
        $this->assertInstanceOf(\App\Services\Credentials\Domains\LegoCertificateIssuer::class, app(\App\Services\Credentials\Domains\CertificateIssuer::class));
        $this->assertSame('_acme-challenge.example.com', app(\App\Services\Credentials\Domains\AcmeDelegation::class)->record('example.com')['host']);

        // The same choice on the page Names and certificates: the real authority, then none. A person who is no operator is sent away.
        $this->actingAs($bo)->post('/operator/dns/certificate-service', ['authority' => 'real', 'email' => 'owner@example.org', 'zone' => 'example.org'])->assertForbidden();
        $this->assertSame('test', $service->state()['authority']);
        $this->actingAs($ann)->actingAs($ann, 'operator');
        $this->post('/operator/dns/certificate-service', ['authority' => 'real', 'email' => 'no address', 'zone' => 'example.org'])->assertSessionHasErrors('service');
        $this->post('/operator/dns/certificate-service', ['authority' => 'real', 'email' => 'owner@example.org', 'zone' => 'example.org'])->assertSessionHasNoErrors();
        $this->assertSame(['real', \App\Services\Credentials\Domains\CertificateServiceSettings::REAL, false],
            [$service->state()['authority'], config('cga.own_domains.acme.server'), config('cga.broker.acme.staging')]);
        // A new request starts from the stored row (the boot overlay), with no machine setting.
        config(['cga.own_domains.acme' => null]);
        (new \App\Providers\InfraOverridesServiceProvider($this->app))->boot();
        $this->assertSame(['lego', \App\Services\Credentials\Domains\CertificateServiceSettings::REAL], [config('cga.own_domains.acme.provider'), config('cga.own_domains.acme.server')]);

        // The DNS key: the provider is asked for the zone of that name with the key; the key goes sealed to the store of the box.
        Http::fake(['api.cloudflare.com/client/v4/zones*' => function ($request) use ($key) {
            return Http::response($request->hasHeader('Authorization', 'Bearer '.$key) && $request['name'] === 'example.org'
                ? ['success' => true, 'result' => [['id' => 'zone0123', 'name' => 'example.org', 'permissions' => ['#dns_records:edit', '#dns_records:read', '#zone:read']]]]
                : ['success' => true, 'result' => []]);
        }]);
        foreach ([['other.example', 'refused'], ['example.org', 'accepted']] as [$domain, $status]) {
            $this->postJson('/api/flows/'.$f.'/restart')->assertOk();
            $this->next($f, '', 'what', 'state');
            $this->next($f, '', 'state', 'job');
            $this->answer($f, '', 'job', ['value' => 'key']);
            $this->next($f, '', 'job', 'key-domain');
            $this->answer($f, '', 'key-domain', ['domain' => $domain]);
            $this->next($f, '', 'key-domain', 'key-make');
            $this->getJson('/api/flows/'.$f.'/steps/key-make')->assertOk()->assertJsonPath('help', '/help/setup/cloudflare')->assertJsonPath('lines.0.key', 'bc_key_rights');
            $this->next($f, '', 'key-make', 'key');
            $said = $this->act($f, 'key', '', ['token' => $key])->assertJsonPath('act.status', $status);
            $this->assertStringNotContainsString($key, $said->getContent());
        }
        $this->assertStringNotContainsString($key, (string) json_encode(DB::table('flow_runs')->get()));
        $this->assertStringNotContainsString($key, (string) file_get_contents($this->dir.'/credentials.json'), 'the store holds it encrypted');
        $store = app(\App\Services\Federation\BrokerCredentialService::class);
        $this->assertSame([['example.org'], 'zone0123', $key], [$store->domains(), $store->zoneFor('example.org'), $store->tokenFor('example.org')]);
        $this->assertSame([true, 'example.org'], [$service->state()['key'], $service->state()['key_domain']]);
        $this->getJson('/api/flows/'.$f.'/steps/after')->assertJsonPath('lines.1.key', 'bc_key_kept');

        // A key with no right to change records is not stored.
        Http::fake(['api.cloudflare.com/client/v4/zones*' => Http::response(['success' => true, 'result' => [['id' => 'zone9', 'name' => 'example.net', 'permissions' => ['#zone:read']]]])]);
        $this->assertNotNull(app(\App\Services\Federation\DnsKeyIntake::class)->store('example.net', $key));
        $this->assertFalse($store->has('example.net'));

        // No service: the box asks nobody and a request waits.
        $this->assertNull($service->save('off', null, null));
        $service->overlay();
        $this->assertInstanceOf(\App\Services\Credentials\Domains\NoAcmeIssuer::class, app(\App\Services\Credentials\Domains\CertificateIssuer::class));
        $this->assertSame('none', config('cga.broker.acme.provider'), 'the name of the box in the mesh asks nobody too');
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
