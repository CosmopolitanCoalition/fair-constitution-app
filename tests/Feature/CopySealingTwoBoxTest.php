<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Backup\BackupStore;
use App\Services\Consent\ConsentLedger;
use App\Services\Links\JoinLinks;
use App\Services\Replication\CopySeal;
use App\Services\Replication\CopyTerms;
use App\Services\Replication\PeerChannelTransport;
use App\Services\Replication\ReplicationHolder;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationStores;
use App\Services\Replication\ReplicationTransport;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-1093 - the owner of a copy chooses closed or open, and the box that keeps copies states what
 * it accepts. Both boxes are in one test (MeshBoxes).
 *
 * Ash box is the box of Ann. Birch box keeps copies for her: Bo approved her link with storage,
 * and Max is the operator of Birch box. Every message between the boxes is the real signed
 * request, answered by the real route on the other box.
 */
class CopySealingTwoBoxTest extends TestCase
{
    use MeshBoxes {
        useBox as private useBoxDatabase;
    }

    private const MARK = 'MARK-OF-ANN-7c1e';

    private string $root;

    private User $ann;

    private User $bo;

    private User $max;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->root = sys_get_temp_dir().'/fc-copy-sealing-test-'.getmypid().'-'.Str::random(8);
        config(['replication.part_bytes' => 65536, 'replication.batch_rows' => 3, 'replication.hold_bytes' => 50 * 1048576]);
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->ann = $this->person('a', 'ann@example.test');
        $this->bo = $this->person('b', 'bo@example.test');
        $this->max = $this->person('b', 'max@example.test', true);
        // Ann asks Bo on Birch box for storage, and Bo approves.
        $this->on('a', fn () => $this->actingAs($this->ann)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->boxIds['b']['peer_id'],
            'target' => 'bo@example.test', 'scopes' => ['storage']])->assertOk());
        $this->on('b', function () {
            $request = (string) DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->value('id');
            $this->actingAs($this->bo)->postJson("/node/links/requests/$request/decide", ['approve' => true])->assertOk();
        });
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        app(BackupStore::class)->remove($this->root);
        $this->endBoxes();
        parent::tearDown();
    }

    /** One box in place: its database, its key and its own folder of kept copies. */
    protected function useBox(string $box): void
    {
        $this->useBoxDatabase($box);
        config(['replication.root' => $this->root.'/'.$box]);
    }

    protected function boxServices(): array
    {
        return [JoinLinks::class, ConsentLedger::class, ReplicationOwner::class, ReplicationHolder::class, ReplicationStores::class, ReplicationTransport::class,
            PeerChannelTransport::class, CopySeal::class, CopyTerms::class];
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
            $t->string('timezone')->default('UTC');
            $t->rememberToken();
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_12_140000_owned_credentials',
            '2026_12_13_120000_create_households', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger',
            '2026_12_18_130000_create_replication_tables', '2026_12_26_120000_peer_contact_times', '2027_01_05_130000_create_peer_refusals',
            '2027_01_28_120000_copy_sealing_choice'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
    }

    private function person(string $box, string $email, bool $operator = false): User
    {
        return $this->on($box, function () use ($email, $operator) {
            $id = (string) Str::uuid();
            DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
                'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

            return User::query()->findOrFail($id);
        });
    }

    /** Notes of Ann on Ash box, each with the mark. */
    private function notes(int $from, int $to): void
    {
        for ($n = $from; $n <= $to; $n++) {
            DB::table('personal_notes')->insert(['id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'user_id' => (string) $this->ann->id, 'title' => "Note $n",
                'body' => self::MARK.' '.$n.' '.bin2hex(random_bytes(200)), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Ann presses Send on her Copies page. Returns the run and her lists. */
    private function send(string $copy): array
    {
        return $this->actingAs($this->ann)->postJson("/settings/copies/$copy/send")->assertOk()->json();
    }

    /** The operator of Birch box states what the box keeps. */
    private function birchAccepts(bool $sealed, bool $open): void
    {
        $this->on('b', fn () => $this->actingAs($this->max)->postJson('/settings/copies/accepts', ['sealed' => $sealed, 'open' => $open])->assertOk());
    }

    /** The part files Birch box keeps for one copy: part id => bytes. */
    private function keptOnBirch(string $copy): array
    {
        return $this->on('b', function () use ($copy) {
            $out = [];
            foreach (glob(app(ReplicationHolder::class)->copyFolder($copy).'/*.bin') ?: [] as $file) {
                if (basename($file) !== 'index.bin') {
                    $out[basename($file, '.bin')] = (string) file_get_contents($file);
                }
            }

            return $out;
        });
    }

    private function carriedPuts(): int
    {
        return count(array_filter($this->carried, fn ($m) => str_ends_with($m['path'], '/replication')));
    }

    public function test_the_owner_chooses_closed_or_open_the_keeping_box_states_what_it_accepts_and_a_copy_it_does_not_accept_is_not_sent(): void
    {
        $this->notes(1, 4);
        $link = (string) DB::table('peer_links')->where('direction', 'outgoing')->value('id');
        $linkOnBirch = (string) $this->on('b', fn () => DB::table('peer_links')->where('direction', 'incoming')->value('id'));

        // 1. Ann starts a copy and makes no choice: it is closed. Birch box keeps closed copies by default.
        $this->actingAs($this->ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $this->ann->id, 'store' => 'notes', 'link_id' => $link])->assertOk();
        $copy = (string) DB::table('replication_copies')->value('id');
        $this->assertSame('sealed', DB::table('replication_copies')->value('sealing'));
        $sent = $this->send($copy);
        $this->assertTrue($sent['run']['complete']);
        $this->assertNull($sent['run']['error']);
        $this->assertSame('sealed', $sent['copies'][0]['sealing']);
        $this->assertFalse($sent['copies'][0]['not_accepted']);
        $closed = $this->keptOnBirch($copy);
        $this->assertNotSame([], $closed);
        // The closed copy cannot be opened on Birch box: no key of it is there, and no part shows the text.
        $this->on('b', function () use ($copy, $closed) {
            $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
            $this->assertSame('sealed', $holding->sealing);
            $this->assertNull($holding->key_sealed);
            $this->assertSame(0, DB::table('credential_owner_keys')->count());
            foreach ($closed as $part => $bytes) {
                $this->assertStringNotContainsString(self::MARK, $bytes);
                $this->assertNull(app(ReplicationHolder::class)->opened($copy, $part));
            }
            $page = $this->actingAs($this->max)->getJson('/settings/copies/data')->assertOk()->json();
            $this->assertSame(['sealed' => true, 'open' => false, 'can_set' => true], $page['accepts']);
            $this->assertSame('sealed', $page['holdings'][0]['sealing']);
        });

        // 2. Birch box states that it keeps only copies it could open. Only its operator states this.
        $this->on('b', fn () => $this->actingAs($this->bo)->postJson('/settings/copies/accepts', ['sealed' => false, 'open' => true])->assertStatus(422));
        $this->birchAccepts(false, true);
        $this->notes(5, 8);
        $before = $this->carriedPuts();
        $sent = $this->send($copy);
        // The closed copy is not sent: one question went to Birch box, and no part.
        $this->assertSame(0, $sent['run']['sent']);
        $this->assertFalse($sent['run']['complete']);
        $this->assertSame('That box keeps only copies it could open. This copy is closed, so nothing was sent.', $sent['run']['error']);
        $this->assertSame(1, $this->carriedPuts() - $before);
        $this->assertSame($closed, $this->keptOnBirch($copy));
        // Ann's page says why, on the copy and on the link.
        $this->assertTrue($sent['copies'][0]['not_accepted']);
        $this->assertSame('open', $sent['copies'][0]['holder_accepts']);
        $mine = collect($this->actingAs($this->ann)->getJson('/node/links')->assertOk()->json('links'))->firstWhere('id', $link);
        $this->assertSame([['store' => 'notes', 'sealing' => 'sealed', 'holder_accepts' => 'open', 'accepted' => false]], $mine['copy_terms']['copies']);
        // The page of Birch box says why, in the list of the operator and on the link.
        $this->on('b', function () use ($linkOnBirch) {
            $page = $this->actingAs($this->max)->getJson('/settings/copies/data')->assertOk()->json();
            $this->assertCount(1, $page['refused']);
            $this->assertSame(['Ash box', 'sealed', 'open'], [$page['refused'][0]['node'], $page['refused'][0]['sealing'], $page['refused'][0]['accepts']]);
            $this->assertSame([], $this->actingAs($this->bo)->getJson('/settings/copies/data')->assertOk()->json('refused'), 'the list of refused copies is for the operator');
            $theirs = collect($this->actingAs($this->bo)->getJson('/node/links')->assertOk()->json('links'))->firstWhere('id', $linkOnBirch);
            $this->assertSame(['sealed' => false, 'open' => true], $theirs['copy_terms']['accepts']);
            $this->assertCount(1, $theirs['copy_terms']['refused']);
        });

        // 3. Ann makes the copy open. Birch box accepts it, gets its key, and could open it.
        $this->actingAs($this->ann)->postJson("/settings/copies/$copy/sealing", ['sealing' => 'open'])->assertOk();
        $sent = $this->send($copy);
        $this->assertNull($sent['run']['error']);
        $this->assertTrue($sent['run']['complete']);
        $this->assertFalse($sent['copies'][0]['not_accepted']);
        $open = $this->keptOnBirch($copy);
        $this->on('b', function () use ($copy, $open) {
            $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
            $this->assertSame('open', $holding->sealing);
            $this->assertNotNull($holding->key_sealed);
            $text = '';
            foreach ($open as $part => $bytes) {
                $this->assertStringNotContainsString(self::MARK, $bytes, 'the part is still sealed on the disk');
                $plain = app(ReplicationHolder::class)->opened($copy, $part);
                $this->assertNotNull($plain, 'Birch box could open a part of the open copy');
                $text .= $plain;
            }
            $this->assertStringContainsString(self::MARK.' 8 ', $text);
            $this->assertSame(0, DB::table('replication_refusals')->count());
            $this->assertSame('open', $this->actingAs($this->max)->getJson('/settings/copies/data')->json('holdings.0.sealing'));
        });
        $this->assertSame(2, DB::table('join_link_events')->where('event', 'copy_sealing')->count(), 'each choice of the owner is in the record of the link');

        // 4. Birch box keeps public records only. Neither kind of copy is sent.
        $this->birchAccepts(false, false);
        $this->notes(9, 10);
        $sent = $this->send($copy);
        $this->assertSame(0, $sent['run']['sent']);
        $this->assertSame('That box keeps public records only. This copy is open, so nothing was sent.', $sent['run']['error']);
        $this->assertSame('none', $sent['copies'][0]['holder_accepts']);

        // 5. Ann closes the copy again and Birch box accepts closed copies. The copy gets a new key,
        //    every part is sent again, and the key Birch box had opens none of them.
        $oldKey = (string) $this->on('b', fn () => DB::table('replication_holdings')->where('copy_wire_id', $copy)->value('key_sealed'));
        $this->birchAccepts(true, false);
        $this->actingAs($this->ann)->postJson("/settings/copies/$copy/sealing", ['sealing' => 'sealed'])->assertOk();
        $sent = $this->send($copy);
        $this->assertNull($sent['run']['error']);
        $this->assertTrue($sent['run']['complete']);
        $this->assertGreaterThan(0, $sent['run']['sent']);
        $again = $this->keptOnBirch($copy);
        $this->on('b', function () use ($copy, $again, $oldKey) {
            $holding = DB::table('replication_holdings')->where('copy_wire_id', $copy)->first();
            $this->assertSame('sealed', $holding->sealing);
            $this->assertNull($holding->key_sealed);
            $key = base64_decode(app(\App\Services\Federation\InstanceIdentityService::class)->openSealed($oldKey));
            foreach ($again as $part => $bytes) {
                $this->assertNull(app(ReplicationHolder::class)->opened($copy, $part));
                foreach ([1, 2, 3] as $version) {
                    $this->assertNull(app(CopySeal::class)->open($key, $copy, $part, $version, $bytes), 'the key Birch box had does not open the new part');
                }
            }
        });
    }
}
