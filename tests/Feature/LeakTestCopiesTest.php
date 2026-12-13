<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Backup\BackupStore;
use App\Services\Backup\PeopleBackup;
use App\Services\Replication\ReplicationHolder;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Leak tests (W-0609): copies on another box and backups.
 *
 * A private item travels to a holding box sealed. The box that holds the copy, its operator and
 * every other person read counts and sizes, never a word of the item. The Backups page tells
 * times and sizes, never content.
 *
 * One database plays both boxes, as in ReplicationTest: the owner's tables and the holder's tables
 * are different tables, and the channel between the boxes is a fake.
 */
class LeakTestCopiesTest extends LeakTestWorld
{
    private string $root;

    private string $holderServer;

    private LeakTestLoopbackTransport $wire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeUsersTable();
        foreach (['replication_holdings', 'replication_parts', 'replication_copies', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        $this->loadMigrations([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_130000_create_replication_tables',
        ]);
        $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/fc-leak-test-'.getmypid().'-'.Str::random(8);
        config([
            'replication.root' => $this->root.'/copies', 'replication.part_bytes' => 65536, 'replication.batch_rows' => 3, 'replication.hold_bytes' => 50 * 1048576,
            'backup.root' => $this->root.'/backups', 'backup.people_dir' => null,
        ]);
        $this->holderServer = (string) Str::uuid();
        $this->wire = new LeakTestLoopbackTransport(app(ReplicationHolder::class), (string) Str::uuid());
        $this->app->instance(ReplicationTransport::class, $this->wire);
        $this->quietMiddleware();
    }

    protected function tearDown(): void
    {
        app(BackupStore::class)->remove($this->root);
        parent::tearDown();
    }

    /** An approved storage link from this person to the other box. Returns the link id. */
    private function storageLink(User $by): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'person',
            'target_label' => 'Oak', 'requester_user_id' => (string) $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $this->holderServer, 'peer_name' => 'Oak box', 'scopes' => json_encode(['storage']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_a_sealed_copy_tells_its_holder_and_other_people_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $operator = $this->person('olga@example.test', true);
        $cy = $this->person('cy@example.test');
        $items = $this->plant($ann, ['note']);
        $linkId = $this->storageLink($ann);

        // Ann copies her notes to the other box.
        $this->actingAs($ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $linkId])->assertOk();
        $copyId = (string) DB::table('replication_copies')->where('owner_id', $ann->id)->where('link_id', $linkId)->value('id');
        $run = app(ReplicationOwner::class)->send($copyId);
        $this->assertNull($run['error']);
        $this->assertTrue($run['complete']);
        $this->assertGreaterThan(0, $run['sent']);

        // What travelled and what the holder keeps on its disk: sealed bytes.
        $this->assertNotSame([], $this->wire->log);
        foreach ($this->wire->log as $message) {
            $this->assertNoLeak($items, $message, 'a message to the holding box');
            $this->assertNoLeak($items, (string) base64_decode((string) ($message['data'] ?? ''), false), 'the bytes sent to the holding box');
        }
        $parts = DB::table('replication_parts')->where('copy_id', $copyId)->get();
        $this->assertGreaterThan(0, $parts->count());
        foreach ($parts as $part) {
            $file = app(ReplicationHolder::class)->copyFolder($copyId).'/'.$part->id.'.bin';
            $this->assertFileExists($file);
            $this->assertNoLeak($items, (string) file_get_contents($file), 'a stored part on the holding box');
        }
        $this->assertNoLeak($items, DB::table('replication_holdings')->get()->all(), 'the rows the holding box keeps');
        $this->assertNoLeak($items, DB::table('replication_parts')->get()->all(), 'the part rows');
        $this->assertNoLeak($items, DB::table('replication_copies')->get()->all(), 'the copy rows');

        // The owner reads the copy back and gets the note, so the copy does hold it.
        $back = app(ReplicationOwner::class)->retrieve($copyId, $this->root.'/back');
        $this->assertNull($back['error']);
        $this->assertShown($items['note'], (string) file_get_contents($this->root.'/back/personal_notes.jsonl'), 'the copy she reads back');

        // The operator of the holding box lists what the box holds: counts and sizes.
        $listing = $this->actingAs($operator)->getJson('/settings/copies/data')->assertOk();
        $this->assertCount(1, $listing->json('holdings'));
        $this->assertSame([], $listing->json('copies'), 'Another person\'s copy is not in the operator\'s own list.');
        $this->assertNoLeak($items, $listing, 'the copies list of the operator');
        $this->assertNoLeak($items, $this->actingAs($operator)->get('/settings/copies', ['X-Inertia' => 'true']), 'the Copies page of the operator');

        // Another person lists nothing of it, and cannot send, check, move, stop or start a copy of Ann's data.
        $other = $this->actingAs($cy)->getJson('/settings/copies/data')->assertOk();
        $this->assertSame([[], []], [$other->json('copies'), $other->json('holdings')]);
        $this->assertNoLeak($items, $other, 'the copies list of another person');
        foreach ([$cy, $operator] as $person) {
            foreach (['send', 'check'] as $act) {
                $answer = $this->actingAs($person)->postJson("/settings/copies/$copyId/$act");
                $answer->assertStatus(404);
                $this->assertNoLeak($items, $answer, "the $act action by {$person->name}");
            }
            $start = $this->actingAs($person)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $linkId]);
            $start->assertStatus(422);
            $this->assertNoLeak($items, $start, "a copy of Ann's notes asked by {$person->name}");
        }
        $this->assertSame(1, DB::table('replication_copies')->count());
    }

    public function test_the_backups_page_tells_times_and_sizes_and_no_content(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $operator = $this->person('olga@example.test', true);
        $items = $this->plant($ann);

        // The node makes its backup of the rows of real people.
        $dir = $this->root.'/backups/people/20261224-170000';
        $manifest = app(PeopleBackup::class)->dump($dir);
        $this->assertSame(3, $manifest['people']);
        $this->assertGreaterThan(0, $manifest['tables']['personal_notes']['rows']);
        $this->assertNoLeak($items, (string) file_get_contents($dir.'/manifest.json'), 'the list of files of the backup');

        // Another person and the operator open the Backups page.
        foreach ([$bo, $operator] as $person) {
            $data = $this->actingAs($person)->getJson('/node/backups/data')->assertOk();
            $this->assertSame('20261224-170000', collect($data->json('kinds'))->firstWhere('kind', 'people')['last_backup']['name'] ?? null);
            $this->assertNoLeak($items, $data, "the Backups data read by {$person->name}");
            $this->assertNoLeak($items, $this->actingAs($person)->get('/node/backups', ['X-Inertia' => 'true']), "the Backups page read by {$person->name}");
        }
        $this->signOut();
        $this->getJson('/node/backups/data')->assertStatus(401);
    }
}

/**
 * The fake channel between the two boxes. It hands each message to the holder's side as the
 * signed peer channel would: as plain JSON, from the owner's box. The holder looks for a link
 * that came IN from that box, so for the length of one message the link row reads as the holder
 * would hold it.
 */
class LeakTestLoopbackTransport implements ReplicationTransport
{
    /** @var list<array<string, mixed>> every message the owner's side sent */
    public array $log = [];

    public function __construct(private readonly ReplicationHolder $holder, private readonly string $ownerServer) {}

    public function send(string $serverId, array $message): ?array
    {
        $this->log[] = $message;
        $message = json_decode((string) json_encode($message), true);
        $links = DB::table('peer_links')->where('direction', 'outgoing')->get(['id', 'peer_server_id']);
        foreach ($links as $link) {
            DB::table('peer_links')->where('id', $link->id)->update(['direction' => 'incoming', 'peer_server_id' => $this->ownerServer]);
        }
        try {
            return $this->holder->receive($this->ownerServer, 'Owner box', $message)[1];
        } finally {
            foreach ($links as $link) {
                DB::table('peer_links')->where('id', $link->id)->update(['direction' => 'outgoing', 'peer_server_id' => $link->peer_server_id]);
            }
        }
    }
}
