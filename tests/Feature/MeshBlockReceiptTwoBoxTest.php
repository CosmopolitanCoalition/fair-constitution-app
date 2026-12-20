<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\EngineResult;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\StandingAttestation;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Consent\ConsentLedger;
use App\Services\Federation\BrokerAuthorizationService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\TransportService;
use App\Services\Identity\ActorIdentityService;
use App\Services\Identity\AttestationService;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\CarriedFilings;
use App\Services\Mesh\FilingAnswers;
use App\Services\Mesh\MeshHealth;
use App\Services\Mesh\PeerBlocks;
use App\Services\Mesh\PeerContact;
use App\Services\Mesh\WaitingDeliveries;
use App\Support\InstanceClass;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-0691 and W-0695, with two boxes in one test (MeshBoxes).
 *
 * Ash box and Birch box are two sqlite databases, each with its own node identity. Every message
 * between them is the real signed request, answered by the real route on the other box.
 *
 *   W-0691  the operator of Ash box blocks Birch box. The next sync, write, join link and consent
 *           request of Birch box each get the refusal. The mesh health page of Ash box shows the
 *           block with who and when. The end of the block waits for an operator's approval, the
 *           same approval a new node key needs.
 *   W-0695  a person on Ash box files a form for a place Birch box holds. The page shows the
 *           filing as carried to Birch box, with a reference, then as accepted or refused. A
 *           refusal puts a notice with the reason in the person's inbox.
 *
 * The one stand-in is the constitutional engine of the box that holds the place: it files or
 * refuses by the display name in the filing. The forms and their rules have their own tests.
 * The person's standing is a real attestation signed by their home box and their device.
 */
class MeshBlockReceiptTwoBoxTest extends TestCase
{
    use MeshBoxes;

    protected function setUp(): void
    {
        parent::setUp();
        InstanceClass::override(InstanceClass::PRODUCTION);
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->mock(TransportService::class, function ($m) {
            $m->shouldReceive('recordPeerTransports')->andReturnNull();
            $m->shouldReceive('selfEndpoints')->andReturn([]);
        });
        $this->mock(CapabilityService::class, function ($m) {
            $m->shouldReceive('recordPeerCapabilities')->andReturnNull();
            $m->shouldReceive('selfCapabilities')->andReturn([]);
        });
        $this->mock(BrokerAuthorizationService::class, function ($m) {
            $m->shouldReceive('ingest')->andReturn(0);
            $m->shouldReceive('wire')->andReturn([]);
        });
        // The engine of the box that holds the place. It refuses the name "Refuse me" with a rule, and files the rest.
        $this->mock(ConstitutionalEngine::class, function ($m) {
            $m->shouldReceive('file')->andReturnUsing(function (string $form, ?User $actor, array $payload) {
                if (($payload['display_name'] ?? '') === 'Refuse me') {
                    throw new ConstitutionalViolation('This name is not allowed.', 'Art. I');
                }

                return new EngineResult($form, (new AuditEntry)->forceFill(['seq' => 7, 'hash' => str_repeat('a', 64)]), $payload);
            });
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        InstanceClass::flush();
        parent::tearDown();
    }

    protected function boxServices(): array
    {
        return [JoinLinks::class, ConsentLedger::class, MeshHealth::class, WaitingDeliveries::class, PeerContact::class, PeerBlocks::class,
            CarriedFilings::class, FilingAnswers::class, FederationClient::class, AttestationService::class];
    }

    protected function boxTables(string $box): void
    {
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
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('authoritative_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('forwarded_writes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('origin_server_id');
            $t->string('idempotency_key', 128);
            $t->string('form_id', 64);
            $t->uuid('jurisdiction_id')->nullable();
            $t->string('status', 12)->default('pending');
            $t->bigInteger('audit_seq')->nullable();
            $t->string('result_hash', 128)->nullable();
            $t->string('citation', 255)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
            $t->unique(['origin_server_id', 'idempotency_key']);
        });
        Schema::create('attestation_revocations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('attestation_id');
            $t->uuid('issuer_server_id');
            $t->string('reason', 48)->nullable();
            $t->timestampTz('revoked_at');
            $t->text('signature');
            $t->uuid('source_server_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor',
            '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_130000_create_replication_tables',
            '2026_12_25_150000_create_node_connections', '2026_12_25_160000_join_approval', '2026_12_26_120000_peer_contact_times',
            '2027_01_05_130000_create_peer_refusals', '2027_01_07_130000_create_peer_blocks_and_carried_filings',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function person(string $box, string $email, bool $operator = false, ?string $id = null, ?string $home = null): User
    {
        return $this->on($box, function () use ($email, $operator, $id, $home) {
            $id ??= (string) Str::uuid();
            DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
                'is_operator' => $operator, 'home_server_id' => $home, 'created_at' => now(), 'updated_at' => now()]);

            return User::query()->findOrFail($id);
        });
    }

    /** The answers Ash box gave to the messages of Birch box on one path, as a list of statuses. */
    private function answersToBirch(string $path): array
    {
        return array_values(array_map(fn ($c) => $c['status'], array_filter($this->carried, fn ($c) => $c['from'] === 'b' && $c['to'] === 'a' && $c['path'] === $path)));
    }

    private function birchOnThePage(User $reader): array
    {
        $data = $this->actingAs($reader)->getJson('/settings/mesh-health/data')->assertOk()->json();

        return collect($data['nodes'])->firstWhere('server_id', $this->boxIds['b']['server_id']);
    }

    /** The actor block of one filing: the person's home box attests the person, and the person's device signs this filing. */
    private function signedBy(string $homeBox, User $person, string $form, array $payload): array
    {
        return $this->on($homeBox, function () use ($person, $form, $payload) {
            $device = sodium_crypto_sign_keypair();
            $devicePublic = sodium_bin2base64(sodium_crypto_sign_publickey($device), SODIUM_BASE64_VARIANT_ORIGINAL);
            $identity = app(InstanceIdentityService::class);
            $attestation = new StandingAttestation(['id' => (string) Str::uuid(), 'subject_user_id' => (string) $person->id, 'device_public_key' => $devicePublic,
                'issuer_server_id' => $identity->serverId(), 'roles' => ['R-02'],
                'issued_at' => CarbonImmutable::now()->subMinute(), 'expires_at' => CarbonImmutable::now()->addHour()]);
            $at = now()->timestamp;
            $action = ActorIdentityService::actionSigningString('POST', '/actor/write', $at,
                AuditService::canonicalJson(['form_id' => $form, 'payload' => $payload, 'subject_user_id' => (string) $person->id]));

            return ['attestation' => ['id' => $attestation->id, 'subject_user_id' => (string) $person->id, 'device_public_key' => $devicePublic,
                'issuer_server_id' => $identity->serverId(), 'roles' => ['R-02'],
                'issued_at' => $attestation->issued_at->getTimestamp(), 'expires_at' => $attestation->expires_at->getTimestamp(),
                'signature' => $identity->sign(app(AttestationService::class)->attestationCanonical($attestation))],
                'timestamp' => $at,
                'action_signature' => sodium_bin2base64(sodium_crypto_sign_detached($action, sodium_crypto_sign_secretkey($device)), SODIUM_BASE64_VARIANT_ORIGINAL)];
        });
    }

    // ── W-0691 ───────────────────────────────────────────────────────────────────────────────

    public function test_the_operator_blocks_the_other_box_its_next_requests_are_refused_and_the_block_ends_by_an_operator_approval(): void
    {
        $op = $this->person('a', 'olga@example.test', true);
        $bo = $this->person('a', 'bo@example.test');
        $kim = $this->person('b', 'kim@example.test');
        $this->travelTo(now()->startOfSecond());

        // Before the block: Kim on Birch box has a link with Bo on Ash box, and Ash box holds a place.
        $this->on('b', fn () => $this->actingAs($kim)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->boxIds['a']['peer_id'],
            'target' => 'bo@example.test', 'scopes' => ['calendar', 'datastore']])->assertOk());
        $request = (string) DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->value('id');
        $this->actingAs($bo)->postJson("/node/links/requests/$request/decide", ['approve' => true])->assertOk();
        $linkOnB = $this->on('b', fn () => (string) DB::table('peer_links')->where('status', 'active')->value('id'));
        $this->assertNotSame('', $linkOnB, 'the link is on Birch box');
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Ash Ward', 'authoritative_server_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $this->on('b', fn () => DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Ash Ward', 'authoritative_server_id' => $this->boxIds['a']['server_id'],
            'created_at' => now(), 'updated_at' => now()]));
        $this->assertSame([200], $this->answersToBirch('/api/federation/join-link'));

        // The operator opens Birch box on the mesh health page and presses Block. A person who is not the operator cannot.
        $peer = $this->boxIds['b']['peer_id'];
        $this->actingAs($bo)->postJson("/settings/mesh-health/$peer/block", ['reason' => 'It sends false records.', 'password' => 'pw'])->assertForbidden();
        $this->travel(1)->minutes();
        $blockedAt = now();
        $this->actingAs($op)->postJson("/settings/mesh-health/$peer/block", ['reason' => 'It sends false records.', 'password' => 'pw'])
            ->assertOk()->assertJsonPath('done', 'blocked');
        $this->carried = [];

        // The next signed requests of Birch box, each made by the real sender on Birch box.
        $this->travel(1)->minutes();
        $this->on('b', function () use ($kim, $linkOnB, $place) {
            // A sync.
            $sync = app(FederationClient::class)->post($this->boxUrls['a'], '/api/federation/sync', ['entries' => []]);
            $this->assertSame([403, PeerBlocks::ANSWER], [$sync->status(), $sync->json('message')]);
            // A write: Kim files a form for the place Ash box holds.
            $payload = ['jurisdiction_id' => $place, 'display_name' => 'Kim'];
            $filing = $this->actingAs($kim)->postJson('/civic/carried-filings', ['form_id' => 'F-IND-002', 'payload' => $payload,
                'actor' => $this->signedBy('b', $kim, 'F-IND-002', $payload)])->assertOk()->json('filing');
            $this->assertSame('waiting', $filing['state'], 'Ash box filed nothing and sent no answer');
            // A join link request.
            $this->actingAs($kim)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->boxIds['a']['peer_id'], 'target' => 'olga@example.test', 'scopes' => ['calendar']]);
            // A consent entry: Kim shares her tasks over the link.
            $this->actingAs($kim)->postJson('/settings/sharing', ['link_id' => $linkOnB, 'what_type' => 'store', 'what_id' => 'tasks', 'verbs' => ['read'], 'days' => null]);
        });
        foreach (['/api/federation/sync', '/api/federation/write', '/api/federation/join-link', '/api/federation/consent-entry'] as $path) {
            $this->assertSame([403], $this->answersToBirch($path), "$path of the blocked box is refused");
        }
        // Nothing of it is on Ash box.
        $this->assertSame(0, DB::table('forwarded_writes')->count());
        $this->assertSame(0, DB::table('filing_answers')->count());
        $this->assertSame(1, DB::table('join_requests')->count());
        $this->assertSame(0, DB::table('consent_grants')->count());

        // The mesh health page of Ash box shows Birch box as blocked, with who blocked it and when. Any signed-in person reads it.
        $row = $this->birchOnThePage($bo);
        $this->assertSame(['Birch box', 'Olga', 'It sends false records.', 4], [$row['name'], $row['block']['by'], $row['block']['reason'], $row['block']['refused']]);
        $this->assertSame($blockedAt->toIso8601String(), \Illuminate\Support\Carbon::parse($row['block']['at'])->toIso8601String());
        $this->assertFalse($row['can_unblock']);
        $this->actingAs($bo)->get('/settings/mesh-health', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('component', 'Personal/MeshHealth');

        // The end of the block: only the operator asks, and it then waits for the approval a new node key needs.
        $this->actingAs($bo)->postJson("/settings/mesh-health/$peer/unblock", ['password' => 'pw'])->assertForbidden();
        $this->actingAs($op)->postJson("/settings/mesh-health/$peer/unblock", ['password' => 'pw'])->assertOk()->assertJsonPath('done', 'unblock_asked');
        $approval = DB::table('join_requests')->where('peer_server_id', $this->boxIds['b']['server_id'])->where('node_join', true)->first();
        $this->assertSame(['pending', 'community', $this->boxIds['b']['public']], [$approval->status, $approval->kind, $approval->node_public_key]);
        $this->assertTrue($this->birchOnThePage($bo)['block']['unblock_waiting']);
        // The block holds while the approval waits. A person who is not an operator cannot approve it.
        $this->assertSame(403, $this->on('b', fn () => app(FederationClient::class)->post($this->boxUrls['a'], '/api/federation/heartbeat', [])->status()));
        $this->actingAs($bo)->postJson("/node/links/requests/{$approval->id}/decide", ['approve' => true]);
        $this->assertTrue(PeerBlocks::blocks($this->boxIds['b']['server_id']));

        // The operator approves it on the links page. The block ends and Birch box is heard again.
        $this->actingAs($op)->postJson("/node/links/requests/{$approval->id}/decide", ['approve' => true])->assertOk();
        $this->assertFalse(PeerBlocks::blocks($this->boxIds['b']['server_id']));
        $this->assertNull($this->birchOnThePage($bo)['block']);
        $this->assertSame(200, $this->on('b', fn () => app(FederationClient::class)->post($this->boxUrls['a'], '/api/federation/heartbeat', [])->status()));
    }

    // ── W-0695 ───────────────────────────────────────────────────────────────────────────────

    public function test_a_filing_for_a_place_of_the_other_box_shows_carried_then_accepted_or_refused_with_an_inbox_notice(): void
    {
        $ann = $this->person('a', 'ann@example.test');
        // Birch box knows Ann as a person whose home is Ash box.
        $this->person('b', 'ann@example.test', false, (string) $ann->id, $this->boxIds['a']['server_id']);
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Birch Ward', 'authoritative_server_id' => $this->boxIds['b']['server_id'], 'created_at' => now(), 'updated_at' => now()]);
        $this->on('b', fn () => DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Birch Ward', 'authoritative_server_id' => null, 'created_at' => now(), 'updated_at' => now()]));
        $file = function (string $name) use ($ann, $place): array {
            $payload = ['jurisdiction_id' => $place, 'display_name' => $name];

            return $this->actingAs($ann)->postJson('/civic/carried-filings', ['form_id' => 'F-IND-002', 'payload' => $payload,
                'actor' => $this->signedBy('a', $ann, 'F-IND-002', $payload)])->assertOk()->json('filing');
        };
        $shown = fn (string $id): array => collect($this->actingAs($ann)->getJson('/civic/carried-filings')->assertOk()->json('filings'))->firstWhere('id', $id);

        // 1. Ann files. Ash box does not take messages for a moment, so the answer of Birch box comes later.
        $this->boxDown['a'] = true;
        $first = $file('Ann');
        // The page shows "Filed, carried to Birch box" with the reference, waiting for the answer.
        $this->assertSame(['waiting', 'Birch box', 'Birch Ward'], [$first['shown'], $first['node'], $first['place']]);
        $this->assertTrue(Str::isUuid($first['reference']));
        $this->assertNotNull($first['carried_at']);
        $this->assertStringContainsString("t('c_personal.nbr_carried_to', { node: f.node })", (string) file_get_contents(resource_path('js/Components/Civic/CarriedFilings.vue')));
        // Birch box filed it once, as Ann, under the reference, and owes its answer.
        $this->on('b', function () use ($first) {
            $write = DB::table('forwarded_writes')->first();
            $this->assertSame([$first['reference'], 'executed', $this->boxIds['a']['server_id']], [$write->idempotency_key, $write->status, $write->origin_server_id]);
            $this->assertSame(1, DB::table('filing_answers')->where('owed', true)->count());
        });
        // Ash box takes messages again. Birch box sends its signed answer. The page shows accepted.
        $this->boxDown['a'] = false;
        $this->assertSame(1, $this->on('b', fn () => app(FilingAnswers::class)->deliverOwed()));
        $this->assertSame(['accepted', null], [$shown($first['id'])['shown'], $shown($first['id'])['reason']]);
        $this->assertNotNull($shown($first['id'])['answered_at']);
        $this->assertSame(0, DB::table('mail_messages')->count(), 'an accepted filing makes no notice');

        // 2. A filing the rules of the place do not allow. Birch box refuses it and names the rule.
        //    The answer comes right after the request. The page shows refused with the reason.
        $second = $file('Refuse me');
        $refused = $shown($second['id']);
        $this->assertSame(['refused', 'The rules of that place did not allow this filing.', 'Art. I'], [$refused['shown'], $refused['reason'], $refused['citation']]);
        // Ann has one notice in her inbox with the reason and the reference.
        $mail = DB::table('mail_messages')->where('user_id', $ann->id)->get();
        $this->assertCount(1, $mail);
        $this->assertStringContainsString('Birch box', $mail[0]->subject);
        $this->assertStringContainsString('The reason: The rules of that place did not allow this filing.', $mail[0]->body);
        $this->assertStringContainsString($second['reference'], $mail[0]->body);
        $this->assertFalse((bool) $mail[0]->is_read);

        // 3. A filing whose signature is not for this filing is refused by Birch box before it is filed. Ann gets a second notice.
        $payload = ['jurisdiction_id' => $place, 'display_name' => 'Ann'];
        $actor = $this->signedBy('a', $ann, 'F-IND-002', ['jurisdiction_id' => $place, 'display_name' => 'Another name']);
        $third = $this->actingAs($ann)->postJson('/civic/carried-filings', ['form_id' => 'F-IND-002', 'payload' => $payload, 'actor' => $actor])->assertOk()->json('filing');
        $this->assertSame(['refused', CarriedFilings::reasonText('actor_not_confirmed')], [$shown($third['id'])['shown'], $shown($third['id'])['reason']]);
        $this->assertSame(2, DB::table('mail_messages')->where('user_id', $ann->id)->count());
        $this->on('b', function () {
            $this->assertEqualsCanonicalizing(['executed', 'rejected'], DB::table('forwarded_writes')->pluck('status')->all());
            $this->assertSame(0, DB::table('filing_answers')->where('owed', true)->count(), 'every answer was taken');
        });
    }
}
