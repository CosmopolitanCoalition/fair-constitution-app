<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupStore;
use App\Services\Replication\CopyRestore;
use App\Services\Replication\CopySeal;
use App\Services\Replication\ReplicationHolder;
use App\Services\Replication\ReplicationOwner;
use App\Services\Replication\ReplicationTransport;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0505, lane copies-restore - a copy is read back into the tables. A preview first, then the
 * owner's confirmation. A changed part is refused. Rows that differ follow the owner's choice:
 * keep mine, take the copy, or keep both. A restore without the key is refused. A new box of
 * the same person restores the copy with the key file.
 *
 * Runs on the sqlite fixture connection. One database plays every box: the owner's tables and
 * the holder's tables are different tables. The channel between the boxes is a fake, and the
 * new box is a different server id and a different person row.
 */
class CopyRestoreTest extends TestCase
{
    private const PHRASE = 'river stone lamp';

    private string $root;

    private string $holderServer;

    private string $oldServer;

    private CopyRestoreLoopback $wire;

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
        foreach (['replication_restores', 'replication_holdings', 'replication_parts', 'replication_copies', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_130000_create_replication_tables',
            '2026_12_26_170000_create_copy_restores',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->root = sys_get_temp_dir().'/fc-copy-restore-test-'.getmypid().'-'.Str::random(8);
        config([
            'replication.root' => $this->root, 'replication.part_bytes' => 65536, 'replication.batch_rows' => 3,
            'replication.hold_bytes' => 50 * 1048576, 'replication.key_file_rounds' => 1000,
        ]);
        $this->holderServer = (string) Str::uuid();
        $this->oldServer = (string) Str::uuid();
        $this->wire = new CopyRestoreLoopback(app(ReplicationHolder::class), $this->oldServer);
        $this->app->instance(ReplicationTransport::class, $this->wire);
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        app(BackupStore::class)->remove($this->root);
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** An approved storage link from this person to the holder box. Returns the link id. */
    private function linkTo(User $by): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'person',
            'target_label' => 'Bo', 'requester_user_id' => (string) $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $this->holderServer, 'peer_name' => 'Oak box', 'scopes' => json_encode(['storage']), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Notes of about 40 KB each, with ids in a fixed order. Two notes fill one part. */
    private function notes(User $by, int $from, int $to): void
    {
        for ($n = $from; $n <= $to; $n++) {
            DB::table('personal_notes')->insert([
                'id' => $this->noteId($n), 'user_id' => (string) $by->id, 'title' => "Note $n",
                'body' => 'Words '.$n.' '.bin2hex(random_bytes(20000)), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function noteId(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    /** The notes of a person as plain arrays, by id. */
    private function notesOf(User $by): array
    {
        return DB::table('personal_notes')->where('user_id', (string) $by->id)->orderBy('id')->get()
            ->mapWithKeys(fn ($r) => [(string) $r->id => (array) $r])->all();
    }

    /** A copy of the person's notes, sent whole to the holder. Returns the copy id. */
    private function sentCopy(User $by): string
    {
        $linkId = $this->linkTo($by);
        $this->assertNull(app(ReplicationOwner::class)->choose($by, 'person', (string) $by->id, 'notes', $linkId));
        $copyId = (string) DB::table('replication_copies')->where('owner_id', $by->id)->where('link_id', $linkId)->value('id');
        $run = app(ReplicationOwner::class)->send($copyId);
        $this->assertTrue($run['complete']);

        return $copyId;
    }

    private function partFile(string $copyId, string $partId): string
    {
        return app(ReplicationHolder::class)->copyFolder($copyId).'/'.$partId.'.bin';
    }

    public function test_a_round_trip_through_a_holder_restores_equal_rows(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 6);
        $copyId = $this->sentCopy($ann);
        $before = $this->notesOf($ann);
        $this->assertCount(6, $before);

        // The notes are lost on this box.
        DB::table('personal_notes')->where('user_id', (string) $ann->id)->delete();

        // The preview reads every part back and writes nothing to the tables.
        $this->postJson("/settings/copies/$copyId/restore")->assertUnauthorized();
        $preview = $this->actingAs($ann)->postJson("/settings/copies/$copyId/restore")->assertOk()->json('restore');
        $this->assertSame('previewed', $preview['status']);
        $this->assertSame(6, $preview['counts']['add']);
        $this->assertSame(0, $preview['counts']['differ']);
        $this->assertSame([], $this->notesOf($ann), 'A preview writes nothing.');
        $this->assertSame(3, count(array_filter($this->wire->log, fn ($m) => $m['type'] === 'fetch')));

        // Another person cannot confirm it.
        $bo = $this->person('bo@example.test');
        $this->actingAs($bo)->postJson("/settings/copies/restores/{$preview['id']}/confirm", ['choice' => 'mine'])->assertStatus(422);
        $this->actingAs($bo)->postJson("/settings/copies/$copyId/restore")->assertStatus(422);

        $done = $this->actingAs($ann)->postJson("/settings/copies/restores/{$preview['id']}/confirm", ['choice' => 'mine'])->assertOk()->json('restore');
        $this->assertSame('done', $done['status']);
        $this->assertSame(6, $done['counts']['add']);
        $this->assertSame(0, $done['counts']['failed']);
        $this->assertEquals($before, $this->notesOf($ann), 'The restored rows equal the rows that were copied.');

        // A restore is done once.
        $this->actingAs($ann)->postJson("/settings/copies/restores/{$preview['id']}/confirm", ['choice' => 'mine'])->assertStatus(422);

        // The list names who restored and when.
        $list = $this->actingAs($ann)->getJson('/settings/copies/restores')->assertOk()->json('restores');
        $this->assertSame('restore', $list[0]['kind']);
        $this->assertSame('done', $list[0]['status']);
        $this->assertSame('Ann', $list[0]['who']);
        $this->assertNotNull($list[0]['confirmed_at']);
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/copies/restores')->assertOk()->json('restores'));

        // A second preview of the same data finds every row the same.
        $again = app(CopyRestore::class)->preview($ann, $copyId);
        $this->assertNull($again['error']);
        $this->assertSame(6, $again['restore']['counts']['same']);
        $this->assertSame(0, $again['restore']['counts']['add']);
    }

    public function test_a_changed_part_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 6);
        $copyId = $this->sentCopy($ann);
        DB::table('personal_notes')->where('user_id', (string) $ann->id)->delete();
        $restore = app(CopyRestore::class);

        // The preview is good. Then one byte of one stored part changes on the holder's disk.
        $preview = $restore->preview($ann, $copyId);
        $this->assertNull($preview['error']);
        $victim = DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 1)->first();
        $file = $this->partFile($copyId, (string) $victim->id);
        $original = (string) file_get_contents($file);
        $bytes = $original;
        $at = intdiv(strlen($bytes), 2);
        $bytes[$at] = chr(ord($bytes[$at]) ^ 0x01);
        file_put_contents($file, $bytes);

        // The confirmation checks every part before it writes a row. Nothing is written.
        $out = $restore->confirm($ann, $preview['restore']['id'], 'copy');
        $this->assertStringContainsString('changed', (string) $out['error']);
        $this->assertSame('refused', $out['restore']['status']);
        $this->assertSame([], $this->notesOf($ann));

        // A new preview is refused the same way, and the refusal is recorded.
        $again = $restore->preview($ann, $copyId);
        $this->assertStringContainsString('changed', (string) $again['error']);
        $this->assertSame(2, DB::table('replication_restores')->where('copy_id', $copyId)->where('status', 'refused')->count());
        $this->assertSame([], $this->notesOf($ann));

        // With that part put right, a part that is gone from the holder is refused too.
        file_put_contents($file, $original);
        $this->assertNull($restore->preview($ann, $copyId)['error']);
        unlink($this->partFile($copyId, (string) DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 2)->value('id')));
        $this->assertStringContainsString('every part', (string) $restore->preview($ann, $copyId)['error']);
    }

    public function test_the_three_conflict_choices(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 4);
        $copyId = $this->sentCopy($ann);
        $copied = $this->notesOf($ann);
        $restore = app(CopyRestore::class);

        // Two notes change here and one is lost.
        DB::table('personal_notes')->where('id', $this->noteId(1))->update(['title' => 'Mine 1']);
        DB::table('personal_notes')->where('id', $this->noteId(2))->update(['title' => 'Mine 2']);
        DB::table('personal_notes')->where('id', $this->noteId(4))->delete();

        $preview = $restore->preview($ann, $copyId)['restore'];
        $this->assertSame(['add' => 1, 'same' => 1, 'differ' => 2], array_intersect_key($preview['counts'], ['add' => 1, 'same' => 1, 'differ' => 1]));
        $this->assertSame(['title'], $preview['rows'][0]['columns']);
        $this->assertSame('Mine 1', $preview['rows'][0]['label']);

        // Keep mine for all, and take the copy for note 2. The lost note comes back.
        $done = $restore->confirm($ann, $preview['id'], 'mine', ['personal_notes:'.$this->noteId(2) => 'copy']);
        $this->assertNull($done['error']);
        $this->assertSame(['add' => 1, 'kept' => 1, 'replaced' => 1], array_intersect_key($done['restore']['counts'], ['add' => 1, 'kept' => 1, 'replaced' => 1]));
        $now = $this->notesOf($ann);
        $this->assertSame('Mine 1', $now[$this->noteId(1)]['title'], 'Keep mine leaves the row here as it is.');
        $this->assertSame('Note 2', $now[$this->noteId(2)]['title'], 'Take the copy writes the row of the copy.');
        $this->assertEquals($copied[$this->noteId(2)], $now[$this->noteId(2)]);
        $this->assertEquals($copied[$this->noteId(4)], $now[$this->noteId(4)]);

        // Keep both: the row here stays, and the row of the copy is added as a new row.
        DB::table('personal_notes')->where('id', $this->noteId(3))->update(['title' => 'Mine 3']);
        $preview = $restore->preview($ann, $copyId)['restore'];
        $this->assertSame(2, $preview['counts']['differ']);
        $done = $restore->confirm($ann, $preview['id'], 'both');
        $this->assertSame(2, $done['restore']['counts']['both']);
        $now = $this->notesOf($ann);
        $this->assertCount(6, $now);
        $this->assertSame('Mine 1', $now[$this->noteId(1)]['title']);
        $this->assertSame('Mine 3', $now[$this->noteId(3)]['title']);
        $titles = array_column($now, 'title');
        sort($titles);
        $this->assertSame(['Mine 1', 'Mine 3', 'Note 1', 'Note 2', 'Note 3', 'Note 4'], $titles);
        foreach ($now as $row) {
            $this->assertSame((string) $ann->id, (string) $row['user_id']);
        }

        // A choice the service does not know is refused.
        $preview = $restore->preview($ann, $copyId)['restore'];
        $this->assertNotNull($restore->confirm($ann, $preview['id'], 'merge')['error']);
    }

    public function test_a_restore_without_the_key_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 4);
        $copyId = $this->sentCopy($ann);
        DB::table('personal_notes')->where('user_id', (string) $ann->id)->delete();

        // The key of the copy is gone from this box.
        app(CopySeal::class)->forgetKey($copyId);
        $this->wire->log = [];
        $out = $this->actingAs($ann)->postJson("/settings/copies/$copyId/restore")->assertStatus(422)->json();
        $this->assertStringContainsString('key', (string) $out['error']);
        $this->assertSame([], $this->wire->log, 'Without the key nothing is asked of the holder.');
        $this->assertSame('refused', DB::table('replication_restores')->where('copy_id', $copyId)->value('status'));
        $this->assertSame([], $this->notesOf($ann));

        // A file that is not a key file brings no key.
        $restore = app(CopyRestore::class);
        $this->assertSame('This is not a key file.', $restore->importKey($ann, '{"hello":1}', self::PHRASE, $this->linkTo($ann)));
    }

    public function test_a_new_box_of_the_same_person_restores_with_the_key_file(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 6);
        $copyId = $this->sentCopy($ann);
        $before = array_values($this->notesOf($ann));
        $key = (string) app(CopySeal::class)->key($copyId);

        // A short phrase is refused.
        $this->actingAs($ann)->postJson("/settings/copies/$copyId/key", ['phrase' => 'short'])->assertStatus(422);

        // The key file is made once. The holder now has the sealed list of parts.
        $res = $this->actingAs($ann)->postJson("/settings/copies/$copyId/key", ['phrase' => self::PHRASE])->assertOk();
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $file = $res->json('file');
        $this->assertSame('cga-copy-key', $file['format']);
        $raw = (string) json_encode($file);
        $this->assertStringNotContainsString(base64_encode($key), $raw, 'The key in the file is sealed with the phrase.');
        $this->assertStringNotContainsString(self::PHRASE, $raw);
        $this->assertFileExists(app(ReplicationHolder::class)->copyFolder($copyId).'/index.bin');
        $this->assertNotNull(DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('claim_check'));
        // This box keeps neither the file nor the phrase in plain form.
        foreach (['replication_restores', 'replication_copies', 'credential_owner_keys'] as $table) {
            $dump = (string) json_encode(DB::table($table)->get());
            $this->assertStringNotContainsString(base64_encode($key), $dump);
            $this->assertStringNotContainsString(self::PHRASE, $dump);
        }
        $this->assertSame('key_export', DB::table('replication_restores')->where('copy_id', $copyId)->value('kind'));

        // The old box is lost: its copy record, its key and its notes are gone. The holder keeps the copy.
        DB::table('replication_parts')->where('copy_id', $copyId)->delete();
        DB::table('replication_copies')->where('id', $copyId)->delete();
        app(CopySeal::class)->forgetKey($copyId);
        DB::table('personal_notes')->where('user_id', (string) $ann->id)->delete();

        // The same person on a new box: a new server, a new person row, and a new storage link to the holder.
        $newServer = (string) Str::uuid();
        $this->wire->ownerServer = $newServer;
        $ann2 = $this->person('ann.new@example.test');
        $linkId = $this->linkTo($ann2);
        $text = (string) json_encode($file);

        $this->actingAs($ann2)->postJson('/settings/copies/import', ['key_file' => $text, 'phrase' => 'wrong phrase here', 'link_id' => $linkId])
            ->assertStatus(422)->assertJsonPath('message', 'The phrase does not open this key file.');
        $this->assertSame(0, DB::table('replication_copies')->count());

        // Before the takeover, the new box cannot read the copy.
        $holder = app(ReplicationHolder::class);
        $this->assertSame('missing', $holder->receive($newServer, 'New box', ['type' => 'index_fetch', 'copy' => $copyId])[1]['state']);

        $this->actingAs($ann2)->postJson('/settings/copies/import', ['key_file' => $text, 'phrase' => self::PHRASE, 'link_id' => $linkId])->assertOk();
        $copy = DB::table('replication_copies')->where('id', $copyId)->first();
        $this->assertSame((string) $ann2->id, (string) $copy->owner_id);
        $this->assertSame('imported', $copy->origin);
        $this->assertSame($key, app(CopySeal::class)->key($copyId));
        // The holder now answers the new box only.
        $this->assertSame($newServer, (string) DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('owner_server_id'));
        $this->assertSame('missing', $holder->receive($this->oldServer, 'Old box', ['type' => 'index_fetch', 'copy' => $copyId])[1]['state']);
        // The same file a second time finds the copy here already.
        $this->actingAs($ann2)->postJson('/settings/copies/import', ['key_file' => $text, 'phrase' => self::PHRASE, 'link_id' => $linkId])->assertStatus(422);

        // Before the copy is read back, the new box sends nothing: its own rows must not replace the parts the holder keeps.
        $this->notes($ann2, 7, 8);
        $this->wire->log = [];
        $early = app(ReplicationOwner::class)->send($copyId);
        $this->assertFalse($early['complete']);
        $this->assertStringContainsString('Read this copy back first', (string) $early['error']);
        $this->assertSame([], $this->wire->log);
        DB::table('personal_notes')->where('user_id', (string) $ann2->id)->delete();

        // The restore on the new box checks every part against the sealed list and writes the notes to the new person.
        $preview = $this->actingAs($ann2)->postJson("/settings/copies/$copyId/restore")->assertOk()->json('restore');
        $this->assertSame(6, $preview['counts']['add']);
        $this->actingAs($ann2)->postJson("/settings/copies/restores/{$preview['id']}/confirm", ['choice' => 'mine'])->assertOk();
        $after = array_values($this->notesOf($ann2));
        $this->assertCount(6, $after);
        foreach ($before as $i => $row) {
            $row['user_id'] = (string) $ann2->id;
            $this->assertEquals($row, $after[$i]);
        }
        $kinds = array_column($this->actingAs($ann2)->getJson('/settings/copies/restores')->json('restores'), 'kind');
        $this->assertContains('key_import', $kinds);
        $this->assertContains('restore', $kinds);

        // A changed list of parts on the holder is refused on the new box.
        $index = app(ReplicationHolder::class)->copyFolder($copyId).'/index.bin';
        $bytes = (string) file_get_contents($index);
        $bytes[40] = chr(ord($bytes[40]) ^ 0x01);
        file_put_contents($index, $bytes);
        DB::table('personal_notes')->where('user_id', (string) $ann2->id)->delete();
        $this->assertStringContainsString('changed', (string) app(CopyRestore::class)->preview($ann2, $copyId)['error']);
        $this->assertSame([], $this->notesOf($ann2));
    }
}

/**
 * The fake channel between the boxes. It hands each message to the holder's side as the signed
 * peer channel would: as plain JSON, from the box named by $ownerServer. The holder looks for a
 * link that came IN from that box, so for the length of one message the link rows read as the
 * holder would hold them.
 */
class CopyRestoreLoopback implements ReplicationTransport
{
    /** @var list<array<string, mixed>> every message sent */
    public array $log = [];

    public function __construct(private readonly ReplicationHolder $holder, public string $ownerServer) {}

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
