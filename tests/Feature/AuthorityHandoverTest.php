<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalEngine;
use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Engine\Contracts\ResolvesRoles;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditCheckpoint;
use App\Models\AuditEntry;
use App\Models\ChamberVote;
use App\Models\LegislatureMember;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\AuditService;
use App\Services\ChamberVoteService;
use App\Services\ClockService;
use App\Services\EnactmentService;
use App\Services\Federation\FederationClient;
use App\Services\Federation\FederationSyncService;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\Handover\HandoverWire;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Federation\PartitionExportService;
use App\Services\Federation\PeerSignatureV2;
use App\Services\Legislature\ChamberActService;
use App\Services\Legislature\CommitteeService;
use App\Services\Legislature\ElectionBoardTransitionService;
use App\Services\PublicRecordService;
use App\Services\RoleService;
use App\Services\SettingsResolver;
use App\Support\InstanceClass;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * W-0690 (lane authority-handover) - a place's write authority moves to another node by a
 * governed vote.
 *
 * This node plays both sides in turn. The other node is simulated: it holds a real Ed25519 key
 * pair, signs what it sends to this node, and answers what this node sends it through a faked
 * HTTP client. When this node hands a place over, the simulated node checks the manifest
 * signature with this node's public key and opens the sealed election keys with its own secret
 * key before it answers.
 *
 * Runs on the sqlite fixture connection with hand-made tables. The form engine, the handlers,
 * the chamber adoption dispatch, the authority flip, the sealed bundle and the fail-closed
 * re-wrap are the real ones. The audit chain, the chamber vote engine and the sync checkpoint
 * need PostgreSQL, so they are stand-ins: the audit append writes one plain row, the vote engine
 * records the vote type, and the checkpoint answers sequence 0.
 */
class AuthorityHandoverTest extends TestCase
{
    use \Tests\Feature\Concerns\TrainingGateTables;

    private const WIRE = '/api/federation/authority-handover';

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** @var list<string> the vote types the stand-in chamber engine opened */
    public static array $opened = [];

    /** @var list<string> the titles of the public records written */
    public static array $records = [];

    /** @var list<array<string, mixed>> the messages this node sent to the simulated node */
    private array $sent = [];

    /** How the simulated node answers a transfer: held | failed | down | lost_once. */
    private string $mode = 'held';

    /** What this node's copy of the place said while the simulated node took the transfer. */
    private array $seenDuringTransfer = [];

    private array $birch;

    private string $region;

    private string $town;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed to sign as another node.');
        }
        self::$opened = [];
        self::$records = [];
        $this->tables();
        DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => 'Elm node', 'federation_enabled' => true,
            'created_at' => now(), 'updated_at' => now()]);
        InstanceClass::override(InstanceClass::PRODUCTION);

        $this->app->instance(AuditService::class, new class extends AuditService
        {
            public function __construct() {}

            public function append(string $module, string $event, array $payload, ?string $ref = null, ?string $actorId = null, ?string $jurisdictionId = null, bool $rejected = false, ?string $blockedReason = null): AuditEntry
            {
                $id = (string) Str::uuid();
                DB::table('audit_log')->insert(['id' => $id, 'module' => $module, 'event' => $event, 'payload' => json_encode($payload), 'ref' => $ref,
                    'actor_user_id' => $actorId, 'rejected' => $rejected]);

                return (new AuditEntry)->forceFill(['id' => $id, 'module' => $module, 'event' => $event, 'rejected' => $rejected]);
            }
        });
        $this->app->instance(PublicRecordService::class, new class extends PublicRecordService
        {
            public function __construct() {}

            public function publish(string $kind, string $title, ?string $body = null, array $attrs = []): PublicRecord
            {
                AuthorityHandoverTest::$records[] = $title;

                return new PublicRecord;
            }
        });
        $this->app->instance(ChamberVoteService::class, new class extends ChamberVoteService
        {
            public function __construct() {}

            public function open(string $bodyType, string $bodyId, string $voteType, ?Model $votable = null, ?string $stage = null, ?\App\Models\LegislatureSession $session = null, ?LegislatureMember $opener = null, ?string $basisOverride = null, ?\DateTimeInterface $closesAt = null): ChamberVote
            {
                AuthorityHandoverTest::$opened[] = $voteType;

                return (new ChamberVote)->forceFill(['id' => (string) Str::uuid(), 'votable_id' => (string) $votable?->getKey()]);
            }
        });
        $this->app->instance(AchievementService::class, new class extends AchievementService
        {
            public function __construct() {}

            public function awardSelf(User $filer, string $awardKey): bool
            {
                return false;
            }
        });
        $this->app->instance(RoleService::class, $this->createMock(RoleService::class));
        // A current seat gives R-09.
        $this->app->bind(ResolvesRoles::class, fn () => new class implements ResolvesRoles
        {
            public function rolesFor(?User $user): array
            {
                if ($user === null) {
                    return [];
                }
                $roles = ['R-01'];
                if (DB::table('legislature_members')->where('user_id', $user->getKey())->whereIn('status', LegislatureMember::CURRENT_STATUSES)->whereNull('deleted_at')->exists()) {
                    $roles[] = 'R-09';
                }

                return $roles;
            }
        });
        // The sync checkpoint locks rows with FOR UPDATE, which sqlite has not.
        $this->mock(FederationSyncService::class, function ($m) {
            $m->shouldReceive('publishCheckpoint')->andReturnUsing(fn () => (new AuditCheckpoint)->forceFill(['audit_seq' => 0]));
        });

        $this->birch = $this->node('Birch node');
        Http::fake(fn (OutgoingRequest $r) => $this->simulatedBirch($r));
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        $root = $this->place('Earthland', null);
        $this->region = $this->place('Northreach', $root);
        $this->town = $this->place('Millbrook', $this->region);
    }

    protected function tearDown(): void
    {
        InstanceClass::flush();
        parent::tearDown();
    }

    private function tables(): void
    {
        foreach (['authority_handover_board_votes', 'authority_handovers', 'peer_refusals', 'replication_holdings', 'replication_parts', 'replication_copies',
            'join_approval_settings', 'consent_grants', 'consent_entries', 'join_link_events', 'peer_links', 'join_requests', 'node_connections',
            'partition_exports', 'operational_partition_exports', 'authority_claims', 'elections', 'executives', 'judiciaries', 'organizations', 'org_staff_grants',
            'residency_confirmations', 'constitutional_settings', 'chamber_vote_proposals', 'legislature_members', 'legislatures', 'jurisdictions',
            'federation_peers', 'instance_settings', 'audit_log', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->makeTrainingGateTables(); // the engine asks the training gate for every gated form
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
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('instance_class')->nullable();
            $t->string('map_mode')->nullable();
            $t->string('time_mode')->nullable();
            $t->integer('setup_step_completed')->default(0);
            $t->text('hosted_node_types')->nullable();
            $t->text('node_scopes')->nullable();
            $t->uuid('mirror_of_server_id')->nullable();
            $t->uuid('server_id')->nullable();
            $t->text('public_key')->nullable();
            $t->text('private_key_encrypted')->nullable();
            $t->timestampTz('signing_key_generated_at')->nullable();
            $t->boolean('federation_enabled')->default(false);
            $t->timestampTz('setup_completed_at')->nullable();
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
        Schema::create('audit_log', function ($t) {
            $t->increments('seq');
            $t->uuid('id');
            $t->string('module');
            $t->string('event');
            $t->text('payload')->nullable();
            $t->string('ref')->nullable();
            $t->uuid('actor_user_id')->nullable();
            $t->boolean('rejected')->default(false);
        });
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('slug')->nullable();
            $t->uuid('parent_id')->nullable();
            $t->integer('adm_level')->default(2);
            $t->uuid('authoritative_server_id')->nullable();
            $t->string('authoritative_server_url')->nullable();
            $t->timestampTz('last_synced_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->date('term_starts_on')->nullable();
            $t->date('term_ends_on')->nullable();
            $t->integer('type_a_seats')->default(5);
            $t->integer('type_b_seats')->default(0);
            $t->uuid('speaker_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('legislature_members', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->uuid('user_id');
            $t->string('seat_type')->default('a');
            $t->string('status')->default('seated');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('chamber_vote_proposals', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('legislature_id');
            $t->string('proposal_kind');
            $t->uuid('vote_id')->nullable();
            $t->text('payload')->nullable();
            $t->uuid('proposed_by_member_id')->nullable();
            $t->string('status')->default('open');
            $t->timestampTz('decided_at')->nullable();
            $t->string('result_type')->nullable();
            $t->uuid('result_id')->nullable();
            $t->timestampsTz();
        });
        Schema::create('constitutional_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->unique();
            $t->integer('election_interval_months')->nullable();
            $t->timestampsTz();
        });
        Schema::create('residency_confirmations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->uuid('jurisdiction_id');
            $t->boolean('is_active')->default(true);
            $t->integer('depth')->nullable();
            $t->timestampTz('confirmed_at')->nullable();
        });
        // The tables the place manifest counts, and the elections the sealed bundle reads.
        foreach (['executives', 'judiciaries'] as $table) {
            Schema::create($table, function ($t) {
                $t->uuid('id')->primary();
                $t->uuid('jurisdiction_id');
                $t->timestampsTz();
                $t->softDeletesTz();
            });
        }
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('jurisdiction_id')->nullable();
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
        Schema::create('elections', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->index();
            $t->string('kind')->default('general');
            $t->string('status')->default('scheduled');
            $t->text('ballot_key_wrapped')->nullable();
            $t->string('ballot_public_key', 64)->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The flip ledgers, in the shape of the baseline schema.
        Schema::create('partition_exports', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('direction', 12);
            $t->uuid('peer_id')->nullable();
            $t->text('manifest')->nullable();
            $t->string('checksum')->nullable();
            $t->bigInteger('checkpoint_audit_seq')->nullable();
            $t->uuid('signed_by')->nullable();
            $t->text('signature')->nullable();
            $t->string('status', 24);
            $t->timestampTz('authority_flipped_at')->nullable();
            $t->text('error')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('operational_partition_exports', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('root_jurisdiction_id')->nullable();
            $t->string('direction', 12);
            $t->uuid('peer_server_id')->nullable();
            $t->integer('election_count')->default(0);
            $t->integer('applied_count')->default(0);
            $t->string('sealed_fingerprint')->nullable();
            $t->string('status', 12);
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('authority_claims', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->uuid('claimed_by_peer_id')->nullable();
            $t->string('resolution', 24);
            $t->timestampTz('authority_flipped_at')->nullable();
            $t->uuid('partition_export_id')->nullable();
            $t->text('notes')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_14_100000_household_decision_rule_and_successor', '2026_12_15_110000_household_relationship_roles_and_link_invites',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_130000_create_replication_tables',
            '2026_12_25_150000_create_node_connections', '2026_12_25_160000_join_approval', '2026_12_26_120000_peer_contact_times',
            '2027_01_05_130000_create_peer_refusals', '2027_01_07_120000_create_authority_handovers', '2027_01_07_120100_allow_authority_handover_proposal_kind',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    // ── The simulated node and the fixture ───────────────────────────────────────────────────

    /** Another node with a real key pair and a trusted row here. */
    private function node(string $name, string $status = 'trust_established'): array
    {
        $pair = sodium_crypto_sign_keypair();
        $node = ['id' => (string) Str::uuid(), 'server_id' => (string) Str::uuid(), 'name' => $name, 'url' => 'https://'.Str::slug($name).'.example.test',
            'secret' => sodium_crypto_sign_secretkey($pair), 'public' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)];
        DB::table('federation_peers')->insert(['id' => $node['id'], 'server_id' => $node['server_id'], 'name' => $name, 'url' => $node['url'],
            'public_key' => $node['public'], 'status' => $status, 'relation' => 'sovereign', 'created_at' => now(), 'updated_at' => now()]);

        return $node;
    }

    /** An approved community link with the node that lets it be a member node. Returns the link id. */
    private function link(array $node, string $status = 'active', array $scopes = ['members']): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert(['id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'incoming',
            'kind' => 'community', 'target_label' => 'Elm node', 'requester_name' => $node['name'], 'peer_server_id' => $node['server_id'],
            'peer_name' => $node['name'], 'scopes' => json_encode($scopes), 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function place(string $name, ?string $parent, ?string $heldBy = null): string
    {
        $id = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $id, 'name' => $name, 'slug' => Str::slug($name), 'parent_id' => $parent,
            'authoritative_server_id' => $heldBy, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function person(string $name, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A seated legislature of the place with one serving member. Returns [legislature id, member]. */
    private function chamber(string $place): array
    {
        $legislature = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'active', 'term_starts_on' => now()->subYear()->toDateString(),
            'term_ends_on' => now()->addYears(4)->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        $member = $this->person('Member '.Str::random(5));
        DB::table('legislature_members')->insert(['id' => (string) Str::uuid(), 'legislature_id' => $legislature, 'user_id' => $member->id,
            'seat_type' => 'a', 'status' => 'seated', 'created_at' => now(), 'updated_at' => now()]);

        return [$legislature, $member];
    }

    /** The node sends one signed message to this node. Options: at, secret (another key), v2 with nonce. */
    private function deliver(array $node, mixed $body, array $opt = []): TestResponse
    {
        $raw = is_string($body) ? $body : (string) json_encode($body, self::JSON);
        $at = $opt['at'] ?? now()->timestamp;
        $server = ['HTTP_X_FEDERATION_SERVER_ID' => $node['server_id'], 'HTTP_X_FEDERATION_TIMESTAMP' => (string) $at,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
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

        return $this->call('POST', self::WIRE, server: $server, content: $raw);
    }

    /** Birch asks this node for a place. Returns the holder row. */
    private function birchAsks(string $place, ?string $wire = null): object
    {
        $wire ??= (string) Str::uuid();
        $this->deliver($this->birch, ['type' => 'request', 'wire_id' => $wire, 'jurisdiction_id' => $place, 'reasons' => 'Our community meets in this place.', 'requester_name' => 'Kim'])
            ->assertOk();

        return DB::table('authority_handovers')->where('side', 'holder')->where('wire_id', $wire)->first();
    }

    private function row(string $id): object
    {
        return DB::table('authority_handovers')->where('id', $id)->first();
    }

    private function holderOf(string $place): ?string
    {
        $v = DB::table('jurisdictions')->where('id', $place)->value('authoritative_server_id');

        return $v !== null ? (string) $v : null;
    }

    /**
     * The simulated Birch node answers what this node sends it. A transfer is checked as a real
     * node would: the manifest signature against this node's public key, and the sealed election
     * keys opened with Birch's own secret key.
     */
    private function simulatedBirch(OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        $body = json_decode($r->body(), true) ?: [];
        $this->sent[] = $body;
        if (($body['type'] ?? '') === 'request') {
            return Http::response(['state' => 'deciding'], 200);
        }
        // A return carries what a transfer carries, and Birch checks it the same way.
        if (! in_array($body['type'] ?? '', ['transfer', 'return'], true)) {
            return Http::response(['state' => 'ok'], 200);
        }
        if ($this->mode === 'down') {
            return Http::response([], 503);
        }
        $this->seenDuringTransfer[] = [
            'holder' => $this->holderOf((string) $body['jurisdiction_id']),
            'status' => (string) DB::table('authority_handovers')->where('side', 'holder')->where('wire_id', $body['wire_id'])->value('status'),
        ];

        $manifestOk = InstanceIdentityService::verify(app(InstanceIdentityService::class)->publicKey(),
            app(PartitionExportService::class)->signingPayload((array) $body['manifest']), (string) $body['signature']);
        $x = sodium_crypto_sign_ed25519_sk_to_curve25519($this->birch['secret']);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($x, sodium_crypto_box_publickey_from_secretkey($x));
        $opened = sodium_crypto_box_seal_open(sodium_base642bin((string) $body['sealed'], SODIUM_BASE64_VARIANT_ORIGINAL), $pair);
        $bundle = $opened === false ? null : json_decode($opened, true);
        $this->assertTrue($manifestOk, 'Birch checks the manifest with the public key of this node.');
        $this->assertSame($this->birch['server_id'], $bundle['to_server_id'] ?? null, 'Only Birch can open the election keys.');

        if ($this->mode === 'failed') {
            return Http::response(['state' => 'failed', 'reason' => 'The counted results did not come out the same.'], 422);
        }
        if ($this->mode === 'lost_once') {
            $this->mode = 'held';

            return Http::response([], 504);
        }

        return Http::response(['state' => 'held'], 200);
    }

    private function sentOfType(string $type): array
    {
        return array_values(array_filter($this->sent, fn ($m) => ($m['type'] ?? '') === $type));
    }

    private function engine(): ConstitutionalEngine
    {
        return app(ConstitutionalEngine::class);
    }

    /** Close an opened proposal vote with an outcome through the real adoption dispatch. */
    private function close(string $proposalId, string $outcome): void
    {
        $voteId = (string) DB::table('chamber_vote_proposals')->where('id', $proposalId)->value('vote_id');
        $vote = (new ChamberVote)->forceFill(['id' => $voteId, 'votable_id' => $proposalId, 'outcome' => $outcome]);
        $acts = new ChamberActService(app(ChamberVoteService::class), $this->createMock(EnactmentService::class), app(PublicRecordService::class),
            $this->createMock(CommitteeService::class), $this->createMock(ElectionBoardTransitionService::class), app(SettingsResolver::class),
            $this->createMock(ClockService::class), app(RoleService::class));
        $acts->resolveProposalVote($vote, $outcome);
    }

    private function violation(callable $fn): string
    {
        try {
            $fn();
        } catch (ConstitutionalViolation $e) {
            return $e->getMessage();
        }
        $this->fail('A ConstitutionalViolation was expected.');
    }

    // ── 1. A pass moves authority only after the re-wrap is confirmed ────────────────────────

    public function test_a_passed_chamber_vote_moves_authority_only_after_the_other_node_confirms(): void
    {
        $this->link($this->birch);
        [$legislature, $member] = $this->chamber($this->region);
        $row = $this->birchAsks($this->region);
        $this->assertSame('deciding', $row->status);
        $this->assertSame('legislature', $row->decided_by);
        $this->assertContains('Request for write authority received', self::$records);

        // A serving member opens the vote. It runs as a supermajority of all serving members in each chamber.
        $filed = $this->engine()->file('F-LEG-049', $member, ['legislature_id' => $legislature, 'handover_id' => $row->id]);
        $this->assertSame([AuthorityHandovers::VOTE_TYPE], self::$opened);
        $this->assertSame('committee_create', AuthorityHandovers::VOTE_TYPE);
        $this->assertNull($this->holderOf($this->region), 'Opening the vote moves nothing.');

        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);

        // Birch took the transfer while this node still held the place and refused writes for it.
        $this->assertSame([['holder' => null, 'status' => 'sending']], $this->seenDuringTransfer);
        // Only on Birch's confirmation did the flip run: the place and the town inside it are Birch's now.
        $done = $this->row($row->id);
        $this->assertSame('confirmed', $done->status);
        $this->assertNull($done->sealed, 'The sealed keys are not kept after the handover.');
        $this->assertSame($this->birch['server_id'], $this->holderOf($this->region));
        $this->assertSame($this->birch['server_id'], $this->holderOf($this->town));
        $this->assertSame(1, DB::table('partition_exports')->where('direction', 'outbound')->count());
        $this->assertSame(1, DB::table('operational_partition_exports')->where('direction', 'outbound')->count());
        $this->assertContains('Write authority handed over', self::$records);
        $this->assertSame('adopted', DB::table('chamber_vote_proposals')->where('id', $filed->recorded['proposal_id'])->value('status'));

        // A change to the place is now refused here, with the name of the node that holds it.
        $message = $this->violation(fn () => $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => 18]));
        $this->assertSame('This place is now held by Birch node. Make this change on Birch node.', $message);

        // The place page and the mesh page show the holder.
        $this->get('/jurisdictions/northreach/handover')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Jurisdictions/Handover')
            ->where('view.holder.here', false)->where('view.holder.name', 'Birch node')->where('view.handovers.0.status', 'confirmed'));
        $mesh = app(AuthorityHandovers::class)->meshView();
        $this->assertSame('Northreach', $mesh[0]['place_name']);
        $this->assertSame('Birch node', $mesh[0]['holder']['name']);
    }

    // ── 2. A failed vote moves nothing ───────────────────────────────────────────────────────

    public function test_a_failed_vote_moves_nothing_and_the_other_node_is_told_why(): void
    {
        $this->link($this->birch);
        [$legislature, $member] = $this->chamber($this->region);
        $row = $this->birchAsks($this->region);
        $filed = $this->engine()->file('F-LEG-049', $member, ['legislature_id' => $legislature, 'handover_id' => $row->id]);

        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_FAILED);

        $done = $this->row($row->id);
        $this->assertSame('refused', $done->status);
        $this->assertSame('The legislature did not pass the handover.', $done->reason);
        $this->assertNull($done->owed, 'Birch took the answer.');
        $this->assertNull($this->holderOf($this->region));
        $this->assertSame([], $this->sentOfType('transfer'));
        $answer = $this->sentOfType('answer');
        $this->assertCount(1, $answer);
        $this->assertSame('refused', $answer[0]['state']);
        $this->assertSame('The legislature did not pass the handover.', $answer[0]['reason']);
        $this->assertSame(0, DB::table('partition_exports')->count());
    }

    // ── 3. A refused re-wrap moves nothing, and both sides hold the reason ───────────────────

    public function test_a_refused_rewrap_moves_nothing_on_the_holder(): void
    {
        $this->link($this->birch);
        [$legislature, $member] = $this->chamber($this->region);
        $row = $this->birchAsks($this->region);
        $filed = $this->engine()->file('F-LEG-049', $member, ['legislature_id' => $legislature, 'handover_id' => $row->id]);
        $this->mode = 'failed';

        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);

        $done = $this->row($row->id);
        $this->assertSame('failed', $done->status);
        $this->assertStringContainsString('Birch node could not take the place. Nothing moved.', (string) $done->reason);
        $this->assertStringContainsString('The counted results did not come out the same.', (string) $done->reason);
        $this->assertNull($this->holderOf($this->region));
        $this->assertNull($this->holderOf($this->town));
        $this->assertSame(0, DB::table('partition_exports')->count());
    }

    public function test_the_asking_node_refuses_keys_it_cannot_rewrap_and_takes_nothing(): void
    {
        // This node asks. Oak holds the place, and this node's copy says so.
        $oak = $this->node('Oak node');
        $this->link($oak);
        $place = $this->place('Riverside', null, $oak['server_id']);
        $operator = $this->person('Operator', true);
        $this->actingAs($operator)->post('/jurisdictions/riverside/handover/ask', ['peer_id' => $oak['id'], 'reasons' => 'We run the meetings here.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        app('auth')->forgetGuards();
        $asked = DB::table('authority_handovers')->where('side', 'seeker')->first();
        $this->assertSame('request', $this->sent[0]['type']);
        $this->assertSame($place, $this->sent[0]['jurisdiction_id']);

        // Oak sends the place with a key for an election this node does not know. The re-wrap fails closed.
        $manifest = ['root_jurisdiction_id' => $place, 'descendant_ids' => [$place], 'descendant_count' => 1, 'checkpoint_audit_seq' => 0];
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(app(PartitionExportService::class)->signingPayload($manifest), $oak['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        $sealed = InstanceIdentityService::sealTo(app(InstanceIdentityService::class)->publicKey(), (string) json_encode([
            'schema' => 'cga.operational-bundle.v1', 'root_jurisdiction_id' => $place, 'from_server_id' => $oak['server_id'],
            'to_server_id' => app(InstanceIdentityService::class)->serverId(),
            'election_keys' => [['election_id' => (string) Str::uuid(), 'k_e' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES))]],
        ]));
        $transfer = ['type' => 'transfer', 'wire_id' => $asked->wire_id, 'jurisdiction_id' => $place, 'manifest' => $manifest, 'signature' => $signature, 'sealed' => $sealed];

        $this->deliver($oak, $transfer)->assertStatus(422)->assertJsonPath('state', 'failed');

        $row = $this->row($asked->id);
        $this->assertSame('failed', $row->status);
        $this->assertStringContainsString('could not take the election keys', (string) $row->reason);
        $this->assertSame($oak['server_id'], $this->holderOf($place), 'Nothing was taken.');
        $this->assertSame(0, DB::table('partition_exports')->count());
        $this->assertSame(1, DB::table('operational_partition_exports')->where('status', 'failed')->count());
        // A second copy gets the same answer and changes nothing.
        $this->deliver($oak, $transfer)->assertStatus(422)->assertJsonPath('state', 'failed');
        $this->assertSame(1, DB::table('operational_partition_exports')->where('status', 'failed')->count());
    }

    public function test_the_asking_node_takes_a_place_once_when_the_transfer_arrives_twice(): void
    {
        $oak = $this->node('Oak node');
        $this->link($oak);
        $place = $this->place('Riverside', null, $oak['server_id']);
        $inside = $this->place('Riverside Ward', $place, $oak['server_id']);
        $operator = $this->person('Operator', true);
        $this->actingAs($operator)->post('/jurisdictions/riverside/handover/ask', ['peer_id' => $oak['id'], 'reasons' => 'We run the meetings here.'])->assertRedirect();
        app('auth')->forgetGuards();
        $asked = DB::table('authority_handovers')->where('side', 'seeker')->first();

        $manifest = ['root_jurisdiction_id' => $place, 'descendant_ids' => [$place, $inside], 'descendant_count' => 2, 'checkpoint_audit_seq' => 0];
        $signature = sodium_bin2base64(sodium_crypto_sign_detached(app(PartitionExportService::class)->signingPayload($manifest), $oak['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        $sealed = InstanceIdentityService::sealTo(app(InstanceIdentityService::class)->publicKey(), (string) json_encode([
            'schema' => 'cga.operational-bundle.v1', 'root_jurisdiction_id' => $place, 'from_server_id' => $oak['server_id'],
            'to_server_id' => app(InstanceIdentityService::class)->serverId(), 'election_keys' => [],
        ]));
        $transfer = ['type' => 'transfer', 'wire_id' => $asked->wire_id, 'jurisdiction_id' => $place, 'manifest' => $manifest, 'signature' => $signature, 'sealed' => $sealed];

        // A manifest signed by another key is refused before any key is opened.
        $forged = $transfer;
        $forged['signature'] = sodium_bin2base64(sodium_crypto_sign_detached(app(PartitionExportService::class)->signingPayload($manifest), $this->birch['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        $this->deliver($oak, $forged)->assertStatus(422)->assertJsonPath('state', 'invalid');
        $this->assertSame($oak['server_id'], $this->holderOf($place));

        // A signed manifest that names a place outside the asked one is refused before any key is opened.
        $wide = ['root_jurisdiction_id' => $place, 'descendant_ids' => [$place, $inside, $this->region], 'descendant_count' => 3, 'checkpoint_audit_seq' => 0];
        $grab = $transfer;
        $grab['manifest'] = $wide;
        $grab['signature'] = sodium_bin2base64(sodium_crypto_sign_detached(app(PartitionExportService::class)->signingPayload($wide), $oak['secret']), SODIUM_BASE64_VARIANT_ORIGINAL);
        $this->deliver($oak, $grab)->assertStatus(422)->assertJsonPath('state', 'invalid');
        $this->assertSame($oak['server_id'], $this->holderOf($place));
        $this->assertNull($this->holderOf($this->region));
        $this->assertSame(0, DB::table('operational_partition_exports')->count());

        $this->deliver($oak, $transfer)->assertOk()->assertJsonPath('state', 'held');
        $this->deliver($oak, $transfer)->assertOk()->assertJsonPath('state', 'held');

        $this->assertSame('held', $this->row($asked->id)->status);
        $this->assertNull($this->holderOf($place));
        $this->assertNull($this->holderOf($inside));
        $this->assertSame(1, DB::table('partition_exports')->where('direction', 'inbound')->count());
        $this->assertSame(1, DB::table('operational_partition_exports')->where('direction', 'inbound')->count());
        $this->get('/jurisdictions/riverside/handover')->assertOk()->assertInertia(fn (Assert $p) => $p->where('view.holder.here', true));

        // Oak undoes the handover before it confirmed: the place goes back to Oak.
        $this->deliver($oak, ['type' => 'cancel', 'wire_id' => $asked->wire_id])->assertOk()->assertJsonPath('state', 'undone');
        $this->assertSame($oak['server_id'], $this->holderOf($place));
        $this->assertSame('undone', $this->row($asked->id)->status);
    }

    // ── 4. A repeated delivery does not move it twice ────────────────────────────────────────

    public function test_a_repeated_delivery_does_not_move_the_place_twice(): void
    {
        $this->link($this->birch);
        $wire = (string) Str::uuid();
        [$legislature, $member] = $this->chamber($this->region);
        $row = $this->birchAsks($this->region, $wire);
        // The same request again: the same answer, one row.
        $again = $this->birchAsks($this->region, $wire);
        $this->assertSame($row->id, $again->id);
        $this->assertSame(1, DB::table('authority_handovers')->count());

        // Birch takes the transfer but its first answer is lost. This node sends it again.
        $this->mode = 'lost_once';
        $filed = $this->engine()->file('F-LEG-049', $member, ['legislature_id' => $legislature, 'handover_id' => $row->id]);
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame('sending', $this->row($row->id)->status);
        $this->assertNull($this->holderOf($this->region));

        $this->assertSame(1, app(HandoverWire::class)->resend());
        $this->assertSame('confirmed', $this->row($row->id)->status);
        $this->assertSame(0, app(HandoverWire::class)->resend(), 'Nothing is owed any more.');
        $this->assertCount(2, $this->sentOfType('transfer'));
        $this->assertSame(1, DB::table('partition_exports')->count());

        // A vote closed twice changes nothing more.
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame(1, DB::table('partition_exports')->count());
        $operator = $this->person('Operator', true);
        $this->assertSame('This handover is already confirmed.', app(AuthorityHandovers::class)->complete($operator, $row->id));
    }

    // ── 5. A write in the gap is refused ─────────────────────────────────────────────────────

    public function test_a_write_in_the_gap_is_refused_and_the_operator_can_undo(): void
    {
        $this->link($this->birch);
        [$legislature, $member] = $this->chamber($this->region);
        $row = $this->birchAsks($this->region);
        $this->mode = 'down';
        $filed = $this->engine()->file('F-LEG-049', $member, ['legislature_id' => $legislature, 'handover_id' => $row->id]);
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame('sending', $this->row($row->id)->status);
        $this->assertSame('transfer', $this->row($row->id)->owed);

        // A change to the place while it moves is refused with the name of the other node.
        $message = $this->violation(fn () => $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => 18]));
        $this->assertSame('This place is being handed to Birch node. Changes wait until the handover ends.', $message);
        // A place inside it is refused the same way.
        $this->assertSame('This place is being handed to Birch node. Changes wait until the handover ends.',
            app(\App\Services\Federation\Handover\HandoverWriteGate::class)->refusal('F-LEG-047', ['jurisdiction_id' => $this->town], true));
        // Another place is not touched.
        $other = $this->place('Southmere', null);
        $this->assertNull(app(\App\Services\Federation\Handover\HandoverWriteGate::class)->refusal('F-LEG-047', ['jurisdiction_id' => $other], true));

        // Only the operator undoes it. Nothing moved, and Birch is told.
        $this->actingAs($member)->post("/handovers/{$row->id}/undo")->assertForbidden();
        app('auth')->forgetGuards();
        $operator = $this->person('Operator', true);
        $this->actingAs($operator)->post("/handovers/{$row->id}/undo")->assertRedirect()->assertSessionHasNoErrors();
        app('auth')->forgetGuards();
        $done = $this->row($row->id);
        $this->assertSame('undone', $done->status);
        $this->assertNull($done->sealed);
        $this->assertNull($done->owed, 'Birch took the cancel.');
        $this->assertCount(1, $this->sentOfType('cancel'));
        $this->assertNull($this->holderOf($this->region));
        $this->assertSame(0, DB::table('partition_exports')->count());
        // Writes are taken again.
        $this->assertNull(app(\App\Services\Federation\Handover\HandoverWriteGate::class)->refusal('F-LEG-047', ['legislature_id' => $legislature], true));
    }

    // ── 6. An election in its voting period does not hold a handover by vote ─────────────────

    /**
     * Operator ruling 2026-12-19, night (rubric mesh-leave-during-election): no wait. Work row
     * W-1067: a handover a node asks for follows the same rule as the return at a link end. This
     * test pinned the refusal before; it pins the new rule now.
     */
    public function test_a_place_with_an_election_in_its_voting_period_is_handed_over_by_vote_with_no_wait(): void
    {
        $this->link($this->birch);
        DB::table('elections')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->town, 'status' => 'ranked_open', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull(app(AuthorityHandovers::class)->holderRefusal($this->region));

        // The request is taken and waits for the decision, as with no election.
        $ann = $this->person('Ann', true);
        $row = $this->birchAsks($this->region);
        $this->assertSame('deciding', $row->status);
        $this->assertNull($row->reason);

        // The vote passes during the voting period, and the place moves when Birch confirms.
        $this->actingAs($ann)->post("/handovers/{$row->id}/board", ['decision' => 'yes'])->assertRedirect()->assertSessionHasNoErrors();
        app('auth')->forgetGuards();
        $this->assertSame('confirmed', $this->row($row->id)->status);
        $this->assertSame($this->birch['server_id'], $this->holderOf($this->region));
        $this->assertSame($this->birch['server_id'], $this->holderOf($this->town));
    }

    // ── 7. With no legislature the operator board decides ────────────────────────────────────

    public function test_with_no_seated_legislature_the_operator_board_decides(): void
    {
        $this->link($this->birch);
        $ann = $this->person('Ann', true);
        $bo = $this->person('Bo', true);
        $kim = $this->person('Kim');
        $row = $this->birchAsks($this->region);
        $this->assertSame('board', $row->decided_by);

        // A person who is not an operator is not on the board.
        $this->assertStringContainsString('operator board', $this->violation(fn () => $this->engine()->file('F-LEG-050', $kim, ['handover_id' => $row->id, 'decision' => 'yes'])));

        // Two operators: both must say yes.
        $this->actingAs($ann)->post("/handovers/{$row->id}/board", ['decision' => 'yes'])->assertRedirect()->assertSessionHasNoErrors();
        app('auth')->forgetGuards();
        $this->assertSame('deciding', $this->row($row->id)->status);
        $this->assertSame(['size' => 2, 'required' => 2, 'yes' => 1, 'no' => 0], app(AuthorityHandovers::class)->boardTally($row->id));
        // One operator decides once.
        $this->assertStringContainsString('already decided', $this->violation(fn () => $this->engine()->file('F-LEG-050', $ann, ['handover_id' => $row->id, 'decision' => 'yes'])));

        $this->actingAs($bo)->post("/handovers/{$row->id}/board", ['decision' => 'yes'])->assertRedirect()->assertSessionHasNoErrors();
        app('auth')->forgetGuards();

        $this->assertSame('confirmed', $this->row($row->id)->status);
        $this->assertSame('board', $this->row($row->id)->decided_by);
        $this->assertSame($this->birch['server_id'], $this->holderOf($this->region));

        // A second request where one operator says no cannot reach the threshold: refused, nothing moves.
        $second = $this->birchAsks($this->place('Eastvale', null));
        $this->actingAs($ann)->post("/handovers/{$second->id}/board", ['decision' => 'no'])->assertRedirect();
        app('auth')->forgetGuards();
        $this->assertSame('refused', $this->row($second->id)->status);
        $this->assertSame('The operator board did not pass the handover.', $this->row($second->id)->reason);
    }

    public function test_a_seated_legislature_supersedes_the_board(): void
    {
        $this->link($this->birch);
        $ann = $this->person('Ann', true);
        $this->chamber($this->region);
        $row = $this->birchAsks($this->region);

        $this->assertStringContainsString('seated legislature', $this->violation(fn () => $this->engine()->file('F-LEG-050', $ann, ['handover_id' => $row->id, 'decision' => 'yes'])));
        $this->assertSame('deciding', $this->row($row->id)->status);
    }

    // ── 8. The route refuses no signature, a wrong signature, an ended link and a replay ────

    // ── The return when a link ends (operator ruling 2026-12-19, rubric end-box-link, W-0966) ─

    /** Birch holds Riverside and hands it to this node under a community link. Returns [link id, place, place inside, operator]. */
    private function heldFromBirch(): array
    {
        $link = $this->link($this->birch);
        $place = $this->place('Riverside', null, $this->birch['server_id']);
        $inside = $this->place('Riverside Ward', $place, $this->birch['server_id']);
        $operator = $this->person('Operator', true);
        $this->actingAs($operator)->post('/jurisdictions/riverside/handover/ask', ['peer_id' => $this->birch['id'], 'reasons' => 'We run the meetings here.'])->assertRedirect();
        app('auth')->forgetGuards();
        $asked = DB::table('authority_handovers')->where('side', 'seeker')->first();
        $this->deliver($this->birch, ['type' => 'transfer', 'wire_id' => $asked->wire_id] + $this->fromBirch($place, [$place, $inside]))
            ->assertOk()->assertJsonPath('state', 'held');
        $this->assertNull($this->holderOf($place));
        $this->sent = [];
        $this->seenDuringTransfer = [];

        return [$link, $place, $inside, $operator];
    }

    /** What Birch sends with a place: the manifest it signed and the election keys sealed to this node. */
    private function fromBirch(string $place, array $all): array
    {
        $manifest = ['root_jurisdiction_id' => $place, 'descendant_ids' => $all, 'descendant_count' => count($all), 'checkpoint_audit_seq' => 0];

        return [
            'jurisdiction_id' => $place, 'manifest' => $manifest,
            'signature' => sodium_bin2base64(sodium_crypto_sign_detached(app(PartitionExportService::class)->signingPayload($manifest), $this->birch['secret']), SODIUM_BASE64_VARIANT_ORIGINAL),
            'sealed' => InstanceIdentityService::sealTo(app(InstanceIdentityService::class)->publicKey(), (string) json_encode([
                'schema' => 'cga.operational-bundle.v1', 'root_jurisdiction_id' => $place, 'from_server_id' => $this->birch['server_id'],
                'to_server_id' => app(InstanceIdentityService::class)->serverId(), 'election_keys' => [],
            ])),
        ];
    }

    public function test_the_owner_ends_a_link_and_the_place_the_box_held_goes_back_before_the_link_ends(): void
    {
        [$link, $place, $inside, $operator] = $this->heldFromBirch();
        [$legislature, $member] = $this->chamber($place);
        $links = app(\App\Services\Links\JoinLinks::class);
        $wire = (string) DB::table('peer_links')->where('id', $link)->value('wire_id');

        // The page first says which authority the box loses.
        $shown = collect($links->view($operator)['links'])->firstWhere('id', $link);
        $this->assertSame(['Riverside'], $shown['loses']);
        $this->assertSame([], $shown['stays']);
        $this->assertFalse($shown['returning']);

        // Birch does not answer. The return waits, the link stays, and the box takes no changes for the place.
        $this->mode = 'down';
        [$error, $waiting] = $links->endWithTransition($operator, $link);
        $this->assertNull($error);
        $this->assertSame('This box is handing its places back to Birch node and takes no changes for them now. The link ends when Birch node confirms. If Birch node does not answer for 7 days, the link ends then and the places stay readable on this box.', $waiting);
        $this->assertSame('active', DB::table('peer_links')->where('id', $link)->value('status'));
        $back = DB::table('authority_handovers')->where('side', 'holder')->where('jurisdiction_id', $place)->first();
        $this->assertSame(['sending', 'owner', 'return', $link], [$back->status, $back->decided_by, $back->owed, $back->link_id]);
        $this->assertNull($this->holderOf($place), 'Nothing moved before Birch confirmed.');
        $this->assertSame('This place is being handed to Birch node. Changes wait until the handover ends.',
            $this->violation(fn () => $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => 18])));
        $this->assertTrue(collect($links->view($operator)['links'])->firstWhere('id', $link)['returning']);
        $this->assertContains('Write authority return started', self::$records);

        // Birch answers. It checked the manifest and opened the keys while this node still held the place.
        $this->mode = 'held';
        app(HandoverWire::class)->resend();
        $this->assertSame([['holder' => null, 'status' => 'sending']], $this->seenDuringTransfer);
        $this->assertSame('confirmed', $this->row($back->id)->status);
        $this->assertNull($this->row($back->id)->sealed);
        $this->assertSame($this->birch['server_id'], $this->holderOf($place));
        $this->assertSame($this->birch['server_id'], $this->holderOf($inside));
        $this->assertSame('returned', DB::table('authority_handovers')->where('side', 'seeker')->where('jurisdiction_id', $place)->value('status'));

        // Only now the link ends, and Birch is told. This node records the leaving and the end.
        $ended = DB::table('peer_links')->where('id', $link)->first();
        $this->assertSame(['ended', 'target', (string) $operator->id], [$ended->status, $ended->ended_side, $ended->ended_by_user_id]);
        $this->assertCount(1, $this->sentOfType('end'));
        $this->assertEqualsCanonicalizing(['leaving', 'ended'], DB::table('join_link_events')->where('wire_id', $wire)->pluck('event')->all());

        // The leaving box refuses writes for the place. The node that gave it writes it.
        $this->assertSame('This place is now held by Birch node. Make this change on Birch node.',
            $this->violation(fn () => $this->engine()->file('F-LEG-047', $member, ['legislature_id' => $legislature, 'value' => 18])));
        // The box keeps its own data: the place rows and the legislature are still here.
        $this->assertSame(1, DB::table('legislatures')->where('id', $legislature)->count());
        $this->assertSame(2, DB::table('jurisdictions')->whereIn('id', [$place, $inside])->count());
    }

    public function test_a_link_that_carries_no_authority_ends_in_one_step_and_an_election_in_its_voting_period_does_not_hold_the_return(): void
    {
        // No place is held through the link: it ends now.
        $oak = $this->node('Oak node');
        $plain = $this->link($oak);
        $operator = $this->person('Operator One', true);
        $links = app(\App\Services\Links\JoinLinks::class);
        $this->assertSame([null, null], $links->endWithTransition($operator, $plain));
        $this->assertSame('ended', DB::table('peer_links')->where('id', $plain)->value('status'));
        $this->assertSame(0, DB::table('authority_handovers')->count());

        // An election in the held place is in its voting period. Operator ruling 2026-12-19, night
        // (rubric mesh-leave-during-election, work row W-0997): there is no wait. The same act
        // hands the place back and ends the link in one step.
        [$link, $place] = $this->heldFromBirch();
        DB::table('elections')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $place, 'status' => 'ranked_open', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([null, null], $links->endWithTransition($operator, $link));
        $this->assertSame('ended', DB::table('peer_links')->where('id', $link)->value('status'));
        $this->assertSame('confirmed', DB::table('authority_handovers')->where('side', 'holder')->value('status'));
        $this->assertSame('returned', DB::table('authority_handovers')->where('side', 'seeker')->value('status'));
        $this->assertSame($this->birch['server_id'], $this->holderOf($place));
        $this->assertSame($this->birch['server_id'], $this->holderOf($place));
    }

    public function test_when_the_other_node_ended_the_link_this_node_hands_its_place_back(): void
    {
        [$link, $place] = $this->heldFromBirch();
        $handovers = app(AuthorityHandovers::class);

        // While the link stands, nothing goes back.
        $this->assertSame(0, $handovers->returnDue());
        $this->assertNull($this->holderOf($place));

        // Birch ended the link. This node returns the place with no act of its owner.
        DB::table('peer_links')->where('id', $link)->update(['status' => 'ended', 'ended_side' => 'requester']);
        $this->assertSame(1, $handovers->returnDue($this->birch['server_id']));
        $back = DB::table('authority_handovers')->where('side', 'holder')->where('jurisdiction_id', $place)->first();
        $this->assertSame(['confirmed', 'peer'], [$back->status, $back->decided_by]);
        $this->assertSame($this->birch['server_id'], $this->holderOf($place));
        $this->assertSame(0, $handovers->returnDue(), 'A place that went back is not returned twice.');
    }

    public function test_the_node_that_gave_a_place_takes_it_back_once_and_only_a_place_it_gave(): void
    {
        // This node hands Northreach to Birch by a passed vote.
        $link = $this->link($this->birch);
        [$legislature, $member] = $this->chamber($this->region);
        $row = $this->birchAsks($this->region);
        $filed = $this->engine()->file('F-LEG-049', $member, ['legislature_id' => $legislature, 'handover_id' => $row->id]);
        $this->close((string) $filed->recorded['proposal_id'], ChamberVote::OUTCOME_ADOPTED);
        $this->assertSame($this->birch['server_id'], $this->holderOf($this->region));
        $shown = collect(app(\App\Services\Links\JoinLinks::class)->view($this->person('Operator', true))['links'])->firstWhere('id', $link);
        $this->assertSame(['Northreach'], $shown['stays'], 'The page says which places stay with the other node.');

        // Birch leaves. The link has ended on this node already. A return needs no link and no vote.
        DB::table('peer_links')->where('id', $link)->update(['status' => 'ended']);
        self::$opened = [];
        $wire = (string) Str::uuid();
        $return = ['type' => 'return', 'wire_id' => $wire] + $this->fromBirch($this->region, [$this->region, $this->town]);

        // A place this node never handed to Birch is refused, and nothing moves.
        $other = $this->place('Southmere', null, $this->birch['server_id']);
        $this->deliver($this->birch, ['type' => 'return', 'wire_id' => (string) Str::uuid()] + $this->fromBirch($other, [$other]))
            ->assertStatus(404)->assertJsonPath('state', 'not_found');
        $this->assertSame($this->birch['server_id'], $this->holderOf($other));

        $this->deliver($this->birch, $return)->assertOk()->assertJsonPath('state', 'held');
        $this->deliver($this->birch, $return)->assertOk()->assertJsonPath('state', 'held');
        $this->assertNull($this->holderOf($this->region));
        $this->assertNull($this->holderOf($this->town));
        $this->assertSame([], self::$opened, 'No vote opens for a return.');
        $this->assertSame('returned', $this->row($row->id)->status);
        $took = DB::table('authority_handovers')->where('side', 'seeker')->where('wire_id', $wire)->first();
        $this->assertSame(['held', 'return'], [$took->status, $took->decided_by]);
        $this->assertSame(1, DB::table('partition_exports')->where('direction', 'inbound')->count());
        $this->assertContains('Write authority returned', self::$records);

        // This node writes the place again.
        $this->assertNull(app(\App\Services\Federation\Handover\HandoverWriteGate::class)->refusal('F-LEG-047', ['jurisdiction_id' => $this->region], true));
    }

    public function test_the_route_refuses_no_signature_a_wrong_signature_an_ended_link_and_a_replay(): void
    {
        $linkId = $this->link($this->birch);
        $request = fn () => ['type' => 'request', 'wire_id' => (string) Str::uuid(), 'jurisdiction_id' => $this->region, 'reasons' => 'Our community meets here.'];

        // No signature.
        $this->call('POST', self::WIRE, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: (string) json_encode($request()))
            ->assertUnauthorized();
        // A signature by another key under Birch's name.
        $stranger = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->deliver($this->birch, $request(), ['secret' => $stranger])->assertUnauthorized();
        $this->assertGreaterThan(0, DB::table('peer_refusals')->where('reason', 'bad_signature')->where('server_id', $this->birch['server_id'])->count());

        // A replay in the second signed form: the nonce is taken once.
        $nonce = bin2hex(random_bytes(16));
        $at = now()->timestamp;
        $body = $request();
        $this->deliver($this->birch, $body, ['v2' => true, 'nonce' => $nonce, 'at' => $at])->assertOk()->assertJsonPath('state', 'deciding');
        $this->deliver($this->birch, $body, ['v2' => true, 'nonce' => $nonce, 'at' => $at])->assertUnauthorized();
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'replayed')->count());
        $this->assertSame(1, DB::table('authority_handovers')->count());

        // An ended link: the node is still known, but it may not ask for a place.
        DB::table('peer_links')->where('id', $linkId)->update(['status' => 'ended']);
        $this->deliver($this->birch, $request())->assertForbidden()->assertJsonPath('state', 'no_link');
        $this->assertSame(1, DB::table('authority_handovers')->count());
        $this->assertSame(1, DB::table('peer_refusals')->where('reason', 'refused_entry')->where('server_id', $this->birch['server_id'])->count());
        // A link that does not grant member standing is refused the same way.
        $this->link($this->birch, 'active', ['calendar']);
        $this->deliver($this->birch, $request())->assertForbidden();

        // A node that was ended is refused at once.
        DB::table('federation_peers')->where('server_id', $this->birch['server_id'])->update(['status' => 'departed']);
        $this->deliver($this->birch, $request())->assertUnauthorized();
        $this->assertSame(1, DB::table('authority_handovers')->count());

        // Bad bodies change nothing.
        DB::table('federation_peers')->where('server_id', $this->birch['server_id'])->update(['status' => 'trust_established']);
        $this->link($this->birch);
        $this->deliver($this->birch, ['type' => 'request', 'wire_id' => 'not-a-uuid'])->assertStatus(422);
        $this->deliver($this->birch, ['type' => 'request', 'wire_id' => (string) Str::uuid(), 'jurisdiction_id' => ['x']])->assertStatus(422);
        $this->deliver($this->birch, ['type' => 'transfer', 'wire_id' => (string) Str::uuid()])->assertNotFound();
        $this->assertSame(1, DB::table('authority_handovers')->count());
    }
}
