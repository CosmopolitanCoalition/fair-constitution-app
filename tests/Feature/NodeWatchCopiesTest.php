<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Backup\BackupSeal;
use App\Services\Backup\BackupStore;
use App\Services\NodeCare\NodeCopyDrill;
use App\Services\Backup\FilesBackup;
use App\Services\Backup\PeopleBackup;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\NodeCare\NodeCopies;
use App\Services\NodeCare\NodeCopyPack;
use App\Services\NodeCare\NodeWatches;
use App\Services\Notifications\NotificationSettings;
use App\Services\Notifications\WebPushService;
use App\Services\Notifier\Notifier;
use App\Support\InstanceClass;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane node-watch-copies (W-0742, W-0668) - another node watches this node, and sealed copies of
 * this node go to a node the owner chose.
 *
 * The other node is simulated. It holds a real Ed25519 key pair and a linked row here. What it sends
 * to this node is a request signed with its key, through the real peer channel middleware. What this
 * node sends to it goes through the real signed client (FederationClient) with the HTTP layer faked:
 * the fake answers as the other node would, and as a copy home it keeps the chunks in memory. Nothing
 * leaves the machine. Runs on the sqlite fixture connection.
 *
 * With two real boxes the operator does the same by hand: link the two nodes, ask one to watch the
 * other on the "Watch and copies" page, stop the watched box, and wait for the phone notice.
 */
class NodeWatchCopiesTest extends TestCase
{
    private const WATCH = '/api/federation/node-watch';

    private const CHECK = '/api/federation/node-watch/check';

    private const COPY = '/api/federation/node-copy';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const SEAL_KEY = 'owner-kept-backup-key-for-tests-0001';

    /** Every request this node sent out, as the fake received it. */
    private array $sent = [];

    /** The simulated watched node does not answer while this is true. */
    private bool $watchedDown = false;

    private string $watchedServer = '';

    /** The simulated copy home: the chunks it keeps per copy, and a stop after this many chunks. */
    private array $homeChunks = [];

    private ?int $homeFailAfter = null;

    private bool $homeTamper = false;

    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
        }
        foreach (['web_push_deliveries', 'web_push_subscriptions', 'web_push_keys', 'notification_settings', 'jurisdictions', 'organizations',
            'org_staff_grants', 'instance_settings', 'federation_peers', 'users'] as $table) {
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
            $t->uuid('home_server_id')->nullable();
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The smallest form of the table a push subscription points to.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name')->nullable();
        });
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
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_09_21_100000_create_web_push_tables', '2026_12_19_120000_phone_app_notifications', '2026_12_19_140000_create_display_shell_tables',
            '2026_12_27_190000_create_home_rooms', '2027_01_02_140000_create_notifier_tables',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_26_120000_peer_contact_times', '2027_01_05_130000_create_peer_refusals',
            '2027_01_07_160000_create_node_care_tables', '2027_01_29_110000_node_copies_by_kind',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        InstanceClass::override(InstanceClass::PRODUCTION);
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        Queue::fake();

        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->dir = sys_get_temp_dir().'/node-care-'.Str::random(8);
        config([
            'backup.root' => $this->dir.'/backups', 'backup.people_dir' => $this->dir.'/backups/people', 'backup.seal_key' => self::SEAL_KEY,
            'node_care.copies.root' => $this->dir.'/held', 'node_care.copies.drill_root' => $this->dir.'/drill',
            'node_care.copies.chunk_bytes' => 1024, 'node_care.watch.every_floor_seconds' => 60,
        ]);

        Http::fake(fn (OutgoingRequest $request) => $this->answerAsOtherNode($request));
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // Noon, so no quiet hours hold a notice.
        $this->travelTo(Carbon::parse('2027-01-08 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        InstanceClass::flush();
        NotificationSettings::reset();
        WebPushService::reset();
        Notifier::reset();
        if ($this->dir !== '' && is_dir($this->dir)) {
            app(BackupStore::class)->remove($this->dir);
        }
        parent::tearDown();
    }

    // ── The simulated other node ─────────────────────────────────────────────────────────────

    /** What the other node answers to a request this node sent it. */
    private function answerAsOtherNode(OutgoingRequest $request)
    {
        $body = json_decode((string) $request->body(), true) ?: [];
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $this->sent[] = ['method' => $request->method(), 'url' => $request->url(), 'path' => $path, 'body' => $body];
        if ($path === self::CHECK) {
            return $this->watchedDown ? Http::response('', 503) : Http::response(['state' => 'up', 'server_id' => $this->watchedServer], 200);
        }
        if ($path === self::WATCH) {
            return Http::response(['state' => match ($body['type'] ?? '') {
                'ask' => 'pending', 'quiet' => 'quiet', 'end' => 'ended', 'decision' => 'active', default => 'invalid',
            }], 200);
        }
        if ($path === self::COPY) {
            return $this->answerAsCopyHome($body);
        }

        return Http::response(['state' => 'pending'], 200);
    }

    /** The simulated copy home. It keeps the sealed chunks and has no key. */
    private function answerAsCopyHome(array $body)
    {
        $copy = (string) ($body['copy'] ?? '');
        switch ($body['type'] ?? '') {
            case 'begin':
                $this->homeChunks[$copy] ??= [];

                return Http::response(['state' => 'ready'], 200);
            case 'chunk':
                if ($this->homeFailAfter !== null && count($this->homeChunks[$copy] ?? []) >= $this->homeFailAfter) {
                    return Http::response('', 503);
                }
                $data = (string) base64_decode((string) $body['data'], true);
                $this->homeChunks[$copy][(int) $body['idx']] = $data;

                return Http::response(['state' => 'held', 'sha256' => hash('sha256', $data)], 200);
            case 'finish':
                $held = $this->homeChunks[$copy] ?? [];
                ksort($held);
                for ($i = 0; $i < (int) $body['chunks']; $i++) {
                    if (! isset($held[$i])) {
                        return Http::response(['state' => 'missing', 'first_missing' => $i], 200);
                    }
                }

                return Http::response(['state' => 'confirmed', 'whole' => NodeCopyPack::whole(array_map(fn ($d) => hash('sha256', $d), array_values($held)))], 200);
            case 'fetch':
                $data = $this->homeChunks[$copy][(int) $body['idx']] ?? null;
                if ($data !== null && $this->homeTamper) {
                    $data[40] = $data[40] === 'x' ? 'y' : 'x';
                }

                return $data === null ? Http::response(['state' => 'missing'], 200) : Http::response(['state' => 'chunk', 'data' => base64_encode($data)], 200);
            case 'drop':
                unset($this->homeChunks[$copy]);

                return Http::response(['state' => 'dropped'], 200);
        }

        return Http::response(['state' => 'invalid'], 422);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another node with a real key pair and a linked row here. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** An approved link between this node and the other node. Returns the row. */
    private function linkTo(array $node, array $scopes, string $status = 'active'): object
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'community',
            'target_label' => $node['name'], 'requester_name' => 'Owner', 'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'],
            'scopes' => json_encode($scopes), 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('peer_links')->where('id', $id)->first();
    }

    /** The other node sends one signed request to this node. Options: method, secret (another key), v2 with nonce, unsigned. */
    private function deliver(array $node, string $path, array $body = [], array $opt = []): TestResponse
    {
        $method = $opt['method'] ?? 'POST';
        $raw = $method === 'GET' ? '' : (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (empty($opt['unsigned'])) {
            $server['HTTP_X_FEDERATION_SERVER_ID'] = $node['server_id'];
            $server['HTTP_X_FEDERATION_TIMESTAMP'] = (string) $at;
            if (! empty($opt['v2'])) {
                $nonce = $opt['nonce'] ?? bin2hex(random_bytes(16));
                $audience = app(InstanceIdentityService::class)->serverId();
                $message = PeerSignatureV2::signingString($method, $path, $at, $nonce, $audience, $raw);
                $server['HTTP_X_FEDERATION_NONCE'] = $nonce;
                $server['HTTP_X_FEDERATION_AUDIENCE'] = $audience;
            } else {
                $message = FederationClient::signingString($method, $path, $at, $raw);
            }
            $server['HTTP_X_FEDERATION_SIGNATURE'] = sodium_bin2base64(sodium_crypto_sign_detached($message, $opt['secret'] ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        }

        return $this->call($method, $path, server: $server, content: $method === 'GET' ? null : $raw);
    }

    /** This node watches the other node: the ask arrives, and the operator approves it. */
    private function watchApproved(array $oak, User $operator): object
    {
        $link = $this->linkTo($oak, ['calendar']);
        $wire = (string) Str::uuid();
        $this->deliver($oak, self::WATCH, ['type' => 'ask', 'wire' => $wire, 'link' => $link->wire_id, 'owner_name' => 'Ana',
            'contact' => 'ana@example.test', 'every_seconds' => 60, 'misses' => 3])->assertOk()->assertJsonPath('state', 'pending');
        $row = DB::table('node_watches')->where('wire_id', $wire)->first();
        $this->actingAs($operator)->postJson("/settings/node-care/watches/{$row->id}/decide", ['approve' => true])->assertOk();
        app('auth')->forgetGuards();

        return DB::table('node_watches')->where('id', $row->id)->first();
    }

    private function signals(): \Illuminate\Support\Collection
    {
        return DB::table('notifier_signals')->where('source', 'node_watch')->orderBy('created_at')->get();
    }

    private function checksSent(): int
    {
        return count(array_filter($this->sent, fn ($s) => $s['path'] === self::CHECK));
    }

    /** One check round a minute later. */
    private function nextMinute(): array
    {
        $this->travel(61)->seconds();

        return app(NodeWatches::class)->checkDue();
    }

    /** A people backup of this node with two notes of one person. */
    private function backupWithNotes(User $ana): string
    {
        foreach (['Buy oat milk', 'Call the plumber'] as $body) {
            DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $ana->id, 'title' => 'Note', 'body' => $body,
                'created_at' => now(), 'updated_at' => now()]);
        }
        // Notes of another person that do not compress, so the backup fills several chunks.
        $cy = $this->person('cy@example.test');
        for ($i = 0; $i < 20; $i++) {
            DB::table('personal_notes')->insert(['id' => (string) Str::uuid(), 'user_id' => $cy->id, 'title' => 'Filler', 'body' => bin2hex(random_bytes(100)),
                'created_at' => now(), 'updated_at' => now()]);
        }
        $dir = app(BackupStore::class)->open('people');
        app(PeopleBackup::class)->dump($dir);

        return $dir;
    }

    /** A copy home on the other node and one confirmed copy there. */
    private function confirmedCopy(User $owner, array $elm): object
    {
        $link = $this->linkTo($elm, ['storage']);
        $this->actingAs($owner)->postJson('/settings/node-care/homes', ['link_id' => $link->id])->assertOk();
        app('auth')->forgetGuards();
        $run = app(NodeCopies::class)->runDue(30);
        $this->assertSame(1, $run['confirmed'], implode(' ', $run['problems']));

        return DB::table('node_copies')->first();
    }

    // ── W-0742: the watch, on the watching node ─────────────────────────────────────────────

    public function test_a_missed_check_run_raises_one_signal_and_one_more_when_the_node_is_back(): void
    {
        $kim = $this->person('kim@example.test', true);
        $ana = $this->person('ana@example.test');
        $oak = $this->otherNode('Oak node');
        $this->watchedServer = $oak['server_id'];
        $watch = $this->watchApproved($oak, $kim);
        $this->assertSame('active', $watch->status);
        $this->assertSame($ana->id, $watch->notify_user_id);
        // The decision went to the watched node over the signed channel.
        $this->assertTrue(collect($this->sent)->contains(fn ($s) => $s['path'] === self::WATCH && ($s['body']['type'] ?? '') === 'decision'));

        // The first check is answered.
        $this->assertSame(1, app(NodeWatches::class)->checkDue()['checked']);
        $this->assertSame('up', DB::table('node_watches')->where('id', $watch->id)->value('state'));

        // The watched node stops. Two missed checks raise nothing; the third raises one top-priority signal.
        $this->watchedDown = true;
        $this->nextMinute();
        $this->nextMinute();
        $this->assertCount(0, $this->signals());
        $this->assertSame(1, $this->nextMinute()['down']);
        $this->assertCount(1, $this->signals());
        $down = $this->signals()->first();
        $this->assertSame(1, (int) $down->priority);
        $this->assertSame($ana->id, $down->audience_id);
        $this->assertStringContainsString('Oak node', $down->title);

        // While it stays down nothing more is raised.
        $this->nextMinute();
        $this->nextMinute();
        $this->assertCount(1, $this->signals());

        // It answers again: one more signal, with how long it was down.
        $this->watchedDown = false;
        $this->assertSame(1, $this->nextMinute()['back']);
        $this->assertCount(2, $this->signals());
        $back = $this->signals()->last();
        $this->assertStringContainsString('answers again', $back->title);
        $this->assertStringContainsString('down for', (string) $back->body);
        $this->nextMinute();
        $this->assertCount(2, $this->signals());
    }

    public function test_an_announced_shutdown_raises_no_signal(): void
    {
        $kim = $this->person('kim@example.test', true);
        $this->person('ana@example.test');
        $oak = $this->otherNode('Oak node');
        $this->watchedServer = $oak['server_id'];
        $watch = $this->watchApproved($oak, $kim);
        app(NodeWatches::class)->checkDue();

        // The watched node announces thirty minutes of quiet, then stops.
        $this->deliver($oak, self::WATCH, ['type' => 'quiet', 'wire' => $watch->wire_id, 'until' => now()->addMinutes(30)->toIso8601String(), 'reason' => 'Update'])
            ->assertOk()->assertJsonPath('state', 'quiet');
        $this->watchedDown = true;
        for ($i = 0; $i < 10; $i++) {
            $this->nextMinute();
        }
        $this->assertCount(0, $this->signals());

        // After the quiet time a node that is still down raises the alarm as usual.
        $this->travel(25)->minutes();
        $this->nextMinute();
        $this->nextMinute();
        $this->nextMinute();
        $this->assertCount(1, $this->signals());
    }

    public function test_a_watch_ended_by_the_operator_of_the_watching_node_stops_the_checks(): void
    {
        $kim = $this->person('kim@example.test', true);
        $this->person('ana@example.test');
        $oak = $this->otherNode('Oak node');
        $this->watchedServer = $oak['server_id'];
        $watch = $this->watchApproved($oak, $kim);
        app(NodeWatches::class)->checkDue();
        $this->assertSame(1, $this->checksSent());

        // Only the operator ends it. The watched node is told.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson("/settings/node-care/watches/{$watch->id}/end")->assertForbidden();
        $this->actingAs($kim)->postJson("/settings/node-care/watches/{$watch->id}/end")->assertOk();
        app('auth')->forgetGuards();
        $this->assertSame('ended', DB::table('node_watches')->where('id', $watch->id)->value('status'));
        $this->assertTrue(collect($this->sent)->contains(fn ($s) => $s['path'] === self::WATCH && ($s['body']['type'] ?? '') === 'end'));

        $this->watchedDown = true;
        for ($i = 0; $i < 5; $i++) {
            $this->nextMinute();
        }
        $this->assertSame(1, $this->checksSent());
        $this->assertCount(0, $this->signals());
    }

    // ── W-0742: the watch, on the watched node ──────────────────────────────────────────────

    public function test_the_owner_asks_a_node_to_watch_and_this_node_answers_its_checks(): void
    {
        $ana = $this->person('ana@example.test', true);
        $elm = $this->otherNode('Elm node');
        $link = $this->linkTo($elm, ['calendar']);

        $this->actingAs($ana)->postJson('/settings/node-care/watches', ['link_id' => $link->id, 'contact' => 'ana@elm.example.test', 'every_minutes' => 5])->assertOk();
        app('auth')->forgetGuards();
        $ask = collect($this->sent)->first(fn ($s) => $s['path'] === self::WATCH);
        $this->assertSame('ask', $ask['body']['type']);
        $this->assertSame($link->wire_id, $ask['body']['link']);
        $this->assertSame(300, $ask['body']['every_seconds']);
        $this->assertStringStartsWith($elm['url'], $ask['url']);
        $row = DB::table('node_watches')->where('side', 'watched')->first();
        $this->assertSame('pending', $row->status);

        // The watching node approves. The same decision twice changes nothing.
        $this->deliver($elm, self::WATCH, ['type' => 'decision', 'wire' => $row->wire_id, 'decision' => 'approved', 'decided_by_name' => 'Kim'])->assertOk()->assertJsonPath('state', 'active');
        $this->deliver($elm, self::WATCH, ['type' => 'decision', 'wire' => $row->wire_id, 'decision' => 'refused'])->assertOk()->assertJsonPath('state', 'active');

        // Its light check is answered "up", with this node's id.
        $own = app(InstanceIdentityService::class)->serverId();
        $this->deliver($elm, self::CHECK.'?wire='.$row->wire_id, [], ['method' => 'GET'])->assertOk()
            ->assertJsonPath('state', 'up')->assertJsonPath('server_id', $own);
        // Another linked node cannot check under this watch. The refusal is recorded for the mesh health page.
        $ash = $this->otherNode('Ash node');
        $this->deliver($ash, self::CHECK.'?wire='.$row->wire_id, [], ['method' => 'GET'])->assertNotFound();
        $this->assertSame(1, DB::table('peer_refusals')->where('server_id', $ash['server_id'])->where('reason', 'refused_entry')->count());

        // Before an update the owner tells the watchers.
        $this->actingAs($ana)->postJson('/settings/node-care/quiet', ['minutes' => 20, 'reason' => 'Update'])->assertOk()->assertJsonPath('quiet.told', 1);
        $quiet = collect($this->sent)->first(fn ($s) => $s['path'] === self::WATCH && ($s['body']['type'] ?? '') === 'quiet');
        $this->assertSame($row->wire_id, $quiet['body']['wire']);

        // The page lists who watches this node.
        $data = $this->actingAs($ana)->getJson('/settings/node-care/data')->assertOk()->json();
        $this->assertSame('Elm node', $data['watches']['watched_by'][0]['node']);
        $this->assertSame('active', $data['watches']['watched_by'][0]['status']);

        // The owner ends it; the next check from the watcher hears "ended".
        $this->postJson("/settings/node-care/watches/{$row->id}/end")->assertOk();
        app('auth')->forgetGuards();
        $this->deliver($elm, self::CHECK.'?wire='.$row->wire_id, [], ['method' => 'GET'])->assertOk()->assertJsonPath('state', 'ended');
    }

    // ── W-0668: copies, on the node that sends them ─────────────────────────────────────────

    public function test_a_copy_is_sent_in_chunks_resumes_after_a_stop_and_the_home_cannot_open_it(): void
    {
        $ana = $this->person('ana@example.test', true);
        $elm = $this->otherNode('Elm node');
        $this->backupWithNotes($ana);
        $link = $this->linkTo($elm, ['storage']);

        // A link without storage is refused as a copy home.
        $plain = $this->linkTo($this->otherNode('Ash node'), ['calendar']);
        $this->actingAs($ana)->postJson('/settings/node-care/homes', ['link_id' => $plain->id])->assertStatus(422);
        $this->actingAs($ana)->postJson('/settings/node-care/homes', ['link_id' => $link->id])->assertOk();
        app('auth')->forgetGuards();

        // The copy home stops after two chunks. The run stops there.
        $this->homeFailAfter = 2;
        $first = app(NodeCopies::class)->runDue(30);
        $this->assertSame(1, $first['started']);
        $this->assertSame(2, $first['sent_chunks']);
        $copy = DB::table('node_copies')->first();
        $this->assertSame('sending', $copy->status);
        $this->assertSame(2, (int) $copy->acked);
        $this->assertGreaterThan(3, (int) $copy->chunks, 'The test backup needs more than three chunks.');

        // The next run continues with the third chunk and finishes. No new copy is started.
        $this->homeFailAfter = null;
        $second = app(NodeCopies::class)->runDue(30);
        $this->assertSame(0, $second['started']);
        $this->assertSame(1, $second['confirmed']);
        $copy = DB::table('node_copies')->first();
        $this->assertSame('confirmed', $copy->status);
        $this->assertSame((int) $copy->chunks, (int) $copy->acked);
        $held = $this->homeChunks[$copy->wire_id];
        ksort($held);
        $this->assertSame(range(0, (int) $copy->chunks - 1), array_keys($held));
        $chunkPosts = array_filter($this->sent, fn ($s) => $s['path'] === self::COPY && ($s['body']['type'] ?? '') === 'chunk');
        $this->assertCount((int) $copy->chunks + 1, $chunkPosts, 'Each chunk is sent once, and the one refused during the stop once more.');
        $this->assertSame(1, DB::table('node_copies')->count());

        // The copy home holds bytes it cannot read: no clear text, and another key does not open them.
        $otherKey = NodeCopyPack::copyKey((string) BackupSeal::keyFromText('the-copy-home-has-its-own-key-0002'), (string) $copy->wire_id);
        foreach ($held as $i => $bytes) {
            $this->assertStringNotContainsString('oat milk', $bytes);
            $this->assertStringNotContainsString('manifest', $bytes);
            $this->assertNull(NodeCopyPack::open($otherKey, (string) $copy->wire_id, (int) $i, $i === (int) $copy->chunks - 1, $bytes));
        }
        // The owner's key opens them.
        $ownKey = NodeCopyPack::copyKey((string) BackupSeal::keyFromText(self::SEAL_KEY), (string) $copy->wire_id);
        $this->assertNotNull(NodeCopyPack::open($ownKey, (string) $copy->wire_id, 0, false, $held[0]));

        // The page shows the copy with its date, size and the confirmed checksum.
        $data = $this->actingAs($ana)->getJson('/settings/node-care/data')->assertOk()->json();
        $shown = $data['copies']['homes'][0]['copies'][0];
        $this->assertTrue($shown['confirmed']);
        $this->assertGreaterThan(0, $shown['bytes']);
        $this->assertNotNull($shown['made_at']);

        // The same backup is not sent twice.
        DB::table('node_copy_homes')->update(['next_run_at' => now()->subMinute()]);
        $this->assertSame(0, app(NodeCopies::class)->runDue(30)['started']);
    }

    public function test_the_drill_restores_one_item_to_scratch_and_reports_a_match_then_a_difference(): void
    {
        $ana = $this->person('ana@example.test', true);
        $elm = $this->otherNode('Elm node');
        $this->backupWithNotes($ana);
        $copy = $this->confirmedCopy($ana, $elm);
        $notes = DB::table('personal_notes')->orderBy('id')->get()->toArray();

        $drill = fn (string $key) => $this->actingAs($ana)->postJson("/settings/node-care/copies/{$copy->id}/drill", [
            'key' => $key, 'kind' => 'person', 'table' => 'personal_notes', 'person' => 'ana@example.test',
        ])->assertOk()->json('drill');

        $match = $drill(self::SEAL_KEY);
        $this->assertSame('matches', $match['status'], (string) $match['error']);
        $this->assertSame(2, $match['result']['copy_rows']);
        // Nothing in the live data changed, and the scratch space is empty again.
        $this->assertEquals($notes, DB::table('personal_notes')->orderBy('id')->get()->toArray());
        $this->assertSame([], glob($this->dir.'/drill/*') ?: []);

        // A note changed since the copy: the drill names the difference.
        DB::table('personal_notes')->where('body', 'Buy oat milk')->update(['body' => 'Buy rice milk']);
        $differs = $drill(self::SEAL_KEY);
        $this->assertSame('differs', $differs['status']);
        $this->assertSame(1, $differs['result']['changed']);
        $this->assertContains('body', $differs['result']['changed_columns']);

        // A wrong key opens nothing.
        $wrong = $drill('not-the-key-of-this-node-000000');
        $this->assertSame('failed', $wrong['status']);
        $this->assertNull($wrong['result']);

        // A chunk changed on the copy home does not pass the checksum this node kept.
        $this->homeTamper = true;
        $this->assertSame('failed', $drill(self::SEAL_KEY)['status']);
        $this->homeTamper = false;

        // Only the operator runs a drill.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson("/settings/node-care/copies/{$copy->id}/drill", ['key' => self::SEAL_KEY, 'kind' => 'table', 'table' => 'personal_notes'])->assertForbidden();
        $this->assertSame(4, DB::table('node_copy_drills')->count());
    }

    /** A file backup of a private folder with a letter, a large picture and a few small files. */
    private function backupWithFiles(): string
    {
        $root = $this->dir.'/private';
        app(BackupStore::class)->ensure($root.'/letters');
        file_put_contents($root.'/letters/plan.txt', str_repeat("The plan of the summer garden.\n", 40));
        file_put_contents($root.'/picture.bin', random_bytes(250000));
        for ($i = 0; $i < 5; $i++) {
            file_put_contents("$root/small-$i.txt", 'Small file '.$i);
        }
        config(['backup.files.stores' => 'private='.$root]);
        $dir = app(BackupStore::class)->open('files');
        app(FilesBackup::class)->dump($dir);

        return $root;
    }

    /** A chat backup as the nightly run leaves it: dumped files and a manifest that names them. */
    private function backupWithChat(): string
    {
        $box = app(BackupStore::class);
        $dir = $box->open('matrix');
        $box->ensure($dir.'/matrix');
        file_put_contents($dir.'/matrix/events.jsonl.gz', (string) gzencode(str_repeat('{"event":"hello"}'."\n", 50)));
        $box->writeManifest($dir, ['kind' => 'matrix', 'made_at' => now()->toIso8601String(), 'files' => ['matrix/events.jsonl.gz' => [
            'bytes' => (int) filesize($dir.'/matrix/events.jsonl.gz'), 'sha256' => hash_file('sha256', $dir.'/matrix/events.jsonl.gz')]]]);

        return $dir;
    }

    public function test_the_files_and_the_chat_go_to_the_copy_home_too_and_a_drill_brings_one_file_back(): void
    {
        $ana = $this->person('ana@example.test', true);
        $elm = $this->otherNode('Elm node');
        $this->backupWithNotes($ana);
        $root = $this->backupWithFiles();
        $chat = $this->backupWithChat();
        $link = $this->linkTo($elm, ['storage']);

        // No kind chosen is refused. With no word about kinds, every kind goes.
        $this->actingAs($ana)->postJson('/settings/node-care/homes', ['link_id' => $link->id, 'kinds' => ['photos']])->assertStatus(422);
        $this->actingAs($ana)->postJson('/settings/node-care/homes', ['link_id' => $link->id])->assertOk()
            ->assertJsonPath('copies.homes.0.kinds', ['people', 'matrix', 'files']);
        app('auth')->forgetGuards();
        $run = app(NodeCopies::class)->runDue(60);
        $this->assertSame(3, $run['started']);
        $this->assertSame(3, $run['confirmed'], implode(' ', $run['problems']));
        $copies = DB::table('node_copies')->get()->keyBy('kind');
        $this->assertEqualsCanonicalizing(['people', 'matrix', 'files'], $copies->keys()->all());

        // The copy home learns the kind of each copy and reads nothing in it.
        $named = array_column(array_filter(array_column($this->sent, 'body'), fn ($b) => ($b['type'] ?? '') === 'begin'), 'series');
        $this->assertEqualsCanonicalizing(['people', 'matrix', 'files'], $named);
        foreach ($this->homeChunks[$copies['files']->wire_id] as $bytes) {
            $this->assertStringNotContainsString('summer garden', $bytes);
            $this->assertStringNotContainsString('plan.txt', $bytes);
        }

        $drill = function (string $kind, array $body) use ($ana, $copies): array {
            $this->travel(1)->minutes(); // The route takes a few drills each minute.

            return $this->actingAs($ana)->postJson("/settings/node-care/copies/{$copies[$kind]->id}/drill", $body + ['key' => self::SEAL_KEY])->assertOk()->json('drill');
        };

        // One file comes back whole and equals the original. The large picture is not brought back for it.
        $fetches = fn () => count(array_filter($this->sent, fn ($s) => ($s['body']['type'] ?? '') === 'fetch'));
        $before = $fetches();
        $one = $drill('files', ['kind' => 'file', 'table' => 'private/letters/plan.txt']);
        $this->assertSame('matches', $one['status'], (string) $one['error']);
        $this->assertSame('same', $one['result']['original']);
        $this->assertSame(hash_file('sha256', $root.'/letters/plan.txt'), $one['result']['sha256']);
        $this->assertLessThan((int) $copies['files']->chunks / 2, $fetches() - $before, 'Only the parts that hold the file are read.');
        $big = $drill('files', ['kind' => 'file', 'table' => 'private/picture.bin']);
        $this->assertSame('matches', $big['status'], (string) $big['error']);
        $this->assertSame(250000, $big['result']['bytes']);
        // With no name the box takes one file.
        $any = $drill('files', ['kind' => 'file']);
        $this->assertSame('matches', $any['status'], (string) $any['error']);
        $this->assertStringStartsWith('private/', $any['result']['item']);

        // The original changed, then it is gone. The drill says so and changes nothing on this box.
        file_put_contents($root.'/letters/plan.txt', 'A new plan.');
        $this->assertSame(['differs', 'changed'], [($r = $drill('files', ['kind' => 'file', 'table' => 'private/letters/plan.txt']))['status'], $r['result']['original']]);
        $this->assertSame('A new plan.', file_get_contents($root.'/letters/plan.txt'));
        unlink($root.'/letters/plan.txt');
        $this->assertSame('gone', $drill('files', ['kind' => 'file', 'table' => 'private/letters/plan.txt'])['result']['original']);
        $this->assertSame([], glob($this->dir.'/drill/*') ?: []);
        $this->assertSame('private/letters/plan.txt', app(NodeCopyDrill::class)->history()[0]['table']);

        // One part of the chat comes back and equals the backup on this box.
        $part = $drill('matrix', ['kind' => 'part', 'table' => 'matrix/events.jsonl.gz']);
        $this->assertSame('matches', $part['status'], (string) $part['error']);
        $this->assertSame(hash_file('sha256', $chat.'/matrix/events.jsonl.gz'), $part['result']['sha256']);

        // A wrong key, a name that is not there and an item of another kind are refused in words.
        $this->assertSame('failed', $drill('files', ['kind' => 'file', 'table' => 'private/picture.bin', 'key' => 'not-the-key-of-this-node-000000'])['status']);
        $this->assertSame('failed', $drill('files', ['kind' => 'file', 'table' => 'private/../secret'])['status']);
        $this->assertSame('failed', $drill('files', ['kind' => 'table', 'table' => 'users'])['status']);

        // The drill at the console uses the key of the box and prints no name of a file.
        $this->artisan('node:care-run', ['--drill' => $copies['files']->id, '--item' => 'private/picture.bin'])
            ->expectsOutputToContain('matches the original')->doesntExpectOutputToContain('picture.bin')->assertSuccessful();
        $this->artisan('node:care-run', ['--drill' => $copies['people']->id, '--item' => 'personal_notes', '--person' => 'ana@example.test'])->assertSuccessful();

        // The owner takes the files off. The next run sends the new backup of people only.
        $this->actingAs($ana)->postJson('/settings/node-care/homes', ['link_id' => $link->id, 'kinds' => ['people']])->assertOk()
            ->assertJsonPath('copies.homes.0.kinds', ['people']);
        $this->travel(2)->hours();
        $this->backupWithFiles();
        app(PeopleBackup::class)->dump(app(BackupStore::class)->open('people'));
        $this->assertSame(1, app(NodeCopies::class)->runDue(60)['confirmed']);
        $this->assertSame(1, DB::table('node_copies')->where('kind', 'files')->count());
    }

    // ── W-0668: copies, on the copy home ────────────────────────────────────────────────────

    /** The other node sends one whole copy here: begin, sealed chunks, finish. Returns the finish answer. */
    private function sendCopyHere(array $oak, object $link, string $wire, int $chunks, array $opt = []): TestResponse
    {
        $key = NodeCopyPack::copyKey((string) BackupSeal::keyFromText('oak-backup-key-never-sent-0003'), $wire);
        $this->deliver($oak, self::COPY, ['type' => 'begin', 'copy' => $wire, 'link' => $link->wire_id, 'chunks' => $chunks, 'bytes' => $chunks * 1100])
            ->assertOk()->assertJsonPath('state', 'ready');
        for ($i = 0; $i < $chunks; $i++) {
            $sealed = NodeCopyPack::seal($key, $wire, $i, $i === $chunks - 1, str_repeat('Oak data '.$i, 100));
            $this->deliver($oak, self::COPY, ['type' => 'chunk', 'copy' => $wire, 'idx' => $i, 'sha256' => hash('sha256', $sealed), 'data' => base64_encode($sealed)])
                ->assertOk()->assertJsonPath('state', 'held');
        }

        return $this->deliver($oak, self::COPY, ['type' => 'finish', 'copy' => $wire, 'chunks' => $chunks]);
    }

    public function test_the_copy_home_keeps_its_limit_and_removes_the_oldest(): void
    {
        $kim = $this->person('kim@example.test', true);
        $oak = $this->otherNode('Oak node');
        $link = $this->linkTo($oak, ['storage']);
        $this->actingAs($kim)->postJson('/settings/node-care/hold', ['keep' => 2])->assertOk();
        app('auth')->forgetGuards();
        config(['node_care.copies.space_bytes' => 20000]);

        $wires = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $this->sendCopyHere($oak, $link, $wires[0], 3)->assertOk()->assertJsonPath('state', 'confirmed');
        $this->travel(1)->hours();
        $this->sendCopyHere($oak, $link, $wires[1], 3)->assertOk()->assertJsonPath('removed', []);
        $this->travel(1)->hours();
        // A third copy is kept; the oldest goes, and the answer names it.
        $this->sendCopyHere($oak, $link, $wires[2], 3)->assertOk()->assertJsonPath('removed', [$wires[0]]);
        $this->assertSame('removed', DB::table('node_copy_holdings')->where('wire_id', $wires[0])->value('status'));
        $this->assertDirectoryDoesNotExist($this->dir.'/held/held/'.$wires[0]);
        $this->assertDirectoryExists($this->dir.'/held/held/'.$wires[2]);

        // A copy larger than the space is refused.
        $this->deliver($oak, self::COPY, ['type' => 'begin', 'copy' => (string) Str::uuid(), 'link' => $link->wire_id, 'chunks' => 30, 'bytes' => 30000])
            ->assertStatus(507)->assertJsonPath('state', 'full');
        // A copy that needs room removes the oldest complete copy first.
        $this->deliver($oak, self::COPY, ['type' => 'begin', 'copy' => (string) Str::uuid(), 'link' => $link->wire_id, 'chunks' => 15, 'bytes' => 15000])
            ->assertOk()->assertJsonPath('removed', [$wires[1]]);

        // The same chunk twice is stored once.
        $wire = $wires[2];
        $again = random_bytes(64);
        foreach ([1, 2] as $time) {
            $this->deliver($oak, self::COPY, ['type' => 'chunk', 'copy' => $wire, 'idx' => 0, 'sha256' => hash('sha256', $again), 'data' => base64_encode($again)])
                ->assertOk()->assertJsonPath('state', 'held');
        }
        $holding = DB::table('node_copy_holdings')->where('wire_id', $wire)->first();
        $this->assertSame(3, (int) $holding->have);
        $this->assertSame($again, file_get_contents($this->dir.'/held/held/'.$wire.'/0.bin'));
        $this->assertSame(3, DB::table('node_copy_held_chunks')->where('holding_id', $holding->id)->count());

        // Another linked node cannot read or delete a copy of Oak.
        $ash = $this->otherNode('Ash node');
        $this->linkTo($ash, ['storage']);
        $this->deliver($ash, self::COPY, ['type' => 'fetch', 'copy' => $wire, 'idx' => 0])->assertOk()->assertJsonPath('state', 'missing');
        $this->deliver($ash, self::COPY, ['type' => 'drop', 'copy' => $wire])->assertForbidden();
        $this->assertSame('complete', DB::table('node_copy_holdings')->where('wire_id', $wire)->value('status'));
        // Oak reads its chunk back as it sent it.
        $this->deliver($oak, self::COPY, ['type' => 'fetch', 'copy' => $wire, 'idx' => 0])->assertOk()->assertJsonPath('state', 'chunk');

        // The page of the operator lists what this node keeps for others.
        $data = $this->actingAs($kim)->getJson('/settings/node-care/data')->assertOk()->json();
        $this->assertSame(2, $data['hold_settings']['keep']);
        $this->assertNotEmpty($data['held']);
    }

    public function test_the_copy_home_counts_the_copies_of_each_kind_apart(): void
    {
        $this->person('kim@example.test', true);
        $oak = $this->otherNode('Oak node');
        $link = $this->linkTo($oak, ['storage']);
        config(['node_care.copies.keep' => 2, 'node_care.copies.space_bytes' => 20000]);
        $send = function (string $series, int $chunks) use ($oak, $link): array {
            $wire = (string) Str::uuid();
            $key = NodeCopyPack::copyKey((string) BackupSeal::keyFromText('oak-backup-key-never-sent-0003'), $wire);
            $begin = $this->deliver($oak, self::COPY, ['type' => 'begin', 'copy' => $wire, 'link' => $link->wire_id, 'chunks' => $chunks, 'bytes' => $chunks * 1100, 'series' => $series]);
            for ($i = 0; $begin->json('state') === 'ready' && $i < $chunks; $i++) {
                $sealed = NodeCopyPack::seal($key, $wire, $i, $i === $chunks - 1, str_repeat('Oak data '.$i, 100));
                $this->deliver($oak, self::COPY, ['type' => 'chunk', 'copy' => $wire, 'idx' => $i, 'sha256' => hash('sha256', $sealed), 'data' => base64_encode($sealed)])->assertOk();
            }
            $end = $begin->json('state') === 'ready' ? $this->deliver($oak, self::COPY, ['type' => 'finish', 'copy' => $wire, 'chunks' => $chunks]) : null;
            $this->travel(1)->hours();

            return ['wire' => $wire, 'begin' => $begin->json(), 'removed' => array_merge($begin->json('removed') ?? [], $end?->json('removed') ?? [])];
        };
        $files = $send('files', 3);
        $people = [$send('people', 2), $send('people', 2)];
        // A third copy of people pushes out the first copy of people. The files stay.
        $this->assertSame([$people[0]['wire']], $send('people', 2)['removed']);
        $this->assertSame('complete', DB::table('node_copy_holdings')->where('wire_id', $files['wire'])->value('status'));
        // A chat copy that needs room takes it from a kind with two copies, never the only copy of the files.
        $this->assertSame([$people[1]['wire']], $send('matrix', 12)['removed']);
        // A copy that cannot fit is refused, and no copy is removed for it.
        $refused = $send('people', 14);
        $this->assertSame('full', $refused['begin']['state']);
        $this->assertSame([], $refused['removed']);
        $this->assertSame(1, DB::table('node_copy_holdings')->where('series', 'people')->where('status', 'complete')->count());
        $this->assertSame('complete', DB::table('node_copy_holdings')->where('wire_id', $files['wire'])->value('status'));
        // A kind this box does not know is refused.
        $this->assertSame('invalid', $send('other', 1)['begin']['state']);
    }

    // ── The routes refuse what a hostile node sends ─────────────────────────────────────────

    public function test_the_routes_refuse_no_signature_a_wrong_signature_an_ended_link_and_a_replay(): void
    {
        $this->person('kim@example.test', true);
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $link = $this->linkTo($oak, ['storage', 'calendar']);
        $ask = ['type' => 'ask', 'wire' => (string) Str::uuid(), 'link' => $link->wire_id, 'contact' => 'ana@example.test'];
        $begin = ['type' => 'begin', 'copy' => (string) Str::uuid(), 'link' => $link->wire_id, 'chunks' => 1, 'bytes' => 100];

        foreach ([[self::WATCH, $ask, 'POST'], [self::COPY, $begin, 'POST'], [self::CHECK.'?wire='.Str::uuid(), [], 'GET']] as [$path, $body, $method]) {
            // No signature.
            $this->deliver($oak, $path, $body, ['method' => $method, 'unsigned' => true])->assertUnauthorized();
            // A signature by another key under Oak's name.
            $this->deliver($oak, $path, $body, ['method' => $method, 'secret' => $pine['secret']])->assertUnauthorized();
        }
        $this->assertSame(0, DB::table('node_watches')->count());
        $this->assertSame(0, DB::table('node_copy_holdings')->count());
        $this->assertGreaterThan(0, DB::table('peer_refusals')->where('server_id', $oak['server_id'])->where('reason', 'bad_signature')->count());

        // A replay in the second signed form is refused; the first one counted once.
        $nonce = bin2hex(random_bytes(16));
        $this->deliver($oak, self::WATCH, $ask, ['v2' => true, 'nonce' => $nonce])->assertOk()->assertJsonPath('state', 'pending');
        $this->deliver($oak, self::WATCH, $ask, ['v2' => true, 'nonce' => $nonce])->assertUnauthorized();
        $nonce = bin2hex(random_bytes(16));
        $this->deliver($oak, self::COPY, $begin, ['v2' => true, 'nonce' => $nonce])->assertOk();
        $this->deliver($oak, self::COPY, $begin, ['v2' => true, 'nonce' => $nonce])->assertUnauthorized();
        $this->assertSame(2, (int) DB::table('peer_refusals')->where('reason', 'replayed')->sum('count'));
        // The same message again in a fresh signature changes nothing.
        $this->deliver($oak, self::WATCH, $ask)->assertOk()->assertJsonPath('state', 'pending');
        $this->assertSame(1, DB::table('node_watches')->count());
        $this->assertSame(1, DB::table('node_copy_holdings')->count());

        // An ended link: a new ask and a new copy are refused and recorded; a chunk of the copy begun before is refused.
        DB::table('peer_links')->where('id', $link->id)->update(['status' => 'ended']);
        $this->deliver($oak, self::WATCH, ['type' => 'ask', 'wire' => (string) Str::uuid(), 'link' => $link->wire_id, 'contact' => 'ana@example.test'])
            ->assertForbidden()->assertJsonPath('state', 'refused_link');
        $this->deliver($oak, self::COPY, ['type' => 'begin', 'copy' => (string) Str::uuid(), 'link' => $link->wire_id, 'chunks' => 1, 'bytes' => 100])->assertForbidden();
        $sealed = random_bytes(64);
        $this->deliver($oak, self::COPY, ['type' => 'chunk', 'copy' => $begin['copy'], 'idx' => 0, 'sha256' => hash('sha256', $sealed), 'data' => base64_encode($sealed)])
            ->assertForbidden();
        $this->assertGreaterThanOrEqual(2, (int) DB::table('peer_refusals')->where('server_id', $oak['server_id'])->where('reason', 'refused_entry')->sum('count'));
        // The watch on the ended link ends at the next check, and no check goes out for it.
        DB::table('node_watches')->update(['status' => 'active', 'notify_user_id' => DB::table('users')->value('id'), 'next_check_at' => now()]);
        $this->assertSame(1, app(NodeWatches::class)->checkDue()['ended']);
        $this->assertSame(0, $this->checksSent());
    }
}
