<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Household\Households;
use App\Services\ProfileCard\ContactExchange;
use App\Services\ProfileCard\LinkProofs;
use App\Services\ProfileCard\ProofFetcher;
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
 * Lane profile-card (W-0679) - the profile card, its outside links and proofs, WebFinger, and the
 * contact exchange between two people on two linked nodes.
 *
 * The other node is simulated: it holds a real Ed25519 key pair, signs its messages the way the
 * peer channel does, and seals its handles to this node's key. What this node sends to it is
 * caught by a faked HTTP client and opened with the other node's key. No name is looked up and
 * nothing leaves the machine. Runs on the sqlite fixture connection.
 */
class ProfileCardTest extends TestCase
{
    private const WIRE = '/api/federation/contact-exchange';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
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
            $t->timestampTz('last_heartbeat_at')->nullable();
            $t->timestampTz('trust_established_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['contact_exchanges', 'profile_links', 'profile_card_settings', 'peer_refusals', 'join_link_events', 'peer_links', 'join_requests',
            'addresses', 'address_ids', 'credential_assets'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_150000_create_addresses_and_credential_assets',
            '2027_01_03_130000_group_contact_lists', '2027_01_05_130000_create_peer_refusals', '2027_01_07_100000_create_profile_card_tables',
            '2027_01_24_160600_crm_contacts_exchange_handles',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        // The peer channel writes a refused signature to the audit chain. The chain is not under test here.
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        ProofFetcher::$resolver = null;
        parent::tearDown();
    }

    // ── The simulated people and nodes ───────────────────────────────────────────────────────

    private function person(string $email, string $display): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'display_name' => $display, 'email' => $email,
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Another node with a real key pair and a trusted row here. */
    private function node(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** An approved person link: Kim on the other node asked, and the person here approved. */
    private function personLink(array $node, User $here, string $other): object
    {
        $id = (string) Str::uuid();
        $wire = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming', 'kind' => 'person',
            'target_id' => (string) $here->id, 'target_label' => (string) $here->display_name, 'requester_user_id' => null, 'requester_name' => $other,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode(['members']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('peer_links')->where('id', $id)->first();
    }

    /** The node posts one signed message to this node. Options: at (time), secret (another key), v2 with nonce, unsigned. */
    private function deliver(array $node, array $body, array $opt = []): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = $opt['at'] ?? now()->timestamp;
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if (empty($opt['unsigned'])) {
            $server['HTTP_X_FEDERATION_SERVER_ID'] = $node['server_id'];
            $server['HTTP_X_FEDERATION_TIMESTAMP'] = (string) $at;
            if (! empty($opt['v2'])) {
                $nonce = $opt['nonce'] ?? bin2hex(random_bytes(16));
                $audience = app(InstanceIdentityService::class)->serverId();
                $message = PeerSignatureV2::signingString('POST', self::WIRE, $at, $nonce, $audience, $raw);
                $server['HTTP_X_FEDERATION_NONCE'] = $nonce;
                $server['HTTP_X_FEDERATION_AUDIENCE'] = $audience;
            } else {
                $message = FederationClient::signingString('POST', self::WIRE, $at, $raw);
            }
            $server['HTTP_X_FEDERATION_SIGNATURE'] = sodium_bin2base64(sodium_crypto_sign_detached($message, $opt['secret'] ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        }
        app('auth')->forgetGuards();

        return $this->call('POST', self::WIRE, server: $server, content: $raw);
    }

    /** A set of handles as the other node seals it for this node. */
    private function sealedFor(string $wire, int $seq, array $handles): string
    {
        $set = ['to' => app(InstanceIdentityService::class)->serverId(), 'wire_id' => $wire, 'seq' => $seq, 'handles' => $handles];

        return InstanceIdentityService::sealTo(app(InstanceIdentityService::class)->publicKey(), (string) json_encode($set, self::JSON));
    }

    /** The other node opens a set this node sealed for it. */
    private function openAs(array $node, string $sealed): array
    {
        $x = sodium_crypto_sign_ed25519_sk_to_curve25519($node['secret']);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($x, sodium_crypto_box_publickey_from_secretkey($x));
        $plain = sodium_crypto_box_seal_open(sodium_base642bin($sealed, SODIUM_BASE64_VARIANT_ORIGINAL), $pair);
        $this->assertIsString($plain);

        return json_decode($plain, true);
    }

    /** The exchange messages this node sent to the other node, oldest first. */
    private function sent(): array
    {
        return Http::recorded(fn (OutgoingRequest $r) => str_ends_with($r->url(), self::WIRE))
            ->map(fn ($pair) => json_decode($pair[0]->body(), true))->values()->all();
    }

    private function linkLabels(?User $reader, User $owner): array
    {
        app('auth')->forgetGuards();
        $call = $reader !== null ? $this->actingAs($reader) : $this;

        return array_column($call->getJson('/people/card?who='.$owner->id)->assertOk()->json('links'), 'label');
    }

    // ── WebFinger ────────────────────────────────────────────────────────────────────────────

    public function test_webfinger_answers_only_a_person_who_chose_to_be_findable(): void
    {
        $ann = $this->person('ann@example.test', 'Ann');
        $bo = $this->person('bo@example.test', 'Bo');
        foreach ([[$ann, 'ann'], [$bo, 'bo']] as [$who, $name]) {
            DB::table('addresses')->insert(['id' => (string) Str::uuid(), 'owner_type' => 'user', 'owner_id' => (string) $who->id, 'name' => $name, 'local' => $name,
                'sub' => '', 'chain' => 'localhost', 'zone' => 'localhost', 'zone_kind' => 'tree', 'created_at' => now(), 'updated_at' => now()]);
        }

        // Off by default: the answer is the same as for a name that does not exist.
        $hidden = $this->getJson('/.well-known/webfinger?resource=acct:ann@localhost')->assertNotFound()->getContent();
        $unknown = $this->getJson('/.well-known/webfinger?resource=acct:zed@localhost')->assertNotFound()->getContent();
        $this->assertSame($unknown, $hidden);

        $this->actingAs($ann)->putJson('/settings/profile-card/settings', ['findable' => true])->assertOk()->assertJsonPath('settings.findable', true);
        app('auth')->forgetGuards();

        $answer = $this->getJson('/.well-known/webfinger?resource=acct:ann@localhost')->assertOk();
        $this->assertStringContainsString('application/jrd+json', (string) $answer->headers->get('Content-Type'));
        $answer->assertJsonPath('subject', 'acct:ann@localhost');
        $self = collect($answer->json('links'))->firstWhere('rel', 'self');
        $this->assertStringEndsWith('/people/card?who='.$ann->id, $self['href']);
        $page = collect($answer->json('links'))->firstWhere('rel', 'http://webfinger.net/rel/profile-page');
        $this->assertStringEndsWith('/people?who='.$ann->id, $page['href']);
        // The card it points to answers.
        $this->getJson('/people/card?who='.$ann->id)->assertOk()->assertJsonPath('name', 'Ann');

        // Bo did not choose it. A name on another node is not answered here. A bad resource is refused.
        $this->assertSame($unknown, $this->getJson('/.well-known/webfinger?resource=acct:bo@localhost')->assertNotFound()->getContent());
        $this->getJson('/.well-known/webfinger?resource=acct:ann@other.example.test')->assertNotFound();
        $this->getJson('/.well-known/webfinger?resource=https://example.test/ann')->assertNotFound();
        $this->getJson('/.well-known/webfinger')->assertStatus(400);

        // Ann turns it off again.
        $this->actingAs($ann)->putJson('/settings/profile-card/settings', ['findable' => false])->assertOk();
        app('auth')->forgetGuards();
        $this->getJson('/.well-known/webfinger?resource=acct:ann@localhost')->assertNotFound();
    }

    // ── Who sees which link ──────────────────────────────────────────────────────────────────

    public function test_a_signed_out_reader_sees_only_public_links_and_each_reader_sees_what_their_ring_allows(): void
    {
        $ann = $this->person('ann@example.test', 'Ann');
        $bo = $this->person('bo@example.test', 'Bo');
        $cy = $this->person('cy@example.test', 'Cy');
        $household = (string) app(Households::class)->home((string) $ann->id)->id;
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => (string) $bo->id, 'role' => 'adult',
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'website', 'label' => 'My site', 'address' => 'https://ann.example.test', 'audience' => 'public'])->assertOk();
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'writing', 'label' => 'Family diary', 'address' => 'https://diary.example.test/ann',
            'audience' => 'household', 'audience_ref' => $household])->assertOk();
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'other', 'label' => 'Notes to self', 'address' => 'https://self.example.test', 'audience' => 'me'])->assertOk();
        // A household Ann is not in, and an address that is not a web address, are refused.
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'website', 'label' => 'X', 'address' => 'https://x.example.test',
            'audience' => 'household', 'audience_ref' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'website', 'label' => 'X', 'address' => 'javascript:alert(1)', 'audience' => 'public'])->assertStatus(422);

        $this->assertSame(['My site'], $this->linkLabels(null, $ann));
        $this->assertSame(['My site', 'Family diary'], $this->linkLabels($bo, $ann));
        $this->assertSame(['My site'], $this->linkLabels($cy, $ann));
        $this->assertSame(['My site', 'Family diary', 'Notes to self'], $this->linkLabels($ann, $ann));

        // Bo leaves the household and loses sight at once.
        DB::table('household_members')->where('user_id', $bo->id)->update(['status' => 'left']);
        $this->assertSame(['My site'], $this->linkLabels($bo, $ann));

        // Another person cannot change Ann's link.
        $link = (string) DB::table('profile_links')->where('label', 'My site')->value('id');
        app('auth')->forgetGuards();
        $this->actingAs($cy)->deleteJson("/settings/profile-card/links/$link")->assertStatus(422);
        $this->assertNull(DB::table('profile_links')->where('id', $link)->value('deleted_at'));
    }

    // ── Proofs ───────────────────────────────────────────────────────────────────────────────

    public function test_the_proof_fetch_refuses_local_addresses_other_hosts_and_large_bodies_and_proves_a_good_backlink(): void
    {
        $ann = $this->person('ann@example.test', 'Ann');
        // No name is looked up off the machine. One name stands for a private number.
        ProofFetcher::$resolver = fn (string $host) => $host === 'inside.example.test' ? ['10.0.0.5'] : ['93.184.216.34'];
        $code = 'cga-proof-'.Str::lower(Str::random(12));
        Http::fake([
            'proof.example.test/*' => Http::response('<a href="https://elm.example.test/people/card?who='.$ann->id.'">my card</a>', 200),
            'moved.example.test/*' => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/page']),
            'same.example.test/start' => Http::response('', 301, ['Location' => '/final']),
            'same.example.test/final' => Http::response('code: '.$code, 200),
            'big.example.test/*' => Http::response(str_repeat('a', ProofFetcher::maxBytes() + 10), 200),
            'flaky.example.test/*' => Http::sequence()->push('here is '.$code)->push('nothing here')->push('nothing here'),
            'empty.example.test/*' => Http::response('nothing here', 200),
            '*' => Http::response('unexpected', 500),
        ]);
        $fetch = app(ProofFetcher::class);

        foreach (['https://127.0.0.1/x', 'https://localhost/x', 'https://[::1]/x', 'https://2130706433/x', 'https://router.lan/x', 'https://inside.example.test/x'] as $local) {
            $this->assertSame('local_address', $fetch->fetch($local)['reason'] ?? null, "$local must be refused.");
        }
        $this->assertSame('not_https', $fetch->fetch('http://proof.example.test/me')['reason']);
        $this->assertSame('redirect_other_host', $fetch->fetch('https://moved.example.test/a')['reason']);
        $this->assertSame('too_large', $fetch->fetch('https://big.example.test/')['reason']);
        $same = $fetch->fetch('https://same.example.test/start');
        $this->assertTrue($same['ok']);
        $this->assertStringContainsString($code, $same['body']);
        // Nothing was sent to a local address or to the other host of a redirect.
        Http::assertNotSent(fn (OutgoingRequest $r) => str_contains($r->url(), '127.0.0.1') || str_contains($r->url(), 'inside.example.test') || str_contains($r->url(), 'elsewhere.example.test'));

        // A good back-link: Ann presses Check, the queued job reads the page, and the link shows as proven with the date.
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'social', 'label' => 'My page', 'address' => 'https://proof.example.test/me', 'audience' => 'public'])->assertOk();
        $id = (string) DB::table('profile_links')->where('label', 'My page')->value('id');
        $this->actingAs($ann)->postJson("/settings/profile-card/links/$id/check")->assertOk();
        $row = DB::table('profile_links')->where('id', $id)->first();
        $this->assertSame(['proven', 'backlink'], [$row->proof_state, $row->proof_method]);
        $this->assertNotNull($row->proven_at);
        app('auth')->forgetGuards();
        $shown = $this->getJson('/people/card?who='.$ann->id)->assertOk()->json('links.0');
        $this->assertTrue($shown['proven']);
        $this->assertNotNull($shown['proven_at']);

        // A page without the link or the code does not prove it. An http address cannot be checked.
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'other', 'label' => 'Empty', 'address' => 'https://empty.example.test/p', 'audience' => 'public'])->assertOk();
        $empty = (string) DB::table('profile_links')->where('label', 'Empty')->value('id');
        $this->actingAs($ann)->postJson("/settings/profile-card/links/$empty/check")->assertOk();
        $this->assertSame(['failed', 'not_on_page'], [DB::table('profile_links')->where('id', $empty)->value('proof_state'), DB::table('profile_links')->where('id', $empty)->value('last_check_note')]);
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'other', 'label' => 'Plain', 'address' => 'http://plain.example.test/p', 'audience' => 'public'])->assertOk();
        $plain = (string) DB::table('profile_links')->where('label', 'Plain')->value('id');
        $this->actingAs($ann)->postJson("/settings/profile-card/links/$plain/check")->assertStatus(422);

        // A code placed on the page proves a link. Two failed checks in a row make it no longer proven.
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'code', 'label' => 'Flaky', 'address' => 'https://flaky.example.test/p', 'audience' => 'public'])->assertOk();
        $flaky = (string) DB::table('profile_links')->where('label', 'Flaky')->value('id');
        DB::table('profile_links')->where('id', $flaky)->update(['proof_code' => $code]);
        $proofs = app(LinkProofs::class);
        $this->assertSame('proven', $proofs->check($flaky));
        $this->assertSame('code', DB::table('profile_links')->where('id', $flaky)->value('proof_method'));
        $this->assertSame('proven', $proofs->check($flaky));
        $this->assertSame('lapsed', $proofs->check($flaky));

        // The slow check takes proven links that are due, and leaves the ones whose owner turned it off.
        DB::table('profile_links')->where('id', $id)->update(['last_checked_at' => now()->subDays(40)]);
        $this->assertSame(1, $proofs->recheckDue());
        DB::table('profile_links')->where('id', $id)->update(['last_checked_at' => now()->subDays(40)]);
        $this->actingAs($ann)->patchJson("/settings/profile-card/links/$id", ['recheck' => false])->assertOk();
        $this->assertSame(0, $proofs->recheckDue());
    }

    // ── Contact exchange ─────────────────────────────────────────────────────────────────────

    public function test_an_exchange_discloses_nothing_until_both_approve_then_only_the_chosen_handles_and_ending_removes_them(): void
    {
        $oak = $this->node('Oak node');
        $ann = $this->person('ann@example.test', 'Ann');
        $link = $this->personLink($oak, $ann, 'Kim');
        Http::fake(['*' => Http::response(['state' => 'ok'], 200)]);

        $this->actingAs($ann)->putJson('/settings/profile-card/settings', ['contact_phone' => '+1 555 0100', 'contact_chat' => 'ann-chat'])->assertOk();
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'website', 'label' => 'Site', 'address' => 'https://ann.example.test', 'audience' => 'public'])->assertOk();
        $this->actingAs($ann)->postJson('/settings/profile-card/links', ['kind' => 'code', 'label' => 'Repos', 'address' => 'https://code.example.test/ann', 'audience' => 'public'])->assertOk();

        // 1. Kim on the Oak node asks. The request names kinds only. Nothing is disclosed on either side.
        $wire = (string) Str::uuid();
        $ask = ['type' => 'request', 'wire_id' => $wire, 'link' => $link->wire_id, 'name' => 'Kim', 'kinds' => ['mail', 'link_website']];
        $this->deliver($oak, $ask)->assertOk()->assertJsonPath('state', 'waiting');
        $row = DB::table('contact_exchanges')->where('wire_id', $wire)->first();
        $this->assertSame(['in', 'waiting'], [$row->direction, $row->status]);
        $this->assertNull($row->received);
        $this->assertSame(0, DB::table('crm_contacts')->count());
        $this->assertSame([], $this->sent());

        // 2. Ann approves and picks phone and code links. Only those travel, sealed to the Oak node.
        $this->actingAs($ann)->postJson("/settings/profile-card/exchanges/{$row->id}/approve", ['kinds' => ['phone', 'link_code']])->assertOk();
        $approve = $this->sent()[0];
        $this->assertSame(['approve', $wire, ['phone', 'link_code']], [$approve['type'], $approve['wire_id'], $approve['kinds']]);
        $this->assertStringNotContainsString('555', (string) json_encode(array_diff_key($approve, ['sealed' => true])));
        $set = $this->openAs($oak, $approve['sealed']);
        $this->assertSame($oak['server_id'], $set['to']);
        $this->assertSame([['kind' => 'phone', 'label' => 'Phone', 'value' => '+1 555 0100'], ['kind' => 'link_code', 'label' => 'Repos', 'value' => 'https://code.example.test/ann']], $set['handles']);
        // Ann holds nothing of Kim's until Kim's handles arrive.
        $this->assertSame(0, DB::table('crm_contacts')->count());

        // 3. Kim's handles arrive. A kind Kim did not say it discloses is dropped. The card is marked as from Kim.
        $kim = [['kind' => 'mail', 'label' => 'Mail', 'value' => 'kim@oak.example.test'], ['kind' => 'link_website', 'label' => 'Kim site', 'value' => 'https://kim.example.test'],
            ['kind' => 'phone', 'label' => 'Phone', 'value' => '+44 20 0000']];
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor($wire, 1, $kim)])->assertOk();
        $contact = DB::table('crm_contacts')->where('user_id', $ann->id)->first();
        $this->assertSame(['Kim', 'kim@oak.example.test', null, 'from Kim', 'exchange'], [$contact->name, $contact->email, $contact->phone, $contact->copied_from_label, $contact->external_source]);
        $this->assertSame(['mail', 'link_website'], array_column(json_decode((string) DB::table('contact_exchanges')->where('id', $row->id)->value('received'), true), 'kind'));
        // Every disclosed handle is on the contact card itself, the outside link too, not only mail and phone.
        $this->assertSame([['kind' => 'mail', 'label' => 'Mail', 'value' => 'kim@oak.example.test'], ['kind' => 'link_website', 'label' => 'Kim site', 'value' => 'https://kim.example.test']],
            json_decode((string) $contact->handles, true));

        // A newer set updates the card. An older set that arrives again changes nothing.
        $kim[0]['value'] = 'kim.new@oak.example.test';
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor($wire, 2, $kim)])->assertOk();
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor($wire, 1, [['kind' => 'mail', 'label' => 'Mail', 'value' => 'old@oak.example.test']])])->assertOk();
        $this->assertSame('kim.new@oak.example.test', DB::table('crm_contacts')->where('id', $contact->id)->value('email'));
        $this->assertSame(1, DB::table('crm_contacts')->count());
        // A set sealed for another exchange is refused.
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor((string) Str::uuid(), 9, $kim)])->assertStatus(422);

        // Ann changes a disclosed handle: the new set goes to the Oak node. A change to a kind she did not pick sends nothing.
        $this->actingAs($ann)->putJson('/settings/profile-card/settings', ['contact_phone' => '+1 555 0199'])->assertOk();
        $update = collect($this->sent())->last();
        $this->assertSame('handles', $update['type']);
        $newSet = $this->openAs($oak, $update['sealed']);
        $this->assertSame(2, $newSet['seq']);
        $this->assertSame('+1 555 0199', $newSet['handles'][0]['value']);
        $count = count($this->sent());
        $this->actingAs($ann)->putJson('/settings/profile-card/settings', ['contact_chat' => 'ann-chat-2'])->assertOk();
        $this->assertCount($count, $this->sent());

        // Ann ends the exchange: Kim's card leaves her contacts and the Oak node is told.
        $this->actingAs($ann)->postJson("/settings/profile-card/exchanges/{$row->id}/end")->assertOk();
        $this->assertSame(0, DB::table('crm_contacts')->count());
        $this->assertSame('end', collect($this->sent())->last()['type']);
        $this->assertSame('ended', DB::table('contact_exchanges')->where('id', $row->id)->value('status'));
        // A late set for the ended exchange changes nothing.
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor($wire, 3, $kim)])->assertOk()->assertJsonPath('state', 'ended');
        $this->assertSame(0, DB::table('crm_contacts')->count());

        // 4. Now Ann asks. Her request names kinds only, and holds none of her handles.
        $this->actingAs($ann)->postJson('/settings/profile-card/exchanges', ['link_id' => $link->id, 'kinds' => ['mail']])->assertOk();
        $request = collect($this->sent())->last();
        $this->assertSame(['request', $link->wire_id, ['mail']], [$request['type'], $request['link'], $request['kinds']]);
        $this->assertArrayNotHasKey('sealed', $request);
        $this->assertStringNotContainsString('ann@example.test', json_encode($request));
        $mine = DB::table('contact_exchanges')->where('user_id', $ann->id)->where('status', 'asked')->first();

        // Kim approves with a phone number. Ann's node takes it, then sends Ann's mail only.
        $this->deliver($oak, ['type' => 'approve', 'wire_id' => $mine->wire_id, 'kinds' => ['phone'],
            'sealed' => $this->sealedFor($mine->wire_id, 1, [['kind' => 'phone', 'label' => 'Phone', 'value' => '+44 20 1111']])])->assertOk()->assertJsonPath('state', 'active');
        $this->assertSame('+44 20 1111', DB::table('crm_contacts')->where('user_id', $ann->id)->value('phone'));
        $this->assertSame([['kind' => 'phone', 'label' => 'Phone', 'value' => '+44 20 1111']], json_decode((string) DB::table('crm_contacts')->where('user_id', $ann->id)->value('handles'), true));
        app(ContactExchange::class)->resend();
        $handles = collect($this->sent())->last();
        $this->assertSame('handles', $handles['type']);
        $this->assertSame([['kind' => 'mail', 'label' => 'Mail', 'value' => 'ann@example.test']], $this->openAs($oak, $handles['sealed'])['handles']);

        // Kim ends it on the Oak node: the card leaves Ann's contacts.
        $this->deliver($oak, ['type' => 'end', 'wire_id' => $mine->wire_id])->assertOk();
        $this->assertSame(0, DB::table('crm_contacts')->count());
        $this->assertSame('ended', DB::table('contact_exchanges')->where('id', $mine->id)->value('status'));
    }

    public function test_the_node_to_node_route_refuses_no_signature_a_wrong_signature_an_ended_link_and_a_replay(): void
    {
        $oak = $this->node('Oak node');
        $ann = $this->person('ann@example.test', 'Ann');
        $link = $this->personLink($oak, $ann, 'Kim');
        Http::fake(['*' => Http::response(['state' => 'ok'], 200)]);
        $ask = fn () => ['type' => 'request', 'wire_id' => (string) Str::uuid(), 'link' => $link->wire_id, 'name' => 'Kim', 'kinds' => ['mail']];

        // No signature, and a signature by another key.
        $this->deliver($oak, $ask(), ['unsigned' => true])->assertUnauthorized();
        $other = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->deliver($oak, $ask(), ['secret' => $other])->assertUnauthorized();
        $this->assertSame(0, DB::table('contact_exchanges')->count());
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'bad_signature')->count());

        // A replay of the same signed message changes nothing. A replayed nonce is refused.
        $body = $ask();
        $at = now()->timestamp;
        $this->deliver($oak, $body, ['at' => $at])->assertOk()->assertJsonPath('state', 'waiting');
        $this->deliver($oak, $body, ['at' => $at])->assertOk()->assertJsonPath('state', 'waiting');
        $this->assertSame(1, DB::table('contact_exchanges')->count());
        $nonce = bin2hex(random_bytes(16));
        $this->deliver($oak, ['type' => 'end', 'wire_id' => $body['wire_id']], ['v2' => true, 'nonce' => $nonce])->assertOk();
        $this->deliver($oak, ['type' => 'end', 'wire_id' => $body['wire_id']], ['v2' => true, 'nonce' => $nonce])->assertUnauthorized();
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'replayed')->count());

        // An active exchange, then the link ends. Every message under it is refused, and the card goes.
        $wire = (string) Str::uuid();
        $this->deliver($oak, ['type' => 'request', 'wire_id' => $wire, 'link' => $link->wire_id, 'name' => 'Kim', 'kinds' => ['mail']])->assertOk();
        $id = (string) DB::table('contact_exchanges')->where('wire_id', $wire)->value('id');
        $this->actingAs($ann)->postJson("/settings/profile-card/exchanges/$id/approve", ['kinds' => ['mail']])->assertOk();
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor($wire, 1, [['kind' => 'mail', 'label' => 'Mail', 'value' => 'kim@oak.example.test']])])->assertOk();
        $this->assertSame(1, DB::table('crm_contacts')->count());

        DB::table('peer_links')->where('id', $link->id)->update(['status' => 'ended', 'ended_at' => now()]);
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => $wire, 'sealed' => $this->sealedFor($wire, 2, [['kind' => 'mail', 'label' => 'Mail', 'value' => 'x@oak.example.test']])])
            ->assertForbidden()->assertJsonPath('state', 'no_link');
        $this->assertSame(0, DB::table('crm_contacts')->count());
        $this->assertSame('ended', DB::table('contact_exchanges')->where('id', $id)->value('status'));
        $this->deliver($oak, $ask())->assertForbidden()->assertJsonPath('state', 'no_link');
        $this->assertGreaterThan(0, DB::table('peer_refusals')->where('reason', 'refused_entry')->where('path', 'api/federation/contact-exchange')->count());
        // Nothing of Ann's left this node after the link ended.
        $this->actingAs($ann)->postJson('/settings/profile-card/exchanges', ['link_id' => $link->id, 'kinds' => ['mail']])->assertStatus(422);

        // A node that is no longer linked is refused before the message is read.
        DB::table('federation_peers')->where('server_id', $oak['server_id'])->update(['status' => 'departed']);
        $this->deliver($oak, $ask())->assertUnauthorized();
        // Bodies of the wrong shape are refused without a fault.
        DB::table('federation_peers')->where('server_id', $oak['server_id'])->update(['status' => 'trust_established']);
        $this->deliver($oak, ['type' => ['x'], 'wire_id' => (string) Str::uuid()])->assertStatus(422);
        $this->deliver($oak, ['type' => 'handles', 'wire_id' => 'not-a-wire'])->assertStatus(422);
    }
}
