<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\OwnSync\FieldMerge;
use App\Services\OwnSync\OwnSync;
use App\Services\OwnSync\OwnSyncStores;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane home-shares (W-0723): one person's calendar and tasks on two nodes of their own, apart for
 * a while and then synced.
 *
 * Node A (home) is this app on the sqlite fixture connection. Node B (the car box) is a second
 * in-memory sqlite database with the same tables, its own server id and a real Ed25519 key pair.
 * B runs the same OwnSync code and speaks through the real FederationClient: it signs each
 * request with its key. The HTTP layer is faked: a request to A's address is handed to this app
 * as a signed request, and every other request is answered "ok" without leaving the machine.
 */
class OwnSyncTest extends TestCase
{
    private const A_URL = 'https://home.example.test';

    private const B_URL = 'https://car.example.test';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private array $b = [];

    /** The connection of node A, the fixture connection of the test. */
    private string $a = 'sqlite';

    private string $aServer = '';

    private string $wire = '';

    private string $linkA = '';

    private string $linkB = '';

    private User $annA;

    private string $annB = '';

    private OwnSync $bSync;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
        }
        $this->a = DB::getDefaultConnection();
        config(['database.connections.node_b' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $this->schema(true);
        $this->onB(fn () => $this->schema(false));

        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // Node A: this app. Its identity is minted on first use.
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Home box', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->aServer = app(InstanceIdentityService::class)->serverId();
        $aPublic = app(InstanceIdentityService::class)->publicKey();

        // Node B: a real key pair and its own server id.
        $pair = sodium_crypto_sign_keypair();
        $this->b = ['server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];

        // Each node knows the other as a linked node.
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->b['server_id'], 'name' => 'Car box', 'url' => self::B_URL,
            'public_key' => $this->b['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);
        $this->onB(fn () => DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $this->aServer, 'name' => 'Home box', 'url' => self::A_URL,
            'public_key' => $aPublic, 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]));

        // Ann has an account on each node. On B she asked for a link to herself on A, and approved it on A.
        $this->annA = $this->person('ann@home.example.test');
        $this->annB = $this->onB(fn () => (string) $this->person('ann@car.example.test')->id);
        $this->wire = (string) Str::uuid();
        $this->linkA = (string) Str::uuid();
        $this->linkB = (string) Str::uuid();
        $scopes = json_encode(['calendar', 'datastore']);
        DB::table('peer_links')->insert(['id' => $this->linkA, 'wire_id' => $this->wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming', 'kind' => 'person',
            'target_id' => $this->annA->id, 'target_label' => 'Ann', 'requester_user_id' => null, 'requester_name' => 'Ann', 'peer_server_id' => $this->b['server_id'],
            'peer_name' => 'Car box', 'scopes' => $scopes, 'status' => 'active', 'own_box' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->onB(fn () => DB::table('peer_links')->insert(['id' => $this->linkB, 'wire_id' => $this->wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing',
            'kind' => 'person', 'target_id' => null, 'target_label' => 'ann@home.example.test', 'requester_user_id' => $this->annB, 'requester_name' => 'Ann',
            'peer_server_id' => $this->aServer, 'peer_name' => 'Home box', 'scopes' => $scopes, 'status' => 'active', 'own_box' => true, 'created_at' => now(), 'updated_at' => now()]));

        // Node B runs the same code with its own identity and its own client.
        $identity = new class($this->b['server_id'], $this->b['public'], $this->b['secret']) extends InstanceIdentityService
        {
            public function __construct(private readonly string $sid, private readonly string $pub, private readonly string $sec) {}

            public function serverId(): string
            {
                return $this->sid;
            }

            public function publicKey(): string
            {
                return $this->pub;
            }

            public function sign(string $message): string
            {
                return sodium_bin2base64(sodium_crypto_sign_detached($message, $this->sec), SODIUM_BASE64_VARIANT_ORIGINAL);
            }
        };
        $this->bSync = new OwnSync(new OwnSyncStores, new FederationClient($identity), $identity);

        // The HTTP layer: a request to A is handed to this app as it was signed. Nothing leaves the machine.
        Http::fake(function (OutgoingRequest $req) {
            if (! str_starts_with($req->url(), self::A_URL)) {
                return Http::response(['state' => 'ok'], 200);
            }
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach (['X-Federation-Server-Id', 'X-Federation-Timestamp', 'X-Federation-Signature', PeerSignatureV2::NONCE_HEADER, PeerSignatureV2::AUDIENCE_HEADER] as $h) {
                if ($req->hasHeader($h)) {
                    $server['HTTP_'.strtoupper(str_replace('-', '_', $h))] = (string) $req->header($h)[0];
                }
            }
            $before = DB::getDefaultConnection();
            DB::setDefaultConnection($this->a);
            try {
                $res = $this->call($req->method(), substr($req->url(), strlen(self::A_URL)), server: $server, content: $req->body());
            } finally {
                DB::setDefaultConnection($before);
            }

            return Http::response($res->getContent(), $res->getStatusCode(), ['Content-Type' => 'application/json']);
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection($this->a);
        DB::purge('node_b');
        parent::tearDown();
    }

    // ── The two nodes ────────────────────────────────────────────────────────────────────────

    /** The tables of one node. Node A also gets the signing and ledger tables. */
    private function schema(bool $isA): void
    {
        Schema::dropIfExists('users');
        Schema::create('users', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('display_name')->nullable();
            $t->string('email')->unique();
            $t->string('password');
            $t->string('status')->default('registered');
            $t->boolean('is_operator')->default(false);
            $t->uuid('home_server_id')->nullable();
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['organizations', 'org_staff_grants', 'instance_settings', 'federation_peers'] as $table) {
            Schema::dropIfExists($table);
        }
        // Stand-ins for the organizations module, in the shape JoinLinks reads.
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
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
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->bigInteger('last_synced_seq')->nullable();
            $t->bigInteger('peer_head_seq')->nullable();
            $t->string('constitutional_version')->nullable();
            $t->string('app_release')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['peer_refusals', 'join_approval_settings', 'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests',
            'own_sync_peers', 'own_sync_conflicts', 'own_sync_fields', 'folder_share_settings', 'folder_share_logins'] as $table) {
            Schema::dropIfExists($table);
        }
        $migrations = ['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_26_120000_peer_contact_times', '2027_01_07_170000_create_folder_shares_and_own_sync'];
        // Lane satellite-node (W-0723): own-sync runs only over an own-box link; the column comes from this lane's migration.
        $after = ['2027_01_08_130000_satellite_node'];
        if ($isA) {
            $migrations = array_merge($migrations, ['2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
                '2026_12_18_110000_create_consent_ledger', '2026_12_25_160000_join_approval', '2027_01_05_130000_create_peer_refusals']);
        }
        foreach (array_merge($migrations, $after) as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    /** Runs a step as node B: its database is the default connection while the step runs. */
    private function onB(callable $step): mixed
    {
        $before = DB::getDefaultConnection();
        DB::setDefaultConnection('node_b');
        try {
            return $step();
        } finally {
            DB::setDefaultConnection($before);
        }
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Ann', 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Ann on A lets her car box sync her calendar and tasks. */
    private function allowOnA(): void
    {
        foreach (['calendar', 'tasks'] as $store) {
            $this->actingAs($this->annA)->postJson("/settings/own-sync/{$this->linkA}/allow", ['store' => $store])->assertOk();
        }
        app('auth')->forgetGuards();
    }

    /** B starts a sync with A, as Ann presses "Sync now" on the car box. */
    private function syncFromB(): array|string
    {
        return $this->onB(fn () => $this->bSync->run(User::query()->findOrFail($this->annB), $this->linkB));
    }

    private function calendarOf(string $userId): string
    {
        $id = DB::table('personal_calendars')->where('user_id', $userId)->value('id');
        if ($id === null) {
            $id = (string) Str::uuid();
            DB::table('personal_calendars')->insert(['id' => $id, 'user_id' => $userId, 'name' => 'Calendar', 'source' => 'native', 'created_at' => now(), 'updated_at' => now()]);
        }

        return (string) $id;
    }

    private function addEvent(string $userId, string $title): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert(['id' => $id, 'user_id' => $userId, 'calendar_id' => $this->calendarOf($userId), 'title' => $title,
            'starts_at' => '2027-02-01 09:00:00', 'ends_at' => '2027-02-01 10:00:00', 'all_day' => false, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function addTask(string $userId, string $title): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_tasks')->insert(['id' => $id, 'user_id' => $userId, 'title' => $title, 'status' => 'open', 'priority' => 3, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** An edit as the calendar page makes it: new values and a new change time. */
    private function edit(string $table, string $id, array $values): void
    {
        DB::table($table)->where('id', $id)->update($values + ['updated_at' => now()]);
    }

    /** Every row of the tables a sync may change, for comparison before and after. */
    private function snapshot(): array
    {
        $out = [];
        foreach (['personal_events', 'personal_tasks', 'own_sync_conflicts', 'own_sync_fields'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    private function openCards(): int
    {
        return DB::table('own_sync_conflicts')->where('status', 'open')->count();
    }

    // ── The merge ────────────────────────────────────────────────────────────────────────────

    public function test_an_event_and_a_task_added_on_the_car_box_while_apart_appear_at_home_once(): void
    {
        $this->allowOnA();
        // While apart: Ann adds an event and a task in the car, and an event at home.
        [$event, $task] = $this->onB(fn () => [$this->addEvent($this->annB, 'Dentist'), $this->addTask($this->annB, 'Buy tyres')]);
        $home = $this->addEvent((string) $this->annA->id, 'Parents evening');

        $result = $this->syncFromB();
        $this->assertIsArray($result, is_string($result) ? $result : '');
        $this->assertSame(2, $result['sent']);
        $this->assertSame(['calendar', 'tasks'], $result['stores']);

        // At home: the car's event and task, with the same ids, owned by Ann here.
        $this->assertSame(2, DB::table('personal_events')->count());
        $this->assertSame('Dentist', DB::table('personal_events')->where('id', $event)->value('title'));
        $this->assertSame((string) $this->annA->id, (string) DB::table('personal_events')->where('id', $event)->value('user_id'));
        $this->assertSame('Buy tyres', DB::table('personal_tasks')->where('id', $task)->value('title'));
        // In the car: the home event.
        $this->assertSame('Parents evening', $this->onB(fn () => DB::table('personal_events')->where('id', $home)->value('title')));

        // Again, and again: no item is doubled on either node.
        $this->syncFromB();
        $this->syncFromB();
        $this->assertSame(2, DB::table('personal_events')->count());
        $this->assertSame(1, DB::table('personal_tasks')->count());
        $this->assertSame(2, $this->onB(fn () => DB::table('personal_events')->count()));
        $this->assertSame(1, $this->onB(fn () => DB::table('personal_tasks')->count()));
        $this->assertSame(0, $this->openCards());
    }

    /**
     * The two-box test of 2026-12-18: a task deleted on the task page did not reach the other node.
     * The delete set deleted_at and left updated_at, so a task older than the sync cursor was never
     * read again. The delete now sets the change time too.
     */
    public function test_a_task_deleted_on_the_task_page_after_a_later_sync_is_deleted_on_the_other_node(): void
    {
        $this->allowOnA();
        $old = $this->addTask((string) $this->annA->id, 'Old task');
        $this->travel(10)->seconds();
        $this->addTask((string) $this->annA->id, 'New task');
        $this->syncFromB();
        $this->assertNull($this->onB(fn () => DB::table('personal_tasks')->where('id', $old)->value('deleted_at')));

        // Later, Ann deletes the older task at home on the task page. Its change time moves with it.
        $this->travel(10)->seconds();
        $this->actingAs($this->annA)->deleteJson("/workspace/api/tasks/$old")->assertNoContent();
        app('auth')->forgetGuards();
        $this->assertSame(now()->format('Y-m-d H:i:s'), OwnSyncStores::normal('time', DB::table('personal_tasks')->where('id', $old)->value('updated_at')));

        $this->travel(5)->seconds();
        $this->syncFromB();
        $this->assertNotNull($this->onB(fn () => DB::table('personal_tasks')->where('id', $old)->value('deleted_at')));
    }

    public function test_the_same_item_edited_in_different_fields_on_both_nodes_merges_both(): void
    {
        $this->allowOnA();
        $event = $this->onB(fn () => $this->addEvent($this->annB, 'Dentist'));
        $task = $this->onB(fn () => $this->addTask($this->annB, 'Buy tyres'));
        $this->syncFromB();

        // While apart: the car moves the title, home adds a place. The task is done at home, its note changes in the car.
        $this->travel(5)->seconds();
        $this->onB(fn () => $this->edit('personal_events', $event, ['title' => 'Dentist, moved']));
        $this->onB(fn () => $this->edit('personal_tasks', $task, ['notes' => 'Winter tyres']));
        $this->edit('personal_events', $event, ['location' => 'Main street 4']);
        $this->edit('personal_tasks', $task, ['status' => 'done']);

        $this->travel(5)->seconds();
        $this->syncFromB();
        // Both nodes now hold both changes.
        $home = DB::table('personal_events')->where('id', $event)->first();
        $car = $this->onB(fn () => DB::table('personal_events')->where('id', $event)->first());
        foreach ([$home, $car] as $row) {
            $this->assertSame('Dentist, moved', $row->title);
            $this->assertSame('Main street 4', $row->location);
        }
        $this->assertSame(['done', 'Winter tyres'], [DB::table('personal_tasks')->where('id', $task)->value('status'), DB::table('personal_tasks')->where('id', $task)->value('notes')]);
        $this->assertSame(['done', 'Winter tyres'], $this->onB(fn () => [DB::table('personal_tasks')->where('id', $task)->value('status'), DB::table('personal_tasks')->where('id', $task)->value('notes')]));
        $this->assertSame(0, $this->openCards());
        $this->assertSame(0, $this->onB(fn () => $this->openCards()));
    }

    public function test_the_same_field_edited_on_both_nodes_gives_a_card_keeps_both_values_and_a_repeated_sync_changes_nothing(): void
    {
        $this->allowOnA();
        $event = $this->onB(fn () => $this->addEvent($this->annB, 'Dentist'));
        $this->syncFromB();

        $this->travel(5)->seconds();
        $this->onB(fn () => $this->edit('personal_events', $event, ['title' => 'Dentist at 10']));
        $this->edit('personal_events', $event, ['title' => 'Dentist at 11']);
        $this->travel(5)->seconds();
        $result = $this->syncFromB();
        $this->assertSame(1, $result['conflicts'], 'The car box opens its own card.');

        // Each node keeps its value and opens one card with the other value. The item is not doubled or lost.
        $this->assertSame('Dentist at 11', DB::table('personal_events')->where('id', $event)->value('title'));
        $this->assertSame('Dentist at 10', $this->onB(fn () => DB::table('personal_events')->where('id', $event)->value('title')));
        $this->assertSame(1, DB::table('personal_events')->count());
        $card = DB::table('own_sync_conflicts')->where('status', 'open')->first();
        $this->assertSame(['title', 'Dentist at 11', 'Dentist at 10', 'Car box'], [$card->field, json_decode($card->local_value), json_decode($card->remote_value), $card->remote_name]);
        $this->assertSame(1, $this->onB(fn () => $this->openCards()));

        // The page shows the card with both values.
        $page = $this->actingAs($this->annA)->getJson('/settings/own-sync/data')->assertOk();
        $this->assertSame('Dentist at 11', $page->json('cards.0.here'));
        $this->assertSame('Dentist at 10', $page->json('cards.0.there'));
        app('auth')->forgetGuards();

        // A repeated sync changes nothing on either node.
        $this->travel(5)->seconds();
        $homeBefore = $this->snapshot();
        $carBefore = $this->onB(fn () => $this->snapshot());
        $this->syncFromB();
        $this->assertSame($homeBefore, $this->snapshot());
        $this->assertSame($carBefore, $this->onB(fn () => $this->snapshot()));

        // Ann chooses the car's value at home. The next sync closes the card in the car too.
        $this->actingAs($this->annA)->postJson("/settings/own-sync/cards/{$card->id}", ['side' => 'there'])->assertOk()->assertJsonCount(0, 'state.cards');
        app('auth')->forgetGuards();
        $this->assertSame('Dentist at 10', DB::table('personal_events')->where('id', $event)->value('title'));
        $this->travel(5)->seconds();
        $this->syncFromB();
        $this->assertSame('Dentist at 10', $this->onB(fn () => DB::table('personal_events')->where('id', $event)->value('title')));
        $this->assertSame(0, $this->openCards());
        $this->assertSame(0, $this->onB(fn () => $this->openCards()));
        $this->assertSame(1, $this->onB(fn () => DB::table('personal_events')->count()));
    }

    public function test_the_field_rule_is_last_change_wins_without_a_conflict_and_a_card_with_one(): void
    {
        $a = '00000000-0000-4000-8000-00000000000a';
        $b = '00000000-0000-4000-8000-00000000000b';
        $field = fn (string $v, array $c) => ['hash' => FieldMerge::hash($v), 'clock' => $c];
        $this->assertSame('take', FieldMerge::decide($field('x', [$a => 1]), $field('y', [$a => 1, $b => 1]))['action']);
        $this->assertSame('keep', FieldMerge::decide($field('x', [$a => 2]), $field('y', [$a => 1]))['action']);
        $this->assertSame('conflict', FieldMerge::decide($field('x', [$a => 2]), $field('y', [$a => 1, $b => 1]))['action']);
        $this->assertSame('agree', FieldMerge::decide($field('x', [$a => 2]), $field('x', [$a => 1, $b => 1]))['action']);
        $this->assertSame([$a => 2, $b => 1], FieldMerge::decide($field('x', [$a => 2]), $field('x', [$a => 1, $b => 1]))['clock']);
        $this->assertSame('take', FieldMerge::decide(null, $field('y', [$b => 1]))['action']);
        // A clock that names something other than a node, or a count that is not a whole number, is not valid.
        $this->assertNull(FieldMerge::clock(['../x' => 1]));
        $this->assertNull(FieldMerge::clock([$a => 1.5]));
        $this->assertNull(FieldMerge::clock([$a => -1]));
    }

    // ── The route between the nodes ──────────────────────────────────────────────────────────

    /** B sends one signed request to A by hand. Options: secret (another key), at (time), v2 and nonce. */
    private function deliver(array $body, array $opt = []): TestResponse
    {
        $path = OwnSync::WIRE_PATH;
        $raw = (string) json_encode($body, self::JSON);
        $at = $opt['at'] ?? now()->timestamp;
        $server = ['HTTP_X_FEDERATION_SERVER_ID' => $this->b['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (! empty($opt['v2'])) {
            $nonce = $opt['nonce'] ?? bin2hex(random_bytes(16));
            $message = PeerSignatureV2::signingString('POST', $path, $at, $nonce, $this->aServer, $raw);
            $server['HTTP_X_FEDERATION_NONCE'] = $nonce;
            $server['HTTP_X_FEDERATION_AUDIENCE'] = $this->aServer;
        } else {
            $message = FederationClient::signingString('POST', $path, $at, $raw);
        }
        $server['HTTP_X_FEDERATION_SIGNATURE'] = sodium_bin2base64(sodium_crypto_sign_detached($message, $opt['secret'] ?? $this->b['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: $server, content: $raw);
    }

    private function oneEvent(string $id, string $title): array
    {
        $clock = [$this->b['server_id'] => 1];

        return ['link' => $this->wire, 'store' => 'calendar', 'items' => [['id' => $id, 'fields' => [
            'title' => ['v' => $title, 'c' => $clock], 'starts_at' => ['v' => '2027-02-01 09:00:00', 'c' => $clock], 'ends_at' => ['v' => '2027-02-01 10:00:00', 'c' => $clock],
        ]]]];
    }

    public function test_the_route_refuses_no_signature_a_wrong_signature_no_grant_an_ended_link_and_a_replay(): void
    {
        $id = (string) Str::uuid();
        $body = $this->oneEvent($id, 'Dentist');

        // No signature.
        $this->postJson(OwnSync::WIRE_PATH, $body)->assertUnauthorized();
        // A signature by another key under B's name.
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->deliver($body, ['secret' => $other])->assertUnauthorized();
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'bad_signature')->where('server_id', $this->b['server_id'])->count());
        // A good signature, but Ann has not allowed the sync of her calendar here.
        $this->deliver($body)->assertForbidden()->assertJsonPath('state', 'not_covered');
        $this->assertSame(0, DB::table('personal_events')->count());

        // Allowed: the event lands once, and the same message again changes nothing.
        $this->allowOnA();
        $at = now()->timestamp;
        $this->deliver($body, ['at' => $at])->assertOk()->assertJsonPath('state', 'ok')->assertJsonPath('merged', 1);
        $this->deliver($body, ['at' => $at])->assertOk()->assertJsonPath('merged', 0);
        $this->assertSame(1, DB::table('personal_events')->count());
        // In the second signed form a used nonce is refused.
        $nonce = bin2hex(random_bytes(16));
        $this->deliver($body, ['v2' => true, 'nonce' => $nonce, 'at' => $at])->assertOk();
        $this->deliver($body, ['v2' => true, 'nonce' => $nonce, 'at' => $at])->assertUnauthorized();
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'replayed')->count());
        // An old message is refused.
        $this->deliver($body, ['at' => now()->timestamp - 3600])->assertUnauthorized();

        // A body of the wrong shape or too large is refused and changes nothing.
        $this->deliver(['link' => $this->wire, 'store' => 'mail', 'items' => []])->assertStatus(422);
        $this->deliver(['link' => $this->wire, 'store' => 'calendar', 'items' => array_fill(0, OwnSync::PAGE + 1, ['id' => $id])])->assertStatus(422);
        // An id that belongs to another person here is never written over.
        $bo = $this->person('bo@home.example.test');
        $bos = $this->addEvent((string) $bo->id, 'Bo private');
        $this->deliver($this->oneEvent($bos, 'Taken'))->assertOk()->assertJsonPath('merged', 0);
        $this->assertSame('Bo private', DB::table('personal_events')->where('id', $bos)->value('title'));

        // The link ends on A: refused at once, and recorded for the mesh health page.
        DB::table('peer_links')->where('id', $this->linkA)->update(['status' => 'ended']);
        $this->deliver($this->oneEvent((string) Str::uuid(), 'After the end'))->assertForbidden()->assertJsonPath('state', 'no_link');
        $this->assertSame(2, DB::table('personal_events')->count());
        $this->assertGreaterThan(0, DB::table('peer_refusals')->where('reason', 'refused_entry')->where('path', 'api/federation/own-sync')->count());

        // The car box says so in plain words.
        $this->assertSame('Your other node refused the sync. Check the link on both nodes.', $this->syncFromB());
    }
}
