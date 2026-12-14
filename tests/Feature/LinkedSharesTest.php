<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\Households;
use App\Services\Mesh\GrantedRead;
use App\Services\Mesh\LinkedShareWire;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Lane linked-shares (W-0617) - shared calendars, notes and files seen from a linked node.
 *
 * Data leaves a node only when the link is approved, a live grant in the consent ledger covers the
 * item for the receiver, and the audience rule of the item allows it, checked at each read. The
 * other node is a key pair and a faked HTTP client. Runs on the sqlite fixture connection.
 */
class LinkedSharesTest extends TestCase
{
    private const JOIN_WIRE = '/api/federation/join-link';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign the answers.');
        }
        Schema::dropIfExists('users');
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
        Schema::dropIfExists('instance_settings');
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
        Schema::dropIfExists('federation_peers');
        Schema::create('federation_peers', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('server_id');
            $t->string('name')->nullable();
            $t->string('url')->nullable();
            $t->text('public_key')->nullable();
            $t->string('status')->default('discovered');
            $t->string('relation')->nullable();
            $t->text('metadata')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['linked_share_copies', 'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_110000_create_household_files', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_26_100000_create_linked_share_copies',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        Storage::fake((string) config('household.files.disk', 'local'));
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A second node that this node trusts: its row here, and the secret key it signs with. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair), 'url' => 'https://'.Str::slug($name).'.example.test'];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The other node posts one signed message to this node. */
    private function postFrom(array $node, string $path, array $body): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** The other node asks this node with one signed GET. */
    private function getFrom(array $node, string $path, array $query): TestResponse
    {
        $target = $path.'?'.http_build_query($query);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('GET', $target, $at, ''), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('GET', $target, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'HTTP_ACCEPT' => 'application/json',
        ]);
    }

    /** The other node opens an answer of this node: it checks the signature, then opens the sealed data with its own key. */
    private function openAs(array $node, array $envelope): array
    {
        $this->assertTrue(InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(), $envelope['payload'], $envelope['signature']));
        $doc = json_decode($envelope['payload'], true);
        $this->assertSame($node['server_id'], $doc['to']);
        $x = sodium_crypto_sign_ed25519_sk_to_curve25519($node['secret']);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($x, sodium_crypto_box_publickey_from_secretkey($x));
        $plain = sodium_crypto_box_seal_open(sodium_base642bin($doc['sealed'], SODIUM_BASE64_VARIANT_ORIGINAL), $pair);
        $this->assertIsString($plain);

        return json_decode($plain, true);
    }

    /** An answer as the other node seals it for this node. $signer is the node whose key signs it. */
    private function sealFrom(array $node, array $signer, string $link, string $what, ?string $id, string $nonce, array $data): array
    {
        $payload = (string) json_encode([
            'protocol' => LinkedShareWire::PROTOCOL, 'version' => LinkedShareWire::VERSION, 'server_id' => $node['server_id'],
            'to' => app(InstanceIdentityService::class)->serverId(), 'link' => $link, 'what' => $what, 'id' => $id, 'nonce' => $nonce,
            'issued_at' => now()->timestamp,
            'sealed' => InstanceIdentityService::sealTo(app(InstanceIdentityService::class)->publicKey(), (string) json_encode($data, self::JSON)),
        ], self::JSON);

        return ['protocol' => LinkedShareWire::PROTOCOL, 'version' => LinkedShareWire::VERSION, 'server_id' => $node['server_id'], 'payload' => $payload,
            'signature' => sodium_bin2base64(sodium_crypto_sign_detached($payload, $signer['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    private function grantOf(string $itemId): string
    {
        return (string) DB::table('consent_grants')->where('what_id', $itemId)->orderByDesc('created_at')->value('id');
    }

    private function kinds(array $items): array
    {
        $kinds = array_column($items, 'kind');
        sort($kinds);

        return $kinds;
    }

    /** A household of Ann with a calendar and an event, two notes and a file. Returns the ids. */
    private function household(User $ann): array
    {
        $h = (string) app(Households::class)->home($ann->id)->id;
        $ids = ['household' => $h, 'calendar' => (string) Str::uuid(), 'event' => (string) Str::uuid(), 'note' => (string) Str::uuid(), 'secret' => (string) Str::uuid(), 'file' => (string) Str::uuid()];
        DB::table('personal_calendars')->insert(['id' => $ids['calendar'], 'user_id' => $ann->id, 'household_id' => $h, 'name' => 'Family', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_events')->insert(['id' => $ids['event'], 'user_id' => $ann->id, 'calendar_id' => $ids['calendar'], 'title' => 'Dinner',
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHour(), 'all_day' => false, 'status' => 'confirmed', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ids['note'], 'Shopping', 'Milk and bread'], [$ids['secret'], 'Gift ideas', 'Not for the cousins']] as [$id, $title, $body]) {
            DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $ann->id, 'household_id' => $h, 'section' => 'note', 'title' => $title, 'body' => $body,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
        $path = "households/$h/{$ids['file']}";
        Storage::disk((string) config('household.files.disk', 'local'))->put($path, 'hello');
        DB::table('household_files')->insert(['id' => $ids['file'], 'household_id' => $h, 'user_id' => $ann->id, 'name' => 'plan.txt', 'mime' => 'text/plain',
            'bytes' => 5, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);

        return $ids;
    }

    public function test_items_shared_here_reach_the_linked_node_only_under_a_live_grant(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        $ids = $this->household($ann);
        Http::fake(['*' => Http::response(['state' => 'ok'], 200)]);

        // Kim on the Oak node asks to join Ann's household. Ann approves.
        $wire = (string) Str::uuid();
        $this->postFrom($oak, self::JOIN_WIRE, ['type' => 'request', 'wire_id' => $wire, 'kind' => 'household', 'target_ref' => 'ann@example.test',
            'requester_name' => 'Kim', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = (string) DB::table('join_requests')->where('wire_id', $wire)->value('id');
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $link = DB::table('peer_links')->where('wire_id', $wire)->first();
        $this->assertSame('active', $link->status);

        // Before any grant the answer is empty.
        app('auth')->forgetGuards();
        $first = $this->getFrom($oak, LinkedShareWire::PATH, ['link' => $wire, 'nonce' => Str::random(32)])->assertOk()->json();
        $this->assertSame([], $this->openAs($oak, $first)['items']);

        // A person outside the household does not share its things. The general sharing form does not take one item.
        $this->actingAs($cy)->postJson('/settings/linked-shares', ['link_id' => $link->id, 'kind' => 'note', 'item_id' => $ids['note']])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/sharing', ['link_id' => $link->id, 'what_type' => 'note', 'what_id' => $ids['note'], 'verbs' => ['read']])->assertStatus(422);
        $this->assertSame(0, DB::table('consent_grants')->count());

        // Ann shares the calendar, one note and the file with Kim. Each is one signed grant that names the item.
        foreach (['calendar', 'note', 'file'] as $kind) {
            $this->actingAs($ann)->postJson('/settings/linked-shares', ['link_id' => $link->id, 'kind' => $kind, 'item_id' => $ids[$kind]])->assertOk();
        }
        $this->assertSame(['cal', 'file', 'note'], DB::table('consent_grants')->orderBy('what_type')->pluck('what_type')->all());
        $this->actingAs($ann)->postJson('/settings/linked-shares', ['link_id' => $link->id, 'kind' => 'note', 'item_id' => $ids['note']])->assertStatus(422);
        // The grants went to the Oak node over the signed peer channel.
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === $oak['url'].'/api/federation/consent-entry' && $r->hasHeader('X-Federation-Signature'));

        // The Oak node asks what is shared with Kim. All three kinds arrive, and the event of the calendar. The other note does not.
        app('auth')->forgetGuards();
        $answer = $this->getFrom($oak, LinkedShareWire::PATH, ['link' => $wire, 'nonce' => Str::random(32)])->assertOk()->json();
        $items = $this->openAs($oak, $answer)['items'];
        $this->assertSame(['calendar', 'event', 'file', 'note'], $this->kinds($items));
        $this->assertNotContains($ids['secret'], array_column($items, 'id'));
        $byId = collect($items)->keyBy('id');
        $this->assertSame('Milk and bread', $byId[$ids['note']]['body']);
        $this->assertSame($ids['calendar'], $byId[$ids['event']]['parent']);
        $this->assertSame('plan.txt', $byId[$ids['file']]['title']);

        // The one check other lanes call says the same.
        $check = app(GrantedRead::class);
        $this->assertTrue($check->allows($oak['server_id'], $wire, 'note', $ids['note']));
        $this->assertTrue($check->allows($oak['server_id'], $wire, 'event', $ids['event']));
        $this->assertFalse($check->allows($oak['server_id'], $wire, 'note', $ids['secret']));
        $this->assertFalse($check->allows($pine['server_id'], $wire, 'note', $ids['note']));

        // The file bytes travel only with the check made again now.
        $file = $this->getFrom($oak, LinkedShareWire::FILE_PATH, ['link' => $wire, 'id' => $ids['file'], 'nonce' => Str::random(32)])->assertOk()->json();
        $data = $this->openAs($oak, $file);
        $this->assertSame('hello', base64_decode($data['content']));
        $this->assertSame(hash('sha256', 'hello'), $data['sha256']);

        // A trusted node with no link is refused. A request with no signature is refused.
        $this->getFrom($pine, LinkedShareWire::PATH, ['link' => $wire, 'nonce' => Str::random(32)])->assertStatus(403)->assertJsonPath('state', 'no_link');
        $this->getFrom($pine, LinkedShareWire::FILE_PATH, ['link' => $wire, 'id' => $ids['file'], 'nonce' => Str::random(32)])->assertStatus(403);
        $this->getJson(LinkedShareWire::PATH.'?'.http_build_query(['link' => $wire, 'nonce' => Str::random(32)]))->assertStatus(401);

        // Ann withdraws the note and the file. The next read leaves them out.
        $this->actingAs($ann)->postJson('/settings/sharing/'.$this->grantOf($ids['note']).'/withdraw')->assertOk();
        $this->actingAs($ann)->postJson('/settings/sharing/'.$this->grantOf($ids['file']).'/withdraw')->assertOk();
        app('auth')->forgetGuards();
        $after = $this->openAs($oak, $this->getFrom($oak, LinkedShareWire::PATH, ['link' => $wire, 'nonce' => Str::random(32)])->assertOk()->json())['items'];
        $this->assertSame(['calendar', 'event'], $this->kinds($after));
        $this->getFrom($oak, LinkedShareWire::FILE_PATH, ['link' => $wire, 'id' => $ids['file'], 'nonce' => Str::random(32)])->assertStatus(404)->assertJsonPath('state', 'not_shared');
        $this->assertFalse($check->allows($oak['server_id'], $wire, 'note', $ids['note']));

        // The calendar moves out of the household. Its grant no longer covers it.
        DB::table('personal_calendars')->where('id', $ids['calendar'])->update(['household_id' => null]);
        $this->assertFalse(app(GrantedRead::class)->allows($oak['server_id'], $wire, 'calendar', $ids['calendar']));
        DB::table('personal_calendars')->where('id', $ids['calendar'])->update(['household_id' => $ids['household']]);

        // Ann ends the link. Nothing more is read under it.
        $this->actingAs($ann)->postJson("/node/links/{$link->id}/end")->assertOk();
        app('auth')->forgetGuards();
        $this->getFrom($oak, LinkedShareWire::PATH, ['link' => $wire, 'nonce' => Str::random(32)])->assertStatus(403)->assertJsonPath('state', 'no_link');
        $this->assertFalse(app(GrantedRead::class)->allows($oak['server_id'], $wire, 'calendar', $ids['calendar']));
    }

    public function test_a_person_shares_their_own_calendar_and_note_under_a_person_link(): void
    {
        $oak = $this->otherNode('Oak node');
        $bo = $this->person('bo@example.test');
        Http::fake(['*' => Http::response(['state' => 'pending'], 200)]);
        $cal = (string) Str::uuid();
        $note = (string) Str::uuid();
        $other = (string) Str::uuid();
        DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $bo->id, 'name' => 'Work', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_notes')->insert(['id' => $note, 'user_id' => $bo->id, 'section' => 'note', 'title' => 'Plan', 'body' => 'Meet on Friday', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_notes')->insert(['id' => $other, 'user_id' => $bo->id, 'section' => 'note', 'title' => 'Diary', 'body' => 'Private', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        // Bo asks Kim on the Oak node for a link, and the Oak node approves it.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = DB::table('join_requests')->first();
        app('auth')->forgetGuards();
        $this->postFrom($oak, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $request->wire_id, 'decision' => 'approved', 'scopes' => ['calendar', 'datastore'], 'decided_by_name' => 'Kim'])->assertOk();
        $link = DB::table('peer_links')->first();

        // The form offers Bo his own calendar and notes, and the link to Kim.
        $pick = $this->actingAs($bo)->getJson('/settings/linked-shares')->assertOk()->json();
        $this->assertSame([(string) $link->id], array_column($pick['links'], 'id'));
        $this->assertContains($cal, array_column($pick['items']['calendar'], 'id'));
        $this->actingAs($bo)->postJson('/settings/linked-shares', ['link_id' => $link->id, 'kind' => 'calendar', 'item_id' => $cal, 'days' => 7])->assertOk();
        $this->actingAs($bo)->postJson('/settings/linked-shares', ['link_id' => $link->id, 'kind' => 'note', 'item_id' => $note])->assertOk();
        // The sharing page names the item.
        $this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->assertJsonCount(2, 'given');

        app('auth')->forgetGuards();
        $items = $this->openAs($oak, $this->getFrom($oak, LinkedShareWire::PATH, ['link' => $link->wire_id, 'nonce' => Str::random(32)])->assertOk()->json())['items'];
        $this->assertSame(['calendar', 'note'], $this->kinds($items));
        $this->assertNotContains($other, array_column($items, 'id'));

        // The grant for a week ends by itself. The next read leaves the calendar out.
        $this->travel(8)->days();
        $items = $this->openAs($oak, $this->getFrom($oak, LinkedShareWire::PATH, ['link' => $link->wire_id, 'nonce' => Str::random(32)])->assertOk()->json())['items'];
        $this->assertSame(['note'], $this->kinds($items));
    }

    public function test_items_a_linked_node_shares_show_here_marked_and_read_only_until_the_grant_ends(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $bo = $this->person('bo@example.test');
        $cal = (string) Str::uuid();
        $event = (string) Str::uuid();
        $note = (string) Str::uuid();
        $file = (string) Str::uuid();
        $grant = (string) Str::uuid();
        $start = now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z');
        $end = now()->addDay()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');
        // What the Oak node shares with Bo. The test changes it to stand for a grant that ended there.
        $shared = [
            ['kind' => 'calendar', 'id' => $cal, 'grant' => $grant, 'owner' => 'Kim', 'title' => 'Kim work'],
            ['kind' => 'event', 'id' => $event, 'parent' => $cal, 'grant' => $grant, 'owner' => 'Kim', 'title' => 'Lunch', 'starts_at' => $start, 'ends_at' => $end, 'all_day' => false, 'status' => 'confirmed'],
            ['kind' => 'note', 'id' => $note, 'grant' => (string) Str::uuid(), 'owner' => 'Kim', 'title' => 'Recipe', 'body' => '<b>Two</b> eggs'],
            ['kind' => 'file', 'id' => $file, 'grant' => (string) Str::uuid(), 'owner' => 'Kim', 'title' => 'menu.txt', 'mime' => 'text/plain', 'bytes' => 5],
            // An event of a calendar that is not shared, and a thing of an unknown kind, are left out.
            ['kind' => 'event', 'id' => (string) Str::uuid(), 'parent' => (string) Str::uuid(), 'title' => 'Hidden', 'starts_at' => $start, 'ends_at' => $end],
            ['kind' => 'command', 'id' => (string) Str::uuid(), 'title' => 'Delete everything'],
        ];
        $signer = $oak;
        $wire = null;
        Http::fake(function (OutgoingRequest $r) use (&$shared, &$signer, &$wire, $oak, $file) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if (str_contains($r->url(), LinkedShareWire::FILE_PATH)) {
                return Http::response($this->sealFrom($oak, $signer, (string) $q['link'], 'file', (string) $q['id'], (string) $q['nonce'],
                    ['id' => $file, 'name' => 'menu.txt', 'mime' => 'text/plain', 'bytes' => 5, 'sha256' => hash('sha256', 'hello'), 'content' => base64_encode('hello')]), 200);
            }
            if (str_contains($r->url(), LinkedShareWire::PATH)) {
                $this->assertSame($wire, $q['link']);

                return Http::response($this->sealFrom($oak, $signer, (string) $q['link'], 'list', null, (string) $q['nonce'], ['node' => 'Oak node', 'items' => $shared]), 200);
            }

            return Http::response(['state' => 'pending'], 200);
        });

        // Bo links to Kim on the Oak node.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = DB::table('join_requests')->first();
        $wire = (string) $request->wire_id;
        app('auth')->forgetGuards();
        $this->postFrom($oak, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $wire, 'decision' => 'approved', 'scopes' => ['calendar', 'datastore'], 'decided_by_name' => 'Kim'])->assertOk();
        $link = DB::table('peer_links')->first();

        // An answer signed with another node's key is refused, and nothing is kept.
        $signer = $pine;
        $this->actingAs($bo)->getJson('/workspace/linked-shares')->assertOk()->assertJsonCount(0, 'items')->assertJsonPath('failed.0.reason', 'signature');
        $this->assertSame(0, DB::table('linked_share_copies')->count());

        // The real answer. Bo sees the calendar, its event, the note and the file, each marked with the node and read-only.
        $signer = $oak;
        $items = $this->actingAs($bo)->postJson('/workspace/linked-shares/refresh')->assertOk()->json('items');
        $this->assertSame(['calendar', 'event', 'file', 'note'], $this->kinds($items));
        foreach ($items as $item) {
            $this->assertSame('Oak node', $item['node']);
            $this->assertTrue($item['read_only']);
            $this->assertSame('Kim', $item['owner']);
        }
        $byKind = collect($items)->keyBy('kind');
        // Text from the other node is data: the tags are gone.
        $this->assertSame('Two eggs', $byKind['note']['body']);
        $this->assertSame($cal, $byKind['event']['parent']);
        $this->actingAs($bo)->getJson('/workspace/linked-shares?kinds=note')->assertOk()->assertJsonCount(1, 'items');
        // The copies never become rows of this node.
        $this->assertSame(0, DB::table('personal_notes')->count());
        $this->assertSame(0, DB::table('personal_calendars')->count());
        $this->assertSame(0, DB::table('personal_events')->count());

        // The file is read from the Oak node when Bo opens it.
        $copy = (string) $byKind['file']['id'];
        $open = $this->actingAs($bo)->get("/workspace/linked-shares/files/$copy")->assertOk();
        $this->assertSame('hello', $open->getContent());
        // Another person here cannot open Bo's copy.
        $cy = $this->person('cy@example.test');
        $this->actingAs($cy)->get("/workspace/linked-shares/files/$copy")->assertNotFound();
        $this->actingAs($cy)->getJson('/workspace/linked-shares')->assertOk()->assertJsonCount(0, 'items');

        // Kim ends the grant of the note and the file on the Oak node. On the next read they are gone here.
        $shared = array_slice($shared, 0, 2);
        $this->travel(2)->minutes();
        $items = $this->actingAs($bo)->getJson('/workspace/linked-shares')->assertOk()->json('items');
        $this->assertSame(['calendar', 'event'], $this->kinds($items));
        $this->assertSame(0, DB::table('linked_share_copies')->whereIn('kind', ['note', 'file'])->count());

        // A grant this node holds as ended drops its copies at once, before any read.
        DB::table('consent_grants')->insert(['id' => $grant, 'link_id' => $link->id, 'link_wire_id' => $wire, 'grantor_side' => 'target', 'grantor_type' => 'person',
            'grantor_id' => null, 'grantor_server_id' => $oak['server_id'], 'grantor_name' => 'Kim', 'grantee_type' => 'person', 'grantee_id' => $bo->id,
            'grantee_server_id' => app(InstanceIdentityService::class)->serverId(), 'grantee_name' => 'Bo', 'what_type' => 'cal', 'what_id' => $cal,
            'verbs' => json_encode(['read']), 'status' => 'withdrawn', 'grantor_seq' => 1, 'head_entry_id' => (string) Str::uuid(), 'ended_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($bo)->getJson('/workspace/linked-shares')->assertOk()->assertJsonCount(0, 'items');

        // A grant this node holds as past its end date drops its copies too.
        DB::table('consent_grants')->where('id', $grant)->delete();
        $this->actingAs($bo)->postJson('/workspace/linked-shares/refresh')->assertOk()->assertJsonCount(2, 'items');
        DB::table('consent_grants')->insert(['id' => $grant, 'link_id' => $link->id, 'link_wire_id' => $wire, 'grantor_side' => 'target', 'grantor_type' => 'person',
            'grantor_id' => null, 'grantor_server_id' => $oak['server_id'], 'grantor_name' => 'Kim', 'grantee_type' => 'person', 'grantee_id' => $bo->id,
            'grantee_server_id' => app(InstanceIdentityService::class)->serverId(), 'grantee_name' => 'Bo', 'what_type' => 'cal', 'what_id' => $cal,
            'verbs' => json_encode(['read']), 'expires_at' => now()->subDay()->utc()->format('Y-m-d\TH:i:s\Z'), 'status' => 'active', 'grantor_seq' => 1,
            'head_entry_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($bo)->getJson('/workspace/linked-shares')->assertOk()->assertJsonCount(0, 'items');

        // The link ends here. Every copy under it is dropped.
        DB::table('consent_grants')->where('id', $grant)->delete();
        $this->actingAs($bo)->postJson('/workspace/linked-shares/refresh')->assertOk()->assertJsonCount(2, 'items');
        $this->actingAs($bo)->postJson("/node/links/{$link->id}/end")->assertOk();
        $this->actingAs($bo)->getJson('/workspace/linked-shares')->assertOk()->assertJsonCount(0, 'items');
        $this->assertSame(0, DB::table('linked_share_copies')->count());
    }
}
