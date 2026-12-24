<?php

namespace Tests\Feature;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Mesh\LinkedShareWire;
use App\Services\Mesh\Probes\SharedItemsProbe;
use App\Services\Mesh\TwoNodeCheck;
use App\Services\Mesh\TwoNodeProbe;
use App\Support\StoredText;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0617 in the two-node check - the granted_read step (SharedItemsProbe). Runs on the sqlite
 * fixture connection. The second node is a key pair and a faked HTTP client that answers as that
 * node would. The probe passes against a good node, fails with a plain reason against a node that
 * refuses, is skipped when there is nothing to check, and leaves no test row.
 */
class SharedItemsProbeTest extends TestCase
{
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
        app(InstanceIdentityService::class)->ensureIdentity();
    }

    private function owner(): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Owner', 'email' => 'owner@example.test', 'password' => Hash::make('pw'), 'is_operator' => true,
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A second node this node trusts: its row here, and the secret key it signs with. */
    private function otherNode(string $name): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = [
            'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair),
            'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL),
        ];
        DB::table('federation_peers')->insert(['id' => (string) Str::uuid(), 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => 'trust_established', 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    private function peerRow(array $node): FederationPeer
    {
        return FederationPeer::query()->where('server_id', $node['server_id'])->firstOrFail();
    }

    /** An approved link from the owner to a person on the other node. Returns the wire id. */
    private function linkTo(User $owner, array $node, array $scopes = ['calendar', 'datastore']): string
    {
        $wire = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => (string) Str::uuid(), 'wire_id' => $wire, 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'person',
            'target_label' => 'Kim', 'requester_user_id' => (string) $owner->id, 'requester_name' => $owner->name,
            'peer_server_id' => $node['server_id'], 'peer_name' => $node['name'], 'scopes' => json_encode($scopes), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $wire;
    }

    /** The owner's own note, which the probe must never touch. */
    private function ownNote(User $owner): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert(['id' => $id, 'user_id' => (string) $owner->id, 'section' => 'note', 'title' => 'Shopping', 'body' => 'Bread and milk.',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** An answer as the other node seals it for this node. $signer is the node whose key signs it. */
    private function sealFrom(array $node, array $signer, string $link, string $nonce, array $data): array
    {
        $payload = (string) json_encode([
            'protocol' => LinkedShareWire::PROTOCOL, 'version' => LinkedShareWire::VERSION, 'server_id' => $node['server_id'],
            'to' => app(InstanceIdentityService::class)->serverId(), 'link' => $link, 'what' => 'list', 'id' => null, 'nonce' => $nonce,
            'issued_at' => now()->timestamp,
            'sealed' => InstanceIdentityService::sealTo(app(InstanceIdentityService::class)->publicKey(), (string) json_encode($data, self::JSON)),
        ], self::JSON);

        return ['protocol' => LinkedShareWire::PROTOCOL, 'version' => LinkedShareWire::VERSION, 'server_id' => $node['server_id'], 'payload' => $payload,
            'signature' => sodium_bin2base64(sodium_crypto_sign_detached($payload, $signer['secret']), SODIUM_BASE64_VARIANT_ORIGINAL)];
    }

    /**
     * The other node answers over HTTP. A good node takes ledger entries and answers the
     * shared-items read with one shared note, signed by $signer. A refusing node refuses all.
     */
    private function answerAs(array $node, bool $refuse, ?array $signer = null): void
    {
        $signer ??= $node;
        Http::fake(function (OutgoingRequest $r) use ($node, $refuse, $signer) {
            $path = (string) parse_url($r->url(), PHP_URL_PATH);
            if ($refuse) {
                return $path === ConsentLedger::WIRE_PATH ? Http::response(['state' => 'no_link'], 409) : Http::response(['state' => 'no_link'], 403);
            }
            if ($path === ConsentLedger::WIRE_PATH) {
                return Http::response(['state' => 'ok'], 200);
            }
            if ($path === LinkedShareWire::PATH) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

                return Http::response($this->sealFrom($node, $signer, (string) ($q['link'] ?? ''), (string) ($q['nonce'] ?? ''), ['node' => $node['name'], 'items' => [
                    ['kind' => 'note', 'id' => (string) Str::uuid(), 'grant' => (string) Str::uuid(), 'owner' => 'Kim', 'title' => 'Recipe', 'body' => 'Two eggs'],
                ]]), 200);
            }

            return Http::response(['message' => 'Not found.'], 404);
        });
    }

    private function assertNoTestRowLeft(string $ownNote): void
    {
        $this->assertSame([$ownNote], DB::table('personal_notes')->pluck('id')->map(fn ($v) => (string) $v)->all());
        $this->assertSame(0, DB::table('consent_grants')->count());
        $this->assertSame(0, DB::table('linked_share_copies')->count());
        $this->assertSame(1, DB::table('peer_links')->where('status', 'active')->count());
    }

    /** The detail is stored, so a probe gives it as a StoredText. Here it is read as a person reads it. */
    private function read(array $out): array
    {
        self::assertStringContainsString("\x1e", $out['detail'], 'The detail is made with StoredText::of().');

        return ['detail' => StoredText::read($out['detail'])] + $out;
    }

    public function test_the_probe_is_the_class_the_two_node_check_names(): void
    {
        $this->assertSame(SharedItemsProbe::class, TwoNodeCheck::PROBES['granted_read']);
        $this->assertInstanceOf(TwoNodeProbe::class, app(SharedItemsProbe::class));
    }

    public function test_the_probe_passes_against_a_good_node_and_leaves_no_test_row(): void
    {
        $owner = $this->owner();
        $oak = $this->otherNode('Oak node');
        $wire = $this->linkTo($owner, $oak);
        $own = $this->ownNote($owner);
        $this->answerAs($oak, false);

        $out = $this->read(app(SharedItemsProbe::class)->probe($this->peerRow($oak), $owner));

        $this->assertTrue($out['ok'], $out['detail']);
        $this->assertTrue(empty($out['skipped']));
        $this->assertStringContainsString('valid signed answer that lists 1 shared item.', $out['detail']);
        $this->assertStringContainsString('no longer served', $out['detail']);
        Http::assertSent(fn (OutgoingRequest $r) => str_starts_with($r->url(), $oak['url'].LinkedShareWire::PATH.'?')
            && str_contains($r->url(), 'link='.$wire) && $r->hasHeader('X-Federation-Signature'));
        // The grant was made and withdrawn. Its signed entries stay in the chain as history.
        $this->assertSame(['grant', 'withdraw'], DB::table('consent_entries')->orderBy('seq')->pluck('action')->all());
        $this->assertNoTestRowLeft($own);
    }

    public function test_the_probe_fails_with_a_plain_reason_against_a_node_that_refuses(): void
    {
        $owner = $this->owner();
        $pine = $this->otherNode('Pine node');
        $this->linkTo($owner, $pine);
        $own = $this->ownNote($owner);
        $this->answerAs($pine, true);

        $out = $this->read(app(SharedItemsProbe::class)->probe($this->peerRow($pine), $owner));

        $this->assertFalse($out['ok']);
        $this->assertTrue(empty($out['skipped']));
        $this->assertStringContainsString('The other node refused the shared-items read (code 403, no_link).', $out['detail']);
        $this->assertStringNotContainsString('secret', $out['detail']);
        $this->assertNoTestRowLeft($own);
    }

    public function test_an_answer_signed_with_another_key_is_a_fault(): void
    {
        $owner = $this->owner();
        $oak = $this->otherNode('Oak node');
        $pine = $this->otherNode('Pine node');
        $this->linkTo($owner, $oak);
        $own = $this->ownNote($owner);
        $this->answerAs($oak, false, $pine);

        $out = $this->read(app(SharedItemsProbe::class)->probe($this->peerRow($oak), $owner));

        $this->assertFalse($out['ok']);
        $this->assertStringContainsString('The answer of the other node did not pass the check. The signature does not match the key this node holds.', $out['detail']);
        $this->assertNoTestRowLeft($own);
    }

    public function test_the_probe_is_skipped_when_nothing_exists_to_check(): void
    {
        $owner = $this->owner();
        $oak = $this->otherNode('Oak node');
        $this->answerAs($oak, false);

        // No link of the owner to that node.
        $out = $this->read(app(SharedItemsProbe::class)->probe($this->peerRow($oak), $owner));
        $this->assertTrue($out['skipped'] ?? false);
        $this->assertFalse($out['ok']);
        $this->assertStringContainsString('No active link of yours to that node allows shared data.', $out['detail']);

        // A link that does not carry data is not a link to check either.
        $this->linkTo($owner, $oak, ['calendar']);
        $out = $this->read(app(SharedItemsProbe::class)->probe($this->peerRow($oak), $owner));
        $this->assertTrue($out['skipped'] ?? false);

        // Nothing was made and nothing was sent.
        $this->assertSame(0, DB::table('personal_notes')->count());
        $this->assertSame(0, DB::table('consent_grants')->count());
        $this->assertSame(0, DB::table('consent_entries')->count());
        Http::assertNothingSent();
    }
}
