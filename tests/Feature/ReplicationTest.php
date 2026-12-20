<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Backup\BackupStore;
use App\Services\Household\Households;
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
 * W-0505 - copies of a person's data on a linked box. The owner chooses the store and the box.
 * The holder stores sealed parts it cannot read and proves that it holds them. A bad part is
 * found and sent again alone. A revoke replaces the key. A box with no approved storage link is
 * refused. A stopped run continues with what is missing.
 *
 * Runs on the sqlite fixture connection. One database plays both boxes: the owner's tables and
 * the holder's tables are different tables. The channel between the boxes is a fake.
 */
class ReplicationTest extends TestCase
{
    private const MARK = 'PLAIN-WORDS-OF-THE-OWNER';

    private string $root;

    private string $holderServer;

    private LoopbackReplicationTransport $wire;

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
        foreach (['replication_holdings', 'replication_parts', 'replication_copies', 'join_link_events', 'peer_links', 'join_requests'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_130000_create_replication_tables',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->root = sys_get_temp_dir().'/fc-replication-test-'.getmypid().'-'.Str::random(8);
        config(['replication.root' => $this->root, 'replication.part_bytes' => 65536, 'replication.batch_rows' => 3, 'replication.hold_bytes' => 50 * 1048576]);
        $this->holderServer = (string) Str::uuid();
        $this->wire = new LoopbackReplicationTransport(app(ReplicationHolder::class), (string) Str::uuid());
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

    /** An approved link from this person to a target on the other box. Returns the link id. */
    private function linkTo(User $by, array $scopes = ['storage'], string $status = 'active', ?string $server = null, string $name = 'Oak box'): string
    {
        $id = (string) Str::uuid();
        DB::table('peer_links')->insert([
            'id' => $id, 'wire_id' => (string) Str::uuid(), 'join_request_id' => (string) Str::uuid(), 'direction' => 'outgoing', 'kind' => 'person',
            'target_label' => 'Bo', 'requester_user_id' => (string) $by->id, 'requester_name' => $by->name,
            'peer_server_id' => $server ?? $this->holderServer, 'peer_name' => $name, 'scopes' => json_encode($scopes), 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Notes of about 40 KB each, with ids in a fixed order. Two notes fill one part. */
    private function notes(User $by, int $from, int $to): void
    {
        for ($n = $from; $n <= $to; $n++) {
            DB::table('personal_notes')->insert([
                'id' => sprintf('00000000-0000-4000-8000-%012d', $n), 'user_id' => (string) $by->id, 'title' => "Note $n",
                'body' => self::MARK.' '.$n.' '.bin2hex(random_bytes(20000)), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** Ann with ten notes, a storage link, and a copy of her notes chosen on the page. Returns the copy id. */
    private function copyOfNotes(User $ann, ?string $linkId = null): string
    {
        $linkId ??= $this->linkTo($ann);
        $this->actingAs($ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $linkId])->assertOk();

        return (string) DB::table('replication_copies')->where('owner_id', $ann->id)->where('link_id', $linkId)->value('id');
    }

    private function puts(): array
    {
        return array_values(array_filter($this->wire->log, fn ($m) => $m['type'] === 'put'));
    }

    private function partFile(string $copyId, string $partId): string
    {
        return app(ReplicationHolder::class)->copyFolder($copyId).'/'.$partId.'.bin';
    }

    public function test_the_holder_stores_sealed_parts_and_cannot_read_them(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 10);
        $this->getJson('/settings/copies/data')->assertUnauthorized();
        $linkId = $this->linkTo($ann);
        // Ann heads her own household, so its data is hers to copy too.
        $home = app(Households::class)->home((string) $ann->id);
        $view = $this->actingAs($ann)->getJson('/settings/copies/data')->assertOk()->json();
        $this->assertTrue($view['ready']);
        $this->assertContains('notes', $view['owners'][0]['stores']);
        $this->assertSame((string) $home->id, $view['owners'][1]['id']);
        $this->assertSame($linkId, $view['boxes'][0]['link_id']);
        $this->assertSame([], $view['copies'], 'Nothing is copied before the owner chooses it.');

        $copyId = $this->copyOfNotes($ann, $linkId);
        $this->assertSame([], $this->wire->log, 'Choosing a copy sends nothing yet.');
        $run = app(ReplicationOwner::class)->send($copyId);
        $this->assertNull($run['error']);
        $this->assertTrue($run['complete']);
        $this->assertSame(5, $run['sent']);

        // What travelled: sealed bytes and their hash. No key, no plain words.
        $seal = app(CopySeal::class);
        $key = $seal->key($copyId);
        $this->assertSame(32, strlen((string) $key));
        foreach ($this->wire->log as $message) {
            $this->assertSame([], array_diff(array_keys($message), ['type', 'copy', 'link', 'part', 'sha256', 'data']));
            $raw = (string) json_encode($message);
            $this->assertStringNotContainsString(self::MARK, $raw);
            $this->assertStringNotContainsString(base64_encode((string) $key), $raw);
            $this->assertStringNotContainsString(self::MARK, (string) base64_decode($message['data']));
        }

        // What the holder keeps: five files it cannot open, and a row of counts.
        $parts = DB::table('replication_parts')->where('copy_id', $copyId)->get();
        $this->assertCount(5, $parts);
        foreach ($parts as $part) {
            $stored = (string) file_get_contents($this->partFile($copyId, (string) $part->id));
            $this->assertSame($part->cipher_sha, hash('sha256', $stored));
            $this->assertStringNotContainsString(self::MARK, $stored);
            $this->assertNull($seal->open(random_bytes(32), $copyId, (string) $part->id, 1, $stored), 'A box without the key opens nothing.');
            $this->assertNull($seal->open((string) $key, $copyId, (string) Str::uuid(), 1, $stored), 'A part cannot be passed off as another part.');
            $this->assertStringContainsString(self::MARK, (string) $seal->open((string) $key, $copyId, (string) $part->id, 1, $stored));
        }
        $holding = DB::table('replication_holdings')->where('copy_wire_id', $copyId)->first();
        $this->assertSame(5, (int) $holding->parts);
        $this->assertSame((int) $parts->sum('bytes'), (int) $holding->bytes);
        $this->assertSame([], array_values(array_filter(array_keys((array) $holding), fn ($c) => str_contains($c, 'key'))), 'The holder has no key column.');

        $view = $this->actingAs($ann)->getJson('/settings/copies/data')->assertOk()->json();
        $this->assertSame('good', $view['copies'][0]['health']);
        $this->assertSame(5, $view['copies'][0]['parts_held']);

        // The owner reads the whole copy back and gets the same notes.
        $dir = $this->root.'/back';
        $back = app(ReplicationOwner::class)->retrieve($copyId, $dir);
        $this->assertNull($back['error']);
        $this->assertSame(5, $back['parts']);
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($dir.'/personal_notes.jsonl'))));
        $this->assertCount(10, $lines);
        $this->assertSame('Note 1', json_decode($lines[0], true)['title']);
    }

    public function test_a_tampered_part_fails_its_proof_and_is_repaired_alone(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 10);
        $copyId = $this->copyOfNotes($ann);
        $owner = app(ReplicationOwner::class);
        $owner->send($copyId);
        $this->assertSame(['asked' => 5, 'good' => 5, 'bad' => 0], array_intersect_key($owner->prove($copyId, 100), ['asked' => 1, 'good' => 1, 'bad' => 1]));

        // One byte of one stored part changes on the holder's disk.
        $victim = DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 2)->first();
        $file = $this->partFile($copyId, (string) $victim->id);
        $bytes = (string) file_get_contents($file);
        $at = intdiv(strlen($bytes), 2);
        $bytes[$at] = chr(ord($bytes[$at]) ^ 0x01);
        file_put_contents($file, $bytes);

        $round = $owner->prove($copyId, 100);
        $this->assertSame(1, $round['bad']);
        $this->assertSame(4, $round['good']);
        $this->assertSame('bad', DB::table('replication_parts')->where('id', $victim->id)->value('state'));
        $this->assertSame(4, (int) DB::table('replication_parts')->where('copy_id', $copyId)->where('state', 'held')->count());
        $view = $this->actingAs($ann)->getJson('/settings/copies/data')->assertOk()->json();
        $this->assertSame('bad', $view['copies'][0]['health']);
        $this->assertSame(1, $view['copies'][0]['parts_bad']);

        // The repair sends that one part and no other.
        $this->wire->log = [];
        $fixed = $this->actingAs($ann)->postJson("/settings/copies/$copyId/send")->assertOk()->json();
        $this->assertSame(1, $fixed['run']['sent']);
        $this->assertSame(4, $fixed['run']['kept']);
        $this->assertCount(1, $this->puts());
        $this->assertSame((string) $victim->id, $this->puts()[0]['part']);
        $this->assertSame('good', $fixed['copies'][0]['health']);
        $again = $owner->prove($copyId, 100);
        $this->assertSame(5, $again['good']);
        $this->assertSame(0, $again['bad']);

        // A part that is gone from the holder is found the same way.
        $gone = DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 4)->first();
        unlink($this->partFile($copyId, (string) $gone->id));
        $checked = $this->actingAs($ann)->postJson("/settings/copies/$copyId/check")->assertOk()->json();
        $this->assertSame(1, $checked['run']['bad']);
        $this->wire->log = [];
        $this->assertSame(1, $owner->repair($copyId)['sent']);
        $this->assertSame((string) $gone->id, $this->puts()[0]['part']);

        // A holder that does not answer is counted. Its parts are not marked bad.
        $this->wire->down = true;
        $silent = $owner->prove($copyId, 100);
        $this->assertNotNull($silent['error']);
        $this->assertSame(0, $silent['bad']);
        $this->assertSame(1, (int) DB::table('replication_copies')->where('id', $copyId)->value('no_answer'));
        $this->assertSame(0, (int) DB::table('replication_parts')->where('copy_id', $copyId)->where('state', 'bad')->count());
    }

    public function test_a_failing_box_is_flagged_and_the_copy_is_repaired_on_another_box(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 10);
        $oak = $this->linkTo($ann);
        $copyId = $this->copyOfNotes($ann, $oak);
        $owner = app(ReplicationOwner::class);
        $seal = app(CopySeal::class);
        $owner->send($copyId);
        $oldKey = (string) $seal->key($copyId);
        // With only one box, a failing box is flagged and the copy stays where it is.
        $this->wire->downServers = [$this->holderServer];
        foreach ([1, 2, 3] as $round) {
            $this->assertNotNull($owner->prove($copyId, 100)['error']);
        }
        $this->assertTrue($owner->failing($owner->copy($copyId)));
        $this->actingAs($ann)->getJson('/settings/copies/data')->assertOk()->assertJsonPath('copies.0.health', 'failing');
        $this->assertSame(['stopped' => 0, 'told' => 0, 'failing' => 1, 'moved' => 0], $owner->upkeep());
        $this->assertStringContainsString('No other box', (string) $owner->copy($copyId)->last_error);
        $this->assertSame('active', $owner->copy($copyId)->status);

        // Ann asked a second box to hold copies. The next upkeep repairs the copy there.
        $pine = (string) Str::uuid();
        $pineLink = $this->linkTo($ann, ['storage'], 'active', $pine, 'Pine box');
        $this->assertSame(['stopped' => 0, 'told' => 0, 'failing' => 1, 'moved' => 1], $owner->upkeep());
        $moved = DB::table('replication_copies')->where('link_id', $pineLink)->first();
        $this->assertSame(['active', $pine, 'notes'], [$moved->status, (string) $moved->holder_server_id, $moved->store]);
        // The failing box's copy is stopped: its key is replaced, and the delete waits for the box to answer.
        $old = $owner->copy($copyId);
        $this->assertSame(['revoked', 'revoke', 2], [$old->status, $old->owed, (int) $old->key_version]);
        $this->assertNotSame($oldKey, (string) $seal->key($copyId));
        $this->assertStringContainsString('Pine box', (string) $old->last_error);
        // The repaired copy is sent whole to the new box, sealed with its own key, and proves good there.
        $sent = $owner->send((string) $moved->id);
        $this->assertSame(5, $sent['sent']);
        $this->assertTrue($sent['complete']);
        $this->assertSame(['asked' => 5, 'good' => 5, 'bad' => 0], array_intersect_key($owner->prove((string) $moved->id, 100), ['asked' => 1, 'good' => 1, 'bad' => 1]));
        $part = DB::table('replication_parts')->where('copy_id', $moved->id)->where('seq', 0)->first();
        $this->assertNull($seal->open($oldKey, (string) $moved->id, (string) $part->id, 1, (string) file_get_contents($this->partFile((string) $moved->id, (string) $part->id))));
        $view = $this->actingAs($ann)->getJson('/settings/copies/data')->assertOk()->json('copies');
        $this->assertEqualsCanonicalizing(['good', 'stopping'], array_column($view, 'health'));

        // The failing box answers again. The upkeep tells it, and it deletes its copy.
        $this->wire->downServers = [];
        $this->assertSame(1, $owner->upkeep()['told']);
        $this->assertSame('deleted', DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('status'));
    }

    public function test_a_part_that_fails_its_proof_again_after_a_repair_flags_the_box(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 4);
        $copyId = $this->copyOfNotes($ann);
        $owner = app(ReplicationOwner::class);
        $owner->send($copyId);
        $victim = DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 1)->first();
        $spoil = function () use ($copyId, $victim) {
            $file = $this->partFile($copyId, (string) $victim->id);
            $bytes = (string) file_get_contents($file);
            $bytes[10] = chr(ord($bytes[10]) ^ 0x01);
            file_put_contents($file, $bytes);
        };
        $spoil();
        $this->assertSame(1, $owner->prove($copyId, 100)['bad']);
        $this->assertFalse($owner->failing($owner->copy($copyId)), 'one bad part is repaired in place');
        $this->assertSame(1, $owner->repair($copyId)['sent']);
        $spoil();
        $this->assertSame(1, $owner->prove($copyId, 100)['bad']);
        $this->assertTrue($owner->failing($owner->copy($copyId)));
        $this->actingAs($ann)->getJson('/settings/copies/data')->assertOk()->assertJsonPath('copies.0.health', 'failing');
    }

    public function test_a_part_with_no_questions_left_is_read_back_and_checked(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 4);
        $copyId = $this->copyOfNotes($ann);
        $owner = app(ReplicationOwner::class);
        $owner->send($copyId);
        DB::table('replication_parts')->where('copy_id', $copyId)->update(['proofs' => '[]']);

        $this->wire->log = [];
        $round = $owner->prove($copyId, 100);
        $this->assertSame(2, $round['good']);
        $this->assertSame(['fetch', 'fetch'], array_column($this->wire->log, 'type'));
        $this->assertCount((int) config('replication.proofs_per_part'), json_decode((string) DB::table('replication_parts')->where('copy_id', $copyId)->value('proofs'), true));
    }

    public function test_revoke_replaces_the_key_and_the_holder_deletes(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 10);
        $linkId = $this->linkTo($ann);
        $copyId = $this->copyOfNotes($ann, $linkId);
        $owner = app(ReplicationOwner::class);
        $seal = app(CopySeal::class);
        $owner->send($copyId);
        $oldKey = (string) $seal->key($copyId);
        $part = DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 0)->first();
        $file = $this->partFile($copyId, (string) $part->id);
        $stored = (string) file_get_contents($file);
        $this->assertNotNull($seal->open($oldKey, $copyId, (string) $part->id, 1, $stored));

        // The holder cannot be reached, so it does not delete. The owner's side stops all the same.
        $this->wire->down = true;
        $this->actingAs($ann)->postJson("/settings/copies/$copyId/stop")->assertOk()->assertJsonPath('copies.0.health', 'stopping');
        $copy = DB::table('replication_copies')->where('id', $copyId)->first();
        $this->assertSame('revoked', $copy->status);
        $this->assertSame('revoke', $copy->owed);
        $this->assertSame(2, (int) $copy->key_version);
        $newKey = (string) $seal->key($copyId);
        $this->assertSame(32, strlen($newKey));
        $this->assertNotSame($oldKey, $newKey);
        // The copy that was not deleted is useless: no key on this box opens it.
        $this->assertFileExists($file);
        $this->assertNull($seal->open($newKey, $copyId, (string) $part->id, 1, $stored));
        $this->assertNull($seal->open($newKey, $copyId, (string) $part->id, 2, $stored));
        $this->assertSame(0, DB::table('replication_parts')->where('copy_id', $copyId)->count());

        // Sending has stopped. The copy does not start again before the holder confirms the delete.
        $this->wire->down = false;
        $this->wire->log = [];
        $this->assertNotNull($owner->send($copyId)['error']);
        $this->assertSame([], $this->puts());
        $this->actingAs($ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $linkId])->assertStatus(422);

        // The scheduled upkeep asks again. Now the holder deletes.
        $this->assertSame(1, $owner->upkeep()['told']);
        $this->assertFileDoesNotExist($file);
        $this->assertSame('deleted', DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('status'));
        $this->assertNull(DB::table('replication_copies')->where('id', $copyId)->value('owed'));

        // The owner starts the copy again. New parts are sealed with the new key.
        $this->actingAs($ann)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $linkId])->assertOk();
        $this->assertSame(5, $owner->send($copyId)['sent']);
        $fresh = DB::table('replication_parts')->where('copy_id', $copyId)->where('seq', 0)->first();
        $this->assertSame(2, (int) $fresh->key_version);
        $sealed = (string) file_get_contents($this->partFile($copyId, (string) $fresh->id));
        $this->assertNull($seal->open($oldKey, $copyId, (string) $fresh->id, 2, $sealed));
        $this->assertNotNull($seal->open($newKey, $copyId, (string) $fresh->id, 2, $sealed));
    }

    public function test_a_box_with_no_approved_storage_link_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->notes($ann, 1, 4);
        $ask = fn (User $by, string $linkId) => $this->actingAs($by)->postJson('/settings/copies', ['owner_type' => 'person', 'owner_id' => (string) $ann->id, 'store' => 'notes', 'link_id' => $linkId]);

        // No link, a link that does not allow storage, an ended link, and another person's link.
        $ask($ann, (string) Str::uuid())->assertStatus(422);
        $ask($ann, $this->linkTo($ann, ['calendar', 'messages']))->assertStatus(422);
        $ask($ann, $this->linkTo($ann, ['storage'], 'ended'))->assertStatus(422);
        $ask($ann, $this->linkTo($bo))->assertStatus(422);
        // Bo does not choose copies of Ann's data, even with his own storage link.
        $ask($bo, $this->linkTo($bo))->assertStatus(422);
        $this->assertSame(0, DB::table('replication_copies')->count());
        $this->assertSame([], $this->wire->log);

        // The holder refuses a part that names no link it approved.
        $sealed = random_bytes(600);
        $put = ['type' => 'put', 'copy' => (string) Str::uuid(), 'link' => (string) Str::uuid(), 'part' => (string) Str::uuid(), 'sha256' => hash('sha256', $sealed), 'data' => base64_encode($sealed)];
        $this->assertSame('refused', $this->wire->deliver($put)['state']);
        $this->assertSame(0, DB::table('replication_holdings')->count());

        // With an approved link the copy is held. Only the owner acts on it.
        $linkId = $this->linkTo($ann);
        $copyId = $this->copyOfNotes($ann, $linkId);
        $owner = app(ReplicationOwner::class);
        $this->assertSame(2, $owner->send($copyId)['sent']);
        $this->actingAs($bo)->postJson("/settings/copies/$copyId/send")->assertNotFound();
        $this->actingAs($bo)->postJson("/settings/copies/$copyId/check")->assertNotFound();
        $this->actingAs($bo)->postJson("/settings/copies/$copyId/stop")->assertStatus(422);
        $this->assertSame([], $this->actingAs($bo)->getJson('/settings/copies/data')->assertOk()->json('copies'));
        // Another box cannot read, prove or delete a copy it does not own.
        $partId = (string) DB::table('replication_parts')->where('copy_id', $copyId)->value('id');
        $stranger = (string) Str::uuid();
        $holder = app(ReplicationHolder::class);
        $this->assertSame('missing', $holder->receive($stranger, 'Stranger', ['type' => 'fetch', 'copy' => $copyId, 'part' => $partId])[1]['state']);
        $this->assertSame('refused', $holder->receive($stranger, 'Stranger', ['type' => 'revoke', 'copy' => $copyId])[1]['state']);
        $this->assertFileExists($this->partFile($copyId, $partId));

        // The link ends. The owner sends nothing more, the holder takes nothing more, and both sides clean up.
        DB::table('peer_links')->where('id', $linkId)->update(['status' => 'ended']);
        $this->wire->log = [];
        $this->assertNotNull($owner->send($copyId)['error']);
        $this->assertSame([], $this->wire->log);
        $put['link'] = (string) DB::table('peer_links')->where('id', $linkId)->value('wire_id');
        $this->assertSame('refused', $this->wire->deliver($put)['state']);
        $this->assertSame(1, $holder->sweep());
        $this->assertFileDoesNotExist($this->partFile($copyId, $partId));
        $this->assertSame(1, $owner->upkeep()['stopped']);
        $this->assertSame('revoked', DB::table('replication_copies')->where('id', $copyId)->value('status'));
    }

    public function test_the_holder_refuses_a_part_when_the_allowance_is_used_up(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 10);
        $copyId = $this->copyOfNotes($ann);
        // Room for about two sealed parts of 40 KB each.
        config(['replication.hold_bytes' => 100000]);
        $run = app(ReplicationOwner::class)->send($copyId);
        $this->assertFalse($run['complete']);
        $this->assertStringContainsString('no room', (string) $run['error']);
        $this->assertGreaterThan(0, $run['sent']);
        $this->assertLessThan(5, $run['sent']);
        $this->assertLessThanOrEqual(100000, (int) DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('bytes'));
    }

    public function test_a_stopped_run_continues_with_what_is_missing(): void
    {
        $ann = $this->person('ann@example.test');
        $this->notes($ann, 1, 10);
        $copyId = $this->copyOfNotes($ann);
        $owner = app(ReplicationOwner::class);

        // The first run stops after two parts.
        $first = $owner->send($copyId, 2);
        $this->assertSame(2, $first['sent']);
        $this->assertFalse($first['complete']);
        $this->assertCount(2, $this->puts());
        $this->assertSame('sending', $this->actingAs($ann)->getJson('/settings/copies/data')->json('copies.0.health'));

        // The next run sends the three that are missing and none of the two that are held.
        $heldBefore = DB::table('replication_parts')->where('copy_id', $copyId)->where('state', 'held')->pluck('id')->all();
        $this->wire->log = [];
        $second = $owner->send($copyId);
        $this->assertSame(3, $second['sent']);
        $this->assertSame(2, $second['kept']);
        $this->assertTrue($second['complete']);
        $this->assertSame([], array_intersect(array_column($this->puts(), 'part'), $heldBefore));

        // Nothing changed, so nothing is sent.
        $this->wire->log = [];
        $third = $owner->send($copyId);
        $this->assertSame(0, $third['sent']);
        $this->assertSame(5, $third['kept']);
        $this->assertSame([], $this->wire->log);

        // New notes arrive while the holder cannot be reached. The run reports it and loses nothing.
        $this->notes($ann, 11, 12);
        $this->wire->down = true;
        $failed = $owner->send($copyId);
        $this->assertSame(0, $failed['sent']);
        $this->assertNotNull($failed['error']);
        $this->assertSame(5, (int) DB::table('replication_copies')->where('id', $copyId)->value('parts_held'));
        $this->wire->down = false;
        $this->wire->log = [];
        $resumed = $owner->send($copyId);
        $this->assertSame(1, $resumed['sent']);
        $this->assertSame(5, $resumed['kept']);
        $this->assertTrue($resumed['complete']);
        $this->assertSame(6, (int) DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('parts'));

        // Notes are deleted. The holder is told to drop the part that no longer exists.
        DB::table('personal_notes')->whereIn('id', [sprintf('00000000-0000-4000-8000-%012d', 11), sprintf('00000000-0000-4000-8000-%012d', 12)])->delete();
        $this->wire->log = [];
        $after = $owner->send($copyId);
        $this->assertTrue($after['complete']);
        $this->assertSame(0, $after['sent']);
        $this->assertSame(['drop'], array_column($this->wire->log, 'type'));
        $this->assertSame(5, (int) DB::table('replication_holdings')->where('copy_wire_id', $copyId)->value('parts'));
        $this->assertSame(5, DB::table('replication_parts')->where('copy_id', $copyId)->count());
    }
}

/**
 * The fake channel between the two boxes. It hands each message to the holder's side as the
 * signed peer channel would: as plain JSON, from the owner's box. The holder looks for a link
 * that came IN from that box, so for the length of one message the link row reads as the holder
 * would hold it.
 */
class LoopbackReplicationTransport implements ReplicationTransport
{
    /** @var list<array<string, mixed>> every message the owner's side sent */
    public array $log = [];

    /** True while the other box cannot be reached. */
    public bool $down = false;

    /** @var list<string> the holder boxes that cannot be reached, by server id */
    public array $downServers = [];

    public function __construct(private readonly ReplicationHolder $holder, private readonly string $ownerServer) {}

    public function send(string $serverId, array $message): ?array
    {
        $this->log[] = $message;

        return $this->down || in_array($serverId, $this->downServers, true) ? null : $this->deliver($message);
    }

    /** Delivers one message to the holder's side and returns its answer. */
    public function deliver(array $message): array
    {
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
