<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\Households;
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
 * W-0503 - the consent ledger. A grant needs an approved link. Only the owner of the data
 * grants. A withdrawal refuses the next call. Every step is signed and chained, so a changed
 * entry is found, and an entry with a forged signature from another node is refused.
 * Runs on the sqlite fixture connection. The other node is a key pair and a faked HTTP client.
 */
class ConsentLedgerTest extends TestCase
{
    private const JOIN_WIRE = '/api/federation/join-link';

    private const WIRE = '/api/federation/consent-entry';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign ledger entries.');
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
        foreach (['consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2027_01_23_100000_consent_grant_amount'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** $asker asks for a link on this node and $approver approves it. Returns the id of the link. */
    private function linked(User $asker, User $approver, string $kind, string $target, array $scopes = ['calendar', 'datastore']): string
    {
        $this->actingAs($asker)->postJson('/node/links/requests', ['kind' => $kind, 'target' => $target, 'scopes' => $scopes])->assertOk();
        $request = (string) DB::table('join_requests')->where('requester_user_id', $asker->id)->where('status', 'pending')->orderByDesc('created_at')->value('id');
        $this->actingAs($approver)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();

        return (string) DB::table('peer_links')->where('join_request_id', $request)->value('id');
    }

    private function share(User $by, string $linkId, string $what, array $verbs = ['read'], ?int $days = null, string $type = 'store'): TestResponse
    {
        return $this->actingAs($by)->postJson('/settings/sharing', ['link_id' => $linkId, 'what_type' => $type, 'what_id' => $what, 'verbs' => $verbs, 'days' => $days]);
    }

    private function grantId(string $what): string
    {
        return (string) DB::table('consent_grants')->where('what_id', $what)->orderByDesc('created_at')->value('id');
    }

    private function ledger(): ConsentLedger
    {
        return app(ConsentLedger::class);
    }

    private function ownServer(): string
    {
        return app(InstanceIdentityService::class)->serverId();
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

    /** The other node delivers one signed message to this node over the peer channel. */
    private function fromNode(array $node, string $path, array $body): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /**
     * One ledger entry as the other node writes it: Kim on that node shares her calendar with Bo
     * on this node. $signer is the node whose key signs the text.
     */
    private function entryFrom(array $node, array $signer, string $wire, string $grant, string $kim, int $seq, string $prev, string $action, array $verbs, ?string $granteeId = null): array
    {
        $grantor = ['type' => 'person', 'id' => $kim, 'server' => $node['server_id'], 'name' => 'Kim'];
        $body = (string) json_encode([
            'v' => 1, 'chain' => ConsentLedger::chainKey($grantor), 'seq' => $seq, 'prev' => $prev, 'grant' => $grant, 'action' => $action,
            'link' => $wire, 'signer' => $node['server_id'], 'grantor' => $grantor,
            'grantee' => ['type' => 'person', 'id' => $granteeId, 'server' => $this->ownServer(), 'name' => 'Bo'], 'grantor_side' => 'target',
            'what' => ['type' => 'store', 'id' => 'calendar'], 'verbs' => $verbs, 'expires_at' => null, 'by' => 'Kim',
            'at' => now()->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ], self::JSON);

        return ['body' => $body, 'signature' => sodium_bin2base64(sodium_crypto_sign_detached($body, $signer['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    /** Bo on this node asks Kim on the other node for a link, and the other node approves it. Returns the link row. */
    private function linkToOtherNode(User $bo, array $node): object
    {
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $node['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = DB::table('join_requests')->first();
        app('auth')->forgetGuards();
        $this->fromNode($node, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $request->wire_id, 'decision' => 'approved', 'scopes' => ['calendar', 'datastore'], 'decided_by_name' => 'Kim'])->assertOk();

        return DB::table('peer_links')->first();
    }

    public function test_a_grant_needs_an_approved_link(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $ledger = $this->ledger();
        $this->getJson('/settings/sharing/list')->assertUnauthorized();

        // With no link at all there is nothing to share under.
        $this->share($ann, (string) Str::uuid(), 'calendar')->assertStatus(422);
        // A request that still waits is not a link.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'target' => 'ann@example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = (string) DB::table('join_requests')->value('id');
        $this->share($ann, $request, 'calendar')->assertStatus(422);
        $this->assertFalse($ledger->allowed(ConsentLedger::person($bo->id), 'calendar', 'read'));
        $this->assertSame(0, DB::table('consent_entries')->count());

        // Ann approves. Now she shares her calendar with Bo under the link.
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $link = (string) DB::table('peer_links')->value('id');
        $this->share($ann, $link, 'calendar')->assertOk()->assertJsonCount(1, 'given')->assertJsonPath('given.0.to', 'Bo')->assertJsonPath('given.0.status', 'active')->assertJsonPath('given.0.sound', true);
        $this->assertTrue($ledger->allowed(ConsentLedger::person($bo->id), 'calendar', 'read'));
        $this->assertTrue($ledger->allowed(ConsentLedger::person($bo->id), 'calendar', 'read', ConsentLedger::person($ann->id)));
        // Only the verb that was given, only to the person it was given to, and only for the owner who gave it.
        $this->assertFalse($ledger->allowed(ConsentLedger::person($bo->id), 'calendar', 'sync'));
        $this->assertFalse($ledger->allowed(ConsentLedger::person($cy->id), 'calendar', 'read'));
        $this->assertFalse($ledger->allowed(ConsentLedger::person($bo->id), 'calendar', 'read', ConsentLedger::person($cy->id)));
        $this->assertFalse($ledger->allowed(ConsentLedger::person($bo->id), 'tasks', 'read'));
        $this->assertFalse($ledger->allowed(ConsentLedger::person('not-an-id'), 'calendar', 'read'));

        // The entry is signed by this node and is the first of Ann's chain.
        $entry = DB::table('consent_entries')->first();
        $this->assertSame(['grant', 1, 'local', null], [$entry->action, (int) $entry->seq, $entry->origin, $entry->prev_hash]);
        $this->assertTrue(InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(), $entry->body, $entry->signature));
        $this->assertTrue($ledger->verifyChain(ConsentLedger::chainKey(ConsentLedger::person($ann->id, $this->ownServer())))['ok']);

        // The link does not cover messages, so messages cannot be shared under it. The same thing is not shared twice.
        $this->share($ann, $link, 'messages')->assertStatus(422);
        $this->share($ann, $link, 'calendar')->assertStatus(422);
        $this->assertSame(1, DB::table('consent_grants')->count());

        // Both people open the page. Bo sees it under "shared with me".
        $this->actingAs($bo)->get('/settings/sharing', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Personal/Consent')
            ->assertJsonPath('props.consent.ready', true)->assertJsonCount(1, 'props.consent.received')->assertJsonCount(0, 'props.consent.given');
        $this->actingAs($cy)->getJson('/settings/sharing/list')->assertOk()->assertJsonCount(0, 'given')->assertJsonCount(0, 'received')->assertJsonCount(0, 'links');

        // The link ends. The grant stops with it, and nothing new is shared under an ended link.
        $this->actingAs($bo)->postJson("/node/links/$link/end")->assertOk();
        $this->assertFalse($this->ledger()->allowed(ConsentLedger::person($bo->id), 'calendar', 'read'));
        $this->share($ann, $link, 'tasks')->assertStatus(422);
        $this->actingAs($ann)->getJson('/settings/sharing/list')->assertOk()->assertJsonPath('given.0.status', 'link_ended');
    }

    public function test_a_grant_signs_who_what_how_much_and_until_when_and_either_side_ends_it(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'target' => 'ann@example.test', 'scopes' => ['calendar', 'datastore']])->assertOk();
        $request = (string) DB::table('join_requests')->value('id');
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $link = (string) DB::table('peer_links')->value('id');
        $base = ['link_id' => $link, 'what_type' => 'store', 'what_id' => 'calendar', 'verbs' => ['read']];

        $this->actingAs($ann)->postJson('/settings/sharing', $base + ['days' => 30, 'amount' => -1])->assertStatus(422);
        $this->actingAs($ann)->postJson('/settings/sharing', $base + ['days' => 30, 'amount' => 500])->assertOk()
            ->assertJsonPath('given.0.amount', 500)->assertJsonPath('given.0.to', 'Bo');
        $entry = DB::table('consent_entries')->first();
        $body = json_decode((string) $entry->body, true);
        $this->assertTrue(InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(), $entry->body, $entry->signature));
        // Who gives, who receives, what, how much and until when are all inside the signed text.
        $this->assertSame(['person', (string) $ann->id], [$body['grantor']['type'], $body['grantor']['id']]);
        $this->assertSame(['person', (string) $bo->id], [$body['grantee']['type'], $body['grantee']['id']]);
        $this->assertSame([['type' => 'store', 'id' => 'calendar'], 500], [$body['what'], $body['amount']]);
        $this->assertSame(now()->addDays(30)->utc()->format('Y-m-d'), substr((string) $body['expires_at'], 0, 10));
        $grant = $this->grantId('calendar');

        // A change that sends no amount keeps it. A change with an amount is signed with it.
        $this->actingAs($ann)->postJson("/settings/sharing/$grant", ['verbs' => ['read', 'sync']])->assertOk()->assertJsonPath('given.0.amount', 500);
        $this->actingAs($ann)->postJson("/settings/sharing/$grant", ['verbs' => ['read'], 'amount' => 50])->assertOk()->assertJsonPath('given.0.amount', 50);
        $last = json_decode((string) DB::table('consent_entries')->orderByDesc('seq')->value('body'), true);
        $this->assertSame(['change', 50], [$last['action'], $last['amount']]);
        $this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->assertJsonPath('received.0.amount', 50);
        $this->actingAs($bo)->getJson("/settings/sharing/$grant/history")->assertOk()->assertJsonPath('steps.2.amount', 50);

        // The receiving side ends it. The giver sees it ended.
        $this->actingAs($bo)->postJson("/settings/sharing/$grant/release")->assertOk()->assertJsonPath('received.0.status', 'released');
        $this->actingAs($ann)->getJson('/settings/sharing/list')->assertOk()->assertJsonPath('given.0.status', 'released');
        $this->assertFalse($this->ledger()->allowed(ConsentLedger::person($bo->id), 'calendar', 'read'));

        // The giving side ends a new one.
        $this->travel(2)->seconds();
        $this->actingAs($ann)->postJson('/settings/sharing', $base)->assertOk()->assertJsonPath('given.0.amount', null);
        $this->actingAs($ann)->postJson('/settings/sharing/'.$this->grantId('calendar').'/withdraw')->assertOk()->assertJsonPath('given.0.status', 'withdrawn');
        $this->assertTrue($this->ledger()->verifyChain(ConsentLedger::chainKey(ConsentLedger::person($ann->id, $this->ownServer())))['ok']);
    }

    public function test_a_withdrawal_refuses_the_next_call(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $link = $this->linked($bo, $ann, 'person', 'ann@example.test');
        $boParty = ConsentLedger::person($bo->id);

        $this->share($ann, $link, 'calendar', ['read'], 7)->assertOk();
        $id = $this->grantId('calendar');
        $this->assertTrue($this->ledger()->allowed($boParty, 'calendar', 'read'));

        // Only the giver changes it. After the change Bo may also keep a copy up to date.
        $this->travel(1)->hours();
        $this->actingAs($bo)->postJson("/settings/sharing/$id", ['verbs' => ['read', 'sync'], 'days' => null])->assertStatus(422);
        $this->actingAs($ann)->postJson("/settings/sharing/$id", ['verbs' => ['read', 'sync'], 'days' => null])->assertOk()->assertJsonPath('given.0.verbs', ['read', 'sync'])->assertJsonPath('given.0.expires_at', null);
        $this->assertTrue($this->ledger()->allowed($boParty, 'calendar', 'sync'));
        $this->travel(1)->hours();
        $whileOn = now();

        // A stranger and the receiver do not withdraw it. The giver does, and the next call is refused.
        $this->travel(1)->hours();
        $this->actingAs($cy)->postJson("/settings/sharing/$id/withdraw")->assertStatus(422);
        $this->actingAs($bo)->postJson("/settings/sharing/$id/withdraw")->assertStatus(422);
        $this->assertTrue($this->ledger()->allowed($boParty, 'calendar', 'read'));
        $this->actingAs($ann)->postJson("/settings/sharing/$id/withdraw")->assertOk()->assertJsonPath('given.0.status', 'withdrawn');
        $this->assertFalse($this->ledger()->allowed($boParty, 'calendar', 'read'));
        $this->assertFalse($this->ledger()->allowed($boParty, 'calendar', 'sync'));
        // A grant is withdrawn once, and a withdrawn grant is not changed back on.
        $this->actingAs($ann)->postJson("/settings/sharing/$id/withdraw")->assertStatus(422);
        $this->actingAs($ann)->postJson("/settings/sharing/$id", ['verbs' => ['read'], 'days' => null])->assertStatus(422);

        // The history keeps every step. Both sides read it. A stranger does not.
        $steps = $this->actingAs($bo)->getJson("/settings/sharing/$id/history")->assertOk()->json('steps');
        $this->assertSame(['grant', 'change', 'withdraw'], array_column($steps, 'action'));
        $this->assertSame([true, true, true], array_column($steps, 'sound'));
        $this->assertSame('Ann', $steps[2]['by']);
        $this->actingAs($cy)->getJson("/settings/sharing/$id/history")->assertNotFound();
        // The signed entries still show what Bo was allowed before the withdrawal.
        $this->travel(1)->hours();
        $this->assertTrue($this->ledger()->allowedAt($id, 'sync', $whileOn));
        $this->assertFalse($this->ledger()->allowedAt($id, 'moderate', $whileOn));
        $this->assertFalse($this->ledger()->allowedAt($id, 'sync', now()));

        // The receiver gives a grant back. The giver cannot do that for them.
        $this->share($ann, $link, 'contacts')->assertOk();
        $contacts = $this->grantId('contacts');
        $this->actingAs($ann)->postJson("/settings/sharing/$contacts/release")->assertStatus(422);
        $this->actingAs($bo)->postJson("/settings/sharing/$contacts/release")->assertOk()->assertJsonPath('received.0.status', 'released');
        $this->assertFalse($this->ledger()->allowed($boParty, 'contacts', 'read'));

        // A grant for one day is refused after that day.
        $this->travel(1)->hours();
        $this->share($ann, $link, 'tasks', ['read'], 1)->assertOk();
        $this->assertTrue($this->ledger()->allowed($boParty, 'tasks', 'read'));
        $this->travel(2)->days();
        $this->assertFalse($this->ledger()->allowed($boParty, 'tasks', 'read'));
        $this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->assertJsonPath('received.0.status', 'expired');
    }

    public function test_only_the_owner_of_the_data_grants(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        app(Households::class)->home($ann->id);
        $household = (string) DB::table('households')->value('id');
        $link = $this->linked($bo, $ann, 'household', 'ann@example.test', ['calendar', 'datastore', 'storage']);

        // Bo joined the household. The household calendar is not his to share. A stranger shares nothing here.
        $this->share($bo, $link, 'household_calendar')->assertStatus(422);
        $this->share($cy, $link, 'household_calendar')->assertStatus(422);
        $this->share($cy, $link, 'calendar')->assertStatus(422);
        // The head shares what the household owns. Her own calendar does not go out under the household link.
        $this->share($ann, $link, 'calendar')->assertStatus(422);
        $this->share($ann, $link, 'household_calendar')->assertOk()->assertJsonPath('given.0.from', DB::table('households')->value('name'));
        // The community record and the storage of the box belong to the node operator.
        $this->share($ann, $link, 'community_record')->assertStatus(422);
        $this->share($ann, $link, 'storage', ['call'], null, 'kind')->assertStatus(422);
        $this->share($ann, $link, 'no_such_store')->assertStatus(422);
        $this->assertSame(1, DB::table('consent_grants')->count());

        $this->assertTrue($this->ledger()->allowed(ConsentLedger::person($bo->id), 'household_calendar', 'read', ConsentLedger::party('household', $household, null)));
        $this->assertFalse($this->ledger()->allowed(ConsentLedger::person($bo->id), 'household_calendar', 'read', ConsentLedger::person($ann->id)));

        // Bo shares his own calendar with the household.
        $this->share($bo, $link, 'calendar')->assertOk();
        $this->assertTrue($this->ledger()->allowed(ConsentLedger::party('household', $household, null), 'calendar', 'read', ConsentLedger::person($bo->id)));
        $this->assertFalse($this->ledger()->allowed(ConsentLedger::person($ann->id), 'calendar', 'read'));

        // Each side takes back only what it gave.
        $mine = $this->grantId('calendar');
        $theirs = $this->grantId('household_calendar');
        $this->actingAs($ann)->postJson("/settings/sharing/$mine/withdraw")->assertStatus(422);
        $this->actingAs($bo)->postJson("/settings/sharing/$theirs/withdraw")->assertStatus(422);
        $this->actingAs($cy)->postJson("/settings/sharing/$mine/withdraw")->assertStatus(422);
        $this->assertSame(2, DB::table('consent_grants')->where('status', 'active')->count());

        // The form offers each person only what is theirs to share under the link.
        $forAnn = array_column($this->actingAs($ann)->getJson('/settings/sharing/list')->assertOk()->json('links.0.whats'), 'id');
        $forBo = array_column($this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->json('links.0.whats'), 'id');
        $this->assertContains('household_calendar', $forAnn);
        $this->assertNotContains('calendar', $forAnn);
        $this->assertNotContains('storage', $forAnn);
        $this->assertContains('calendar', $forBo);
        $this->assertNotContains('household_calendar', $forBo);
    }

    public function test_the_chain_detects_a_changed_entry(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $link = $this->linked($bo, $ann, 'person', 'ann@example.test');
        $boParty = ConsentLedger::person($bo->id);

        $this->share($ann, $link, 'calendar')->assertOk();
        $first = $this->grantId('calendar');
        $this->actingAs($ann)->postJson("/settings/sharing/$first", ['verbs' => ['read', 'sync'], 'days' => null])->assertOk();
        $this->actingAs($ann)->postJson("/settings/sharing/$first/withdraw")->assertOk();
        $this->share($ann, $link, 'tasks')->assertOk();

        $chain = ConsentLedger::chainKey(ConsentLedger::person($ann->id, $this->ownServer()));
        $this->assertSame(['ok' => true, 'checked' => 4, 'broken_at' => null, 'reason' => null], $this->ledger()->verifyChain($chain));
        // Each entry names the hash of the entry before it.
        $rows = DB::table('consent_entries')->where('chain_key', $chain)->orderBy('seq')->get();
        $this->assertSame([null, $rows[0]->entry_hash, $rows[1]->entry_hash, $rows[2]->entry_hash], $rows->pluck('prev_hash')->all());

        // The present state is changed in the database to allow more. The signed entry does not say so, and the call is refused.
        $this->assertTrue($this->ledger()->allowed($boParty, 'tasks', 'read'));
        DB::table('consent_grants')->where('what_id', 'tasks')->update(['verbs' => json_encode(['read', 'moderate'])]);
        $this->assertFalse($this->ledger()->allowed($boParty, 'tasks', 'moderate'));
        $this->assertFalse($this->ledger()->allowed($boParty, 'tasks', 'read'));
        DB::table('consent_grants')->where('what_id', 'tasks')->update(['verbs' => json_encode(['read'])]);
        $this->assertTrue($this->ledger()->allowed($boParty, 'tasks', 'read'));

        // The text of the second entry is changed. The chain names the place.
        $changed = str_replace('"sync"', '"moderate"', $rows[1]->body);
        $this->assertNotSame($rows[1]->body, $changed);
        DB::table('consent_entries')->where('id', $rows[1]->id)->update(['body' => $changed]);
        $check = $this->ledger()->verifyChain($chain);
        $this->assertSame([false, 1, 2], [$check['ok'], $check['checked'], $check['broken_at']]);
        // The hash is changed to fit the new text. The signature still does not fit.
        DB::table('consent_entries')->where('id', $rows[1]->id)->update(['entry_hash' => hash('sha256', $changed)]);
        $check = $this->ledger()->verifyChain($chain);
        $this->assertSame([false, 2], [$check['ok'], $check['broken_at']]);
        // The history of the grant marks the changed step.
        $steps = $this->actingAs($ann)->getJson("/settings/sharing/$first/history")->assertOk()->json('steps');
        $this->assertSame([true, false, true], array_column($steps, 'sound'));
        $this->assertFalse($this->ledger()->allowedAt($first, 'read', now()));

        // The entry a live grant stands on is changed. The grant is refused.
        DB::table('consent_entries')->where('id', $rows[3]->id)->update(['body' => str_replace('"read"', '"sync"', $rows[3]->body)]);
        $this->assertFalse($this->ledger()->allowed($boParty, 'tasks', 'read'));
        $this->assertFalse($this->ledger()->allowed($boParty, 'tasks', 'sync'));
        $received = collect($this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->json('received'))->keyBy('what.id');
        $this->assertFalse($received['tasks']['sound']);
        $this->assertTrue($received['calendar']['sound']);
    }

    public function test_a_forged_signature_is_refused(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $bo = $this->person('bo@example.test');
        Http::fake(['*' => Http::response(['state' => 'pending'], 200)]);
        $kim = (string) Str::uuid();
        $grant = (string) Str::uuid();
        $boParty = ConsentLedger::person($bo->id);
        $kimParty = ConsentLedger::person($kim, $oak['server_id']);

        // With no link between the two nodes, a correctly signed grant is not taken.
        $early = $this->entryFrom($oak, $oak, (string) Str::uuid(), $grant, $kim, 1, '', 'grant', ['read']);
        $this->fromNode($oak, self::WIRE, ['entry' => $early])->assertStatus(409)->assertJsonPath('state', 'no_link');

        $link = $this->linkToOtherNode($bo, $oak);
        $real = $this->entryFrom($oak, $oak, $link->wire_id, $grant, $kim, 1, '', 'grant', ['read']);

        // No peer signature at all.
        $this->postJson(self::WIRE, ['entry' => $real])->assertStatus(401);
        // The entry says the Oak node signed it, but the signature is from another key.
        $forged = $this->entryFrom($oak, $pine, $link->wire_id, $grant, $kim, 1, '', 'grant', ['read', 'moderate']);
        $this->fromNode($oak, self::WIRE, ['entry' => $forged])->assertStatus(403)->assertJsonPath('state', 'bad_signature');
        // The text was changed after the Oak node signed it.
        $this->fromNode($oak, self::WIRE, ['entry' => ['body' => str_replace('["read"]', '["read","moderate"]', $real['body']), 'signature' => $real['signature']]])
            ->assertStatus(403)->assertJsonPath('state', 'bad_signature');
        // Another trusted node passes on an entry of the Oak node as its own.
        $this->fromNode($pine, self::WIRE, ['entry' => $real])->assertStatus(403)->assertJsonPath('state', 'forbidden');
        // The link is with Bo. A grant under it that names another person on this node is not taken.
        $cy = $this->person('cy@example.test');
        $other = $this->entryFrom($oak, $oak, $link->wire_id, $grant, $kim, 1, '', 'grant', ['read'], (string) $cy->id);
        $this->fromNode($oak, self::WIRE, ['entry' => $other])->assertStatus(403)->assertJsonPath('state', 'forbidden');
        $this->assertSame(0, DB::table('consent_entries')->count());
        $this->assertSame(0, DB::table('consent_grants')->count());
        $this->assertFalse($this->ledger()->allowed($boParty, 'calendar', 'read'));

        // The real entry is taken once. Bo is found through the link, and the call is allowed.
        $this->fromNode($oak, self::WIRE, ['entry' => $real])->assertOk()->assertJsonPath('state', 'ok');
        $this->fromNode($oak, self::WIRE, ['entry' => $real])->assertOk()->assertJsonPath('state', 'held');
        $this->assertSame(1, DB::table('consent_entries')->where('origin', 'peer')->count());
        $this->assertTrue($this->ledger()->allowed($boParty, 'calendar', 'read', $kimParty));
        $this->assertFalse($this->ledger()->allowed($boParty, 'calendar', 'moderate', $kimParty));
        $this->assertTrue($this->ledger()->verifyChain(ConsentLedger::chainKey($kimParty))['ok']);
        // A second entry for the same place in the chain is not taken.
        $twin = $this->entryFrom($oak, $oak, $link->wire_id, (string) Str::uuid(), $kim, 1, '', 'grant', ['read', 'moderate']);
        $this->fromNode($oak, self::WIRE, ['entry' => $twin])->assertStatus(409)->assertJsonPath('state', 'conflict');
        $this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->assertJsonCount(1, 'received')->assertJsonPath('received.0.from', 'Kim')->assertJsonPath('received.0.node', 'Oak node');
        app('auth')->forgetGuards();

        // The Oak node withdraws. The next call here is refused, and the old grant entry does not bring it back.
        $withdrawal = $this->entryFrom($oak, $oak, $link->wire_id, $grant, $kim, 2, hash('sha256', $real['body']), 'withdraw', []);
        $this->fromNode($oak, self::WIRE, ['entry' => $withdrawal])->assertOk()->assertJsonPath('state', 'ok');
        $this->assertFalse($this->ledger()->allowed($boParty, 'calendar', 'read', $kimParty));
        $this->fromNode($oak, self::WIRE, ['entry' => $real])->assertOk()->assertJsonPath('state', 'held');
        $this->assertFalse($this->ledger()->allowed($boParty, 'calendar', 'read', $kimParty));
        $this->assertSame('withdrawn', DB::table('consent_grants')->where('id', $grant)->value('status'));
        $this->assertTrue($this->ledger()->verifyChain(ConsentLedger::chainKey($kimParty))['ok']);
    }

    public function test_a_withdrawal_stops_here_at_once_and_is_sent_to_the_other_node(): void
    {
        $oak = $this->otherNode('Oak node');
        $bo = $this->person('bo@example.test');
        // The other node takes the join request, misses the grant, takes it on the next try, misses the withdrawal, then takes it.
        Http::fake(['*' => Http::sequence()->push(['state' => 'pending'], 200)->pushStatus(500)->push(['state' => 'ok'], 200)->pushStatus(500)->push(['state' => 'ok'], 200)]);
        $link = $this->linkToOtherNode($bo, $oak);
        $kimParty = ConsentLedger::party('person', null, $oak['server_id']);

        // Bo shares his tasks with Kim on the other node. It is on here. The other node has not been told yet.
        $this->share($bo, $link->id, 'tasks', ['read', 'sync'])->assertOk()->assertJsonPath('given.0.not_told', true)->assertJsonPath('given.0.node', 'Oak node');
        $this->assertTrue($this->ledger()->allowed($kimParty, 'tasks', 'sync'));
        $this->assertSame(1, DB::table('consent_entries')->whereNotNull('owed_server_id')->count());
        Http::assertSent(function (OutgoingRequest $r) {
            $entry = json_decode($r->body(), true)['entry'] ?? null;
            $body = is_array($entry) ? json_decode((string) $entry['body'], true) : null;

            return $r->url() === 'https://oak-node.example.test'.self::WIRE && $r->hasHeader('X-Federation-Signature') && is_array($body)
                && $body['action'] === 'grant' && $body['what'] === ['type' => 'store', 'id' => 'tasks'] && $body['verbs'] === ['read', 'sync']
                && InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(), $entry['body'], $entry['signature']);
        });

        // Bo withdraws. It stops here in this step. The grant reaches the other node first, and the withdrawal stays owed.
        $id = $this->grantId('tasks');
        $this->actingAs($bo)->postJson("/settings/sharing/$id/withdraw")->assertOk()->assertJsonPath('given.0.status', 'withdrawn')->assertJsonPath('given.0.not_told', true);
        $this->assertFalse($this->ledger()->allowed($kimParty, 'tasks', 'sync'));
        $owed = DB::table('consent_entries')->whereNotNull('owed_server_id')->get();
        $this->assertSame(['withdraw'], $owed->pluck('action')->all());
        $this->assertSame($oak['server_id'], (string) $owed[0]->owed_server_id);

        // The next run delivers the withdrawal. After that nothing is owed.
        $this->assertSame(1, $this->ledger()->deliverOwed());
        $this->assertSame(0, DB::table('consent_entries')->whereNotNull('owed_server_id')->count());
        $this->assertSame(0, $this->ledger()->deliverOwed());
        Http::assertSentCount(5);
        $this->actingAs($bo)->getJson('/settings/sharing/list')->assertOk()->assertJsonPath('given.0.not_told', false);
    }
}
