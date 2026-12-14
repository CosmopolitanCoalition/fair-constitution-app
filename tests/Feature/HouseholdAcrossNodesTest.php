<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\FederationClient;
use App\Services\Household\HouseholdAcross;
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
 * W-0618 - household rules across two boxes. A household on this node holds a member whose home
 * is another node, as a reference to that person's household link. Under "adults together" a
 * proposal goes to that node over the signed peer channel, and the member's signed answer comes
 * back. The act runs only when every adult on both boxes agreed. A no on either box closes it on
 * both. An answer for a closed proposal is refused, and an answer signed with the wrong key never
 * reaches the household.
 *
 * Runs on the sqlite fixture connection. The second node is simulated: a key pair that signs what
 * it sends here, and a faked HTTP client that records what this node sends there. Each test plays
 * one side: the household's node, or the member's node.
 */
class HouseholdAcrossNodesTest extends TestCase
{
    private const JOIN_WIRE = '/api/federation/join-link';

    private const WIRE = '/api/federation/household-vote';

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
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('type')->default('household');
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::dropIfExists('jurisdictions');
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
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
        foreach (['household_remote_votes', 'household_proposal_answers', 'household_proposal_deliveries', 'household_remote_members',
            'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests', 'org_staff_grants'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_09_13_190000_org_staff_grants', '2026_12_25_100000_household_kit', '2026_12_17_170000_create_join_requests_and_peer_links',
            '2026_12_18_110000_create_consent_ledger', '2026_12_26_110000_household_across_nodes'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        // A known node that presents a bad signature is written to the audit chain. That chain is a PostgreSQL statement. Here an append only returns an entry.
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);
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
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** The other node delivers one signed message here. With $secret the signature is made with that key instead. */
    private function fromNode(array $node, string $path, array $body, ?string $secret = null): TestResponse
    {
        app('auth')->forgetGuards();
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $secret ?? $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** True for a signed household message of this type, about this proposal, sent by this node. */
    private function sent(string $type, string $proposalId, ?string $status = null): \Closure
    {
        return function (OutgoingRequest $r) use ($type, $proposalId, $status) {
            $b = json_decode($r->body(), true) ?: [];

            return str_ends_with($r->url(), self::WIRE) && $r->hasHeader('X-Federation-Signature')
                && ($b['type'] ?? null) === $type && ($b['proposal_id'] ?? null) === $proposalId
                && ($status === null || ($b['status'] ?? null) === $status);
        };
    }

    private function openProposal(string $hid): object
    {
        return DB::table('household_proposals')->where('household_id', $hid)->where('status', 'open')->orderByDesc('created_at')->first();
    }

    private function householdName(string $hid): string
    {
        return (string) DB::table('households')->where('id', $hid)->value('name');
    }

    /**
     * This node is the household's node. Ann is the head and Bo an adult here. Kim lives on the
     * Oak node and joins the household through an approved household link.
     */
    public function test_an_act_passes_only_when_the_adults_on_both_boxes_agree(): void
    {
        Http::fake(fn () => Http::response(['state' => 'open'], 200));
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $hid = app(Households::class)->home($ann->id)->id;
        $this->actingAs($ann)->postJson("/household/$hid/invite", ['email' => $bo->email, 'role' => 'adult'])->assertOk();
        $this->actingAs($bo)->postJson("/household/$hid/respond", ['accept' => true])->assertOk();
        $this->actingAs($ann)->patchJson("/household/$hid", ['name' => 'Elm home'])->assertOk();
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');

        // Kim's node asks to join the household. Ann approves the link.
        $wire = (string) Str::uuid();
        $this->fromNode($oak, self::JOIN_WIRE, ['type' => 'request', 'wire_id' => $wire, 'kind' => 'household', 'target_ref' => 'ann@example.test',
            'requester_name' => 'Kim', 'scopes' => ['members']])->assertOk();
        $request = (string) DB::table('join_requests')->where('wire_id', $wire)->value('id');
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $link = (string) DB::table('peer_links')->where('wire_id', $wire)->value('id');

        // Kim is held as a reference to the link and the node. No local login is made for her.
        $this->actingAs($bo)->postJson("/household/$hid/across/members", ['link_id' => $link, 'role' => 'adult'])->assertStatus(422);
        $this->actingAs($ann)->postJson("/household/$hid/across/members", ['link_id' => $link, 'role' => 'adult'])->assertOk()
            ->assertJsonPath('households.0.members.0.name', 'Kim')->assertJsonPath('households.0.members.0.linked', true);
        $this->assertSame(['ann@example.test', 'bo@example.test'], DB::table('users')->orderBy('email')->pluck('email')->all());
        $member = DB::table('household_remote_members')->first();
        $this->assertSame([$wire, $oak['server_id']], [(string) $member->link_wire_id, (string) $member->peer_server_id]);

        // Adults decide together. Ann proposes a new name.
        $this->actingAs($ann)->postJson("/household/$hid/rule", ['rule' => 'adults_together'])->assertOk();
        $this->actingAs($ann)->patchJson("/household/$hid", ['name' => 'Elm house'])->assertStatus(422);
        $p = $this->openProposal($hid);
        $this->assertSame('rename', $p->act);

        // With no grant in the consent ledger nothing about the proposal leaves this node.
        Http::assertNotSent($this->sent('proposal', (string) $p->id));
        $this->assertSame('no_grant', DB::table('household_proposal_deliveries')->where('proposal_id', $p->id)->value('held'));

        // Ann shares the member list with Kim. The next send carries the proposal, signed, to the Oak node.
        $this->actingAs($ann)->postJson('/settings/sharing', ['link_id' => $link, 'what_type' => 'kind', 'what_id' => 'members', 'verbs' => ['read']])->assertOk();
        $this->assertSame(1, app(HouseholdAcross::class)->resend());
        Http::assertSent(fn (OutgoingRequest $r) => $this->sent('proposal', (string) $p->id)($r)
            && str_starts_with($r->url(), 'https://oak-node.example.test') && (json_decode($r->body(), true)['details']['name'] ?? null) === 'Elm house');

        // Bo agrees. Every adult on this box agreed, and the act still waits for Kim.
        $this->actingAs($bo)->postJson("/household/$hid/kit/proposals/{$p->id}/agree")->assertOk();
        $this->assertSame('open', DB::table('household_proposals')->where('id', $p->id)->value('status'));
        $this->assertSame('Elm home', $this->householdName($hid));
        $this->actingAs($ann)->getJson('/household/across')->assertOk()->assertJsonPath('households.0.proposals.0.remote.0.answer', null)
            ->assertJsonPath('households.0.proposals.0.remote.0.told', true);

        $yes = ['type' => 'answer', 'proposal_id' => (string) $p->id, 'link_wire_id' => $wire, 'answer' => 'agree'];
        // An answer signed with the wrong key never reaches the household.
        $this->fromNode($oak, self::WIRE, $yes, sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))->assertStatus(401);
        // Another trusted node cannot answer for Kim.
        $this->fromNode($pine, self::WIRE, $yes)->assertStatus(404);
        $this->assertSame(0, DB::table('household_proposal_answers')->count());
        $this->assertSame('open', DB::table('household_proposals')->where('id', $p->id)->value('status'));

        // Kim agrees on her node. The answer arrives signed. The act runs, and the result goes back.
        $this->fromNode($oak, self::WIRE, $yes)->assertOk()->assertJsonPath('state', 'done');
        $this->assertSame('done', DB::table('household_proposals')->where('id', $p->id)->value('status'));
        $this->assertSame('Elm house', $this->householdName($hid));
        $answer = DB::table('household_proposal_answers')->first();
        $this->assertSame(['agree', $oak['server_id']], [$answer->answer, (string) $answer->from_server_id]);
        $this->assertNotEmpty($answer->signature);
        Http::assertSent($this->sent('result', (string) $p->id, 'done'));

        // An answer for a closed proposal is refused.
        $this->fromNode($oak, self::WIRE, $yes)->assertStatus(409)->assertJsonPath('state', 'closed')->assertJsonPath('result', 'done')->assertJsonPath('counted', true);
        $this->fromNode($oak, self::WIRE, ['answer' => 'refuse'] + $yes)->assertStatus(409)->assertJsonPath('counted', false);
        // A field that is a list in place of text is refused.
        $this->fromNode($oak, self::WIRE, ['answer' => ['agree']] + $yes)->assertStatus(422);
        $this->assertSame(1, DB::table('household_proposal_answers')->count());

        // A no from Kim closes the next proposal on this box too, and the result goes back.
        $this->actingAs($ann)->patchJson("/household/$hid", ['name' => 'Oak house'])->assertStatus(422);
        $second = $this->openProposal($hid);
        Http::assertSent($this->sent('proposal', (string) $second->id));
        $this->fromNode($oak, self::WIRE, ['type' => 'answer', 'proposal_id' => (string) $second->id, 'link_wire_id' => $wire, 'answer' => 'refuse'])
            ->assertOk()->assertJsonPath('state', 'refused');
        $this->assertSame('refused', DB::table('household_proposals')->where('id', $second->id)->value('status'));
        Http::assertSent($this->sent('result', (string) $second->id, 'refused'));
        $this->actingAs($bo)->postJson("/household/$hid/kit/proposals/{$second->id}/agree")->assertStatus(422);
        $this->assertSame('Elm house', $this->householdName($hid));

        // A no from an adult here also closes it for Kim's node.
        $this->actingAs($ann)->patchJson("/household/$hid", ['name' => 'Ash house'])->assertStatus(422);
        $third = $this->openProposal($hid);
        $this->actingAs($bo)->postJson("/household/$hid/kit/proposals/{$third->id}/refuse")->assertOk();
        Http::assertSent($this->sent('result', (string) $third->id, 'refused'));

        // The link ends. Kim no longer counts, and a household of two local adults decides alone again.
        $this->actingAs($ann)->postJson("/node/links/$link/end")->assertOk();
        $this->assertFalse(app(HouseholdAcross::class)->hasRemoteAdults($hid));
    }

    /**
     * This node is the member's node. Kim lives here. Her household lives on the Oak node. Kim
     * sees its proposals here and answers here. Her answer goes back signed by this node.
     */
    public function test_the_member_answers_on_her_own_node(): void
    {
        $closed = (string) Str::uuid();
        Http::fake(function (OutgoingRequest $r) use ($closed) {
            $b = json_decode($r->body(), true) ?: [];
            if (str_ends_with($r->url(), self::WIRE) && ($b['type'] ?? '') === 'answer') {
                if (($b['proposal_id'] ?? '') === $closed) {
                    return Http::response(['state' => 'closed', 'result' => 'done'], 409);
                }

                return Http::response(['state' => ($b['answer'] ?? '') === 'refuse' ? 'refused' : 'open'], 200);
            }

            return Http::response(['state' => 'pending'], 200);
        });
        $kim = $this->person('kim@example.test');
        $lu = $this->person('lu@example.test');
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');

        // Kim asks to join a household on the Oak node. The Oak node approves.
        $this->actingAs($kim)->postJson('/node/links/requests', ['kind' => 'household', 'peer_id' => $oak['id'], 'target' => 'ann@oak.example.test', 'scopes' => ['members']])->assertOk();
        $wire = (string) DB::table('join_requests')->value('wire_id');
        $this->fromNode($oak, self::JOIN_WIRE, ['type' => 'decision', 'wire_id' => $wire, 'decision' => 'approved', 'scopes' => ['members'], 'decided_by_name' => 'Ann'])->assertOk();
        $this->assertSame('active', DB::table('peer_links')->where('wire_id', $wire)->value('status'));

        $proposal = fn (string $id, array $extra = []) => $extra + ['type' => 'proposal', 'proposal_id' => $id, 'link_wire_id' => $wire, 'household_name' => 'Elm house',
            'act' => 'rename', 'details' => ['name' => 'Elm cottage', 'user_id' => (string) $kim->id], 'proposed_by_name' => 'Ann'];
        $first = (string) Str::uuid();

        // A proposal signed with the wrong key, from a node the link does not name, or for an unknown act, is not kept.
        $this->fromNode($oak, self::WIRE, $proposal($first), sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair()))->assertStatus(401);
        $this->fromNode($pine, self::WIRE, $proposal($first))->assertStatus(404);
        $this->fromNode($oak, self::WIRE, $proposal($first, ['act' => 'delete_everything']))->assertStatus(422);
        $this->assertSame(0, DB::table('household_remote_votes')->count());

        // The Oak node sends the proposal. It is kept once, marked with its source node.
        $this->fromNode($oak, self::WIRE, $proposal($first))->assertOk()->assertJsonPath('state', 'open');
        $this->fromNode($oak, self::WIRE, $proposal($first))->assertOk();
        $this->assertSame(1, DB::table('household_remote_votes')->count());
        $this->assertSame($oak['server_id'], (string) DB::table('household_remote_votes')->value('peer_server_id'));
        $view = $this->actingAs($kim)->getJson('/household/across')->assertOk()->assertJsonPath('votes.0.act', 'rename')
            ->assertJsonPath('votes.0.details.name', 'Elm cottage')->assertJsonPath('votes.0.may_answer', true)->assertJsonPath('votes.0.node', 'Oak node');
        // A local id named in the incoming text is not looked up here.
        $this->assertArrayNotHasKey('person', $view->json('votes.0.details'));
        $vote = (string) $view->json('votes.0.id');

        // Only Kim answers her copy.
        $this->actingAs($lu)->postJson("/household/across/votes/$vote/answer", ['agree' => true])->assertStatus(422);
        // Kim agrees. The answer goes to the Oak node, signed by this node.
        $this->actingAs($kim)->postJson("/household/across/votes/$vote/answer", ['agree' => true])->assertOk()->assertJsonPath('votes.0.answer', 'agree');
        Http::assertSent(fn (OutgoingRequest $r) => $this->sent('answer', $first)($r) && str_starts_with($r->url(), 'https://oak-node.example.test')
            && (json_decode($r->body(), true)['answer'] ?? null) === 'agree' && (json_decode($r->body(), true)['link_wire_id'] ?? null) === $wire);
        $this->actingAs($kim)->postJson("/household/across/votes/$vote/answer", ['agree' => false])->assertStatus(422);

        // The Oak node says it was done. Both boxes now hold the same result. A later message never reopens it.
        $result = ['type' => 'result', 'proposal_id' => $first, 'link_wire_id' => $wire, 'status' => 'done'];
        $this->fromNode($pine, self::WIRE, $result)->assertStatus(404);
        $this->fromNode($oak, self::WIRE, $result)->assertOk()->assertJsonPath('state', 'done');
        $this->fromNode($oak, self::WIRE, ['status' => 'refused'] + $result)->assertOk()->assertJsonPath('state', 'done');
        $this->assertSame('done', DB::table('household_remote_votes')->where('id', $vote)->value('status'));

        // Kim says no to the next proposal. The Oak node closes it, and her copy shows it.
        $second = (string) Str::uuid();
        $this->fromNode($oak, self::WIRE, $proposal($second))->assertOk();
        $vote2 = (string) DB::table('household_remote_votes')->where('proposal_wire_id', $second)->value('id');
        $this->actingAs($kim)->postJson("/household/across/votes/$vote2/answer", ['agree' => false])->assertOk();
        $this->assertSame(['refused', 'refuse'], array_values((array) DB::table('household_remote_votes')->where('id', $vote2)->first(['status', 'answer'])));

        // An answer that reaches a proposal already closed there is refused there. Her copy says it was not counted.
        $this->fromNode($oak, self::WIRE, $proposal($closed))->assertOk();
        $vote3 = (string) DB::table('household_remote_votes')->where('proposal_wire_id', $closed)->value('id');
        $this->actingAs($kim)->postJson("/household/across/votes/$vote3/answer", ['agree' => true])->assertOk();
        $row = DB::table('household_remote_votes')->where('id', $vote3)->first();
        $this->assertSame(['done', null], [$row->status, $row->owed]);
        $this->assertStringContainsString('not counted', (string) $row->result_note);

        // The link ends. A new proposal for it is not kept.
        $link = (string) DB::table('peer_links')->where('wire_id', $wire)->value('id');
        $this->actingAs($kim)->postJson("/node/links/$link/end")->assertOk();
        $this->fromNode($oak, self::WIRE, $proposal((string) Str::uuid()))->assertStatus(404);
    }
}
