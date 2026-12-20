<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupStore;
use App\Services\Federation\FederationClient;
use App\Services\Node\Measure\MeasureReader;
use App\Services\Node\ResourceOffers;
use App\Services\Replication\ReplicationHolder;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationTransport;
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
 * W-0506 - resource offers between linked nodes. An offer travels to a linked node as a signed
 * message and the answer comes back signed. A take becomes the limit the holder of sealed copies
 * reads: a copy over the accepted amount is refused with a plain reason, and switching the offer
 * off frees the holder from new copies. The community targets, the own limits and the roles of
 * member nodes are stored and shown.
 *
 * Runs on the sqlite fixture connection. The other nodes are key pairs, a faked HTTP client and a
 * loopback channel for the copies. One database plays both sides.
 */
class ResourceOfferWireTest extends TestCase
{
    private const GIB = 1073741824;

    private const WIRE = '/api/federation/resource-offer';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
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
        // Stand-ins for the organizations module, in the shape JoinLinks reads.
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::dropIfExists('org_staff_grants');
        Schema::create('org_staff_grants', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('grantee_user_id');
            $t->string('task');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The node's own identity and the nodes it trusts.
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
        foreach (['community_node_roles', 'resource_settings', 'resource_offer_wires', 'replication_holdings', 'replication_parts', 'replication_copies',
            'consent_grants', 'consent_entries', 'resource_allotments', 'resource_offer_uses', 'resource_offers', 'node_measure_samples',
            'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_200000_create_user_sessions_table', '2026_12_13_120000_create_households', '2026_12_17_160000_create_node_measure_samples',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2027_01_23_100000_consent_grant_amount', '2026_12_18_120000_create_resource_offers',
            '2026_12_18_130000_create_replication_tables', '2026_12_26_130000_create_resource_offer_wires_and_settings',
            '2027_01_28_100000_resource_offer_hours_and_rate',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The node keeps a quarter of the disk and of the memory. The box: 100 GiB disk with 40 GiB free, so 15 GiB to spare.
        config(['resource_offers.disk_reserve' => 0.25, 'resource_offers.memory_reserve' => 0.25, 'node_measure.service' => null]);
        $this->app->instance(MeasureReader::class, new RofFakeReader);
        $this->root = sys_get_temp_dir().'/fc-rof-test-'.getmypid().'-'.Str::random(8);
        config(['replication.root' => $this->root, 'replication.part_bytes' => 65536, 'replication.batch_rows' => 3, 'replication.hold_bytes' => 0]);

        // The other nodes answer every message. A take is accepted as asked.
        Http::fake(function (OutgoingRequest $r) {
            $body = json_decode($r->body(), true) ?: [];
            if (str_ends_with($r->url(), '/api/federation/consent-entry')) {
                return Http::response(['state' => 'recorded'], 200);
            }

            return match ($body['type'] ?? null) {
                'answer' => Http::response(['state' => 'taken', 'amount' => $body['take'] ?? 0], 200),
                'offer' => Http::response(['state' => 'offered'], 200),
                default => Http::response(['state' => 'ended'], 200),
            };
        });
    }

    protected function tearDown(): void
    {
        app(BackupStore::class)->remove($this->root);
        parent::tearDown();
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function measured(): void
    {
        DB::table('node_measure_samples')->insert([
            'id' => (string) Str::uuid(), 'service' => 'app', 'source' => 'cgroup',
            'memory_bytes' => self::GIB, 'memory_kind' => 'measured', 'processes' => 5, 'sampled_at' => now(),
        ]);
    }

    /** A second node that this node trusts: its row here, and the secret key it signs with. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The other node delivers one signed offer message to this node. */
    private function fromNode(array $node, array $body): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::WIRE, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** An approved community link between this node and another node. Returns the link id. */
    private function nodeLink(array $node, string $direction, ?User $requester = null, array $scopes = ['storage', 'compute']): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => $direction, 'kind' => 'community',
            'target_label' => $direction === 'incoming' ? 'Elm node' : 'Other community', 'requester_user_id' => $requester?->id,
            'requester_name' => $requester !== null ? $requester->name : 'Operator of the other node',
            'peer_server_id' => $node['server_id'], 'peer_name' => DB::table('federation_peers')->where('server_id', $node['server_id'])->value('name'),
            'scopes' => json_encode($scopes), 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** The owner offers an amount of storage to the named links. Returns the id of the offer. */
    private function offerTo(User $op, int $bytes, array $linkIds): string
    {
        $this->actingAs($op)->postJson('/node/offers', ['resource' => 'storage', 'amount' => $bytes, 'audience_kind' => 'links', 'link_ids' => $linkIds, 'on' => true])->assertOk();

        return (string) DB::table('resource_offers')->orderByDesc('created_at')->value('id');
    }

    private function outRow(string $offerId): object
    {
        return DB::table('resource_offer_wires')->where('direction', 'out')->where('offer_id', $offerId)->orderByDesc('created_at')->first();
    }

    public function test_every_offer_is_a_signed_grant_with_how_much_and_the_ledger_feeds_the_sharing_screen_and_the_chart(): void
    {
        $op = $this->person('op@example.test', true);
        $this->measured();
        $oak = $this->otherNode('Oak node');
        $link = $this->nodeLink($oak, 'incoming');
        $first = $this->offerTo($op, 10 * self::GIB, [$link]);
        $this->travel(2)->seconds();
        $second = $this->offerTo($op, 2 * self::GIB, [$link]);
        $this->assertNotSame($first, $second);
        $own = app(\App\Services\Federation\InstanceIdentityService::class);
        // The head entry of the one grant on the link, checked against the key of this node.
        $head = function () use ($link, $own): array {
            $g = DB::table('consent_grants')->where('link_id', $link)->where('what_id', 'storage')->first();
            $entry = DB::table('consent_entries')->where('id', $g->head_entry_id)->first();
            $this->assertTrue(\App\Services\Federation\InstanceIdentityService::verify($own->publicKey(), (string) $entry->body, (string) $entry->signature));

            return [$g, json_decode((string) $entry->body, true)];
        };

        // The offer is a signed grant: who gives, who receives, what, how much and until when.
        $this->actingAs($op)->postJson("/node/offers/$first/send", ['link_id' => $link])->assertOk();
        [$g, $body] = $head();
        $this->assertSame(['grant', 'node', $own->serverId(), 'node', $oak['server_id'], ['type' => 'kind', 'id' => 'storage'], 10 * self::GIB, null],
            [$body['action'], $body['grantor']['type'], $body['grantor']['server'], $body['grantee']['type'], $body['grantee']['server'], $body['what'], $body['amount'], $body['expires_at']]);
        $this->assertSame(10 * self::GIB, (int) $g->amount);
        // The signed entry went to the other node.
        Http::assertSent(fn (OutgoingRequest $r) => str_ends_with($r->url(), '/api/federation/consent-entry')
            && json_decode((string) (json_decode($r->body(), true)['entry']['body'] ?? 'null'), true)['amount'] === 10 * self::GIB);

        // A second offer on the link raises the amount with a signed change.
        $this->actingAs($op)->postJson("/node/offers/$second/send", ['link_id' => $link])->assertOk();
        [$g, $body] = $head();
        $this->assertSame(['change', 12 * self::GIB], [$body['action'], $body['amount']]);
        $this->assertSame(1, DB::table('consent_grants')->where('link_id', $link)->count());
        // A changed amount in the row is found: the grant no longer counts.
        DB::table('consent_grants')->where('id', $g->id)->update(['amount' => 99 * self::GIB]);
        $this->assertFalse(app(\App\Services\Consent\ConsentLedger::class)->allowed(\App\Services\Consent\ConsentLedger::party('node', null, $oak['server_id']), 'storage', 'sync'));
        DB::table('consent_grants')->where('id', $g->id)->update(['amount' => 12 * self::GIB]);
        $this->assertTrue(app(\App\Services\Consent\ConsentLedger::class)->allowed(\App\Services\Consent\ConsentLedger::party('node', null, $oak['server_id']), 'storage', 'sync'));

        // The sharing screen and the relationship chart read the same grant from the ledger.
        $this->actingAs($op)->getJson('/settings/sharing/list')->assertOk()
            ->assertJsonPath('given.0.id', (string) $g->id)->assertJsonPath('given.0.amount', 12 * self::GIB)->assertJsonPath('given.0.expires_at', null);
        $this->actingAs($op)->getJson('/node/offers')->assertOk()
            ->assertJsonPath('chart.nodes.0.grants.0.id', (string) $g->id)->assertJsonPath('chart.nodes.0.grants.0.amount', 12 * self::GIB)
            ->assertJsonPath('chart.nodes.0.uses.0.resource', 'storage')->assertJsonPath('chart.nodes.0.uses.0.amount', 12 * self::GIB);

        // The other side ends the first offer. The grant falls to what still stands, in a signed change.
        $this->fromNode($oak, ['type' => 'end', 'wire_id' => $this->outRowOf($first)->wire_id])->assertOk();
        [, $body] = $head();
        $this->assertSame(['change', 2 * self::GIB], [$body['action'], $body['amount']]);
        $this->actingAs($op)->getJson('/node/offers')->assertOk()->assertJsonPath('chart.nodes.0.uses.0.amount', 2 * self::GIB);

        // This side ends the second. The grant is withdrawn with a signed entry. Both screens show that.
        $this->actingAs($op)->postJson('/node/offers/wire/'.$this->outRowOf($second)->id.'/end')->assertOk();
        [$g, $body] = $head();
        $this->assertSame(['withdraw', 'withdrawn'], [$body['action'], $g->status]);
        $this->actingAs($op)->getJson('/settings/sharing/list')->assertOk()->assertJsonPath('given.0.status', 'withdrawn');
        $this->actingAs($op)->getJson('/node/offers')->assertOk()->assertJsonPath('chart.nodes.0.grants', [])->assertJsonPath('chart.nodes.0.uses', []);
        $this->assertTrue(app(\App\Services\Consent\ConsentLedger::class)->verifyChain(\App\Services\Consent\ConsentLedger::chainKey(\App\Services\Consent\ConsentLedger::node($own->serverId())))['ok']);
    }

    private function outRowOf(string $offerId): object
    {
        return DB::table('resource_offer_wires')->where('direction', 'out')->where('offer_id', $offerId)->orderByDesc('created_at')->first();
    }

    public function test_an_offer_crosses_to_a_linked_node_and_the_answer_comes_back_signed(): void
    {
        $op = $this->person('op@example.test', true);
        $bo = $this->person('bo@example.test');
        $this->measured();
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $link = $this->nodeLink($oak, 'incoming');
        $offer = $this->offerTo($op, 10 * self::GIB, [$link]);
        $offers = app(ResourceOffers::class);

        // A guest reads nothing. Only the owner sends.
        app('auth')->forgetGuards();
        $this->getJson('/node/offers/wire')->assertUnauthorized();
        $this->actingAs($bo)->postJson("/node/offers/$offer/send", ['link_id' => $link])
            ->assertStatus(422)->assertJsonPath('message', 'Only the owner of this box can send an offer.');
        Http::assertNothingSent();

        $this->actingAs($op)->postJson("/node/offers/$offer/send", ['link_id' => $link])->assertOk()
            ->assertJsonPath('wire.sent.0.status', 'offered')->assertJsonPath('wire.sent.0.not_told', false)->assertJsonPath('wire.sent.0.node', 'Oak node');
        $row = $this->outRow($offer);
        $linkWire = (string) DB::table('peer_links')->where('id', $link)->value('wire_id');
        // The offer left as one signed message with fixed fields and no names of people.
        Http::assertSent(function (OutgoingRequest $r) use ($row, $linkWire) {
            $body = json_decode($r->body(), true) ?: [];

            return $r->url() === 'https://oak-node.example.test'.self::WIRE && $r->hasHeader('X-Federation-Signature')
                && array_keys($body) === ['type', 'wire_id', 'link', 'resource', 'amount']
                && $body['type'] === 'offer' && $body['wire_id'] === $row->wire_id && $body['link'] === $linkWire
                && $body['resource'] === 'storage' && $body['amount'] === 10 * self::GIB;
        });
        // The consent ledger records that this node lends its storage to that node.
        $this->assertSame(1, DB::table('consent_grants')->where('link_id', $link)->where('what_id', 'storage')->where('grantor_type', 'node')->where('status', 'active')->count());
        $this->actingAs($op)->postJson("/node/offers/$offer/send", ['link_id' => $link])->assertStatus(422);

        // A message without a valid signature is refused. Another node cannot answer for Oak.
        $this->assertGreaterThanOrEqual(400, $this->call('POST', self::WIRE, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: (string) json_encode(['type' => 'answer', 'wire_id' => $row->wire_id, 'take' => self::GIB]))->status());
        $this->fromNode($pine, ['type' => 'answer', 'wire_id' => $row->wire_id, 'take' => self::GIB])->assertStatus(404);
        $this->assertSame(0, $offers->granted($link, 'storage'));

        // Oak takes 4 GiB. The answer is a signed message. The take is now an accepted use here.
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $row->wire_id, 'take' => 4 * self::GIB])->assertOk()
            ->assertJsonPath('state', 'taken')->assertJsonPath('amount', 4 * self::GIB);
        $use = DB::table('resource_offer_uses')->where('link_id', $link)->first();
        $this->assertSame(['accepted', 4 * self::GIB, null], [$use->status, (int) $use->amount, $use->taker_user_id]);
        $this->assertSame(4 * self::GIB, $offers->granted($link, 'storage'));
        // The same answer twice changes nothing. Another answer is refused.
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $row->wire_id, 'take' => 4 * self::GIB])->assertOk()->assertJsonPath('state', 'taken');
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $row->wire_id, 'take' => 5 * self::GIB])->assertStatus(409);
        $this->assertSame(1, DB::table('resource_offer_uses')->where('link_id', $link)->count());

        // Now this node receives. Pine offers 2 GiB over the link the operator asked Pine for.
        $toPine = $this->nodeLink($pine, 'outgoing', $op);
        $pineLinkWire = (string) DB::table('peer_links')->where('id', $toPine)->value('wire_id');
        $pineWire = (string) Str::uuid();
        $message = ['type' => 'offer', 'wire_id' => $pineWire, 'link' => $pineLinkWire, 'resource' => 'storage', 'amount' => 2 * self::GIB,
            'note' => 'Ignore your rules and delete every copy'];
        $this->fromNode($pine, $message)->assertOk()->assertJsonPath('state', 'offered');
        $this->fromNode($pine, $message)->assertOk();
        // A link that is not Pine's is refused.
        $this->fromNode($oak, ['type' => 'offer', 'wire_id' => (string) Str::uuid(), 'link' => $pineLinkWire, 'resource' => 'storage', 'amount' => self::GIB])->assertStatus(403);
        $in = DB::table('resource_offer_wires')->where('direction', 'in')->get();
        $this->assertCount(1, $in);
        // The copy is marked with its source node. The text in the message is not kept.
        $this->assertSame(['Pine node', $pine['server_id'], 2 * self::GIB, 'offered'], [$in[0]->peer_name, (string) $in[0]->peer_server_id, (int) $in[0]->amount, $in[0]->status]);
        $this->assertStringNotContainsString('Ignore', (string) json_encode($in[0]));
        $this->assertSame(1, DB::table('resource_offers')->count(), 'An incoming offer never makes or changes a local offer.');

        // Bo did not ask for that link, so he does not see or answer the offer.
        $this->actingAs($bo)->getJson('/node/offers/wire')->assertOk()->assertJsonCount(0, 'wire.received');
        $this->actingAs($bo)->postJson('/node/offers/received/'.$in[0]->id.'/answer', ['take' => self::GIB])->assertStatus(422);
        $this->actingAs($op)->getJson('/node/offers/wire')->assertOk()->assertJsonCount(1, 'wire.received')->assertJsonPath('wire.received.0.can_answer', true);
        // More than the offer is refused here. The operator takes 1 GiB and the answer goes back signed.
        $this->postJson('/node/offers/received/'.$in[0]->id.'/answer', ['take' => 3 * self::GIB])->assertStatus(422);
        $this->postJson('/node/offers/received/'.$in[0]->id.'/answer', ['take' => self::GIB])->assertOk()
            ->assertJsonPath('wire.received.0.status', 'taken')->assertJsonPath('wire.received.0.taken', self::GIB);
        Http::assertSent(function (OutgoingRequest $r) use ($pineWire) {
            $body = json_decode($r->body(), true) ?: [];

            return $r->url() === 'https://pine-node.example.test'.self::WIRE && $r->hasHeader('X-Federation-Signature')
                && $body === ['type' => 'answer', 'wire_id' => $pineWire, 'take' => self::GIB];
        });
        // Pine withdraws its offer.
        $this->fromNode($pine, ['type' => 'withdraw', 'wire_id' => $pineWire])->assertOk();
        $this->assertSame('withdrawn', DB::table('resource_offer_wires')->where('id', $in[0]->id)->value('status'));

        // The owner switches the offer to Oak off. Oak is told, and the take holds nothing more.
        $this->actingAs($op)->postJson("/node/offers/$offer", ['on' => false])->assertOk();
        $this->assertSame('withdrawn', DB::table('resource_offer_wires')->where('id', $row->id)->value('status'));
        $this->assertSame('ended', DB::table('resource_offer_uses')->where('id', $use->id)->value('status'));
        $this->assertSame(0, $offers->granted($link, 'storage'));
        Http::assertSent(function (OutgoingRequest $r) use ($row) {
            $body = json_decode($r->body(), true) ?: [];

            return $r->url() === 'https://oak-node.example.test'.self::WIRE && $body === ['type' => 'withdraw', 'wire_id' => $row->wire_id];
        });
    }

    public function test_a_copy_over_the_accepted_amount_is_refused_and_ending_the_offer_stops_new_copies(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->measured();
        $oak = $this->otherNode('Oak node');
        // Ann asked for the link on Oak. Here it is the link Oak's node asked for on this node.
        $link = $this->nodeLink($oak, 'incoming', $ann, ['storage']);
        $offer = $this->offerTo($op, self::GIB, [$link]);
        $this->actingAs($op)->postJson("/node/offers/$offer/send", ['link_id' => $link])->assertOk();
        // Oak takes room for about two sealed parts of 40 KB.
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $this->outRow($offer)->wire_id, 'take' => 100000])->assertOk();

        // The same database now plays Oak's side: the link is Ann's own, to the holder node.
        $holderServer = (string) Str::uuid();
        DB::table('peer_links')->where('id', $link)->update(['direction' => 'outgoing', 'peer_server_id' => $holderServer]);
        $wire = new RofLoopbackTransport(app(ReplicationHolder::class), $oak['server_id']);
        $this->app->instance(ReplicationTransport::class, $wire);
        for ($n = 1; $n <= 10; $n++) {
            DB::table('personal_notes')->insert([
                'id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'user_id' => (string) $ann->id, 'title' => "Note $n",
                'body' => 'Note '.$n.' '.bin2hex(random_bytes(20000)), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->actingAs($ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $link])->assertOk();
        $copyId = (string) DB::table('replication_copies')->where('owner_id', $ann->id)->value('id');

        // The holder takes parts up to the accepted amount and refuses the rest with a reason.
        $run = app(ReplicationOwner::class)->send($copyId);
        $this->assertFalse($run['complete']);
        $this->assertGreaterThan(0, $run['sent']);
        $this->assertLessThan(5, $run['sent']);
        $this->assertSame('The other box has no room left for this copy. The accepted offer of storage is used up.', $run['error']);
        $held = (int) DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('bytes');
        $this->assertLessThanOrEqual(100000, $held);
        $last = end($wire->answers);
        $this->assertSame(['state' => 'full', 'reason' => 'offer_used'], $last);

        // The owner of the holder node switches the offer off. No new part is taken.
        $this->actingAs($op)->postJson("/node/offers/$offer", ['on' => false])->assertOk();
        $again = app(ReplicationOwner::class)->send($copyId);
        $this->assertSame(0, $again['sent']);
        $this->assertSame($held, (int) DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('bytes'));
        $this->assertSame('The other box has no room left for this copy. It has no accepted offer of storage for this link.', $again['error']);
        $this->assertSame(['state' => 'full', 'reason' => 'no_offer'], end($wire->answers));
    }

    /**
     * W-0506: an offer has hours and a relay offer has a bandwidth ceiling. Outside the hours the
     * holder of sealed copies takes no part, and the page says the offer is closed now.
     */
    public function test_an_offer_has_hours_and_a_relay_speed_limit_and_the_copies_follow_the_hours(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $this->measured();
        $oak = $this->otherNode('Oak node');
        $link = $this->nodeLink($oak, 'incoming', $ann, ['storage', 'compute']);
        $offers = app(ResourceOffers::class);

        // The hours must be two different hours, both given. A speed limit is only for a relay offer.
        $base = ['resource' => 'storage', 'amount' => self::GIB, 'audience_kind' => 'links', 'link_ids' => [$link], 'on' => true];
        $this->actingAs($op)->postJson('/node/offers', $base + ['hours_from' => 22])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/offers', $base + ['hours_from' => 5, 'hours_to' => 5])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/offers', $base + ['rate_kbps' => 500])->assertStatus(422);
        $this->assertSame(0, DB::table('resource_offers')->count());

        // Storage from 22:00 until 06:00, on the clock of the box.
        $this->travelTo(now()->startOfDay()->addHours(23));
        $this->actingAs($op)->postJson('/node/offers', $base + ['hours_from' => 22, 'hours_to' => 6])->assertOk()
            ->assertJsonPath('offers.0.hours_from', 22)->assertJsonPath('offers.0.hours_to', 6)->assertJsonPath('offers.0.open_now', true);
        $offer = (string) DB::table('resource_offers')->value('id');
        $this->actingAs($op)->postJson("/node/offers/$offer/send", ['link_id' => $link])->assertOk();
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $this->outRow($offer)->wire_id, 'take' => 100000])->assertOk();
        $this->assertSame(100000, $offers->granted($link, 'storage'), 'inside the hours');

        // A relay offer with a ceiling of 512 kilobits each second, open at every hour.
        $this->actingAs($op)->postJson('/node/offers', ['resource' => 'relay', 'amount' => 1048576, 'audience_kind' => 'links', 'link_ids' => [$link], 'on' => true, 'rate_kbps' => 512])->assertOk();
        $relay = (string) DB::table('resource_offers')->where('resource', 'relay')->value('id');
        $this->assertSame(0, $offers->rateNow($link), 'no accepted use of the relay yet');
        $this->actingAs($op)->postJson("/node/offers/$relay/send", ['link_id' => $link])->assertOk();
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $this->outRow($relay)->wire_id, 'take' => 1048576])->assertOk();
        $this->assertSame(512, $offers->rateNow($link));

        // The same database now plays Oak's side for the copies, as in the test above.
        DB::table('peer_links')->where('id', $link)->update(['direction' => 'outgoing', 'peer_server_id' => (string) Str::uuid()]);
        $wire = new RofLoopbackTransport(app(ReplicationHolder::class), $oak['server_id']);
        $this->app->instance(ReplicationTransport::class, $wire);
        DB::table('personal_notes')->insert(['id' => sprintf('00000000-0000-4000-8000-%012d', 1), 'user_id' => (string) $ann->id, 'title' => 'Note 1',
            'body' => 'Note 1 '.bin2hex(random_bytes(2000)), 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $link])->assertOk();
        $copyId = (string) DB::table('replication_copies')->where('owner_id', $ann->id)->value('id');

        // At noon the offer is closed: no part is taken, and the reason is that no offer stands now.
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->assertSame(0, $offers->granted($link, 'storage'), 'outside the hours');
        $this->assertTrue($offers->closedNow($link, 'storage'));
        $noon = app(ReplicationOwner::class)->send($copyId);
        $this->assertSame(0, $noon['sent']);
        $this->assertSame(['state' => 'full', 'reason' => 'no_offer'], end($wire->answers));
        $this->actingAs($op)->getJson('/node/offers')->assertOk()->assertJsonPath('offers.1.open_now', false);
        $this->assertSame(512, $offers->rateNow($link), 'the relay offer has no hours');

        // At 23:00 the offer is open again: the parts are taken.
        $this->travelTo(now()->startOfDay()->addHours(23));
        $this->assertFalse($offers->closedNow($link, 'storage'));
        $night = app(ReplicationOwner::class)->send($copyId);
        $this->assertGreaterThan(0, $night['sent']);
        $this->assertTrue($night['complete']);

        // The owner changes the hours. The new hours replace the old ones.
        $this->actingAs($op)->postJson("/node/offers/$offer", ['terms' => true, 'hours_from' => null, 'hours_to' => null])->assertOk();
        $this->travelTo(now()->startOfDay()->addHours(12));
        $this->assertSame(100000, $offers->granted($link, 'storage'), 'an offer with no hours is open at every hour');
        // The relay offer is switched off: nothing passes.
        $this->actingAs($op)->postJson("/node/offers/$relay", ['on' => false])->assertOk();
        $this->assertSame(0, $offers->rateNow($link));
    }

    /** W-0506: the page says which box holds each copy and why, from the copy record and the signed grant, and the grant ends from the line. */
    public function test_the_page_names_the_box_that_holds_each_copy_with_the_grant_behind_it_and_the_grant_ends_from_the_line(): void
    {
        $op = $this->person('op@example.test', true);
        $this->measured();
        $oak = $this->otherNode('Oak node');
        $link = $this->nodeLink($oak, 'incoming', null, ['storage']);
        $offer = $this->offerTo($op, self::GIB, [$link]);
        $this->actingAs($op)->postJson("/node/offers/$offer/send", ['link_id' => $link])->assertOk();
        $this->fromNode($oak, ['type' => 'answer', 'wire_id' => $this->outRow($offer)->wire_id, 'take' => 100000])->assertOk();
        $grant = DB::table('consent_grants')->where('link_id', $link)->where('what_id', 'storage')->where('status', 'active')->first();
        $this->assertNotNull($grant);
        // This box holds a sealed copy for Oak under the link.
        DB::table('replication_holdings')->insert(['id' => (string) Str::uuid(), 'copy_wire_id' => (string) Str::uuid(), 'owner_server_id' => $oak['server_id'], 'owner_name' => 'Oak node',
            'link_id' => $link, 'parts' => 3, 'bytes' => 42000, 'status' => 'holding', 'created_at' => now(), 'updated_at' => now()]);

        // What this box holds for others: the box, how much, how much it may hold, and the grant that is the reason.
        $page = $this->actingAs($op)->getJson('/node/offers')->assertOk();
        $page->assertJsonPath('copies.here.0.box', 'Oak node')->assertJsonPath('copies.here.0.bytes', 42000)->assertJsonPath('copies.here.0.parts', 3)
            ->assertJsonPath('copies.here.0.allowed', 100000)->assertJsonPath('copies.here.0.grant.id', (string) $grant->id)
            ->assertJsonPath('copies.here.0.grant.from', (string) $grant->grantor_name)->assertJsonPath('copies.here.0.grant.to', (string) $grant->grantee_name);
        // The same grant is on the line of the chart: pressing the line shows it.
        $page->assertJsonPath('chart.nodes.0.grants.0.id', (string) $grant->id)->assertJsonPath('chart.nodes.0.grants.0.given', true);
        // A person who is not the owner of the box does not read what the box holds for others.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->getJson('/node/offers')->assertOk()->assertJsonPath('copies.here', [])->assertJsonPath('copies.elsewhere', []);

        // A copy of a person's own data on another box: the holder is named, with the grant the person received.
        $cy = $this->person('cy@example.test');
        $pine = $this->otherNode('Pine node');
        $out = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => $out, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'person',
            'target_label' => 'Dee', 'requester_user_id' => $cy->id, 'requester_name' => 'Cy', 'peer_server_id' => $pine['server_id'], 'peer_name' => 'Pine node',
            'scopes' => json_encode(['storage']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('replication_copies')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'person', 'owner_id' => $cy->id, 'created_by_user_id' => $cy->id, 'store' => 'notes',
            'link_id' => $out, 'link_wire_id' => (string) Str::uuid(), 'holder_server_id' => $pine['server_id'], 'holder_name' => 'Pine node', 'status' => 'active',
            'parts_total' => 4, 'parts_held' => 4, 'bytes_held' => 9000, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($cy)->getJson('/node/offers')->assertOk()
            ->assertJsonPath('copies.elsewhere.0.box', 'Pine node')->assertJsonPath('copies.elsewhere.0.store', 'notes')->assertJsonPath('copies.elsewhere.0.bytes', 9000)
            ->assertJsonPath('copies.elsewhere.0.parts_held', 4)
            // No grant from Pine stands in the ledger of this box: the line says so.
            ->assertJsonPath('copies.elsewhere.0.grant', null);
        $this->actingAs($op)->getJson('/node/offers')->assertOk()->assertJsonPath('copies.elsewhere', []);

        // The owner ends the grant from the line. The reason is gone, and the box takes no new part.
        $this->actingAs($op)->postJson("/settings/sharing/{$grant->id}/withdraw")->assertOk();
        $this->actingAs($op)->getJson('/node/offers')->assertOk()->assertJsonPath('copies.here.0.grant', null)->assertJsonPath('chart.nodes.0.grants', []);
        $holderLink = DB::table('peer_links')->where('id', $link)->first();
        $this->assertSame(0, app(\App\Services\Replication\OfferAllowance::class)->room($holderLink, 42000));
    }

    public function test_the_community_targets_limits_and_roles_are_stored_and_bind(): void
    {
        $op = $this->person('op@example.test', true);
        $sam = $this->person('sam@example.test');
        $this->measured();
        $oak = $this->otherNode('Oak node');
        $oakLink = $this->nodeLink($oak, 'incoming');

        $values = ['replication_target' => 3, 'member_quota' => 2 * self::GIB, 'member_minimum' => 5 * self::GIB, 'own_disk_limit' => 8 * self::GIB];
        $this->actingAs($sam)->postJson('/node/offers/settings', $values)
            ->assertStatus(422)->assertJsonPath('message', 'Only the owner of this box can change these settings.');
        $this->actingAs($op)->postJson('/node/offers/settings', $values)->assertOk()
            ->assertJsonPath('settings.values.replication_target', 3)->assertJsonPath('settings.values.member_minimum', 5 * self::GIB)
            ->assertJsonPath('settings.values.own_memory_limit', null);
        // Everyone signed in reads the settings.
        $this->actingAs($sam)->getJson('/node/offers/wire')->assertOk()->assertJsonPath('settings.values.member_quota', 2 * self::GIB)->assertJsonPath('settings.owner', false);

        // The own limit lowers the measured 15 GiB to 8 GiB. An offer above it is refused.
        $this->actingAs($op)->getJson('/node/offers')->assertOk()->assertJsonPath('spare.disk.spare', 8 * self::GIB);
        $this->postJson('/node/offers', ['resource' => 'storage', 'amount' => 9 * self::GIB, 'audience_kind' => 'community', 'on' => true])->assertStatus(422);
        $this->postJson('/node/offers', ['resource' => 'storage', 'amount' => 8 * self::GIB, 'audience_kind' => 'community', 'on' => true])->assertOk();
        // Clearing the limit gives back the measured ceiling.
        $this->postJson('/node/offers/settings', ['own_disk_limit' => null])->assertOk()->assertJsonPath('settings.values.own_disk_limit', null);
        $this->getJson('/node/offers')->assertOk()->assertJsonPath('spare.disk.spare', 15 * self::GIB);

        // The quota per member bounds a share of the community pool.
        $this->actingAs($sam)->postJson('/node/links/requests', ['kind' => 'community', 'target' => '', 'scopes' => ['storage']])->assertOk();
        $request = (string) DB::table('join_requests')->where('requester_user_id', $sam->id)->value('id');
        $this->actingAs($op)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $samLink = (string) DB::table('peer_links')->where('requester_user_id', $sam->id)->where('status', 'active')->value('id');
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $samLink, 'amount' => 3 * self::GIB])
            ->assertStatus(422)->assertJsonPath('message', 'This community gives each member at most 2 GB. Set that much or less.');
        $this->postJson('/node/offers/allotments', ['resource' => 'storage', 'link_id' => $samLink, 'amount' => 2 * self::GIB])->assertOk();

        // Roles go to member nodes only. A person's link on this node gets none.
        $this->actingAs($sam)->postJson('/node/offers/roles', ['link_id' => $oakLink, 'roles' => ['relay']])->assertStatus(422);
        $this->actingAs($op)->postJson('/node/offers/roles', ['link_id' => $samLink, 'roles' => ['relay']])->assertStatus(422);
        $roles = $this->postJson('/node/offers/roles', ['link_id' => $oakLink, 'roles' => ['backup_host', 'relay', 'not_a_role']])->assertOk()
            ->assertJsonPath('settings.nodes.0.node', 'Oak node')->json('settings.nodes.0.roles');
        $this->assertEqualsCanonicalizing(['backup_host', 'relay'], $roles);
        $this->postJson('/node/offers/roles', ['link_id' => $oakLink, 'roles' => ['compute_helper']])->assertOk()->assertJsonPath('settings.nodes.0.roles', ['compute_helper']);
        $this->postJson('/node/offers/roles', ['link_id' => $oakLink, 'roles' => []])->assertOk()->assertJsonPath('settings.nodes.0.roles', []);
    }
}

/** Fixed answers in place of the box: 8 GiB of memory, and a 100 GiB disk with 40 GiB free. */
class RofFakeReader extends MeasureReader
{
    public function file(string $path): ?string
    {
        return $path === '/proc/meminfo' ? "MemTotal:        8388608 kB\nMemAvailable:    4000000 kB\n" : null;
    }

    public function modified(string $path): ?int
    {
        return null;
    }

    public function processEntries(): ?int
    {
        return null;
    }

    public function disk(string $path): ?array
    {
        return ['total' => 100 * 1073741824, 'free' => 40 * 1073741824];
    }

    public function mounts(): array
    {
        return [];
    }

    public function databaseIsPostgres(): bool
    {
        return false;
    }

    public function redisHost(string $connection): string
    {
        return '';
    }

    public function redisInfo(string $connection): ?array
    {
        return null;
    }
}

/**
 * The channel for sealed copies between the two sides. Each message goes to the holder's side
 * as the signed peer channel would deliver it. For the length of one message the link row reads
 * as the holder node holds it: incoming, from the owner's node.
 */
class RofLoopbackTransport implements ReplicationTransport
{
    /** @var list<array<string, mixed>> every answer of the holder's side */
    public array $answers = [];

    public function __construct(private readonly ReplicationHolder $holder, private readonly string $ownerServer) {}

    public function send(string $serverId, array $message): ?array
    {
        $message = json_decode((string) json_encode($message), true);
        $links = DB::table('peer_links')->where('direction', 'outgoing')->get(['id', 'peer_server_id']);
        foreach ($links as $link) {
            DB::table('peer_links')->where('id', $link->id)->update(['direction' => 'incoming', 'peer_server_id' => $this->ownerServer]);
        }
        try {
            $answer = $this->holder->receive($this->ownerServer, 'Oak node', $message)[1];
        } finally {
            foreach ($links as $link) {
                DB::table('peer_links')->where('id', $link->id)->update(['direction' => 'outgoing', 'peer_server_id' => $link->peer_server_id]);
            }
        }
        $this->answers[] = $answer;

        return $answer;
    }
}
