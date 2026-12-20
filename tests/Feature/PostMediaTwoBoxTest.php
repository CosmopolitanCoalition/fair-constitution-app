<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\AuditEntry;
use App\Models\User;
use App\Services\AuditService;
use App\Services\Consent\ConsentLedger;
use App\Services\Feed\CommunityGate;
use App\Services\Feed\Copies\PostCopySettings;
use App\Services\Feed\Copies\PostMediaCopies;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\PostReach;
use App\Services\Feed\ScopeReader;
use App\Services\Links\JoinLinks;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\MeshBoxes;
use Tests\TestCase;

/**
 * W-0754 - post media between two boxes, with both boxes in one test (MeshBoxes).
 *
 * Ash box and Birch box are two sqlite databases, each with its own node identity and its own
 * disk. Every message between them is the real signed request, answered by the real route on
 * the other box. Bo on Ash box posts a video. Kim on Birch box plays it. Kim plays it again with
 * Ash box switched off. Bo deletes the post: at the next contact Birch box removes its copy.
 * The copy store of Birch box never holds more than its set size.
 */
class PostMediaTwoBoxTest extends TestCase
{
    use MeshBoxes {
        useBox as private useBoxDatabase;
    }

    private User $bo;

    private User $kim;

    /** @var array<string, string> the link id on each box */
    private array $link = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->app->instance(ScopeReader::class, new PostMediaTwoBoxTestScopes);
        $this->app->instance(CommunityGate::class, new PostMediaTwoBoxTestGate);
        Storage::fake('disk_a');
        Storage::fake('disk_b');
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->bo = $this->person('a', 'bo@example.test');
        $this->kim = $this->person('b', 'kim@example.test', true);

        // Kim on Birch box asks Bo on Ash box for a link. Bo approves it and shares his posts over it.
        $this->on('b', fn () => $this->actingAs($this->kim)->postJson('/node/links/requests', ['kind' => 'person', 'peer_id' => $this->boxIds['a']['peer_id'],
            'target' => 'bo@example.test', 'scopes' => ['calendar', 'datastore']])->assertOk());
        $this->on('a', function () {
            $request = (string) DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->value('id');
            $this->actingAs($this->bo)->postJson("/node/links/requests/$request/decide", ['approve' => true])->assertOk();
            $this->link['a'] = (string) DB::table('peer_links')->where('status', 'active')->value('id');
            $this->actingAs($this->bo)->postJson('/settings/sharing', ['link_id' => $this->link['a'], 'what_type' => 'store', 'what_id' => 'posts', 'verbs' => ['read'], 'days' => null])->assertOk();
        });
        $this->link['b'] = (string) $this->on('b', fn () => DB::table('peer_links')->where('status', 'active')->value('id'));
        $this->assertNotSame('', $this->link['b'], 'the link is on Birch box');
        $this->useBox('a');
    }

    protected function tearDown(): void
    {
        $this->endBoxes();
        parent::tearDown();
    }

    /** One box in place: its database, its key and its own disk. */
    protected function useBox(string $box): void
    {
        $this->useBoxDatabase($box);
        config(['posts.files.disk' => "disk_$box", 'posts.copies.disk' => "disk_$box"]);
    }

    protected function boxServices(): array
    {
        return [JoinLinks::class, ConsentLedger::class, PostReach::class, PostMediaCopies::class, PostCopySettings::class];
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
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_110000_create_consent_ledger', '2026_12_18_140000_create_feed_posts',
            '2026_12_26_120000_peer_contact_times', '2026_12_26_150000_create_post_files_and_reach', '2027_01_05_130000_create_peer_refusals',
            '2027_01_07_150000_create_post_media_copies'] as $m) {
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

    /** Bo posts one public video on Ash box. Returns [post id, file id]. */
    private function boPosts(string $bytes, string $body): array
    {
        return $this->on('a', function () use ($bytes, $body) {
            $post = (string) $this->actingAs($this->bo)->postJson('/posts', ['body' => $body, 'scope' => 'public'])->assertCreated()->json('post.id');
            $files = $this->actingAs($this->bo)->post("/posts/$post/files", ['file' => UploadedFile::fake()->createWithContent('clip.mp4', $bytes)], ['Accept' => 'application/json'])
                ->assertCreated()->json('post.files');

            return [$post, (string) end($files)['id']];
        });
    }

    /** Kim on Birch box reads the list of the posts of her links, and plays one file. Returns [status, bytes]. */
    private function kimPlays(string $fileId, bool $pull = true): array
    {
        return $this->on('b', function () use ($fileId, $pull) {
            if ($pull) {
                $this->actingAs($this->kim)->postJson('/posts/linked/pull')->assertOk();
            }
            foreach ($this->actingAs($this->kim)->getJson('/posts/linked')->assertOk()->json('posts') as $post) {
                foreach ($post['files'] as $f) {
                    if ($f['id'] === $fileId) {
                        $answer = $this->actingAs($this->kim)->get($f['url']);

                        return [$answer->getStatusCode(), $answer->getStatusCode() === 200 ? $answer->streamedContent() : ''];
                    }
                }
            }

            return [0, ''];
        });
    }

    private function copiesOnBirch(): array
    {
        return $this->on('b', fn () => DB::table('post_media_copies')->orderBy('created_at')->get(['file_id', 'state', 'bytes', 'path'])->map(fn ($r) => (array) $r)->all());
    }

    public function test_a_video_posted_on_one_box_plays_on_the_other_also_with_the_first_box_off_and_a_deleted_post_removes_the_copy(): void
    {
        config(['posts.copies.chunk_bytes' => 10]);
        $video = 'VIDEO-BYTES-0123456789abc';
        [$post, $file] = $this->boPosts($video, 'A short video');

        // The video plays on Birch box. It was read from Ash box in ranges, and Birch box keeps a copy on its own disk.
        $this->assertSame([200, $video], $this->kimPlays($file));
        $ranges = array_filter($this->carried, fn ($c) => $c['from'] === 'b' && $c['path'] === '/api/federation/post-media/range');
        $this->assertSame([206, 206, 206], array_values(array_column($ranges, 'status')), '25 bytes in ranges of 10');
        $copies = $this->copiesOnBirch();
        $this->assertCount(1, $copies);
        $this->assertSame([$file, 'complete', 25], [$copies[0]['file_id'], $copies[0]['state'], (int) $copies[0]['bytes']]);
        Storage::disk('disk_b')->assertExists($copies[0]['path']);
        Storage::disk('disk_a')->assertMissing($copies[0]['path']);
        // The kept list on Birch box holds a reference and never the bytes.
        $kept = (string) $this->on('b', fn () => DB::table('feed_remote_posts')->where('source_post_id', $post)->value('files'));
        $this->assertStringNotContainsString($video, $kept);
        // Ash box shows Bo that Birch box holds a copy.
        $this->on('a', fn () => $this->actingAs($this->bo)->getJson('/settings/post-copies/data')->assertOk()->assertJsonPath('held.0.post_id', $post)->assertJsonCount(1, 'held.0.nodes'));

        // Ash box is switched off. Birch box plays the video again, from its copy.
        $this->boxDown['a'] = true;
        $sent = count($this->carried);
        $this->assertSame([200, $video], $this->kimPlays($file, false));
        $this->assertSame($sent, count($this->carried), 'no message reached Ash box');

        // Ash box is on again. Bo deletes the post. At the next contact Birch box removes its copy.
        $this->boxDown['a'] = false;
        $this->on('a', fn () => $this->actingAs($this->bo)->deleteJson("/posts/$post")->assertOk());
        $this->assertCount(1, $this->copiesOnBirch(), 'the copy is on Birch box until the next contact');
        $this->on('a', fn () => $this->artisan('posts:media-copies')->assertSuccessful());
        $notices = array_filter($this->carried, fn ($c) => $c['from'] === 'a' && $c['to'] === 'b' && $c['path'] === '/api/federation/post-media/notice');
        $this->assertSame([200], array_values(array_column($notices, 'status')));
        $this->assertSame([], $this->copiesOnBirch());
        Storage::disk('disk_b')->assertMissing($copies[0]['path']);
        $this->assertSame(0, $this->on('b', fn () => DB::table('post_media_permits')->count()));
        // The video does not play on Birch box any more.
        $this->assertNotSame(200, $this->kimPlays($file, false)[0]);
        $this->assertNotSame(200, $this->kimPlays($file)[0]);
        $this->assertSame(0, $this->on('a', fn () => DB::table('post_media_holders')->count()));
    }

    public function test_the_next_list_also_removes_the_copy_of_a_deleted_post_and_the_copy_store_never_exceeds_its_set_size(): void
    {
        config(['posts.copies.chunk_bytes' => 262144]);
        // The operator of Birch box sets the size of the copy store: one megabyte.
        $this->on('b', fn () => $this->actingAs($this->kim)->putJson('/settings/post-copies', ['max_mb' => 1, 'ttl_hours' => 48])->assertOk()->assertJsonPath('effective.max_mb', 1));
        $max = 1048576;
        $size = 300 * 1024;
        $used = fn (): int => $this->on('b', fn () => app(PostMediaCopies::class)->usedBytes());
        $onDisk = fn (): int => array_sum(array_map(fn ($f) => Storage::disk('disk_b')->size($f), Storage::disk('disk_b')->allFiles(PostCopySettings::FOLDER)));

        // Bo posts five videos of 300 kilobytes. Kim plays each one. The store never holds more than its size.
        $files = [];
        $posts = [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $letter) {
            [$posts[$letter], $files[$letter]] = $this->boPosts(str_repeat($letter, $size), "video $letter");
            $this->travel(1)->seconds();
            $this->assertSame([200, str_repeat($letter, $size)], $this->kimPlays($files[$letter]));
            $this->assertLessThanOrEqual($max, $used(), "after video $letter");
            $this->assertLessThanOrEqual($max, $onDisk(), "the files on the disk after video $letter");
        }
        // Three copies fit. The two played longest ago are gone.
        $this->assertEqualsCanonicalizing([$files['c'], $files['d'], $files['e']], array_column($this->copiesOnBirch(), 'file_id'));

        // Bo deletes the post of video "e". Kim's box reads the list again: that is a contact too, and the copy goes.
        $this->on('a', fn () => $this->actingAs($this->bo)->deleteJson("/posts/{$posts['e']}")->assertOk());
        $this->on('b', fn () => $this->actingAs($this->kim)->postJson('/posts/linked/pull')->assertOk());
        $this->assertEqualsCanonicalizing([$files['c'], $files['d']], array_column($this->copiesOnBirch(), 'file_id'));
        $this->assertSame(2 * $size, $onDisk());
    }
}

/** Households are read from the fixture. A box has no organizations or communities here. */
class PostMediaTwoBoxTestScopes extends LocalScopes
{
    public function organizations(string $userId): array
    {
        return [];
    }

    public function communities(string $userId): array
    {
        return [];
    }
}

/** A community door that files nothing. */
class PostMediaTwoBoxTestGate implements CommunityGate
{
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        return ['thread_id' => null, 'post_id' => null, 'author_display' => 'Resident-test'];
    }
}
