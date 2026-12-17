<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\EngineResult;
use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\Households;
use App\Services\RoleService;
use App\Services\Setup\Steps\S2_3;
use App\Services\Setup\Steps\S2_4;
use App\Services\Setup\Steps\S2_5;
use App\Services\Setup\Steps\S2_6;
use App\Services\Setup\Steps\S2_7;
use App\Services\Setup\Steps\S3_2;
use App\Services\Setup\Steps\S3_3;
use App\Services\Setup\Steps\S3_5;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Setup flow wave V2, lane join (W-0780): the join steps S2.3 to S2.7, S3.2, S3.3 and S3.5.
 *
 * Runs on the sqlite fixture connection with the real step list. Each handler saves through the
 * one save address and its probe reads the real state. The chained page (link the box, then ask
 * to join) opens at the half where the box stands. The search answers with a faked front door
 * and a directory entry. The other box is a faked HTTP client: a join between two real boxes and
 * pairing with a real device are not proven here.
 */
class SetupJoinStepsTest extends TestCase
{
    private const OAK = 'https://oak.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the key of this node.');
        }
        $this->schema();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm home', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'setup_mode' => 'personal', 'created_at' => now(), 'updated_at' => now()]);
        app(InstanceIdentityService::class)->ensureIdentity();
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);

        if (! Route::has('api.setup.join.search')) {
            Route::middleware('web')->group(base_path('routes/setup_v2/join.php'));
            app('router')->getRoutes()->refreshNameLookups();
        }
        // The other box. Every message to it is taken and left waiting.
        Http::preventStrayRequests();
        Http::fake([self::OAK.'/*' => Http::response(['state' => 'pending'], 202)]);

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function schema(): void
    {
        foreach (['users', 'instance_settings', 'federation_peers', 'organizations', 'org_memberships', 'org_staff_grants', 'jurisdictions', 'residency_confirmations', 'directory_entries'] as $table) {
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
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->text('first_run')->nullable();
            $t->uuid('first_run_owner_id')->nullable();
            $t->string('tree_name', 255)->nullable();
            $t->string('node_kind', 16)->nullable();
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
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // AssetOwners::manages reads the managed organizations only when this table exists too.
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable();
            $t->integer('adm_level')->default(0);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->smallInteger('depth')->nullable();
            $t->timestamp('confirmed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('directory_entries', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('server_id');
            $t->text('endpoints');
            $t->integer('priority')->default(100);
            $t->timestampTz('published_at')->nullable();
            $t->timestampTz('expires_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['setup_progress', 'node_connections', 'organization_money_plans', 'organization_money_tiles', 'household_setting_rules', 'peer_refusals', 'join_approval_settings',
            'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests', 'own_sync_peers', 'own_sync_conflicts', 'own_sync_fields',
            'folder_share_settings', 'folder_share_logins'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_16_120000_create_setup_progress', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_25_150000_create_node_connections',
            '2026_12_26_120000_peer_contact_times', '2027_01_07_170000_create_folder_shares_and_own_sync', '2026_12_18_110000_create_consent_ledger',
            '2026_12_25_160000_join_approval', '2027_01_05_130000_create_peer_refusals', '2027_01_08_130000_satellite_node',
            '2027_01_09_160000_create_organization_money_plans', '2027_01_09_140100_create_organization_money_tiles'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The other box, known and trusted, as the connect step leaves it. Returns the peer row id. */
    private function trustedOak(): string
    {
        $pair = sodium_crypto_sign_keypair();
        $key = sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL);
        $server = (string) Str::uuid();
        $peer = (string) Str::uuid();
        DB::table('federation_peers')->insert(['id' => $peer, 'server_id' => $server, 'name' => 'Oak box', 'url' => self::OAK, 'public_key' => $key,
            'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('node_connections')->insert(['id' => (string) Str::uuid(), 'wire_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'peer_server_id' => $server,
            'peer_name' => 'Oak box', 'peer_url' => self::OAK, 'peer_public_key' => $key, 'fingerprint' => '0000 1111 2222 3333 4444 5555', 'status' => 'approved',
            'confirmed_here_at' => now(), 'confirmed_there_at' => now(), 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $peer;
    }

    private function save(User $by, string $step, array $body)
    {
        return $this->actingAs($by)->postJson('/api/setup/step/'.$step, $body);
    }

    private function probe(string $class, ?User $user): ?string
    {
        return app($class)->probe($user);
    }

    public function test_every_join_step_has_a_handler_with_its_page_and_part(): void
    {
        $parts = ['S2.3' => 'household_here', 'S2.4' => 'household_away', 'S2.5' => 'pair', 'S2.6' => 'calendar', 'S2.7' => 'organization',
            'S3.2' => 'search', 'S3.3' => 'community', 'S3.5' => 'tree_name'];
        foreach ($parts as $id => $part) {
            $handler = SetupSteps::handler($id);
            $this->assertNotNull($handler, $id);
            $this->assertSame($id, $handler->id());
            $this->assertSame('Setup/Steps/JoinSteps', $handler->component(), $id);
            $this->assertSame($part, $handler->part(), $id);
            // The rehearsal sample reads no database and carries the same part.
            $this->assertSame($part, $handler->sample(SetupContext::forVariant('owner_full'))['part'], $id);
        }
        $this->assertFileExists(resource_path('js/Pages/Setup/Steps/JoinSteps.vue'));
    }

    public function test_s2_3_asks_a_household_here_and_the_approval_makes_a_member(): void
    {
        $ann = $this->person('ann@example.test', true);
        $bo = $this->person('bo@example.test');
        $home = app(Households::class)->home((string) $ann->id);
        $this->assertSame('not_started', $this->probe(S2_3::class, $bo));

        $this->save($bo, 'S2.3', ['action' => 'ask', 'email' => 'ann@example.test'])->assertOk()->assertJsonPath('next', '/setup/walk/S2.3');
        $this->assertSame('running', $this->probe(S2_3::class, $bo));
        $request = (string) DB::table('join_requests')->where('requester_user_id', $bo->id)->where('kind', 'household')->value('id');

        // The head approves on the Links page. The person is a member at once.
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $this->assertSame('active', DB::table('household_members')->where('household_id', $home->id)->where('user_id', $bo->id)->value('status'));
        $this->assertSame('done', $this->probe(S2_3::class, $bo));
        $this->actingAs($bo)->get('/setup/walk/S2.3')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Setup/Steps/JoinSteps', false)
            ->where('part', 'household_here')->where('joined.0.name', $home->name));

        // An invitation is answered on the page.
        $cy = $this->person('cy@example.test');
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home->id, 'user_id' => $cy->id, 'role' => 'adult',
            'status' => 'invited', 'invited_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('running', $this->probe(S2_3::class, $cy));
        $this->save($cy, 'S2.3', ['action' => 'accept', 'household' => $home->id])->assertOk();
        $this->assertSame('done', $this->probe(S2_3::class, $cy));
        $this->save($cy, 'S2.3', ['action' => 'accept', 'household' => $home->id])->assertStatus(422);
    }

    public function test_s2_6_makes_the_shared_calendar_once(): void
    {
        $ann = $this->person('ann@example.test', true);
        $home = app(Households::class)->home((string) $ann->id);
        $this->assertSame('not_started', $this->probe(S2_6::class, $ann));
        $this->save($ann, 'S2.6', ['household' => $home->id])->assertOk();
        $this->assertSame('done', $this->probe(S2_6::class, $ann));
        $this->save($ann, 'S2.6', ['household' => $home->id])->assertOk();
        $this->assertSame(1, DB::table('personal_calendars')->where('household_id', $home->id)->count());
        // A person outside the household cannot make one there.
        $this->save($this->person('cy@example.test'), 'S2.6', ['household' => $home->id])->assertStatus(422);
    }

    public function test_s2_7_keeps_a_plan_without_a_home_place_and_starts_it_with_one(): void
    {
        $ann = $this->person('ann@example.test', true);
        $roles = $this->createMock(RoleService::class);
        $places = [];
        $roles->method('associationsFor')->willReturnCallback(function () use (&$places) {
            return $places;
        });
        $this->app->instance(RoleService::class, $roles);
        $engine = $this->createMock(ConstitutionalEngine::class);
        $filedPlace = null;
        $engine->expects($this->once())->method('file')->willReturnCallback(function (string $form, User $by, array $payload) use (&$filedPlace) {
            $filedPlace = $payload['jurisdiction_id'];
            $id = (string) Str::uuid();
            DB::table('organizations')->insert(['id' => $id, 'name' => $payload['name'], 'agent_user_id' => $by->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

            return new EngineResult($form, new AuditEntry, ['organization_id' => $id]);
        });
        $this->app->instance(ConstitutionalEngine::class, $engine);

        $body = ['action' => 'start', 'name' => 'Elm Bakers', 'type' => 'business', 'tiles' => ['dues', 'sell']];
        $this->save($ann, 'S2.7', $body)->assertOk()->assertJsonPath('next', '/setup/walk/S2.7');
        $plan = DB::table('organization_money_plans')->where('user_id', $ann->id)->first();
        $this->assertSame(['planned', null, ['dues', 'sell']], [$plan->status, $plan->organization_id, json_decode($plan->tiles, true)]);
        $this->assertSame('running', $this->probe(S2_7::class, $ann));

        // The association chips come root-first, one per level of the sweep. The home place is depth 0.
        $home = (string) Str::uuid();
        $places = [['id' => (string) Str::uuid(), 'name' => 'Earth', 'adm_level' => 0, 'depth' => 2],
            ['id' => (string) Str::uuid(), 'name' => 'Riverland', 'adm_level' => 1, 'depth' => 1],
            ['id' => $home, 'name' => 'Elm', 'adm_level' => 2, 'depth' => 0]];
        $this->save($ann, 'S2.7', array_merge($body, ['tiles' => ['none', 'dues']]))->assertOk();
        $this->assertSame($home, $filedPlace);
        $plan = DB::table('organization_money_plans')->where('user_id', $ann->id)->first();
        $this->assertSame('started', $plan->status);
        $this->assertNotNull($plan->organization_id);
        $this->assertSame(1, DB::table('organization_money_plans')->count());
        // The Finish card of the organization reads the tiles from their one owner (W-0787).
        $tiles = app(\App\Services\Economy\OrgMoneyTiles::class);
        $this->assertSame(['none'], $tiles->chosen((string) $plan->organization_id));
        // A repeated start with the same name files nothing again (the engine expects one call).
        $this->save($ann, 'S2.7', array_merge($body, ['tiles' => ['dues', 'outside']]))->assertOk();
        $this->assertSame(['dues', 'outside'], $tiles->chosen((string) $plan->organization_id));
        $this->assertSame(['dues', 'outside'], array_column(array_filter($tiles->card((string) $plan->organization_id)['tiles'], fn ($t) => $t['chosen']), 'id'));
        $this->save($ann, 'S2.7', $body)->assertOk();
        $this->assertSame(['dues', 'sell'], $tiles->chosen((string) $plan->organization_id));
        $this->assertSame(1, DB::table('organization_money_plans')->count());
        $this->assertSame(1, DB::table('organizations')->where('name', 'Elm Bakers')->count());
        $this->assertSame('done', $this->probe(S2_7::class, $ann));
        // A tile that is not on the list is refused.
        $this->save($ann, 'S2.7', ['action' => 'start', 'name' => 'Elm Two', 'type' => 'business', 'tiles' => ['loans']])->assertStatus(422);
        // One id set: the start card offers the tiles of OrgMoneyTiles, and the old id is refused.
        $this->assertSame(\App\Services\Economy\OrgMoneyTiles::TILES, \App\Http\Controllers\Organizations\OrganizationController::MONEY_TILES);
        $this->save($ann, 'S2.7', ['action' => 'start', 'name' => 'Elm Two', 'type' => 'business', 'tiles' => ['outside_payments']])->assertStatus(422);
        // A person who no longer manages the organization cannot change its money tiles.
        $bo = $this->person('bo@example.test');
        DB::table('organizations')->where('id', $plan->organization_id)->update(['agent_user_id' => $bo->id]);
        $this->save($ann, 'S2.7', array_merge($body, ['tiles' => ['jobs']]))->assertStatus(422);
        $this->assertSame(['dues', 'sell'], $tiles->chosen((string) $plan->organization_id));
        $this->assertSame(['dues', 'sell'], json_decode(DB::table('organization_money_plans')->where('id', $plan->id)->value('tiles'), true));
    }

    public function test_the_tiles_of_a_started_plan_reach_the_finish_card_after_the_update(): void
    {
        $ann = $this->person('ann@example.test');
        [$old, $chosen, $parked] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $plan = fn (?string $org, array $tiles, string $name) => DB::table('organization_money_plans')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $ann->id, 'organization_id' => $org, 'name' => $name, 'type' => 'business',
            'tiles' => json_encode($tiles), 'status' => $org === null ? 'planned' : 'started', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // A plan saved before the fix, with the old id. One organization already has a later choice.
        $plan($old, ['dues', 'outside_payments'], 'Elm Old');
        $plan($chosen, ['sell'], 'Elm Chosen');
        $plan(null, ['jobs'], 'Elm Parked');
        DB::table('organization_money_tiles')->insert(['organization_id' => $chosen, 'tiles' => json_encode(['shares']), 'chosen_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['2027_01_10_120100_organization_money_plans_outside_tile', '2027_01_10_120200_organization_money_tiles_from_started_plans'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $tiles = app(\App\Services\Economy\OrgMoneyTiles::class);
        $this->assertSame(['dues', 'outside'], $tiles->chosen($old));
        $this->assertSame(['shares'], $tiles->chosen($chosen));
        $this->assertSame(2, DB::table('organization_money_tiles')->count());
        // A second run copies nothing.
        (require base_path('database/migrations/2027_01_10_120200_organization_money_tiles_from_started_plans.php'))->up();
        $this->assertSame(2, DB::table('organization_money_tiles')->count());
    }

    public function test_s2_7_asks_an_organization_on_this_box_by_its_code(): void
    {
        $dee = $this->person('dee@example.test');
        $bo = $this->person('bo@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Elm Choir', 'agent_user_id' => $dee->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->save($bo, 'S2.7', ['action' => 'here', 'code' => $org])->assertOk();
        $this->assertSame('running', $this->probe(S2_7::class, $bo));
        // Asking another box is the box owner's request today.
        $this->save($bo, 'S2.7', ['action' => 'away', 'peer' => $this->trustedOak(), 'code' => 'choir'])->assertStatus(422);
    }

    public function test_the_chained_page_resumes_at_the_second_half(): void
    {
        $op = $this->person('op@example.test', true);
        // No link yet: the connect half.
        $this->actingAs($op)->get('/setup/walk/S3.3')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Setup/Steps/JoinSteps', false)->where('part', 'community')->where('half', 'connect')->where('chain.links_on', true));

        // A request waits for the digits: the confirm half, with the digits.
        $wire = (string) Str::uuid();
        DB::table('node_connections')->insert(['id' => $wire, 'wire_id' => $wire, 'direction' => 'outgoing', 'peer_server_id' => (string) Str::uuid(),
            'peer_name' => 'Pine box', 'peer_url' => 'https://pine.example.test', 'peer_public_key' => 'x', 'fingerprint' => '1111 2222 3333 4444 5555 6666',
            'status' => 'pending', 'created_at' => now()->subMinute(), 'updated_at' => now()]);
        $this->actingAs($op)->get('/setup/walk/S3.3')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('half', 'confirm')->where('chain.connection.fingerprint', '1111 2222 3333 4444 5555 6666'));

        // The link is made and the other box is known: the page opens at the second half.
        $peer = $this->trustedOak();
        $this->actingAs($op)->get('/setup/walk/S3.3?address='.urlencode(self::OAK))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('half', 'join')->where('chain.peer_id', $peer)->where('economy', false));
        $this->assertSame('not_started', $this->probe(S3_3::class, $op));

        // The second half sends the request, with the payments switch on.
        $this->save($op, 'S3.3', ['action' => 'join', 'peer' => $peer, 'scopes' => ['members', 'calendar'], 'economy' => true])->assertOk();
        $row = DB::table('join_requests')->where('kind', 'community')->where('direction', 'outgoing')->first();
        $this->assertSame(['members', 'calendar', 'economy'], json_decode($row->scopes, true));
        $this->assertSame('running', $this->probe(S3_3::class, $op));
        $this->actingAs($op)->get('/setup/walk/S3.3?address='.urlencode(self::OAK))->assertOk()->assertInertia(fn (Assert $p) => $p->where('half', 'waiting'));

        // S2.4 on the same link: a person asks a household there by a head's email.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->get('/setup/walk/S2.4')->assertOk()->assertInertia(fn (Assert $p) => $p->where('part', 'household_away')->where('half', 'join'));
        $this->save($bo, 'S2.4', ['action' => 'join', 'peer' => $peer, 'email' => 'kim@example.test'])->assertOk();
        $this->assertSame('running', $this->probe(S2_4::class, $bo));
        $this->actingAs($bo)->get('/setup/walk/S2.4')->assertOk()->assertInertia(fn (Assert $p) => $p->where('half', 'waiting'));
        // Only the box owner links boxes.
        $this->save($bo, 'S2.4', ['action' => 'connect', 'address' => 'https://pine.example.test'])->assertStatus(422);
    }

    public function test_s2_5_pairs_a_satellite_with_its_main_box_inside_the_flow(): void
    {
        DB::table('instance_settings')->update(['node_kind' => 'satellite', 'first_run' => json_encode(['main_box_url' => self::OAK.'/'])]);
        $op = $this->person('op@example.test', true);
        $this->assertSame('not_started', $this->probe(S2_5::class, $op));
        $peer = $this->trustedOak();
        $this->actingAs($op)->get('/setup/walk/S2.5')->assertOk()->assertInertia(fn (Assert $p) => $p->where('part', 'pair')->where('half', 'join')
            ->where('main_box_url', self::OAK)->where('approve_url', self::OAK.S2_5::APPROVE_PATH)->where('chain.peer_id', $peer));

        $this->save($op, 'S2.5', ['action' => 'own', 'peer' => $peer])->assertOk();
        $this->assertSame('running', $this->probe(S2_5::class, null));
        $this->actingAs($op)->get('/setup/walk/S2.5')->assertOk()->assertInertia(fn (Assert $p) => $p->where('half', 'waiting')->where('poll_url', '/node/kind/data'));

        // The main box approves: the link arrives, and the step is done.
        $request = DB::table('join_requests')->where('own_box', true)->first();
        DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => $request->wire_id, 'join_request_id' => $request->id, 'direction' => 'outgoing',
            'kind' => 'person', 'target_label' => 'op@example.test', 'requester_user_id' => $op->id, 'requester_name' => 'Op', 'peer_server_id' => $request->peer_server_id,
            'peer_name' => 'Oak box', 'scopes' => json_encode(['calendar']), 'status' => 'active', 'own_box' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame('done', $this->probe(S2_5::class, $op));

        // A full box never shows the step.
        DB::table('instance_settings')->update(['node_kind' => 'full']);
        $this->actingAs($op)->postJson('/api/setup/step/S2.5', ['action' => 'own', 'peer' => $peer])->assertForbidden();
    }

    public function test_s3_2_search_answers_with_a_faked_peer_and_keeps_the_pick(): void
    {
        $op = $this->person('op@example.test', true);
        config(['cga.federation_bootstrap_urls' => ['https://front.example.test']]);
        Http::fake(['https://front.example.test/*' => Http::response(['protocol' => 'cga-federation', 'version' => 1, 'name' => 'Riverside neighbours',
            'server_id' => (string) Str::uuid(), 'public_key' => 'x', 'federation_self_url' => 'https://riverside.example.test', 'accepting_joins' => true,
            'known_federations' => []], 200)]);
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Old Town', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('directory_entries')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'server_id' => (string) Str::uuid(),
            'endpoints' => json_encode([['transport' => 'https', 'url' => 'https://oldtown.example.test/']]), 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $all = $this->actingAs($op)->getJson('/api/setup/join/search')->assertOk()->json('results');
        $this->assertEqualsCanonicalizing(['https://riverside.example.test', 'https://oldtown.example.test'], array_column($all, 'url'));
        $this->assertEqualsCanonicalizing(['bootstrap', 'directory'], array_column($all, 'source'));
        $this->actingAs($op)->getJson('/api/setup/join/search?q=river')->assertOk()->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.name', 'Riverside neighbours')->assertJsonPath('results.0.accepting_joins', true);
        // The home network is looked at only when asked, and this box knows no home-network address here.
        $this->actingAs($op)->getJson('/api/setup/join/search?lan=1')->assertOk()->assertJsonPath('lan_error', 'This box does not know its home-network address.');
        // This box has its own entry in its directory. The page never lists this box itself.
        $selfId = (string) Str::uuid();
        DB::table('instance_settings')->update(['server_id' => $selfId]);
        DB::table('directory_entries')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'server_id' => strtoupper($selfId),
            'endpoints' => json_encode([['transport' => 'https', 'url' => 'https://this-box.example.test/']]), 'published_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        // The page opens with the directory entry and no network call.
        $this->actingAs($op)->get('/setup/walk/S3.2')->assertOk()->assertInertia(fn (Assert $p) => $p->where('part', 'search')
            ->has('results', 1)->where('results.0.url', 'https://oldtown.example.test')->where('search_url', '/api/setup/join/search'));
        // A person who is not the box owner does not search.
        $this->actingAs($this->person('bo@example.test'))->getJson('/api/setup/join/search')->assertForbidden();

        $this->assertSame('not_started', $this->probe(S3_2::class, $op));
        $this->save($op, 'S3.2', ['address' => 'riverside.example.test'])->assertOk()->assertJsonPath('next', '/setup/walk/S3.3');
        $this->assertSame('https://riverside.example.test', S3_2::picked());
        $this->assertSame('done', $this->probe(S3_2::class, $op));
        $this->actingAs($op)->get('/setup/walk/S3.3')->assertOk()->assertInertia(fn (Assert $p) => $p->where('chain.address', 'https://riverside.example.test'));
    }

    public function test_s3_5_suggests_a_tree_name_and_saves_it(): void
    {
        $op = $this->person('op@example.test', true);
        config(['cga.reach.mesh_roots' => ['example']]);
        $earth = (string) Str::uuid();
        $country = (string) Str::uuid();
        $town = (string) Str::uuid();
        DB::table('jurisdictions')->insert([
            ['id' => $earth, 'name' => 'Earth', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $country, 'name' => 'Riverland', 'parent_id' => $earth, 'created_at' => now(), 'updated_at' => now()],
            ['id' => $town, 'name' => 'Old Town', 'parent_id' => $country, 'created_at' => now(), 'updated_at' => now()],
        ]);
        // The ancestor sweep writes one row per level, all with the same time. The planet row comes first here.
        $stamp = now()->toDateTimeString();
        foreach ([[$earth, 2], [$country, 1], [$town, 0]] as [$place, $depth]) {
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $op->id, 'jurisdiction_id' => $place, 'is_active' => true,
                'depth' => $depth, 'confirmed_at' => $stamp, 'created_at' => $stamp, 'updated_at' => $stamp]);
        }

        $this->assertSame('not_started', $this->probe(S3_5::class, $op));
        $this->actingAs($op)->get('/setup/walk/S3.5')->assertOk()->assertInertia(fn (Assert $p) => $p->where('part', 'tree_name')
            ->where('suggestion', 'elm-home.old-town.riverland.example')->where('linked', false)->where('name', null));
        $this->save($op, 'S3.5', ['name' => 'bad name!'])->assertStatus(422);
        $this->save($op, 'S3.5', ['name' => 'Elm-Home.Old-Town.Riverland.Example'])->assertOk();
        $this->assertSame('elm-home.old-town.riverland.example', DB::table('instance_settings')->value('tree_name'));
        $this->assertSame('done', $this->probe(S3_5::class, $op));
    }

    public function test_box_steps_refuse_a_person_who_is_not_the_owner(): void
    {
        $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        foreach (['S3.2' => ['address' => 'https://a.example.test'], 'S3.3' => ['action' => 'allow'], 'S3.5' => ['name' => 'home']] as $step => $body) {
            $this->save($bo, $step, $body)->assertForbidden();
        }
    }
}
