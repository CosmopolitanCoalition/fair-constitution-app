<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Household\HouseholdAcross;
use App\Services\Household\Households;
use App\Services\Mesh\Probes\HouseholdApprovalProbe;
use App\Services\Mesh\TwoNodeProbe;
use App\Support\StoredText;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * W-0618 step of the two-node check. The probe finds a household of the owner with an adult
 * member on the named node and sends that node the lightest signed household message. It passes
 * against a good node, fails with a plain reason against a node that refuses, is skipped when
 * there is nothing to check, and leaves no row behind.
 *
 * Runs on the sqlite fixture connection. The second node is simulated as in
 * HouseholdAcrossNodesTest: a key pair that signs what it sends here, and a faked HTTP client that
 * answers as that node would. The faked node checks the signature of this node.
 */
class HouseholdApprovalProbeTest extends TestCase
{
    private const JOIN_WIRE = '/api/federation/join-link';

    /** How the simulated node answers household messages: good, refuse, not_ready or down. */
    private string $peerMode = 'good';

    /** The household tables, and every other table the probe could touch. */
    private const WATCHED = ['households', 'household_members', 'household_proposals', 'household_proposal_deliveries', 'household_proposal_answers',
        'household_remote_votes', 'household_remote_members', 'consent_grants', 'consent_entries', 'peer_links', 'join_requests'];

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
        app(InstanceIdentityService::class)->ensureIdentity();
        $audit = $this->createMock(AuditService::class);
        $audit->method('append')->willReturnCallback(fn (...$args) => (new AuditEntry)->forceFill(['event' => (string) $args[1]]));
        $this->app->instance(AuditService::class, $audit);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        // The simulated node. It answers household messages as HouseholdAcross::receive does, after it checks the signature of this node.
        Http::fake(function (OutgoingRequest $r) {
            if (! str_ends_with($r->url(), HouseholdAcross::WIRE_PATH)) {
                return Http::response(['state' => 'open'], 200);
            }
            if ($this->peerMode === 'down') {
                throw new ConnectionException('Connection refused');
            }
            if ($this->peerMode === 'refuse') {
                return Http::response(['message' => 'Invalid signature.'], 401);
            }
            if ($this->peerMode === 'not_ready') {
                return Http::response(['state' => 'not_ready'], 503);
            }
            $signed = FederationClient::signingString('POST', HouseholdAcross::WIRE_PATH, (int) $r->header('X-Federation-Timestamp')[0], $r->body());
            if (! InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(), $signed, (string) $r->header('X-Federation-Signature')[0])) {
                return Http::response(['message' => 'Invalid signature.'], 401);
            }
            $b = json_decode($r->body(), true) ?: [];
            if (($b['type'] ?? '') === 'result' && in_array($b['status'] ?? '', ['done', 'refused', 'failed'], true)) {
                // The good node holds no copy of a proposal with this id.
                return Http::response(['state' => 'not_found'], 404);
            }

            return Http::response(['state' => 'invalid'], 422);
        });
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    private function fromNode(array $node, string $path, array $body): TestResponse
    {
        app('auth')->forgetGuards();
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', $path, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', $path, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /**
     * Ann owns this node and heads a household here. Kim lives on the Oak node and is an adult
     * member through an approved household link. With $grant, Ann shares the member list with Kim.
     *
     * @return array{0: User, 1: FederationPeer, 2: string}
     */
    private function householdWithMemberOnOak(bool $grant = true): array
    {
        $ann = $this->person('ann@example.test', true);
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        $oak = $this->otherNode('Oak node');
        $wire = (string) Str::uuid();
        $this->fromNode($oak, self::JOIN_WIRE, ['type' => 'request', 'wire_id' => $wire, 'kind' => 'household', 'target_ref' => 'ann@example.test',
            'requester_name' => 'Kim', 'scopes' => ['members']])->assertOk();
        $request = (string) DB::table('join_requests')->where('wire_id', $wire)->value('id');
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();
        $link = (string) DB::table('peer_links')->where('wire_id', $wire)->value('id');
        $this->actingAs($ann)->postJson("/household/$hid/across/members", ['link_id' => $link, 'role' => 'adult'])->assertOk();
        if ($grant) {
            $this->actingAs($ann)->postJson('/settings/sharing', ['link_id' => $link, 'what_type' => 'kind', 'what_id' => 'members', 'verbs' => ['read']])->assertOk();
        }

        return [$ann, FederationPeer::query()->findOrFail($oak['id']), $wire];
    }

    /** @return array<string, int> the row count of every watched table */
    private function counts(): array
    {
        $out = [];
        foreach (self::WATCHED as $table) {
            $out[$table] = DB::table($table)->count();
        }

        return $out;
    }

    private function probeOf(FederationPeer $peer, User $by): array
    {
        $probe = app(HouseholdApprovalProbe::class);
        $this->assertInstanceOf(TwoNodeProbe::class, $probe);

        $out = $probe->probe($peer, $by);
        self::assertStringContainsString("\x1e", $out['detail'], 'The detail is made with StoredText::of().');

        return ['detail' => StoredText::read($out['detail'])] + $out;
    }

    public function test_the_probe_passes_against_a_good_node_and_changes_nothing(): void
    {
        [$ann, $oak, $wire] = $this->householdWithMemberOnOak();
        $before = $this->counts();

        $out = $this->probeOf($oak, $ann);

        $this->assertTrue($out['ok'], $out['detail']);
        $this->assertEmpty($out['skipped'] ?? false);
        $this->assertStringContainsString('valid answer', $out['detail']);
        $this->assertStringContainsString('Kim', $out['detail']);
        Http::assertSent(function (OutgoingRequest $r) use ($wire) {
            $b = json_decode($r->body(), true) ?: [];

            return str_starts_with($r->url(), 'https://oak-node.example.test') && str_ends_with($r->url(), HouseholdAcross::WIRE_PATH)
                && $r->hasHeader('X-Federation-Signature') && ($b['type'] ?? null) === 'result' && ($b['link_wire_id'] ?? null) === $wire
                && Str::isUuid((string) ($b['proposal_id'] ?? ''));
        });
        // The probe never sends a proposal or an answer.
        Http::assertNotSent(fn (OutgoingRequest $r) => str_ends_with($r->url(), HouseholdAcross::WIRE_PATH)
            && in_array(json_decode($r->body(), true)['type'] ?? null, ['proposal', 'answer'], true));
        $this->assertSame($before, $this->counts());
    }

    public function test_the_probe_fails_with_a_plain_reason_against_a_node_that_refuses(): void
    {
        [$ann, $oak] = $this->householdWithMemberOnOak();
        $before = $this->counts();

        $this->peerMode = 'refuse';
        $out = $this->probeOf($oak, $ann);
        $this->assertFalse($out['ok']);
        $this->assertEmpty($out['skipped'] ?? false);
        $this->assertStringContainsString('refused the signed household message (code 401)', $out['detail']);

        $this->peerMode = 'not_ready';
        $out = $this->probeOf($oak, $ann);
        $this->assertFalse($out['ok']);
        $this->assertStringContainsString('not ready for households across nodes', $out['detail']);

        $this->peerMode = 'down';
        $out = $this->probeOf($oak, $ann);
        $this->assertFalse($out['ok']);
        $this->assertEmpty($out['skipped'] ?? false);
        $this->assertStringContainsString('did not answer', $out['detail']);
        $this->assertStringNotContainsString('Connection refused', $out['detail']);

        $this->assertSame($before, $this->counts());
    }

    public function test_the_probe_fails_without_a_grant_and_sends_nothing(): void
    {
        [$ann, $oak] = $this->householdWithMemberOnOak(false);
        $before = $this->counts();

        $out = $this->probeOf($oak, $ann);

        $this->assertFalse($out['ok']);
        $this->assertEmpty($out['skipped'] ?? false);
        $this->assertStringContainsString('No live grant', $out['detail']);
        Http::assertNotSent(fn (OutgoingRequest $r) => str_ends_with($r->url(), HouseholdAcross::WIRE_PATH));
        $this->assertSame($before, $this->counts());
    }

    public function test_the_probe_is_skipped_when_nothing_exists_to_check(): void
    {
        // The owner has no household. The probe never makes one.
        $owner = $this->person('owner@example.test', true);
        $oak = $this->otherNode('Oak node');
        $peer = FederationPeer::query()->findOrFail($oak['id']);
        $before = $this->counts();

        $out = $this->probeOf($peer, $owner);
        $this->assertFalse($out['ok']);
        $this->assertTrue($out['skipped'] ?? false);
        $this->assertStringContainsString('No household of yours has an adult member', $out['detail']);
        $this->assertSame($before, $this->counts());
        $this->assertSame(0, DB::table('households')->count());

        // A household whose member lives on another node is not a household with a member on this one.
        [$ann] = $this->householdWithMemberOnOak();
        $pine = $this->otherNode('Pine node');
        $before = $this->counts();
        $out = $this->probeOf(FederationPeer::query()->findOrFail($pine['id']), $ann);
        $this->assertTrue($out['skipped'] ?? false);
        $this->assertSame($before, $this->counts());
        Http::assertNotSent(fn (OutgoingRequest $r) => str_starts_with($r->url(), 'https://pine-node.example.test'));
    }

    /**
     * Lane join (W-0780): an approved household request from another node makes no member row on
     * this node (the person lives there; HouseholdAcross reads the link). An approved request on
     * this same node adds the person as an active member at once.
     */
    public function test_only_a_same_box_household_approval_writes_a_member(): void
    {
        [$ann] = $this->householdWithMemberOnOak();
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        $this->assertSame(1, DB::table('household_members')->where('household_id', $hid)->count(), 'the Oak member is not a member row here');

        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson('/node/links/requests', ['kind' => 'household', 'target' => 'ann@example.test', 'scopes' => ['members']])->assertOk();
        $request = (string) DB::table('join_requests')->where('requester_user_id', $bo->id)->value('id');
        $this->assertFalse(DB::table('household_members')->where('household_id', $hid)->where('user_id', $bo->id)->exists());
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();

        $row = DB::table('household_members')->where('household_id', $hid)->where('user_id', $bo->id)->first();
        $this->assertNotNull($row);
        $this->assertSame(['active', 'adult'], [$row->status, $row->role]);
        $this->assertNotNull(app(Households::class)->membership((string) $bo->id, $hid));
    }

    /** Lane join (W-0780): a child who left and asks to join again comes back as a child, never as an adult. */
    public function test_a_returning_child_keeps_the_child_role(): void
    {
        [$ann] = $this->householdWithMemberOnOak();
        $hid = (string) app(Households::class)->home((string) $ann->id)->id;
        $cy = $this->person('cy@example.test');
        $minor = \Illuminate\Support\Facades\Schema::hasColumn('household_members', 'is_minor');
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $hid, 'user_id' => $cy->id, 'role' => 'child',
            'status' => 'left', 'invited_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()] + ($minor ? ['is_minor' => true] : []));

        $this->actingAs($cy)->postJson('/node/links/requests', ['kind' => 'household', 'target' => 'ann@example.test', 'scopes' => ['members']])->assertOk();
        $request = (string) DB::table('join_requests')->where('requester_user_id', $cy->id)->value('id');
        $this->actingAs($ann)->postJson("/node/links/requests/$request/decide", ['approve' => true, 'scopes' => null])->assertOk();

        $row = DB::table('household_members')->where('household_id', $hid)->where('user_id', $cy->id)->first();
        $this->assertSame(['active', 'child'], [$row->status, $row->role]);
        if ($minor) {
            $this->assertTrue((bool) $row->is_minor);
        }
    }
}
