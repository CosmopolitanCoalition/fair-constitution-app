<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Federation\FederationClient;
use App\Services\Household\Households;
use App\Services\Links\JoinLinks;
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
 * W-0528 - join requests and peer links. A person asks to join a community, a household, an
 * organization or one person. Only the approver of that target decides. A refusal makes no link.
 * Either side ends a link. A message from another node that arrives twice changes nothing.
 * Runs on the sqlite fixture connection. The other node is a key pair and a faked HTTP client.
 */
class JoinLinksTest extends TestCase
{
    private const WIRE = '/api/federation/join-link';

    protected function setUp(): void
    {
        parent::setUp();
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
        // Stand-ins for the organizations module: the agent column and the delegation grants.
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
        foreach (['join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links'] as $m) {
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

    /** $by asks to join a target on this node. Returns the id of the waiting request. */
    private function ask(User $by, string $kind, string $target = '', array $scopes = ['calendar', 'messages']): string
    {
        $this->actingAs($by)->postJson('/node/links/requests', ['kind' => $kind, 'target' => $target, 'scopes' => $scopes])->assertOk();

        return (string) DB::table('join_requests')->where('requester_user_id', $by->id)->where('kind', $kind)->where('status', 'pending')->orderByDesc('created_at')->value('id');
    }

    private function answer(User $by, string $requestId, bool $approve, ?array $scopes = null): TestResponse
    {
        return $this->actingAs($by)->postJson("/node/links/requests/$requestId/decide", ['approve' => $approve, 'scopes' => $scopes]);
    }

    private function statusOf(string $requestId): string
    {
        return (string) DB::table('join_requests')->where('id', $requestId)->value('status');
    }

    /** A second node that this node trusts: its row here, and the secret key it signs with. */
    private function otherNode(string $name): array
    {
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as the other node.');
        }
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The other node delivers one signed join-link message to this node. */
    private function fromNode(array $node, array $body): TestResponse
    {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', self::WIRE, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', self::WIRE, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** True when this node sent a signed message of this type for this request. */
    private function sentToNode(string $type, string $wireId): \Closure
    {
        return function (OutgoingRequest $r) use ($type, $wireId) {
            $body = json_decode($r->body(), true) ?: [];

            return str_ends_with($r->url(), self::WIRE) && $r->hasHeader('X-Federation-Signature') && ($body['type'] ?? null) === $type && ($body['wire_id'] ?? null) === $wireId;
        };
    }

    public function test_only_the_right_approver_decides_each_kind(): void
    {
        $op = $this->person('op@example.test', true);
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $eli = $this->person('eli@example.test');
        $fay = $this->person('fay@example.test');
        app(Households::class)->home($ann->id);
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Elm Bakers', 'agent_user_id' => $dee->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$eli, 'membership'], [$fay, 'profile']] as [$who, $task]) {
            DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $who->id, 'task' => $task, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        // A household: a head decides. A stranger and the person who asked do not.
        $r = $this->ask($bo, 'household', 'ann@example.test');
        $this->answer($cy, $r, true)->assertStatus(422);
        $this->answer($bo, $r, true)->assertStatus(422);
        $this->answer($op, $r, true)->assertStatus(422);
        $this->assertSame('pending', $this->statusOf($r));
        $this->answer($ann, $r, true)->assertOk();
        $this->assertSame('approved', $this->statusOf($r));

        // One person: only that person decides.
        $r = $this->ask($bo, 'person', 'cy@example.test');
        $this->answer($ann, $r, true)->assertStatus(422);
        $this->answer($op, $r, true)->assertStatus(422);
        $this->answer($cy, $r, true)->assertOk();

        // The community on this node: a node operator decides.
        $r = $this->ask($bo, 'community');
        $this->answer($ann, $r, true)->assertStatus(422);
        $this->answer($bo, $r, true)->assertStatus(422);
        $this->answer($op, $r, true)->assertOk();

        // An organization: the agent, or a delegate who holds the membership task. Another task is not enough.
        $r = $this->ask($bo, 'organization', $org);
        $this->answer($fay, $r, true)->assertStatus(422);
        $this->answer($cy, $r, true)->assertStatus(422);
        $this->answer($eli, $r, true)->assertOk();
        $r = $this->ask($cy, 'organization', $org);
        $this->answer($dee, $r, true)->assertOk();

        $this->assertSame(5, DB::table('peer_links')->where('status', 'active')->count());
        // Every decision is recorded with the person who made it.
        $this->assertSame(5, DB::table('join_link_events')->where('event', 'approved')->whereNotNull('actor_user_id')->count());
        $this->assertSame((string) $eli->id, (string) DB::table('join_requests')->where('kind', 'organization')->where('requester_user_id', $bo->id)->value('decided_by_user_id'));
    }

    public function test_a_refused_request_gives_no_link_and_a_request_is_decided_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        app(Households::class)->home($ann->id);

        $r = $this->ask($bo, 'household', 'ann@example.test');
        // A second request to the same place is refused while the first one waits.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'household', 'target' => 'ann@example.test', 'scopes' => ['calendar']])->assertStatus(422);
        $this->answer($ann, $r, false)->assertOk();
        $this->assertSame('refused', $this->statusOf($r));
        $this->assertSame(0, DB::table('peer_links')->count());
        // The same answer, or the other answer, sent again changes nothing.
        $this->answer($ann, $r, true)->assertStatus(422);
        $this->answer($ann, $r, false)->assertStatus(422);
        $this->assertSame('refused', $this->statusOf($r));
        $this->assertSame(0, DB::table('peer_links')->count());
        $this->assertSame(1, DB::table('join_link_events')->where('event', 'refused')->count());

        // Approve with less: the link allows only what the approver ticked, and never more than was asked.
        $r = $this->ask($bo, 'household', 'ann@example.test', ['calendar', 'messages', 'storage']);
        $this->answer($ann, $r, true, ['compute'])->assertStatus(422);
        $this->assertSame('pending', $this->statusOf($r));
        $this->answer($ann, $r, true, ['calendar', 'compute'])->assertOk();
        $link = DB::table('peer_links')->where('join_request_id', $r)->first();
        $this->assertSame(['calendar'], json_decode($link->scopes, true));
        $this->assertSame(1, DB::table('join_link_events')->where('event', 'approved_narrower')->count());
        $links = app(JoinLinks::class);
        $this->assertTrue($links->allows($link->id, 'calendar'));
        $this->assertFalse($links->allows($link->id, 'messages'));
        // A link that is on blocks a second request to the same place.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'household', 'target' => 'ann@example.test', 'scopes' => ['calendar']])->assertStatus(422);

        // Only the person who asked takes a request back. After that it cannot be approved.
        $r = $this->ask($cy, 'household', 'ann@example.test');
        $this->actingAs($ann)->postJson("/node/links/requests/$r/withdraw")->assertStatus(422);
        $this->actingAs($cy)->postJson("/node/links/requests/$r/withdraw")->assertOk();
        $this->answer($ann, $r, true)->assertStatus(422);
        $this->assertSame('withdrawn', $this->statusOf($r));
        $this->assertSame(1, DB::table('peer_links')->count());

        // A request needs a known target, a known kind and something to ask for.
        $this->actingAs($cy)->postJson('/node/links/requests', ['kind' => 'person', 'target' => 'nobody@example.test', 'scopes' => ['calendar']])->assertStatus(422);
        $this->actingAs($cy)->postJson('/node/links/requests', ['kind' => 'person', 'target' => 'cy@example.test', 'scopes' => ['calendar']])->assertStatus(422);
        $this->actingAs($cy)->postJson('/node/links/requests', ['kind' => 'person', 'target' => 'ann@example.test', 'scopes' => []])->assertStatus(422);
        $this->actingAs($cy)->postJson('/node/links/requests', ['kind' => 'planet', 'target' => 'ann@example.test', 'scopes' => ['calendar']])->assertStatus(422);
    }

    public function test_either_side_ends_a_link_and_it_stops_at_once(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        app(Households::class)->home($ann->id);
        $links = app(JoinLinks::class);

        // The person who asked ends it.
        $this->answer($ann, $this->ask($bo, 'household', 'ann@example.test'), true)->assertOk();
        $first = (string) DB::table('peer_links')->value('id');
        $this->assertTrue($links->allows($first, 'calendar'));
        $this->actingAs($cy)->postJson("/node/links/$first/end")->assertStatus(422);
        $this->assertTrue($links->allows($first, 'calendar'));
        $this->actingAs($bo)->postJson("/node/links/$first/end")->assertOk();
        $this->assertFalse($links->allows($first, 'calendar'));
        $row = DB::table('peer_links')->where('id', $first)->first();
        $this->assertSame(['ended', 'requester', (string) $bo->id], [$row->status, $row->ended_side, (string) $row->ended_by_user_id]);
        // A link ends once.
        $this->actingAs($ann)->postJson("/node/links/$first/end")->assertStatus(422);

        // The side that approved ends the next one.
        $this->answer($ann, $this->ask($bo, 'household', 'ann@example.test'), true)->assertOk();
        $second = (string) DB::table('peer_links')->where('status', 'active')->value('id');
        $this->actingAs($ann)->postJson("/node/links/$second/end")->assertOk();
        $this->assertFalse($links->allows($second, 'calendar'));
        $this->assertSame('target', DB::table('peer_links')->where('id', $second)->value('ended_side'));
        $this->assertSame(2, DB::table('join_link_events')->where('event', 'ended')->count());
        // Both people still see the ended links, with no end button left.
        $seen = $this->actingAs($bo)->getJson('/node/links')->assertOk()->json('links');
        $this->assertCount(2, $seen);
        $this->assertSame([false, false], array_column($seen, 'can_end'));
    }

    public function test_a_person_outside_a_household_does_not_see_its_requests(): void
    {
        // A person who is not signed in gets nothing and changes nothing.
        $this->getJson('/node/links')->assertUnauthorized();
        $this->postJson('/node/links/requests', ['kind' => 'community', 'scopes' => ['members']])->assertUnauthorized();
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $gus = $this->person('gus@example.test');
        $home = app(Households::class)->home($ann->id);
        // Gus is a member of the household and not a head.
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home->id, 'user_id' => $gus->id, 'role' => 'adult', 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->ask($bo, 'household', 'ann@example.test');

        foreach ([$cy, $gus] as $other) {
            $this->actingAs($other)->getJson('/node/links')->assertOk()->assertJsonCount(0, 'waiting')->assertJsonCount(0, 'requests')->assertJsonCount(0, 'links');
            $this->answer($other, $r, true)->assertStatus(422);
        }
        $this->actingAs($ann)->getJson('/node/links')->assertOk()->assertJsonCount(1, 'waiting')->assertJsonCount(0, 'requests')
            ->assertJsonPath('waiting.0.who', 'Bo')->assertJsonPath('waiting.0.target', 'Ann household')->assertJsonPath('waiting.0.can_decide', true)
            ->assertJsonPath('waiting.0.scopes', ['calendar', 'messages']);
        $this->actingAs($bo)->getJson('/node/links')->assertOk()->assertJsonCount(0, 'waiting')->assertJsonCount(1, 'requests')
            ->assertJsonPath('requests.0.can_withdraw', true)->assertJsonPath('requests.0.can_decide', false)->assertJsonPath('requests.0.status', 'pending');

        // After the approval both sides list the link. The people outside still see nothing.
        $this->answer($ann, $r, true)->assertOk()->assertJsonCount(1, 'links')->assertJsonCount(0, 'waiting')->assertJsonPath('links.0.my_side', 'target');
        $this->actingAs($bo)->getJson('/node/links')->assertJsonCount(1, 'links')->assertJsonPath('links.0.my_side', 'requester')->assertJsonPath('links.0.can_end', true);
        $this->actingAs($cy)->getJson('/node/links')->assertJsonCount(0, 'links');
        $this->actingAs($gus)->getJson('/node/links')->assertJsonCount(0, 'links');
    }

    public function test_a_request_to_another_node_is_signed_and_its_answer_cannot_be_replayed(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $bo = $this->person('bo@example.test');
        Http::fake(['*' => Http::response(['state' => 'pending'], 200)]);

        // Only the node operator asks another node for a community link.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'community', 'peer_id' => $oak['id'], 'scopes' => ['members']])->assertStatus(422);
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => (string) Str::uuid(), 'target' => 'kim@oak.example.test', 'scopes' => ['calendar']])->assertStatus(422);
        Http::assertNothingSent();

        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar', 'messages'], 'message' => 'Hello from Bo'])
            ->assertOk()->assertJsonPath('requests.0.node', 'Oak node')->assertJsonPath('requests.0.not_told', false);
        $row = DB::table('join_requests')->first();
        $this->assertSame(['outgoing', 'pending', $oak['server_id'], null], [$row->direction, $row->status, (string) $row->peer_server_id, $row->owed]);
        Http::assertSent(function (OutgoingRequest $r) use ($row) {
            $body = json_decode($r->body(), true) ?: [];

            return $r->url() === 'https://oak-node.example.test'.self::WIRE && $r->hasHeader('X-Federation-Signature') && $r->hasHeader('X-Federation-Server-Id')
                && $body['type'] === 'request' && $body['wire_id'] === $row->wire_id && $body['kind'] === 'person' && $body['target_ref'] === 'kim@oak.example.test'
                && $body['requester_name'] === 'Bo' && $body['scopes'] === ['calendar', 'messages'] && $body['message'] === 'Hello from Bo';
        });
        app('auth')->forgetGuards();

        // A message with no signature, and a decision from a node the request was not sent to, change nothing.
        $decision = ['type' => 'decision', 'wire_id' => $row->wire_id, 'decision' => 'approved', 'scopes' => ['calendar', 'compute'], 'decided_by_name' => 'Kim'];
        $this->postJson(self::WIRE, $decision)->assertStatus(401);
        $this->fromNode($pine, $decision)->assertStatus(404);
        $this->assertSame('pending', $this->statusOf($row->id));
        $this->assertSame(0, DB::table('peer_links')->count());

        // The node that was asked approves with less. The link never allows more than was asked.
        $this->fromNode($oak, $decision)->assertOk()->assertJsonPath('state', 'approved');
        $link = DB::table('peer_links')->first();
        $this->assertSame(['outgoing', 'active', ['calendar'], $row->wire_id], [$link->direction, $link->status, json_decode($link->scopes, true), $link->wire_id]);
        // The same answer again, or the opposite answer, makes no second link and does not change the first.
        $this->fromNode($oak, $decision)->assertOk()->assertJsonPath('state', 'approved');
        $this->fromNode($oak, ['type' => 'decision', 'wire_id' => $row->wire_id, 'decision' => 'refused'])->assertOk()->assertJsonPath('state', 'approved');
        $this->assertSame(1, DB::table('peer_links')->count());
        $this->assertSame('approved', $this->statusOf($row->id));
        $this->assertSame(1, DB::table('join_link_events')->where('event', 'approved')->count());

        // Bo ends the link. It stops here at once and the other node is told.
        $this->actingAs($bo)->postJson("/node/links/{$link->id}/end")->assertOk()->assertJsonPath('links.0.status', 'ended')->assertJsonPath('links.0.not_told', false);
        $this->assertFalse(app(JoinLinks::class)->allows($link->id, 'calendar'));
        Http::assertSent($this->sentToNode('end', $row->wire_id));
    }

    public function test_a_link_proposed_on_the_sharing_page_is_a_signed_request_and_the_list_shows_live_state_and_path(): void
    {
        foreach (['node_relays', 'node_zone'] as $table) {
            Schema::dropIfExists($table);
        }
        (require base_path('database/migrations/2026_12_18_170000_create_node_zone_and_relays.php'))->up();
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $home = $this->otherNode('Home node');
        DB::table('federation_peers')->where('id', $home['id'])->update(['url' => 'http://192.168.1.20:8080']);
        $bo = $this->person('bo@example.test');
        $ann = $this->person('ann@example.test');
        Http::fake(['*' => Http::response(['state' => 'pending'], 200)]);
        // The Sharing page holds the form that proposes a link.
        $this->assertStringContainsString('JoinLinks', (string) file_get_contents(resource_path('js/Components/Sharing/BoxLinks.vue')));
        $propose = function (array $node, string $target) use ($bo) {
            $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $node['id'], 'target' => $target, 'scopes' => ['calendar']])->assertOk();

            return DB::table('join_requests')->where('peer_server_id', $node['server_id'])->first();
        };

        // Each proposal leaves as a signed request to the other box.
        $toOak = $propose($oak, 'kim@oak.example.test');
        $toPine = $propose($pine, 'lee@pine.example.test');
        $toHome = $propose($home, 'mo@home.example.test');
        foreach ([$toOak, $toPine, $toHome] as $row) {
            Http::assertSent($this->sentToNode('request', (string) $row->wire_id));
        }
        $this->actingAs($bo)->getJson('/node/links')->assertOk()->assertJsonCount(3, 'requests')->assertJsonPath('requests.0.status', 'pending')->assertJsonCount(0, 'links');
        app('auth')->forgetGuards();

        // Pine refuses. Oak and Home approve.
        $this->fromNode($pine, ['type' => 'decision', 'wire_id' => $toPine->wire_id, 'decision' => 'refused', 'decided_by_name' => 'Lee'])->assertOk()->assertJsonPath('state', 'refused');
        $this->fromNode($oak, ['type' => 'decision', 'wire_id' => $toOak->wire_id, 'decision' => 'approved', 'scopes' => ['calendar'], 'decided_by_name' => 'Kim'])->assertOk();
        $this->fromNode($home, ['type' => 'decision', 'wire_id' => $toHome->wire_id, 'decision' => 'approved', 'scopes' => ['calendar'], 'decided_by_name' => 'Mo'])->assertOk();
        $this->assertSame('refused', $this->statusOf($toPine->id));
        $this->assertSame(0, DB::table('peer_links')->where('peer_server_id', $pine['server_id'])->count());
        // A link on this box between two people.
        $this->actingAs($ann)->postJson('/node/links/requests', ['kind' => 'person', 'target' => 'bo@example.test', 'scopes' => ['calendar']])->assertOk();
        $this->answer($bo, (string) DB::table('join_requests')->where('requester_user_id', $ann->id)->value('id'), true)->assertOk();

        // The list shows each link with its state and the path it uses.
        $paths = function () use ($bo): array {
            $out = [];
            foreach ($this->actingAs($bo)->getJson('/node/links')->assertOk()->json('links') as $l) {
                $out[$l['node'] ?? 'this box'] = [$l['status'], $l['path'], $l['via'], $l['peer_state']];
            }
            ksort($out);

            return $out;
        };
        $this->assertSame([
            'Home node' => ['active', 'lan', null, 'trust_established'],
            'Oak node' => ['active', 'direct', null, 'trust_established'],
            'this box' => ['active', 'same_box', null, null],
        ], $paths());

        // Oak carries traffic for this box through its relay. The list says so and names the relaying box.
        $oakLink = DB::table('peer_links')->where('peer_server_id', $oak['server_id'])->first();
        DB::table('node_relays')->insert(['id' => (string) Str::uuid(), 'wire_id' => $oakLink->wire_id, 'link_id' => $oakLink->id, 'role' => 'client',
            'peer_server_id' => $oak['server_id'], 'peer_name' => 'Oak node', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['active', 'relay', 'Oak node', 'trust_established'], $paths()['Oak node']);
        // This box relays for Home. The list says that path passes this box.
        DB::table('node_relays')->delete();
        $homeLink = DB::table('peer_links')->where('peer_server_id', $home['server_id'])->first();
        DB::table('node_relays')->insert(['id' => (string) Str::uuid(), 'wire_id' => $homeLink->wire_id, 'link_id' => $homeLink->id, 'role' => 'relay',
            'peer_server_id' => $home['server_id'], 'peer_name' => 'Home node', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['active', 'relay', 'Elm node', 'trust_established'], $paths()['Home node']);
        $this->assertSame(['active', 'direct', null, 'trust_established'], $paths()['Oak node']);
        // A box this node no longer trusts shows as gone.
        DB::table('federation_peers')->where('id', $oak['id'])->update(['status' => 'departed']);
        $this->assertSame('departed', $paths()['Oak node'][3]);
        // A box that is not trusted cannot speak for the link.
        app('auth')->forgetGuards();
        $this->fromNode($oak, ['type' => 'end', 'wire_id' => $toOak->wire_id])->assertStatus(401);
        DB::table('federation_peers')->where('id', $oak['id'])->update(['status' => 'trust_established']);

        // The other side ends one link. This side ends the other. The list shows both ended, with no path.
        $this->fromNode($oak, ['type' => 'end', 'wire_id' => $toOak->wire_id])->assertOk();
        $this->actingAs($bo)->postJson("/node/links/{$homeLink->id}/end")->assertOk();
        Http::assertSent($this->sentToNode('end', (string) $toHome->wire_id));
        $after = $paths();
        $this->assertSame(['ended', null, null, null], $after['Oak node']);
        $this->assertSame(['ended', null, null, null], $after['Home node']);
        $this->assertFalse(app(JoinLinks::class)->allows((string) $oakLink->id, 'calendar'));
        $this->assertFalse(app(JoinLinks::class)->allows((string) $homeLink->id, 'calendar'));
    }

    public function test_a_request_from_another_node_waits_for_the_approver_and_arrives_once(): void
    {
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $ann = $this->person('ann@example.test');
        $cy = $this->person('cy@example.test');
        app(Households::class)->home($ann->id);
        Http::fake(['*' => Http::response(['state' => 'approved'], 200)]);
        $wire = (string) Str::uuid();
        $ask = ['type' => 'request', 'wire_id' => $wire, 'kind' => 'household', 'target_ref' => 'ann@example.test', 'requester_name' => 'Kim', 'scopes' => ['calendar', 'messages', 'not-a-scope'], 'message' => 'We are cousins'];

        // A target this node does not hold gives no row.
        $this->fromNode($oak, ['wire_id' => (string) Str::uuid(), 'target_ref' => 'nobody@example.test'] + $ask)->assertStatus(404);
        $this->assertSame(0, DB::table('join_requests')->count());

        $this->fromNode($oak, $ask)->assertOk()->assertJsonPath('state', 'pending');
        // The same request again makes no second row. Another node cannot reuse its id.
        $this->fromNode($oak, $ask)->assertOk()->assertJsonPath('state', 'pending');
        $this->fromNode($pine, $ask)->assertStatus(409);
        $this->assertSame(1, DB::table('join_requests')->count());
        $row = DB::table('join_requests')->first();
        $this->assertSame(['incoming', 'Kim', $oak['server_id'], ['calendar', 'messages']], [$row->direction, $row->requester_name, (string) $row->peer_server_id, json_decode($row->scopes, true)]);

        // The head sees who asks and from which node. A person outside the household sees nothing.
        $this->actingAs($cy)->getJson('/node/links')->assertOk()->assertJsonCount(0, 'waiting');
        $this->answer($cy, $row->id, true)->assertStatus(422);
        $this->actingAs($ann)->getJson('/node/links')->assertOk()->assertJsonCount(1, 'waiting')
            ->assertJsonPath('waiting.0.who', 'Kim')->assertJsonPath('waiting.0.node', 'Oak node')->assertJsonPath('waiting.0.message', 'We are cousins');
        Http::assertNothingSent();

        // The head approves with less. The other node gets the signed decision.
        $this->answer($ann, $row->id, true, ['calendar'])->assertOk()->assertJsonPath('links.0.node', 'Oak node')->assertJsonPath('links.0.my_side', 'target');
        Http::assertSent(function (OutgoingRequest $r) use ($wire) {
            $body = json_decode($r->body(), true) ?: [];

            return $this->sentToNode('decision', $wire)($r) && $body['decision'] === 'approved' && $body['scopes'] === ['calendar'] && $body['decided_by_name'] === 'Ann';
        });
        $link = DB::table('peer_links')->first();
        $this->assertSame(['incoming', 'active', null], [$link->direction, $link->status, $link->owed]);
        app('auth')->forgetGuards();

        // A node that does not hold the link cannot end it. The node that holds it can.
        $this->fromNode($pine, ['type' => 'end', 'wire_id' => $wire])->assertStatus(404);
        $this->assertTrue(app(JoinLinks::class)->allows($link->id, 'calendar'));
        $this->fromNode($oak, ['type' => 'end', 'wire_id' => $wire])->assertOk()->assertJsonPath('state', 'ended');
        $this->assertFalse(app(JoinLinks::class)->allows($link->id, 'calendar'));
        $this->assertSame('requester', DB::table('peer_links')->where('id', $link->id)->value('ended_side'));

        // The first request sent again after all of this opens nothing.
        $this->fromNode($oak, $ask)->assertOk()->assertJsonPath('state', 'approved');
        $this->assertSame(1, DB::table('join_requests')->count());
        $this->assertSame(1, DB::table('peer_links')->count());
        $this->assertSame('ended', DB::table('peer_links')->value('status'));
        $this->actingAs($ann)->postJson("/node/links/{$link->id}/end")->assertStatus(422);
    }

    public function test_a_message_the_other_node_did_not_get_is_sent_again(): void
    {
        $oak = $this->otherNode('Oak node');
        $bo = $this->person('bo@example.test');
        // The other node fails once, then answers.
        Http::fake(['*' => Http::sequence()->pushStatus(500)->push(['state' => 'pending'], 200)]);

        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar']])
            ->assertOk()->assertJsonPath('requests.0.not_told', true);
        $this->assertSame('request', DB::table('join_requests')->value('owed'));

        $this->assertSame(1, app(JoinLinks::class)->resend());
        $this->assertNull(DB::table('join_requests')->value('owed'));
        $this->assertSame(0, app(JoinLinks::class)->resend());
        Http::assertSentCount(2);

        // With links to other nodes switched off, nothing is sent and the endpoint is absent.
        DB::table('instance_settings')->update(['federation_enabled' => false]);
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'lee@oak.example.test', 'scopes' => ['calendar']])->assertStatus(422);
        $this->fromNode($oak, ['type' => 'end', 'wire_id' => (string) Str::uuid()])->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_only_the_join_link_answer_closes_a_message_and_a_crossed_withdrawal_ends_the_link(): void
    {
        $oak = $this->otherNode('Oak node');
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        app(Households::class)->home($ann->id);
        // First a 404 that is not the answer of the join-link endpoint (links switched off there). Then its real "not found".
        Http::fake(['*' => Http::sequence()->push(['message' => ''], 404)->push(['state' => 'not_found'], 404)->push(['state' => 'approved'], 200)]);

        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $oak['id'], 'target' => 'kim@oak.example.test', 'scopes' => ['calendar']])->assertOk();
        $row = DB::table('join_requests')->first();
        $this->assertSame(['pending', 'request'], [$row->status, $row->owed]);
        $this->assertSame(1, app(JoinLinks::class)->resend());
        $row = DB::table('join_requests')->first();
        $this->assertSame(['refused', null], [$row->status, $row->owed]);
        $this->assertSame(1, DB::table('join_link_events')->where('event', 'not_found')->count());

        // The other node asks, the head approves, and a withdrawal that crossed the approval arrives after it.
        $wire = (string) Str::uuid();
        $this->fromNode($oak, ['type' => 'request', 'wire_id' => $wire, 'kind' => 'household', 'target_ref' => 'ann@example.test', 'requester_name' => 'Kim', 'scopes' => ['calendar']])->assertOk();
        $incoming = (string) DB::table('join_requests')->where('wire_id', $wire)->value('id');
        $this->answer($ann, $incoming, true)->assertOk();
        $link = DB::table('peer_links')->where('wire_id', $wire)->first();
        $this->assertTrue(app(JoinLinks::class)->allows($link->id, 'calendar'));
        $this->fromNode($oak, ['type' => 'withdraw', 'wire_id' => $wire])->assertOk()->assertJsonPath('state', 'approved');
        $this->assertFalse(app(JoinLinks::class)->allows($link->id, 'calendar'));
        $this->assertSame(['ended', 'requester'], [DB::table('peer_links')->where('id', $link->id)->value('status'), DB::table('peer_links')->where('id', $link->id)->value('ended_side')]);
        $this->assertFalse(app(JoinLinks::class)->allows('not-an-id', 'calendar'));
    }

    /**
     * Lane join (W-0780, design S2.3): approving a household request on this same box adds the
     * person to the household. A member who left comes back as active. Ending the link takes the
     * person out again, and a head is never taken out. A refusal adds nobody.
     */
    public function test_a_same_box_household_approval_writes_the_member_and_an_end_takes_it_back(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $home = app(Households::class)->home($ann->id);
        $member = fn (User $u) => DB::table('household_members')->where('household_id', $home->id)->where('user_id', $u->id)->first();

        $this->answer($ann, $this->ask($cy, 'household', 'ann@example.test'), false)->assertOk();
        $this->assertNull($member($cy));

        $this->answer($ann, $this->ask($bo, 'household', 'ann@example.test'), true)->assertOk();
        $this->assertSame(['active', 'adult'], [$member($bo)->status, $member($bo)->role]);
        $this->assertNotNull($member($bo)->joined_at);
        $this->assertNotNull(app(Households::class)->membership((string) $bo->id, (string) $home->id));
        // Asking again is refused: the person is a member now.
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'household', 'target' => 'ann@example.test', 'scopes' => ['calendar']])->assertStatus(422);

        $link = (string) DB::table('peer_links')->where('requester_user_id', $bo->id)->where('status', 'active')->value('id');
        $this->actingAs($bo)->postJson("/node/links/$link/end")->assertOk();
        $this->assertSame('left', $member($bo)->status);
        $this->assertSame('active', $member($ann)->status, 'Ann is not the person of the link and stays.');

        // A person who left asks again and is approved: the same row is active again.
        $this->answer($ann, $this->ask($bo, 'household', 'ann@example.test'), true)->assertOk();
        $this->assertSame('active', $member($bo)->status);
        $this->assertSame(1, DB::table('household_members')->where('household_id', $home->id)->where('user_id', $bo->id)->count());

        // Bo is made a head of the household. Ending Bo's link now takes nobody out: a head is never taken out.
        DB::table('household_members')->where('household_id', $home->id)->where('user_id', $bo->id)->update(['role' => 'head']);
        $link = (string) DB::table('peer_links')->where('requester_user_id', $bo->id)->where('status', 'active')->value('id');
        $this->assertNotSame('', $link);
        $this->actingAs($bo)->postJson("/node/links/$link/end")->assertOk();
        $this->assertNotSame('active', DB::table('peer_links')->where('id', $link)->value('status'), 'The link ended.');
        $this->assertSame(['active', 'head'], [$member($bo)->status, $member($bo)->role], 'The head stays in the household.');
    }
}
