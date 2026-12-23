<?php

namespace Tests\Feature;

use App\Domain\Ballots\BallotBox;
use App\Domain\Ballots\BallotCrypto;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditCheckpoint;
use App\Models\AuditEntry;
use App\Models\ElectionRace;
use App\Models\PublicRecord;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Federation\Copy\MeshCopy;
use App\Services\Federation\Copy\MeshCopyBatches;
use App\Services\Federation\Copy\MeshCopyCapture;
use App\Services\Federation\Copy\MeshCopyRestore;
use App\Services\Federation\Copy\MeshCopyStore;
use App\Services\Federation\FederationSyncService;
use App\Services\Federation\Handover\AuthorityHandovers;
use App\Services\Federation\Handover\HandoverDecisions;
use App\Services\Federation\Handover\HandoverWire;
use App\Services\Federation\Handover\HandoverWriteGate;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Links\JoinLinks;
use App\Services\Mesh\MeshResync;
use App\Services\Mesh\MeshSettings;
use App\Services\PublicRecordService;
use App\Services\SettingsResolver;
use App\Support\InstanceClass;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Work rows W-0996, W-0997, W-0998, W-1066 and W-1067 (operator rulings of 2026-12-19, night)
 * with two boxes.
 *
 * Box A and box B are two sqlite databases in this one process. Each has its own node identity,
 * its own application key (so its own ballot key wrap), its own row for the other box and its own
 * side of an approved community link. A message one box sends is the real signed request: the
 * faked HTTP client hands it to the application with the other box's database in place, and the
 * real route, signature check and service answer it. A box that is switched off does not answer.
 *
 * The audit chain, the public record writer and the sync checkpoint need PostgreSQL. They are
 * stand-ins, as in AuthorityHandoverTest. The capture triggers are the sqlite ones. The count to
 * certification is not run here: the proof on box B is that every ballot opens under box B's own
 * key and gives the rankings that were cast on box A.
 */
class MeshRulingsTwoBoxTest extends TestCase
{
    private const URLS = ['a' => 'https://box-a.example.test', 'b' => 'https://box-b.example.test'];

    private string $box = 'a';

    private array $keys = [];

    private array $ids = [];

    /** A box that is switched off. */
    private array $down = ['a' => false, 'b' => false];

    /** A message a box answered with a fault of its own. Every test ends with none. */
    private array $faults = [];

    private string $place;

    private string $ward;

    protected function setUp(): void
    {
        parent::setUp();
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium is needed for the node keys.');
        }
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
                return new PublicRecord;
            }
        });
        $this->mock(FederationSyncService::class, function ($m) {
            $m->shouldReceive('publishCheckpoint')->andReturnUsing(fn () => (new AuditCheckpoint)->forceFill(['audit_seq' => 0]));
        });
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);

        $this->place = (string) Str::uuid();
        $this->ward = (string) Str::uuid();
        $names = ['a' => 'Ash box', 'b' => 'Birch box'];
        foreach (['a', 'b'] as $box) {
            config(["database.connections.box_$box" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            $this->keys[$box] = 'base64:'.base64_encode(random_bytes(32));
            $this->useBox($box);
            $this->tables();
            DB::table('instance_settings')->insert(['id' => (string) Str::uuid(), 'instance_name' => $names[$box], 'federation_enabled' => true,
                'created_at' => now(), 'updated_at' => now()]);
            $identity = app(InstanceIdentityService::class);
            $this->ids[$box] = ['server_id' => $identity->serverId(), 'public' => $identity->publicKey(), 'name' => $names[$box], 'peer_id' => (string) Str::uuid()];
        }
        // Each box knows the other, trusts its key, and holds its side of one approved community link.
        $wire = (string) Str::uuid();
        $request = (string) Str::uuid();
        foreach (['a' => 'b', 'b' => 'a'] as $box => $other) {
            $this->useBox($box);
            DB::table('federation_peers')->insert(['id' => $this->ids[$other]['peer_id'], 'server_id' => $this->ids[$other]['server_id'], 'name' => $this->ids[$other]['name'],
                'url' => self::URLS[$other], 'public_key' => $this->ids[$other]['public'], 'status' => 'trust_established', 'relation' => 'sovereign',
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('peer_links')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'join_request_id' => $request,
                'direction' => $box === 'a' ? 'incoming' : 'outgoing', 'kind' => 'community', 'target_label' => $this->ids['a']['name'],
                'requester_name' => $this->ids['b']['name'], 'peer_server_id' => $this->ids[$other]['server_id'], 'peer_name' => $this->ids[$other]['name'],
                'scopes' => json_encode(['members']), 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            // The same places on both boxes (the same world).
            DB::table('jurisdictions')->insert(['id' => $this->place, 'name' => 'Riverside', 'slug' => 'riverside', 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('jurisdictions')->insert(['id' => $this->ward, 'name' => 'Riverside Ward', 'slug' => 'riverside-ward', 'parent_id' => $this->place, 'created_at' => now(), 'updated_at' => now()]);
        }
        Http::fake(fn (OutgoingRequest $r) => $this->carry($r));
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        $this->assertSame([], $this->faults, 'no box answered a message with a fault');
        InstanceClass::flush();
        config(['database.default' => 'sqlite']);
        DB::setDefaultConnection('sqlite');
        parent::tearDown();
    }

    // ── The two boxes ────────────────────────────────────────────────────────────────────────

    /** Puts one box in place: its database and its application key. */
    private function useBox(string $box): void
    {
        $this->box = $box;
        config(['database.default' => "box_$box", 'app.key' => $this->keys[$box]]);
        DB::setDefaultConnection("box_$box");
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
        foreach ([InstanceIdentityService::class, SettingsResolver::class, MeshCopy::class, MeshCopyRestore::class, MeshCopyCapture::class, MeshCopyBatches::class, MeshCopyStore::class,
            AuthorityHandovers::class, HandoverWire::class, JoinLinks::class, MeshSettings::class, MeshResync::class, BallotBox::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    /** Runs a step on one box and puts the box before it back in place. */
    private function on(string $box, callable $step): mixed
    {
        $before = $this->box;
        $this->useBox($box);
        try {
            return $step();
        } finally {
            $this->useBox($before);
        }
    }

    /** One signed request from a box reaches the other box, or nothing answers. */
    private function carry(OutgoingRequest $r): \GuzzleHttp\Promise\PromiseInterface
    {
        $to = str_starts_with($r->url(), self::URLS['a']) ? 'a' : 'b';
        if ($this->down[$to]) {
            throw new ConnectionException('The box is switched off.');
        }
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($r->headers() as $name => $values) {
            if (stripos($name, 'X-Federation-') === 0) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = (string) ($values[0] ?? '');
            }
        }
        $path = (string) parse_url($r->url(), PHP_URL_PATH);
        try {
            $answer = $this->on($to, fn () => $this->call('POST', $path, server: $server, content: $r->body()));
        } catch (\Throwable $e) {
            $this->faults[] = $path.' on box '.$to.' threw: '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine();
            throw $e;
        }
        if ($answer->getStatusCode() >= 400 && str_contains($path, 'mesh-resync')) {
            $this->faults[] = $path.' on box '.$to.' answered '.$answer->getStatusCode().': '.mb_substr((string) $answer->getContent(), 0, 400);
        }
        if ($answer->getStatusCode() >= 500 && $answer->getStatusCode() !== 503) {
            $this->faults[] = $path.' on box '.$to.': '.($answer->exception?->getMessage() ?? $answer->getStatusCode()).' at '.($answer->exception?->getFile() ?? '').':'.($answer->exception?->getLine() ?? '');
        }

        return Http::response((string) $answer->getContent(), $answer->getStatusCode(), ['Content-Type' => 'application/json']);
    }

    private function person(string $name, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => $name, 'email' => Str::lower(Str::random(10)).'@example.test', 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Box A holds Riverside. Box B's copy of the place names box A as the holder. */
    private function boxAHoldsThePlace(bool $forBoxB = false): void
    {
        $this->on('b', fn () => DB::table('jurisdictions')->whereIn('id', [$this->place, $this->ward])
            ->update(['authoritative_server_id' => $this->ids['a']['server_id'], 'authoritative_server_url' => self::URLS['a']]));
        if (! $forBoxB) {
            return;
        }
        // Box B gave the place to box A earlier, and box A confirmed it: the two rows of that handover.
        $wire = (string) Str::uuid();
        $this->on('a', fn () => DB::table('authority_handovers')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'side' => 'seeker',
            'jurisdiction_id' => $this->place, 'place_name' => 'Riverside', 'peer_server_id' => $this->ids['b']['server_id'], 'peer_name' => $this->ids['b']['name'],
            'link_id' => DB::table('peer_links')->value('id'), 'reasons' => 'We run the meetings here.', 'status' => 'held', 'decided_by' => 'legislature',
            'decided_at' => now(), 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
        $this->on('b', fn () => DB::table('authority_handovers')->insert(['id' => (string) Str::uuid(), 'wire_id' => $wire, 'side' => 'holder',
            'jurisdiction_id' => $this->place, 'place_name' => 'Riverside', 'peer_server_id' => $this->ids['a']['server_id'], 'peer_name' => $this->ids['a']['name'],
            'link_id' => DB::table('peer_links')->value('id'), 'reasons' => 'We run the meetings here.', 'status' => 'confirmed', 'decided_by' => 'legislature',
            'decided_at' => now(), 'confirmed_at' => now(), 'ended_at' => now(), 'created_at' => now(), 'updated_at' => now()]));
    }

    /**
     * An election in a place (Riverside when none is given) on the box in place, open for votes,
     * with its own ballot key. Returns [election id, race id, raw key]. With $raceNamesPlace false
     * the race row names no place: only its election does.
     */
    private function openElection(?string $place = null, bool $raceNamesPlace = true): array
    {
        $place ??= $this->place;
        $key = BallotCrypto::generateDataKey();
        $election = (string) Str::uuid();
        $race = (string) Str::uuid();
        DB::table('elections')->insert(['id' => $election, 'jurisdiction_id' => $place, 'status' => 'ranked_open',
            'ballot_key_wrapped' => BallotCrypto::wrapDataKey($key, BallotCrypto::kekFromAppKey((string) config('app.key'))), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('election_races')->insert(['id' => $race, 'election_id' => $election, 'jurisdiction_id' => $raceNamesPlace ? $place : null, 'seats' => 5, 'created_at' => now(), 'updated_at' => now()]);

        return [$election, $race, $key];
    }

    /** One voter casts one ranked ballot on the box in place: the envelope and the ballot, as BallotBox writes them. Returns the rankings. */
    private function castBallot(string $race, string $key, array $rankings): array
    {
        $voter = $this->person('Voter '.Str::random(6));
        $canonical = BallotCrypto::canonicalRankings($rankings);
        $salt = BallotCrypto::newSaltHex();
        DB::table('ballot_envelopes')->insert(['id' => (string) Str::uuid(), 'race_id' => $race, 'user_id' => $voter->id, 'kind' => 'ranked',
            'committed_at' => now()->startOfHour(), 'created_at' => now()]);
        DB::table('ballots')->insert(['id' => (string) Str::uuid(), 'race_id' => $race, 'kind' => 'ranked', 'payload_encrypted' => BallotCrypto::encryptCanonical($canonical, $key),
            'salt' => $salt, 'ballot_hash' => BallotCrypto::commitmentHash($salt, $canonical), 'cast_bucket' => now()->startOfHour(), 'counted' => false]);

        return BallotCrypto::decryptRankings(BallotCrypto::encryptCanonical($canonical, $key), $key);
    }

    /** Every ballot of a race as the box in place opens it for a count, in a stable order. */
    private function opened(string $race): array
    {
        $out = [];
        foreach (app(BallotBox::class)->decryptForCount(ElectionRace::query()->findOrFail($race)) as $rankings) {
            $out[] = json_encode($rankings);
        }
        sort($out);

        return $out;
    }

    private function sorted(array $cast): array
    {
        $out = array_map(fn ($r) => json_encode($r), $cast);
        sort($out);

        return $out;
    }

    private function candidates(int $n): array
    {
        return array_map(fn () => (string) Str::uuid(), range(1, $n));
    }

    /** A second place that box A holds, known on both boxes. Returns its id. */
    private function secondPlaceOfBoxA(): string
    {
        $hill = (string) Str::uuid();
        foreach (['a', 'b'] as $box) {
            $this->on($box, fn () => DB::table('jurisdictions')->insert(['id' => $hill, 'name' => 'Hillside', 'slug' => 'hillside', 'parent_id' => null,
                'authoritative_server_id' => $box === 'b' ? $this->ids['a']['server_id'] : null, 'authoritative_server_url' => $box === 'b' ? self::URLS['a'] : null,
                'created_at' => now(), 'updated_at' => now()]));
        }

        return $hill;
    }

    /** A legislature that is not seated yet, with one member, on the box in place. Returns [legislature id, member id]. */
    private function formingLegislature(string $place): array
    {
        $legislature = (string) Str::uuid();
        $member = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $legislature, 'jurisdiction_id' => $place, 'status' => 'forming', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('legislature_members')->insert(['id' => $member, 'legislature_id' => $legislature, 'user_id' => $this->person('Member '.Str::random(6))->id,
            'created_at' => now(), 'updated_at' => now()]);

        return [$legislature, $member];
    }

    /**
     * Box B asks box A for a place, and the operator board of box A (one operator, who decides
     * alone) says yes. The vote passes and the transfer runs in the same step. Returns the status
     * of the handover on box A.
     */
    private function boxBTakesByVote(string $place, User $operatorA, User $operatorB): string
    {
        [$why, $asked] = $this->on('b', fn () => app(AuthorityHandovers::class)->ask($operatorB, $place, null, 'Our community meets here.'));
        $this->assertNull($why);
        $this->assertNotNull($asked);
        $row = DB::table('authority_handovers')->where('side', 'holder')->where('jurisdiction_id', $place)->where('status', 'deciding')->first();
        $this->assertNotNull($row, 'box A decides the request, also during the voting');
        $this->assertSame('board', $row->decided_by);
        app(HandoverDecisions::class)->boardDecide($operatorA, (string) $row->id, 'yes');

        return (string) DB::table('authority_handovers')->where('id', $row->id)->value('status');
    }

    /** What box B holds in its own tables, and how many rows of the copy it has opened. */
    private function heldOnBoxB(): array
    {
        return $this->on('b', function () {
            $out = [];
            foreach (['users', 'elections', 'election_races', 'ballots', 'ballot_pool', 'ballot_envelopes', 'legislatures', 'legislature_members', 'laws', 'organizations',
                'election_ballot_key_rewraps', 'partition_exports'] as $table) {
                $out[$table] = DB::table($table)->count();
            }
            $out['copy rows opened'] = DB::table('mesh_copy_rows')->whereNotNull('applied_at')->count();
            $out['copy rows with a mark'] = DB::table('mesh_copy_rows')->whereNotNull('error')->count();
            $out['holder of Riverside'] = DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id');

            return $out;
        });
    }

    // ── W-0996: an act on a community is copied to the mesh at once ──────────────────────────

    public function test_an_act_on_box_a_is_on_box_b_at_once_and_box_b_opens_the_community_when_box_a_is_gone(): void
    {
        $this->boxAHoldsThePlace();
        $c = $this->candidates(3);
        [$election, $race, $key] = $this->openElection();
        $cast = [$this->castBallot($race, $key, [$c[0], $c[1]]), $this->castBallot($race, $key, [$c[1]]), $this->castBallot($race, $key, [$c[2], $c[0], $c[1]])];

        // The first copy: what box A held before the capture started.
        $first = app(MeshCopy::class)->run()[$this->ids['b']['server_id']];
        $this->assertNull($first['error']);
        $this->assertTrue($first['drained']);
        $this->assertTrue(app(MeshCopyCapture::class)->installed(), 'the capture runs while a node receives the copy');

        // An act on the community: a public law and a private record of an organization, in one
        // committed step. The copy starts after the commit, as the form engine starts it.
        $law = (string) Str::uuid();
        $org = (string) Str::uuid();
        $started = microtime(true);
        DB::transaction(function () use ($law, $org) {
            DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $this->place, 'title' => 'Riverside Water Act', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('organizations')->insert(['id' => $org, 'name' => 'Riverside Tenants Union', 'jurisdiction_id' => $this->place, 'created_at' => now(), 'updated_at' => now()]);
            DB::afterCommit(fn () => MeshCopy::kick());
        });
        $seconds = microtime(true) - $started;

        // Box B holds the record of the act before the filing answers: plain where it is public, sealed where it is private.
        $this->assertLessThan((int) config('cga.mesh_copy.target_seconds'), $seconds);
        $this->on('b', function () use ($law, $org, $election) {
            $kept = DB::table('mesh_copy_rows')->where('row_pk', $law)->first();
            $this->assertNotNull($kept, 'box B holds the law');
            $this->assertSame(0, (int) $kept->sealed);
            $this->assertStringContainsString('Riverside Water Act', (string) $kept->payload);
            $sealed = DB::table('mesh_copy_rows')->where('row_pk', $org)->first();
            $this->assertSame(1, (int) $sealed->sealed);
            $this->assertStringNotContainsString('Tenants', (string) $sealed->payload);
            $this->assertStringNotContainsString('Tenants', (string) base64_decode((string) $sealed->payload));
            // The election row is sealed, and no stored key travels.
            $this->assertSame(1, (int) DB::table('mesh_copy_rows')->where('row_pk', $election)->value('sealed'));
            // Nothing is opened on box B while box A holds the place.
            $this->assertSame(0, DB::table('laws')->count());
            $this->assertSame(0, DB::table('organizations')->count());
            $this->assertSame(0, DB::table('ballots')->count());
        });
        $this->assertStringContainsString('MeshCopy::kick()', (string) file_get_contents(app_path('Domain/Engine/ConstitutionalEngine.php')),
            'the form engine starts the copy after each filing commits');

        // A ballot cast now goes at once, closed under the key of its batch. Box B opens it when the key arrives (W-1092).
        $cast[] = $this->castBallot($race, $key, [$c[0]]);
        app(MeshCopy::class)->run();
        $this->assertSame(3, $this->on('b', fn () => DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count()));
        $this->travel(61)->minutes();
        app(MeshCopy::class)->run();
        $this->assertSame(4, $this->on('b', fn () => DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count()));
        $this->assertSame(4, $this->on('b', fn () => DB::table('mesh_copy_rows')->where('table_name', 'ballot_envelopes')->count()));

        // Box A is removed.
        $this->down['a'] = true;
        $this->useBox('b');
        $operator = $this->person('Operator of Birch', true);
        $restore = app(MeshCopyRestore::class);

        // Box A sent a message a moment ago, so box B waits: the wait of the mesh is 7 days.
        [$why] = $restore->open($operator, $this->ids['a']['server_id'], $this->place);
        $this->assertStringContainsString('7 days', (string) $why);
        $this->assertSame($this->ids['a']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));

        // Eight days with no answer from box A.
        $this->travel(8)->days();
        [$why, $done] = $restore->open($operator, $this->ids['a']['server_id'], $this->place);
        $this->assertNull($why);
        $this->assertStringContainsString('This box holds Riverside now', (string) $done);

        // Box B opens the community with every record up to the last act.
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->ward)->value('authoritative_server_id'));
        $this->assertSame('Riverside Water Act', DB::table('laws')->where('id', $law)->value('title'));
        $this->assertSame('Riverside Tenants Union', DB::table('organizations')->where('id', $org)->value('name'));
        $this->assertSame(1, DB::table('audit_log')->where('event', 'authority.taken_from_copy')->count());
        // The open election continues with the ballots already cast: each opens under box B's own key.
        $this->assertSame('ranked_open', DB::table('elections')->where('id', $election)->value('status'));
        $wrapped = (string) DB::table('elections')->where('id', $election)->value('ballot_key_wrapped');
        $this->assertTrue(hash_equals($key, BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey($this->keys['b']))));
        $this->assertSame($this->sorted($cast), $this->opened($race));
        $this->assertSame(4, DB::table('ballot_envelopes')->count(), 'a voter who voted on box A cannot vote again on box B');
        // A voter of box A is a person on box B with no sign-in.
        $this->assertSame(4, DB::table('users')->where('email', 'like', '%@copied.invalid')->count());
        $this->assertSame(0, DB::table('users')->where('email', 'like', '%@copied.invalid')->where('is_operator', true)->count());
    }

    public function test_a_node_with_no_approved_link_is_not_sent_a_copy_and_its_chunk_is_refused(): void
    {
        $this->boxAHoldsThePlace();
        DB::table('peer_links')->update(['status' => 'ended']);
        DB::table('laws')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'title' => 'Not for the mesh', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], app(MeshCopy::class)->run());
        $this->assertFalse(app(MeshCopyCapture::class)->installed(), 'a box with no receiving node keeps no journal');
        $this->assertSame(0, $this->on('b', fn () => DB::table('mesh_copy_rows')->count()));

        // Box B ended its side too. A chunk that box A still sends is refused there.
        DB::table('peer_links')->update(['status' => 'active']);
        $this->on('b', fn () => DB::table('peer_links')->update(['status' => 'ended']));
        $run = app(MeshCopy::class)->run()[$this->ids['b']['server_id']];
        $this->assertSame('The other node has no approved community link with this box.', $run['error']);
        $this->assertSame(0, $this->on('b', fn () => DB::table('mesh_copy_rows')->count()));
    }

    // ── W-1092: a ballot copy goes at once, closed, and one key opens its batch ──────────────

    public function test_a_ballot_copy_is_on_box_b_at_once_closed_and_the_key_of_its_batch_goes_at_the_set_number_or_after_one_hour(): void
    {
        config(['cga.mesh_copy.ballot_batch_size' => 3]);
        $this->boxAHoldsThePlace();
        $c = $this->candidates(3);
        [$election, $race, $key] = $this->openElection();
        app(MeshCopy::class)->run();
        $a = $this->ids['a']['server_id'];

        // One ballot. Its copy and the record that a person voted are on box B at once, in two separate stores.
        $this->castBallot($race, $key, [$c[0], $c[1]]);
        $ballot = (string) DB::table('ballots')->value('id');
        $hash = (string) DB::table('ballots')->value('ballot_hash');
        $voter = (string) DB::table('ballot_envelopes')->value('user_id');
        $run = app(MeshCopy::class)->run()[$this->ids['b']['server_id']];
        $this->assertNull($run['error']);
        $keyOnA = base64_decode(Crypt::decryptString((string) DB::table('mesh_copy_batches_out')->value('key_wrapped')));
        $this->assertNull(DB::table('mesh_copy_batches_out')->value('released_at'), 'the key of the batch is still on box A only');
        $this->on('b', function () use ($a, $ballot, $hash, $voter, $keyOnA) {
            $this->assertSame(1, DB::table('mesh_copy_sealed')->count(), 'the ballot copy is on box B at once');
            $this->assertSame(0, DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count());
            $this->assertSame(1, DB::table('mesh_copy_rows')->where('table_name', 'ballot_envelopes')->count(), 'the record that a person voted is on box B at once, apart from the ballot');
            $copy = DB::table('mesh_copy_sealed')->first();
            $this->assertSame($ballot, (string) $copy->row_pk);
            // Box B cannot read the copy: it is not sealed to box B, and box B holds no key of the batch.
            try {
                app(InstanceIdentityService::class)->openSealed((string) $copy->payload);
                $this->fail('Box B must not open a ballot copy before the key of the batch.');
            } catch (\Throwable $e) {
                $this->assertNotInstanceOf(\PHPUnit\Framework\AssertionFailedError::class, $e);
            }
            $this->assertStringNotContainsString($hash, (string) $copy->payload);
            $this->assertStringNotContainsString($hash, (string) base64_decode((string) $copy->payload));
            $batch = DB::table('mesh_copy_batches')->first();
            $this->assertNull($batch->key_sealed);
            $this->assertNull($batch->opened_at);
            foreach (['mesh_copy_sealed', 'mesh_copy_batches', 'mesh_copy_rows', 'mesh_copy_sources'] as $table) {
                $all = (string) json_encode(DB::table($table)->get());
                $this->assertStringNotContainsString(base64_encode($keyOnA), $all);
            }
            // Box B cannot tie the ballot to the voter: the store of the closed copies has no time and
            // no sequence, and no row of box B holds both the voter and the ballot.
            $this->assertSame(['source_server_id', 'table_name', 'row_pk', 'batch_id', 'payload'], Schema::getColumnListing('mesh_copy_sealed'));
            foreach (['mesh_copy_sealed', 'mesh_copy_batches', 'mesh_copy_rows'] as $table) {
                foreach (DB::table($table)->get() as $row) {
                    $text = (string) json_encode($row);
                    $this->assertFalse(str_contains($text, $voter) && str_contains($text, $ballot), "a row of $table names the voter and the ballot");
                }
            }
            $this->assertSame([['batch_id' => (string) $batch->batch_id, 'hour' => (string) $batch->first_hour, 'ballots' => 1, 'people' => 1]],
                app(MeshCopyBatches::class)->closed($a));
        });
        // On box A the list of the copy has no time and no sequence either: a row carries its batch and its hour.
        $this->assertSame(['bucket', 'table_name', 'row_pk', 'batch_id'], Schema::getColumnListing('mesh_copy_held'));
        $this->assertSame(['peer_server_id', 'table_name', 'row_pk', 'batch_id'], Schema::getColumnListing('mesh_copy_held_out'));

        // The second ballot: still closed. The third ballot fills the batch, and the key goes out.
        $this->castBallot($race, $key, [$c[1]]);
        app(MeshCopy::class)->run();
        $this->assertSame([2, 0], $this->on('b', fn () => [DB::table('mesh_copy_sealed')->count(), DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count()]));
        $this->castBallot($race, $key, [$c[2], $c[0]]);
        app(MeshCopy::class)->run();
        $this->on('b', function () {
            $this->assertSame(0, DB::table('mesh_copy_sealed')->count());
            $this->assertNotNull(DB::table('mesh_copy_batches')->value('opened_at'));
            $rows = DB::table('mesh_copy_rows')->where('table_name', 'ballots')->orderBy('id')->get();
            $this->assertCount(3, $rows);
            // The three copies were opened together, in the order of their random ids.
            $ids = $rows->pluck('row_pk')->all();
            $sorted = $ids;
            sort($sorted);
            $this->assertSame($sorted, $ids);
            $this->assertCount(1, $rows->pluck('received_at')->unique());
            // An opened copy is sealed to box B, like every private row, and is a ballot of the election.
            $data = json_decode(app(InstanceIdentityService::class)->openSealed((string) $rows[0]->payload), true);
            $this->assertSame($rows[0]->row_pk, $data['id']);
            $this->assertArrayNotHasKey('user_id', $data);
        });
        // Box A keeps the key no longer than needed.
        $this->assertSame(0, DB::table('mesh_copy_batches_out')->count());
        $this->assertSame(0, DB::table('mesh_copy_held')->count());
        $this->assertSame(0, DB::table('mesh_copy_held_out')->count());

        // A fourth ballot starts a new batch. It stays closed for one hour, then its key goes out.
        $this->castBallot($race, $key, [$c[0]]);
        app(MeshCopy::class)->run();
        $this->travel(59)->minutes();
        app(MeshCopy::class)->run();
        $this->assertSame(1, $this->on('b', fn () => DB::table('mesh_copy_sealed')->count()));
        $this->travel(2)->minutes();
        app(MeshCopy::class)->run();
        $this->assertSame([0, 4, 4], $this->on('b', fn () => [DB::table('mesh_copy_sealed')->count(),
            DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count(), DB::table('mesh_copy_rows')->where('table_name', 'ballot_envelopes')->count()]));
    }

    public function test_box_a_is_lost_before_the_key_of_a_batch_went_out_and_box_b_lists_who_voted_in_that_batch(): void
    {
        config(['cga.mesh_copy.ballot_batch_size' => 2]);
        $this->boxAHoldsThePlace();
        $c = $this->candidates(3);
        [$election, $race, $key] = $this->openElection();
        app(MeshCopy::class)->run();
        // The first batch is full and its key went out.
        $cast = [$this->castBallot($race, $key, [$c[0], $c[1]]), $this->castBallot($race, $key, [$c[1]])];
        app(MeshCopy::class)->run();
        $first = DB::table('ballot_envelopes')->pluck('user_id')->map(fn ($u) => (string) $u)->all();
        // Two more people vote. The key of their batch has not gone out when box A is lost.
        config(['cga.mesh_copy.ballot_batch_size' => 20]);
        $this->castBallot($race, $key, [$c[2]]);
        $this->castBallot($race, $key, [$c[0]]);
        app(MeshCopy::class)->run();
        $late = DB::table('ballot_envelopes')->whereNotIn('user_id', $first)->pluck('user_id')->map(fn ($u) => (string) $u)->all();
        $names = DB::table('users')->whereIn('id', $late)->orderBy('name')->pluck('name')->all();
        $this->assertCount(2, $late);
        $a = $this->ids['a']['server_id'];

        $this->down['a'] = true;
        $this->useBox('b');
        $this->assertSame(2, DB::table('mesh_copy_sealed')->count());
        // Before box B opens the place it shows the number only. No name is opened.
        $view = app(MeshCopy::class)->view()['from'][0];
        $this->assertSame(2, $view['closed_batches'][0]['ballots']);
        $this->assertSame(2, $view['closed_batches'][0]['people']);
        $this->assertSame([], $view['vote_again']);

        $operator = $this->person('Operator of Birch', true);
        $this->travel(8)->days();
        [$why, $done] = app(MeshCopyRestore::class)->open($operator, $a, $this->place);
        $this->assertNull($why);
        $this->assertStringContainsString('This box holds Riverside now', (string) $done);

        // The ballots of the first batch count on box B. The ballots of the second batch cannot be opened by anybody.
        $this->assertSame($this->sorted($cast), $this->opened($race));
        $this->assertSame(2, DB::table('ballots')->count());
        $this->assertSame(2, DB::table('mesh_copy_sealed')->count());
        // The people of the second batch are listed, and the record that they voted is not opened, so each can vote again.
        $again = app(MeshCopy::class)->view()['from'][0]['vote_again'];
        $this->assertCount(1, $again);
        $people = collect($again[0]['people'])->sortBy('name')->values();
        $this->assertSame($names, $people->pluck('name')->all());
        $listed = $people->pluck('user_id')->all();
        sort($listed);
        sort($late);
        $this->assertSame($late, $listed);
        $this->assertSame([$race], $people->pluck('race_id')->unique()->values()->all());
        $voted = DB::table('ballot_envelopes')->pluck('user_id')->map(fn ($u) => (string) $u)->all();
        sort($voted);
        sort($first);
        $this->assertSame($first, $voted, 'only the people of the opened batch are marked as voted on box B');
        $this->assertSame(2, DB::table('mesh_copy_rows')->where('table_name', 'ballot_envelopes')->where('error', MeshCopyRestore::NO_KEY)->count());
    }

    // ── W-0997: a box leaves the mesh during an election with no wait ────────────────────────

    public function test_the_owner_of_box_a_ends_the_link_during_the_voting_and_box_b_holds_the_election_with_every_ballot(): void
    {
        $this->boxAHoldsThePlace(forBoxB: true);
        $c = $this->candidates(4);
        [$election, $race, $key] = $this->openElection();
        $cast = [$this->castBallot($race, $key, [$c[0], $c[3]]), $this->castBallot($race, $key, [$c[1], $c[0]]), $this->castBallot($race, $key, [$c[2]])];
        app(MeshCopy::class)->run();
        // Two more ballots. Their copies are on box B, closed: the key of their batch is still on box A.
        $cast[] = $this->castBallot($race, $key, [$c[3], $c[2], $c[1]]);
        $cast[] = $this->castBallot($race, $key, [$c[0]]);
        app(MeshCopy::class)->run();
        $this->assertSame(3, $this->on('b', fn () => DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count()));

        // The voting is open, and the owner of box A ends the link. The link ends in that step.
        $owner = $this->person('Owner of Ash', true);
        $link = (string) DB::table('peer_links')->value('id');
        $this->assertSame([null, null], app(JoinLinks::class)->endWithTransition($owner, $link));
        $this->assertSame('ended', DB::table('peer_links')->where('id', $link)->value('status'));
        $this->assertSame('confirmed', DB::table('authority_handovers')->where('side', 'holder')->value('status'));
        $this->assertSame($this->ids['b']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));

        // Box B holds the place and the election, with the ballots cast before the link ended.
        $this->useBox('b');
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->assertSame('ranked_open', DB::table('elections')->where('id', $election)->value('status'));
        $this->assertSame($race, DB::table('election_races')->where('election_id', $election)->value('id'));
        $wrapped = (string) DB::table('elections')->where('id', $election)->value('ballot_key_wrapped');
        $this->assertTrue(hash_equals($key, BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey($this->keys['b']))));
        // The count on box B reproduces every ballot.
        $this->assertSame(5, DB::table('ballots')->count());
        $this->assertSame($this->sorted($cast), $this->opened($race));
        $this->assertSame(5, DB::table('ballot_envelopes')->count());
        // The proof of the key was every ballot, because no count is certified yet.
        $proof = json_decode((string) DB::table('audit_log')->where('event', 'election.ballot_key_rewrapped')->orderBy('seq')->value('payload'), true);
        $this->assertSame(5, $proof['ballots_opened']);
        $this->assertSame(0, $proof['races_verified']);
        // Box B takes changes for the place again.
        $this->assertNull(app(HandoverWriteGate::class)->refusal('F-LEG-047', ['jurisdiction_id' => $this->place], true));
    }

    public function test_a_wrong_election_key_is_refused_by_the_ballots_and_nothing_is_taken(): void
    {
        $this->boxAHoldsThePlace(forBoxB: true);
        $c = $this->candidates(2);
        [$election, $race, $key] = $this->openElection();
        $this->castBallot($race, $key, [$c[0], $c[1]]);
        // The election row names another key than the one the ballots were written with.
        DB::table('elections')->where('id', $election)->update(['ballot_key_wrapped' => BallotCrypto::wrapDataKey(BallotCrypto::generateDataKey(), BallotCrypto::kekFromAppKey($this->keys['a']))]);

        // Records of the place with and without a place column of their own.
        DB::table('laws')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'title' => 'Riverside Water Act', 'created_at' => now(), 'updated_at' => now()]);
        $this->formingLegislature($this->place);

        $owner = $this->person('Owner of Ash', true);
        $link = (string) DB::table('peer_links')->value('id');
        $before = $this->heldOnBoxB();
        [$error] = app(JoinLinks::class)->endWithTransition($owner, $link);
        $this->assertNull($error);
        // Work row W-1066: box B refused the key, so its own tables are as they were before the
        // message. No opened row stays, and every row of the copy is closed in the store.
        $this->assertSame($before, $this->heldOnBoxB());
        $this->assertSame(0, $before['ballots'] + $before['elections'] + $before['legislature_members'] + $before['laws']);
        $this->assertGreaterThan(0, $this->on('b', fn () => DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count()), 'box B keeps the copy, closed');
        // Nothing moved: box A still holds the place, and the failed return is recorded.
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->assertSame('failed', DB::table('authority_handovers')->where('side', 'holder')->value('status'));
        $this->on('b', function () use ($election) {
            $this->assertSame($this->ids['a']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
            $this->assertNull(DB::table('elections')->where('id', $election)->value('ballot_key_wrapped'), 'the key that opens no ballot is not kept');
            $this->assertSame('failed', DB::table('authority_handovers')->where('side', 'seeker')->value('status'));
        });
    }

    // ── W-1082: the intake of a handover runs in bounded parts ───────────────────────────────

    /** Each message opens one chunk of two rows. Box A sends the transfer again until box B holds the place. Returns the number of sends. */
    private function sendUntilTheIntakeEnds(): int
    {
        for ($sends = 0; $sends < 80; $sends++) {
            if (DB::table('authority_handovers')->where('side', 'holder')->value('status') !== 'sending') {
                break;
            }
            app(HandoverWire::class)->resend();
        }

        return $sends;
    }

    public function test_the_intake_of_a_handover_runs_in_committed_parts_and_shows_its_progress(): void
    {
        config(['cga.mesh_copy.chunk_rows' => 2, 'cga.handover.intake_seconds' => 0]);
        $this->boxAHoldsThePlace(forBoxB: true);
        $c = $this->candidates(3);
        [$election, $race, $key] = $this->openElection();
        $cast = [$this->castBallot($race, $key, [$c[0], $c[1]]), $this->castBallot($race, $key, [$c[1]]), $this->castBallot($race, $key, [$c[2], $c[0]])];
        DB::table('laws')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'title' => 'Riverside Water Act', 'created_at' => now(), 'updated_at' => now()]);

        $owner = $this->person('Owner of Ash', true);
        [$error] = app(JoinLinks::class)->endWithTransition($owner, (string) DB::table('peer_links')->value('id'));
        $this->assertNull($error);
        // The first message opened one chunk. Box A still holds the place and waits.
        $this->assertSame('sending', DB::table('authority_handovers')->where('side', 'holder')->value('status'));
        $this->assertStringContainsString('is opening the records', (string) DB::table('authority_handovers')->where('side', 'holder')->value('reason'));
        $this->on('b', function () {
            $seeker = DB::table('authority_handovers')->where('side', 'seeker')->first();
            $this->assertSame('deciding', $seeker->status);
            $this->assertGreaterThan(0, (int) $seeker->intake_left);
            $this->assertStringContainsString('is opening the records', (string) $seeker->reason);
            $this->assertGreaterThan(0, DB::table('handover_intake_undo')->count());
            $this->assertSame($this->ids['a']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        });

        $this->assertGreaterThan(1, $this->sendUntilTheIntakeEnds(), 'the intake took more than one message');
        $this->assertSame('confirmed', DB::table('authority_handovers')->where('side', 'holder')->value('status'));
        $this->useBox('b');
        $this->assertSame('held', DB::table('authority_handovers')->where('side', 'seeker')->value('status'));
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->assertSame(0, DB::table('handover_intake_undo')->count(), 'the undo rows leave when the place is taken');
        $this->assertSame(1, DB::table('laws')->count());
        $this->assertSame($this->sorted($cast), $this->opened($race));
        $wrapped = (string) DB::table('elections')->where('id', $election)->value('ballot_key_wrapped');
        $this->assertTrue(hash_equals($key, BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey($this->keys['b']))));
    }

    public function test_a_wrong_election_key_after_several_parts_takes_back_every_opened_row(): void
    {
        config(['cga.mesh_copy.chunk_rows' => 2, 'cga.handover.intake_seconds' => 0]);
        $this->boxAHoldsThePlace(forBoxB: true);
        $c = $this->candidates(2);
        [$election, $race, $key] = $this->openElection();
        $this->castBallot($race, $key, [$c[0], $c[1]]);
        $this->castBallot($race, $key, [$c[1]]);
        DB::table('elections')->where('id', $election)->update(['ballot_key_wrapped' => BallotCrypto::wrapDataKey(BallotCrypto::generateDataKey(), BallotCrypto::kekFromAppKey($this->keys['a']))]);
        DB::table('laws')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'title' => 'Riverside Water Act', 'created_at' => now(), 'updated_at' => now()]);
        $this->formingLegislature($this->place);

        $before = $this->heldOnBoxB();
        $owner = $this->person('Owner of Ash', true);
        [$error] = app(JoinLinks::class)->endWithTransition($owner, (string) DB::table('peer_links')->value('id'));
        $this->assertNull($error);
        // Committed parts: rows of the place are open on box B before the key is proven.
        $this->assertGreaterThan(0, $this->heldOnBoxB()['copy rows opened']);
        $this->assertGreaterThan(1, $this->sendUntilTheIntakeEnds());

        // The key was refused in the last step. Box B is as it was before the first message.
        $this->assertSame($before, $this->heldOnBoxB());
        $this->assertSame('failed', DB::table('authority_handovers')->where('side', 'holder')->value('status'));
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->on('b', function () {
            $this->assertSame('failed', DB::table('authority_handovers')->where('side', 'seeker')->value('status'));
            $this->assertSame(0, DB::table('handover_intake_undo')->count());
        });
    }

    // ── W-1066: the copy is opened for one place only ────────────────────────────────────────

    public function test_box_a_holds_two_places_and_box_b_opens_the_rows_of_the_place_it_takes_only(): void
    {
        $this->boxAHoldsThePlace();
        $hill = $this->secondPlaceOfBoxA();
        $c = $this->candidates(3);
        // Each place has an election in its voting period. The race rows name no place: only
        // their elections do. Ballots, envelopes and members have no place column at all.
        [$riverElection, $riverRace, $riverKey] = $this->openElection($this->place, false);
        [$hillElection, $hillRace, $hillKey] = $this->openElection($hill, false);
        $riverCast = [$this->castBallot($riverRace, $riverKey, [$c[0], $c[1]]), $this->castBallot($riverRace, $riverKey, [$c[2]])];
        $hillCast = [$this->castBallot($hillRace, $hillKey, [$c[1]]), $this->castBallot($hillRace, $hillKey, [$c[2], $c[0]]), $this->castBallot($hillRace, $hillKey, [$c[0]])];
        [$riverLegislature, $riverMember] = $this->formingLegislature($this->place);
        [$hillLegislature, $hillMember] = $this->formingLegislature($hill);
        $operatorA = $this->person('Owner of Ash', true);
        $operatorB = $this->on('b', fn () => $this->person('Owner of Birch', true));

        // Box B takes Riverside by a vote of box A's operator board, during the voting.
        $this->assertSame('confirmed', $this->boxBTakesByVote($this->place, $operatorA, $operatorB));

        $this->on('b', function () use ($riverElection, $riverRace, $riverCast, $riverMember, $riverLegislature, $hillElection, $hillRace, $hillMember, $hillLegislature, $hill) {
            $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
            $this->assertSame($this->ids['a']['server_id'], DB::table('jurisdictions')->where('id', $hill)->value('authoritative_server_id'));
            // Riverside is open with every row, placed by its own column or by its parent row.
            $this->assertSame([$riverElection], DB::table('elections')->pluck('id')->all());
            $this->assertSame([$riverRace], DB::table('election_races')->pluck('id')->all());
            $this->assertSame([$riverLegislature], DB::table('legislatures')->pluck('id')->all());
            $this->assertSame([$riverMember], DB::table('legislature_members')->pluck('id')->all());
            $this->assertSame(2, DB::table('ballots')->count());
            $this->assertSame(2, DB::table('ballots')->where('race_id', $riverRace)->count());
            $this->assertSame(2, DB::table('ballot_envelopes')->where('race_id', $riverRace)->count());
            $this->assertSame(2, DB::table('ballot_envelopes')->count());
            $this->assertSame($this->sorted($riverCast), $this->opened($riverRace));
            // Hillside stays in the store, closed: its election, its race, its ballots, its envelopes, its member.
            foreach ([['elections', $hillElection, 1], ['election_races', $hillRace, 1], ['legislatures', $hillLegislature, 1], ['legislature_members', $hillMember, 1]] as [$table, $id, $n]) {
                $kept = DB::table('mesh_copy_rows')->where('table_name', $table)->where('row_pk', $id)->first();
                $this->assertNotNull($kept, "box B keeps the $table row of Hillside");
                $this->assertNull($kept->applied_at, "the $table row of Hillside is not opened");
                $this->assertSame('outside the place', $kept->error);
            }
            $this->assertSame(3, DB::table('mesh_copy_rows')->where('table_name', 'ballots')->whereNull('applied_at')->where('error', 'outside the place')->count());
            $this->assertSame(3, DB::table('mesh_copy_rows')->where('table_name', 'ballot_envelopes')->whereNull('applied_at')->where('error', 'outside the place')->count());
            $this->assertSame(0, DB::table('mesh_copy_rows')->whereNull('applied_at')->where('error', '<>', 'outside the place')->count(), 'no row of the copy failed');
        });

        // Later box B takes Hillside too. The rows that were left aside are opened then.
        $this->assertSame('confirmed', $this->boxBTakesByVote($hill, $operatorA, $operatorB));
        $this->on('b', function () use ($hill, $hillRace, $hillCast, $hillKey, $hillElection, $hillMember) {
            $this->assertNull(DB::table('jurisdictions')->where('id', $hill)->value('authoritative_server_id'));
            $this->assertSame(5, DB::table('ballots')->count());
            $this->assertSame($this->sorted($hillCast), $this->opened($hillRace));
            $this->assertSame(1, DB::table('legislature_members')->where('id', $hillMember)->count());
            $wrapped = (string) DB::table('elections')->where('id', $hillElection)->value('ballot_key_wrapped');
            $this->assertTrue(hash_equals($hillKey, BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey($this->keys['b']))));
            $this->assertSame(0, DB::table('mesh_copy_rows')->whereNull('applied_at')->count(), 'every row of the copy is open');
        });
    }

    // ── W-1067: a handover by vote during an election has no wait ────────────────────────────

    public function test_box_b_takes_the_place_by_vote_during_the_voting_and_holds_the_election_with_every_ballot(): void
    {
        $this->boxAHoldsThePlace();
        $c = $this->candidates(4);
        [$election, $race, $key] = $this->openElection();
        $cast = [$this->castBallot($race, $key, [$c[0], $c[3]]), $this->castBallot($race, $key, [$c[1], $c[0]]), $this->castBallot($race, $key, [$c[2]])];
        app(MeshCopy::class)->run();
        // Two more ballots. Their copies are on box B, closed: the key of their batch is still on box A.
        $cast[] = $this->castBallot($race, $key, [$c[3], $c[2], $c[1]]);
        $cast[] = $this->castBallot($race, $key, [$c[0]]);
        app(MeshCopy::class)->run();
        $this->assertSame(3, $this->on('b', fn () => DB::table('mesh_copy_rows')->where('table_name', 'ballots')->count()));
        $this->assertNull(app(AuthorityHandovers::class)->holderRefusal($this->place), 'the voting does not hold the handover');

        $operatorA = $this->person('Owner of Ash', true);
        $operatorB = $this->on('b', fn () => $this->person('Owner of Birch', true));
        $this->assertSame('confirmed', $this->boxBTakesByVote($this->place, $operatorA, $operatorB));
        $this->assertSame($this->ids['b']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));

        // Box B holds the place and the election. The key of the open ballot batch came with the transfer.
        $this->useBox('b');
        $this->assertSame('held', DB::table('authority_handovers')->where('side', 'seeker')->value('status'));
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->assertSame('ranked_open', DB::table('elections')->where('id', $election)->value('status'));
        $wrapped = (string) DB::table('elections')->where('id', $election)->value('ballot_key_wrapped');
        $this->assertTrue(hash_equals($key, BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey($this->keys['b']))), 'the election key is under box B\'s own key');
        $this->assertSame(5, DB::table('ballots')->count());
        $this->assertSame($this->sorted($cast), $this->opened($race));
        $this->assertSame(5, DB::table('ballot_envelopes')->count(), 'a voter who voted on box A cannot vote again on box B');
        $this->assertNull(app(HandoverWriteGate::class)->refusal('F-LEG-047', ['jurisdiction_id' => $this->place], true));
    }

    // ── W-0690: the request, the vote and the reason, on the pages of both boxes ─────────────

    /** The handover page of Riverside as the box in place shows it. */
    private function handoverPage(?User $viewer = null): array
    {
        app('auth')->forgetGuards();
        $request = $viewer !== null ? $this->actingAs($viewer) : $this;

        return (array) $request->get('/jurisdictions/riverside/handover', ['X-Inertia' => 'true'])->assertOk()
            ->assertJsonPath('component', 'Jurisdictions/Handover')->json('props.view');
    }

    public function test_box_b_asks_on_its_page_box_a_votes_on_its_page_and_both_pages_show_the_reason_or_the_new_holder(): void
    {
        $this->boxAHoldsThePlace();
        $operatorA = $this->person('Owner of Ash', true);
        $operatorB = $this->on('b', fn () => $this->person('Owner of Birch', true));
        // An election of the place is open on box A, with one ballot.
        $c = $this->candidates(2);
        [$election, $race, $key] = $this->openElection();
        $cast = [$this->castBallot($race, $key, [$c[0], $c[1]])];
        app(MeshCopy::class)->run();

        $ask = function (string $why) use ($operatorB): void {
            $this->on('b', fn () => $this->actingAs($operatorB)->post('/jurisdictions/riverside/handover/ask', ['peer_id' => $this->ids['a']['peer_id'], 'reasons' => $why])
                ->assertRedirect()->assertSessionHasNoErrors());
            app('auth')->forgetGuards();
        };
        $deciding = fn (): object => DB::table('authority_handovers')->where('side', 'holder')->where('jurisdiction_id', $this->place)->where('status', 'deciding')->firstOrFail();

        // 1. Box B asks on its page. No legislature is seated on box A, so its operator board votes on the page. It says no.
        $ask('Our community meets here.');
        $first = $deciding();
        $page = $this->handoverPage($operatorA);
        $this->assertSame(['deciding', 'Birch box', 'Our community meets here.'], [$page['handovers'][0]['status'], $page['handovers'][0]['node'], $page['handovers'][0]['reasons']]);
        $this->assertSame(['size' => 1, 'required' => 1, 'yes' => 0, 'no' => 0], $page['handovers'][0]['board']);
        $this->actingAs($operatorA)->post("/handovers/{$first->id}/board", ['decision' => 'no'])->assertRedirect()->assertSessionHasNoErrors();
        // Nothing moved, and both pages show the reason.
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $onA = $this->handoverPage($operatorA);
        $this->assertTrue($onA['holder']['here']);
        $this->assertSame(['refused', 'The operator board did not pass the handover.'], [$onA['handovers'][0]['status'], $onA['handovers'][0]['reason']]);
        $onB = $this->on('b', fn () => $this->handoverPage($operatorB));
        $this->assertSame(['Ash box', false], [$onB['holder']['name'], $onB['holder']['here']]);
        $this->assertSame(['refused', 'Ash box did not hand the place over. The operator board did not pass the handover.'], [$onB['handovers'][0]['status'], $onB['handovers'][0]['reason']]);

        // 2. Box B asks again and the board says yes, but the election row on box A names a key that opens no ballot.
        //    Box B refuses the re-wrap. Nothing moves, and both pages show the reason.
        $good = (string) DB::table('elections')->where('id', $election)->value('ballot_key_wrapped');
        DB::table('elections')->where('id', $election)->update(['ballot_key_wrapped' => BallotCrypto::wrapDataKey(BallotCrypto::generateDataKey(), BallotCrypto::kekFromAppKey($this->keys['a']))]);
        $ask('We ask again.');
        $second = $deciding();
        $this->actingAs($operatorA)->post("/handovers/{$second->id}/board", ['decision' => 'yes'])->assertRedirect();
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'), 'box A still holds the place');
        $onA = $this->handoverPage($operatorA);
        $this->assertTrue($onA['holder']['here']);
        $failedA = collect($onA['handovers'])->firstWhere('id', (string) $second->id);
        $this->assertSame('failed', $failedA['status']);
        $this->assertStringContainsString('Birch box could not take the place. Nothing moved.', (string) $failedA['reason']);
        $onB = $this->on('b', fn () => $this->handoverPage($operatorB));
        $this->assertFalse($onB['holder']['here']);
        $failedB = collect($onB['handovers'])->firstWhere('status', 'failed');
        $this->assertNotNull($failedB, 'box B shows the failed handover');
        $this->assertNotSame('', trim((string) $failedB['reason']));
        $this->on('b', function () use ($election) {
            $this->assertSame($this->ids['a']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
            $this->assertNull(DB::table('elections')->where('id', $election)->value('ballot_key_wrapped'), 'the key that opens no ballot is not kept');
            $this->assertSame(0, DB::table('ballots')->count());
        });

        // 3. The key is right again. Box B asks, the board says yes: authority moves, box B holds the election key
        //    under its own key, and the page of box A shows the place as held by box B.
        DB::table('elections')->where('id', $election)->update(['ballot_key_wrapped' => $good]);
        $ask('We ask a third time.');
        $third = $deciding();
        $this->actingAs($operatorA)->post("/handovers/{$third->id}/board", ['decision' => 'yes'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($this->ids['b']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $onA = $this->handoverPage($operatorA);
        $this->assertSame(['Birch box', false], [$onA['holder']['name'], $onA['holder']['here']]);
        $this->assertSame('confirmed', collect($onA['handovers'])->firstWhere('id', (string) $third->id)['status']);
        $this->on('b', function () use ($operatorB, $election, $key, $race, $cast) {
            $this->assertTrue($this->handoverPage($operatorB)['holder']['here']);
            $wrapped = (string) DB::table('elections')->where('id', $election)->value('ballot_key_wrapped');
            $this->assertTrue(hash_equals($key, BallotCrypto::unwrapDataKey($wrapped, BallotCrypto::kekFromAppKey($this->keys['b']))), 'the election key is under box B\'s own key');
            $this->assertSame($this->sorted($cast), $this->opened($race));
        });
        app('auth')->forgetGuards();
    }

    // ── W-0998: the wait for a box that does not answer, and the resync ──────────────────────

    public function test_the_wait_is_a_mesh_setting_the_operators_agree_on_and_a_place_can_set_its_own(): void
    {
        $settings = app(MeshSettings::class);
        $this->assertSame(7, $settings->meshDays(), 'the desk sets the first value at 7 days');
        $this->assertSame('desk', $settings->view(true)['source']);

        // The operator of box A proposes 3 days. Two boxes: both must agree.
        $ann = $this->person('Ann of Ash', true);
        [$error, $proposal] = $settings->propose($ann, 3);
        $this->assertNull($error);
        $this->assertSame(7, $settings->meshDays(), 'one box alone does not change the mesh');
        [$error] = $settings->propose($this->person('Visitor'), 1);
        $this->assertSame('Only the operator of this node can propose a mesh setting.', $error);

        $this->on('b', function () {
            $settings = app(MeshSettings::class);
            $open = $settings->view(true)['proposals'][0];
            $this->assertSame(3, $open['days']);
            $this->assertSame($this->ids['a']['name'], $open['from']);
            $this->assertTrue($open['can_answer']);
            $this->assertNull($settings->answer($this->person('Bo of Birch', true), $open['id'], true));
            $this->assertSame(3, $settings->meshDays());
        });
        $settings = app(MeshSettings::class);
        $this->assertSame(3, $settings->meshDays());
        $this->assertSame('agreed', $settings->view(true)['source']);
        $this->assertSame('agreed', DB::table('mesh_setting_proposals')->where('id', $proposal)->value('status'));

        // A seated legislature set another value for its place. The places inside it follow.
        $this->assertSame(['days' => 3, 'source' => 'mesh'], $settings->waitFor($this->ward));
        DB::table('constitutional_settings')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'mesh_unreachable_wait_days' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        $this->app->forgetInstance(SettingsResolver::class);
        $this->assertSame(['days' => 1, 'source' => 'place'], app(MeshSettings::class)->waitFor($this->ward));
        $this->assertContains('mesh_unreachable_wait_days', \App\Http\Controllers\Legislature\SettingsController::REGISTER_KEYS, 'the legislature changes it by the setting-change act');

        // A proposal the other operator refuses changes nothing.
        [$error] = app(MeshSettings::class)->propose($ann, 30);
        $this->assertNull($error);
        $this->on('b', function () {
            $settings = app(MeshSettings::class);
            $open = collect($settings->view(true)['proposals'])->firstWhere('status', 'open');
            $this->assertNull($settings->answer(User::query()->where('is_operator', true)->firstOrFail(), $open['id'], false));
        });
        $this->assertSame(3, app(MeshSettings::class)->meshDays());
        $this->assertSame('refused', DB::table('mesh_setting_proposals')->where('value', '30')->value('status'));
    }

    public function test_box_b_is_offline_the_link_ends_after_the_wait_and_a_resync_brings_the_boxes_in_step(): void
    {
        $this->boxAHoldsThePlace(forBoxB: true);
        $law = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $law, 'jurisdiction_id' => $this->place, 'title' => 'Riverside Water Act', 'created_at' => now(), 'updated_at' => now()]);
        app(MeshCopy::class)->run();

        // Box B goes offline, and the owner of box A ends the link.
        $this->down['b'] = true;
        $owner = $this->person('Owner of Ash', true);
        $link = (string) DB::table('peer_links')->value('id');
        [$error, $waiting] = app(JoinLinks::class)->endWithTransition($owner, $link);
        $this->assertNull($error);
        $this->assertStringContainsString('7 days', (string) $waiting);
        $this->assertSame('active', DB::table('peer_links')->where('id', $link)->value('status'));
        $return = DB::table('authority_handovers')->where('side', 'holder')->first();
        $this->assertSame('sending', $return->status);
        // A law written on box A while box B is away.
        $late = (string) Str::uuid();
        DB::table('laws')->insert(['id' => $late, 'jurisdiction_id' => $this->place, 'title' => 'Riverside Bridge Act', 'created_at' => now(), 'updated_at' => now()]);

        // Six days: the link still stands. Eight days: the link has ended.
        $this->travel(6)->days();
        app(HandoverWire::class)->resend();
        $this->assertSame('active', DB::table('peer_links')->where('id', $link)->value('status'));
        $this->travel(2)->days();
        app(HandoverWire::class)->resend();
        $this->assertSame('ended', DB::table('peer_links')->where('id', $link)->value('status'));
        // The place stays readable on box A, and takes no changes.
        $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
        $this->assertSame('Riverside Water Act', DB::table('laws')->where('id', $law)->value('title'));
        $kept = DB::table('authority_handovers')->where('id', $return->id)->first();
        $this->assertSame('sending', $kept->status);
        $this->assertStringContainsString('did not answer for 7 days', (string) $kept->reason);
        $this->assertStringContainsString('stays readable', (string) $kept->reason);
        $this->assertNotNull(app(HandoverWriteGate::class)->refusal('F-LEG-047', ['jurisdiction_id' => $this->place], true));

        // While box B is away a resync says so, and changes nothing.
        [$error, $result] = app(MeshResync::class)->start($owner, $this->ids['b']['server_id']);
        $this->assertNull($error);
        $this->assertSame('unreachable', $result['status']);
        $this->assertFalse($result['authenticated']);

        // Box B comes back an hour later. It lost the copy it kept of box A while it was away.
        $this->travel(1)->hours();
        $this->down['b'] = false;
        $this->on('b', function () {
            DB::table('mesh_copy_rows')->delete();
            DB::table('mesh_copy_sources')->delete();
        });
        [$error, $result] = app(MeshResync::class)->start($owner, $this->ids['b']['server_id']);
        $this->assertNull($error);
        // The two boxes authenticate again, compare their records and bring them in step.
        $this->assertSame([], $this->faults);
        $this->assertTrue($result['authenticated'], $result['sentence']);
        $this->assertGreaterThan(0, $result['rows_behind']);
        $this->assertGreaterThan(0, $result['rows_sent']);
        $this->assertSame([], $this->faults);
        $this->assertSame('in_step', $result['status'], $result['sentence']);
        $this->assertStringContainsString('The two boxes are in step.', $result['sentence']);
        // The page states the result: it reads the newest result per node.
        $this->assertSame($result['sentence'], app(MeshResync::class)->latest()[$this->ids['b']['server_id']]['sentence']);
        $this->assertSame('confirmed', DB::table('authority_handovers')->where('id', $return->id)->value('status'));
        $this->assertSame($this->ids['b']['server_id'], DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));

        $this->on('b', function () use ($law, $late) {
            $this->assertNull(DB::table('jurisdictions')->where('id', $this->place)->value('authoritative_server_id'));
            $this->assertSame('Riverside Water Act', DB::table('laws')->where('id', $law)->value('title'));
            $this->assertSame('Riverside Bridge Act', DB::table('laws')->where('id', $late)->value('title'));
        });
    }

    public function test_a_node_that_cannot_prove_its_key_gets_nothing_in_a_resync(): void
    {
        $this->boxAHoldsThePlace();
        // Box A holds another key for box B than the one box B signs with.
        $pair = sodium_crypto_sign_keypair();
        $resync = app(MeshResync::class);
        $proof = MeshResync::proof('aa', $this->ids['a']['server_id'], $this->ids['b']['server_id']);
        $forged = sodium_bin2base64(sodium_crypto_sign_detached($proof, sodium_crypto_sign_secretkey($pair)), SODIUM_BASE64_VARIANT_ORIGINAL);
        $this->assertFalse(InstanceIdentityService::verify($this->ids['b']['public'], $proof, $forged));

        DB::table('federation_peers')->update(['public_key' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_ORIGINAL)]);
        DB::table('laws')->insert(['id' => (string) Str::uuid(), 'jurisdiction_id' => $this->place, 'title' => 'Riverside Water Act', 'created_at' => now(), 'updated_at' => now()]);
        [$error, $result] = $resync->start($this->person('Owner of Ash', true), $this->ids['b']['server_id']);
        $this->assertNull($error);
        $this->assertSame('refused', $result['status']);
        $this->assertFalse($result['authenticated']);
        $this->assertSame(0, $result['rows_sent']);
        $this->assertSame(0, $this->on('b', fn () => DB::table('mesh_copy_rows')->count()));
    }

    // ── The tables of one box ────────────────────────────────────────────────────────────────

    private function tables(): void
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
            $t->string('locale')->nullable();
            $t->timestampTz('terms_accepted_at')->nullable();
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
        Schema::create('laws', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('title');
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
        Schema::create('election_races', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id')->index();
            $t->uuid('jurisdiction_id')->nullable();
            $t->integer('seats')->default(5);
            $t->string('status')->default('open');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('referendum_questions', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id')->index();
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The two ballot tables, in the shape of the baseline schema: no clock time on a ballot.
        Schema::create('ballot_envelopes', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable();
            $t->uuid('user_id');
            $t->string('kind', 12);
            $t->uuid('referendum_question_id')->nullable();
            $t->timestampTz('committed_at');
            $t->timestampTz('created_at')->nullable();
            $t->unique(['race_id', 'user_id']);
        });
        Schema::create('ballots', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id')->nullable();
            $t->string('kind', 12);
            $t->text('payload_encrypted');
            $t->string('salt', 64);
            $t->string('ballot_hash', 64);
            $t->timestampTz('cast_bucket');
            $t->boolean('counted')->default(false);
            $t->uuid('referendum_question_id')->nullable();
        });
        Schema::dropIfExists('ballot_pool');
        (require base_path('database/migrations/2027_01_30_132000_ballot_pool.php'))->up();
        Schema::create('tabulations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('race_id');
            $t->string('status');
            $t->string('record_hash')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('election_ballot_key_rewraps', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('election_id');
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('from_cluster_id')->nullable();
            $t->uuid('to_cluster_id')->nullable();
            $t->string('prior_wrap_fingerprint')->nullable();
            $t->string('new_wrap_fingerprint')->nullable();
            $t->integer('races_verified')->default(0);
            $t->string('count_record_digest')->nullable();
            $t->timestampTz('verified_at')->nullable();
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
            '2027_01_18_100000_mesh_copy_and_mesh_settings', '2027_01_21_100000_handover_intake_parts', '2027_01_28_110000_mesh_copy_ballot_batches',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }
}
