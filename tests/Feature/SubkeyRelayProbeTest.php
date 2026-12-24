<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Assistant\SubkeyRelay;
use App\Services\Federation\FederationClient;
use App\Services\Mesh\Probes\SubkeyRelayProbe;
use App\Services\Mesh\TwoNodeCheck;
use App\Services\Mesh\TwoNodeProbe;
use App\Support\CredentialVault;
use App\Support\SecretVault;
use App\Support\StoredText;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The subkey_relay step of the two-node check (W-0620 with lane subkeys, W-0530). Runs on the
 * sqlite fixture connection, with the fixture of SubkeyRelayTest. The other node is a key pair
 * and a faked HTTP client.
 *
 * The subkey lane has no signed call that reads the counts of a share without a model call. So
 * the probe reports "not run" in every case, and says why. These tests pin that it finds a share
 * in either direction, that it sends nothing to the other node (good or refusing), that it calls
 * no model, and that it makes and changes no row.
 */
class SubkeyRelayProbeTest extends TestCase
{
    private const ISSUER_KEY = 'issuer-key-do-not-show-sbk-probe-7731';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    private const TABLES = ['assistant_subkeys', 'assistant_peer_subkeys', 'assistant_subkey_uses', 'credential_grants', 'consent_grants', 'peer_links', 'two_node_test_rows'];

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign peer messages.');
        }
        foreach (['org_staff_grants', 'org_memberships', 'organizations', 'users', 'instance_settings', 'federation_peers',
            'two_node_test_rows', 'two_node_steps', 'two_node_runs'] as $table) {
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
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('agent_user_id')->nullable();
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_09_120000_create_assistant_approvals_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_13_130000_assistant_approvals_carry_a_tool', '2026_12_16_130000_create_assistant_keyset',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_26_140000_assistant_subkeys_across_nodes', '2026_12_26_190000_create_two_node_checks'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'map_mode' => 'physical_earth', 'time_mode' => 'real',
            'federation_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        config(['assistant.endpoint' => null, 'assistant.model' => null, 'assistant.api_key' => null]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    // ── Helpers (the fixture of SubkeyRelayTest) ─────────────────────────────────────────────

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function keep(User $holder, string $value): string
    {
        $id = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('user', (string) $holder->id, $id, $value) + [
            'id' => $id, 'user_id' => $holder->id, 'name' => 'node key', 'provider' => 'model', 'hint' => SecretVault::hint($value),
            'owner_type' => 'user', 'owner_id' => (string) $holder->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'secret' => sodium_crypto_sign_secretkey($pair), 'url' => 'https://'.Str::slug($name).'.example.test'];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL), 'status' => 'trust_established', 'relation' => 'sovereign',
            'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    private function link(array $node, string $name, string $direction): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => $direction, 'kind' => 'community',
            'target_id' => null, 'target_label' => $direction === 'incoming' ? 'Elm node' : $name, 'requester_user_id' => null, 'requester_name' => $direction === 'incoming' ? $name : 'Elm node',
            'peer_server_id' => $node['server_id'], 'peer_name' => $name, 'scopes' => json_encode(['compute']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function fromNode(array $node, array $body): TestResponse
    {
        $raw = (string) json_encode($body, self::JSON);
        $at = now()->timestamp;
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(FederationClient::signingString('POST', SubkeyRelay::PATH, $at, $raw), $node['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);

        return $this->call('POST', SubkeyRelay::PATH, server: [
            'HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at, 'HTTP_X_FEDERATION_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], content: $raw);
    }

    /** This node's operator shares a model key with the other node, through the routes of the lane. Returns the share id. */
    private function shareWith(User $op, string $linkId): string
    {
        $this->actingAs($op)->postJson('/settings/sharing', ['link_id' => $linkId, 'what_type' => 'kind', 'what_id' => 'compute', 'verbs' => ['call'], 'days' => null])->assertOk();
        app('auth')->forgetGuards();
        $this->actingAs($op)->postJson('/assistant-keys/node-subkeys', [
            'credential_id' => $this->keep($op, self::ISSUER_KEY), 'as' => 'operator', 'link_id' => $linkId, 'label' => 'Shared model',
            'endpoint' => 'https://203.0.113.7/v1', 'model' => 'shared-model', 'requests_per_day' => 50,
        ])->assertCreated();
        app('auth')->forgetGuards();

        return (string) DB::table('assistant_subkeys')->value('id');
    }

    /** The other node answers as a good node: it takes every signed message. */
    private function goodPeer(): void
    {
        Http::fake(['*' => Http::response(['state' => 'ok'], 200)]);
    }

    /** The other node refuses every message. */
    private function refusingPeer(): void
    {
        Http::fake(['*' => Http::response(['message' => 'No.'], 403)]);
    }

    private function peerRow(array $node): FederationPeer
    {
        return FederationPeer::query()->where('server_id', $node['server_id'])->firstOrFail();
    }

    /** @return array<string, string> every row of the tables a probe could touch, as JSON */
    private function snapshot(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $out[$table] = (string) json_encode(DB::table($table)->orderBy('id')->get());
        }

        return $out;
    }

    private function assertNothingSentOrMade(array $before, int $sentBefore): void
    {
        $this->assertSame($before, $this->snapshot(), 'The probe made or changed a row.');
        $this->assertCount($sentBefore, Http::recorded(), 'The probe sent a message to another node or a model.');
        $this->assertSame(0, DB::table('two_node_test_rows')->count());
        $this->assertSame(0, DB::table('assistant_subkey_uses')->count());
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    /** The detail is stored, so a probe gives it as a StoredText. Here it is read as a person reads it. */
    private function read(array $out): array
    {
        self::assertStringContainsString("\x1e", $out['detail'], 'The detail is made with StoredText::of().');

        return ['detail' => StoredText::read($out['detail'])] + $out;
    }

    public function test_the_probe_answers_the_two_node_check(): void
    {
        $this->assertInstanceOf(TwoNodeProbe::class, app(SubkeyRelayProbe::class));
        $this->assertSame(SubkeyRelayProbe::class, TwoNodeCheck::PROBES['subkey_relay']);
    }

    public function test_with_no_share_between_the_nodes_the_step_is_not_run(): void
    {
        $this->goodPeer();
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode('Oak node');
        $this->link($oak, 'Oak node', 'incoming');
        $before = $this->snapshot();

        $out = $this->read(app(SubkeyRelayProbe::class)->probe($this->peerRow($oak), $op));

        $this->assertTrue($out['skipped'] ?? false);
        $this->assertFalse($out['ok']);
        $this->assertStringContainsString('No live model key is shared', $out['detail']);
        $this->assertNothingSentOrMade($before, 0);
    }

    public function test_a_share_this_node_issued_is_found_and_no_count_read_is_sent_to_a_good_peer(): void
    {
        $this->goodPeer();
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode('Oak node');
        $this->shareWith($op, $this->link($oak, 'Oak node', 'incoming'));
        $before = $this->snapshot();
        $sent = count(Http::recorded());

        $out = $this->read(app(SubkeyRelayProbe::class)->probe($this->peerRow($oak), $op));

        $this->assertTrue($out['skipped'] ?? false);
        $this->assertStringContainsString('shares 1 live model key with the other node and holds 0', $out['detail']);
        $this->assertStringContainsString('no signed call that reads the counts without a model call', $out['detail']);
        $this->assertStringNotContainsString(self::ISSUER_KEY, $out['detail']);
        $this->assertStringNotContainsString('203.0.113.7', $out['detail']);
        $this->assertNothingSentOrMade($before, $sent);
    }

    public function test_a_share_from_a_refusing_peer_is_found_and_nothing_is_sent(): void
    {
        $this->refusingPeer();
        $op = $this->person('op@example.test', true);
        $elm = $this->otherNode('Elm holder');
        $this->link($elm, 'Elm holder', 'outgoing');
        $this->fromNode($elm, ['op' => 'notice', 'subkey' => (string) Str::uuid(), 'state' => 'live', 'label' => 'Elm model', 'model' => 'shared-model',
            'limits' => ['requests_per_day' => 5]])->assertOk();
        $before = $this->snapshot();

        $out = $this->read(app(SubkeyRelayProbe::class)->probe($this->peerRow($elm), $op));

        $this->assertTrue($out['skipped'] ?? false);
        $this->assertStringContainsString('shares 0 live model keys with the other node and holds 1', $out['detail']);
        $this->assertNothingSentOrMade($before, 0);
        $this->assertSame('offered', DB::table('assistant_peer_subkeys')->value('status'));
    }

    public function test_an_ended_share_or_a_share_with_another_node_is_not_counted(): void
    {
        $this->goodPeer();
        $op = $this->person('op@example.test', true);
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $id = $this->shareWith($op, $this->link($oak, 'Oak node', 'incoming'));

        // A share with the Oak node is not a share with the Pine node.
        $pineOut = $this->read(app(SubkeyRelayProbe::class)->probe($this->peerRow($pine), $op));
        $this->assertTrue($pineOut['skipped'] ?? false);
        $this->assertStringContainsString('No live model key is shared', $pineOut['detail']);

        // A share whose credential grant ended is not live.
        DB::table('credential_grants')->where('id', DB::table('assistant_subkeys')->where('id', $id)->value('grant_id'))->update(['revoked_at' => now()]);
        $before = $this->snapshot();
        $sent = count(Http::recorded());
        $oakOut = $this->read(app(SubkeyRelayProbe::class)->probe($this->peerRow($oak), $op));
        $this->assertTrue($oakOut['skipped'] ?? false);
        $this->assertStringContainsString('No live model key is shared', $oakOut['detail']);
        $this->assertNothingSentOrMade($before, $sent);
    }
}
