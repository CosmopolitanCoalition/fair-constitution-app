<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\PostKinds;
use App\Services\Feed\ScopeReader;
use App\Services\Household\Households;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaRunner;
use App\Services\Media\Worker\MediaRunResult;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane post-kinds (W-0751): the kind of a post is read from what it holds, each view reads only its
 * kind under the same sight rules as the home feed, the backfill goes on after a stop, and the
 * number of queries for a page does not grow with the number of posts.
 *
 * Runs on the sqlite fixture connection with a minimal users table. Households are the real ones.
 * Organizations and communities are empty.
 */
class PostKindsTest extends TestCase
{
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
        foreach (['feed_post_files', 'feed_circle_links', 'feed_remote_posts', 'feed_reports', 'feed_hides', 'feed_reactions', 'feed_posts', 'feed_circle_members', 'feed_circles', 'media_worker_switch', 'room_broadcasts'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_18_140000_create_feed_posts', '2026_12_26_150000_create_post_files_and_reach', '2026_12_31_130000_add_post_kinds'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        $this->app->instance(ScopeReader::class, new PostKindsTestScopes);
        Storage::fake('local');
        config(['posts.files.disk' => 'local', 'posts.kinds.short_max_seconds' => 90]);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** $head's household with the others joined as adults. Returns the household id. */
    private function household(User $head, User ...$others): string
    {
        $svc = app(Households::class);
        $id = (string) $svc->home((string) $head->id)->id;
        foreach ($others as $o) {
            $this->assertNull($svc->invite((string) $head->id, $id, $o->email, 'adult', null));
            $this->assertTrue($svc->respond((string) $o->id, $id, true));
        }

        return $id;
    }

    private function write(User $by, string $body, string $scope, ?string $ref = null): string
    {
        return (string) $this->actingAs($by)->postJson('/posts', ['body' => $body, 'scope' => $scope, 'scope_ref' => $ref])->assertCreated()->json('post.id');
    }

    /** Adds a file to a post, with what the browser read of it, and returns the kind of the post after. */
    private function attach(User $by, string $postId, string $name, array $facts = []): string
    {
        return (string) $this->actingAs($by)->post("/posts/$postId/files", ['file' => UploadedFile::fake()->createWithContent($name, 'bytes of '.$name)] + $facts, ['Accept' => 'application/json'])
            ->assertCreated()->json('post.kind');
    }

    /** A post with one short upright video. */
    private function shortVideo(User $by, string $body, string $scope, ?string $ref = null): string
    {
        $id = $this->write($by, $body, $scope, $ref);
        $this->assertSame('short_video', $this->attach($by, $id, 'clip.mp4', ['seconds' => 20, 'width' => 720, 'height' => 1280]));

        return $id;
    }

    /** The bodies in one view of the person's feed. */
    private function viewOf(User $reader, string $kind): array
    {
        return array_column($this->actingAs($reader)->getJson('/posts/feed?limit=50&kind='.$kind)->assertOk()->json('data'), 'body');
    }

    private function kindOf(string $postId): ?string
    {
        $kind = DB::table('feed_posts')->where('id', $postId)->value('kind');

        return $kind === null ? null : (string) $kind;
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    public function test_each_kind_is_derived_from_what_the_post_holds(): void
    {
        $ann = $this->person('ann@example.test');

        $text = $this->write($ann, 'Only words', 'public');
        $this->assertSame('text', $this->kindOf($text));

        $pics = $this->write($ann, 'Two pictures', 'public');
        $this->attach($ann, $pics, 'a.jpg');
        $this->assertSame('pictures', $this->attach($ann, $pics, 'b.png'));

        $short = $this->write($ann, 'Upright and short', 'public');
        $this->assertSame('short_video', $this->attach($ann, $short, 'clip.mp4', ['seconds' => 30, 'width' => 1080, 'height' => 1920]));

        $square = $this->write($ann, 'Square and short', 'public');
        $this->assertSame('short_video', $this->attach($ann, $square, 'sq.webm', ['seconds' => 12, 'width' => 800, 'height' => 800]));

        $long = $this->write($ann, 'A whole talk', 'public');
        $this->assertSame('long_video', $this->attach($ann, $long, 'talk.mp4', ['seconds' => 1800, 'width' => 1920, 'height' => 1080]));

        $wide = $this->write($ann, 'Short but wide', 'public');
        $this->assertSame('video', $this->attach($ann, $wide, 'wide.mp4', ['seconds' => 20, 'width' => 1920, 'height' => 1080]));

        $unknown = $this->write($ann, 'Nothing known', 'public');
        $this->assertSame('video', $this->attach($ann, $unknown, 'what.mov'));

        $mixed = $this->write($ann, 'A picture and a short clip', 'public');
        $this->attach($ann, $mixed, 'c.jpg');
        $this->assertSame('video', $this->attach($ann, $mixed, 'clip.mp4', ['seconds' => 10, 'width' => 720, 'height' => 1280]));

        $sound = $this->write($ann, 'A song', 'public');
        $this->assertSame('sound', $this->attach($ann, $sound, 'song.mp3'));

        // Facts out of range are not kept: the video stays "video".
        $bad = $this->write($ann, 'Bad facts', 'public');
        $this->assertSame('video', $this->attach($ann, $bad, 'bad.mp4', ['seconds' => 0, 'width' => 720, 'height' => 1280]));

        // Removing the video makes the post text again.
        $file = (string) DB::table('feed_post_files')->where('post_id', $short)->value('id');
        $this->actingAs($ann)->deleteJson("/posts/$short/files/$file")->assertOk()->assertJsonPath('post.kind', 'text');
        $this->assertSame('text', $this->kindOf($short));

        // A reply holds no file: it is text.
        $reply = (string) $this->actingAs($ann)->postJson("/posts/$text/replies", ['body' => 'More words'])->assertCreated()->json('replies.0.id');
        $this->assertSame('text', $this->kindOf($reply));

        // The rule itself, with the set length.
        $this->assertSame('long_video', PostKinds::derive([['kind' => 'video', 'duration_ms' => 91000, 'width' => 720, 'height' => 1280]], 90));
        $this->assertSame('short_video', PostKinds::derive([['kind' => 'video', 'duration_ms' => 90000, 'width' => 720, 'height' => 1280]], 90));
        $this->assertSame('text', PostKinds::derive([]));
    }

    public function test_the_probe_reads_length_and_shape_when_the_worker_is_on(): void
    {
        Schema::create('media_worker_switch', function ($t) {
            $t->uuid('id')->primary();
            $t->boolean('is_on')->default(false);
            $t->uuid('changed_by')->nullable();
            $t->timestampTz('changed_at')->nullable();
            $t->timestampsTz();
        });
        DB::table('media_worker_switch')->insert(['id' => (string) Str::uuid(), 'is_on' => true, 'created_at' => now(), 'updated_at' => now()]);
        $fake = (new FakeMediaRunner)->respond('ffprobe', fn () => new MediaRunResult(0,
            '{"streams":[{"width":1920,"height":1080,"tags":{"rotate":"90"}}],"format":{"duration":"14.5"}}'));
        $this->app->instance(MediaRunner::class, $fake);

        $ann = $this->person('ann@example.test');
        $post = $this->write($ann, 'Filmed upright on a phone', 'public');
        // The browser said wide and long. The probe answer replaces it.
        $this->assertSame('short_video', $this->attach($ann, $post, 'phone.mp4', ['seconds' => 600, 'width' => 1920, 'height' => 1080]));
        $row = DB::table('feed_post_files')->where('post_id', $post)->first();
        $this->assertSame('probe', (string) $row->facts_from);
        $this->assertSame(14500, (int) $row->duration_ms);
        $this->assertSame([1080, 1920], [(int) $row->width, (int) $row->height]);
        $this->assertCount(1, $fake->callsOf('ffprobe'));
    }

    public function test_the_filter_returns_only_that_kind_and_only_posts_the_person_may_see(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $cat = $this->person('cat@example.test');
        $home = $this->household($ann, $ben);

        $this->shortVideo($ann, 'Home clip', 'household', $home);
        $this->shortVideo($ann, 'Public clip', 'public');
        $this->shortVideo($ann, 'My own clip', 'me');
        $this->write($ann, 'Public words', 'public');
        $pics = $this->write($ann, 'Public pictures', 'public');
        $this->attach($ann, $pics, 'p.jpg');
        $this->write($cat, 'Words of a stranger', 'public');

        $this->assertEqualsCanonicalizing(['Home clip', 'Public clip', 'My own clip'], $this->viewOf($ann, 'short'));
        $this->assertEqualsCanonicalizing(['Home clip', 'Public clip'], $this->viewOf($ben, 'short'));
        // A household-only short video is not in a stranger's short video view.
        $this->assertSame(['Public clip'], $this->viewOf($cat, 'short'));

        $this->assertEqualsCanonicalizing(['Public words', 'Words of a stranger'], $this->viewOf($cat, 'text'));
        $this->assertSame(['Public pictures'], $this->viewOf($cat, 'pictures'));
        $this->assertSame([], $this->viewOf($cat, 'long'));
        // Every post the person may see is in "all", as before.
        $this->assertCount(4, $this->viewOf($cat, 'all'));

        // Each row of a view carries its kind.
        foreach ($this->actingAs($ben)->getJson('/posts/feed?kind=short')->json('data') as $row) {
            $this->assertSame('short_video', $row['kind']);
        }
        // A post hidden by the reader leaves the view too.
        $public = (string) DB::table('feed_posts')->where('body', 'Public clip')->value('id');
        $this->actingAs($cat)->postJson("/posts/$public/hide")->assertOk();
        $this->assertSame([], $this->viewOf($cat, 'short'));

        $this->actingAs($cat)->getJson('/posts/feed?kind=everything')->assertStatus(422);
    }

    public function test_the_backfill_resumes_after_a_stop(): void
    {
        $ann = $this->person('ann@example.test');
        $ids = [];
        foreach (range(1, 5) as $n) {
            $ids[] = $this->write($ann, "Old post $n", 'public');
        }
        DB::table('feed_post_files')->insert(['id' => (string) Str::uuid(), 'post_id' => $ids[4], 'user_id' => (string) $ann->id, 'kind' => 'picture',
            'name' => 'old.jpg', 'mime' => 'image/jpeg', 'bytes' => 3, 'sha256' => str_repeat('a', 64), 'path' => 'posts/x/y', 'position' => 0,
            'created_at' => now(), 'updated_at' => now()]);
        // Posts written before the kind column existed have no kind.
        DB::table('feed_posts')->update(['kind' => null]);

        $this->artisan('posts:kinds', ['--chunk' => 2, '--max-batches' => 1])->assertSuccessful()->execute();
        $this->assertSame(3, DB::table('feed_posts')->whereNull('kind')->count());

        $this->artisan('posts:kinds', ['--chunk' => 2])->assertSuccessful()->execute();
        $this->assertSame(0, DB::table('feed_posts')->whereNull('kind')->count());
        $this->assertSame('pictures', $this->kindOf($ids[4]));
        $this->assertSame('text', $this->kindOf($ids[0]));

        // A run with nothing left changes nothing.
        $this->artisan('posts:kinds')->assertSuccessful()->execute();
        $this->assertSame(4, DB::table('feed_posts')->where('kind', 'text')->count());
    }

    public function test_the_page_query_count_does_not_grow_with_the_number_of_posts(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $home = $this->household($ann, $ben);

        $count = function (string $kind) use ($ben): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($ben)->getJson('/posts/feed?limit=50&kind='.$kind)->assertOk();
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        foreach (range(1, 2) as $n) {
            $this->shortVideo($ann, "Clip $n", 'household', $home);
        }
        // A first request records the session once. The counts are taken after it.
        $this->viewOf($ben, 'short');
        $few = [$count('short'), $count('all')];
        foreach (range(3, 10) as $n) {
            $this->shortVideo($ann, "Clip $n", 'household', $home);
        }
        $this->assertCount(10, $this->viewOf($ben, 'short'));
        $this->assertSame($few, [$count('short'), $count('all')]);
    }

    public function test_the_live_view_lists_rooms_live_now_that_the_person_may_enter(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $this->actingAs($ann)->getJson('/posts/live')->assertOk()->assertExactJson(['data' => []]);

        config(['room_broadcast.secret' => 'test-only']);
        Schema::create('room_broadcasts', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('room', 255)->nullable();
            $t->string('title', 160);
            $t->string('framing', 10)->default('landscape');
            $t->string('status', 10)->default('starting');
            $t->boolean('on_node')->default(true);
            $t->timestampTz('started_at')->nullable();
            $t->timestampsTz();
        });
        $row = fn (User $u, ?string $room, string $title, string $status) => DB::table('room_broadcasts')->insert(['id' => (string) Str::uuid(), 'user_id' => (string) $u->id,
            'room' => $room, 'title' => $title, 'status' => $status, 'on_node' => true, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $row($ann, null, 'My stream', 'live');
        $row($ann, null, 'Old stream', 'ended');
        // A room nobody here may enter: its door refuses.
        $row($ben, '!closed:example.test', 'Closed room', 'live');

        $live = $this->actingAs($ann)->getJson('/posts/live')->assertOk()->json('data');
        $this->assertSame(['My stream'], array_column($live, 'title'));
        $this->assertTrue($live[0]['mine']);
        // The broadcaster always sees their own broadcast.
        $this->assertSame(['Closed room'], array_column($this->actingAs($ben)->getJson('/posts/live')->assertOk()->json('data'), 'title'));
    }
}

/** Households are read from the fixture. Organizations and communities are empty. */
class PostKindsTestScopes extends LocalScopes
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
