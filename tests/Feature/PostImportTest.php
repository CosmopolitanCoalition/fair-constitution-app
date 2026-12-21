<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Feed\CommunityGate;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\Import\ImportTools;
use App\Services\Import\Kinds\PostsImporter;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0827: a person imports the export file of one platform (the outbox file of a Mastodon account
 * export) and the posts show in their feed at the original dates.
 *
 * Runs on the sqlite fixture connection. The export file is a small made-up fixture. No network
 * call is made.
 */
class PostImportTest extends TestCase
{
    /** @var list<string> */
    private array $folders = [];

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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_18_140000_create_feed_posts', '2027_01_06_170000_create_import_runs_and_items'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->app->instance(ScopeReader::class, new PostImportTestScopes);
        $this->app->instance(CommunityGate::class, new PostImportTestGate);
        Http::fake();
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pim-state-'.Str::lower(Str::random(10));
        mkdir($dir, 0777, true);
        $this->folders[] = $dir;
        config(['import_tools.state_path' => (string) realpath($dir)]);
    }

    protected function tearDown(): void
    {
        foreach ($this->folders as $dir) {
            foreach (@scandir($dir) ?: [] as $name) {
                if ($name !== '.' && $name !== '..') {
                    @unlink($dir.DIRECTORY_SEPARATOR.$name);
                }
            }
            @rmdir($dir);
        }
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The outbox file of a made-up account export: three own posts, one answer, one boost and one post with no text. */
    private function outbox(): string
    {
        $note = fn (string $n, string $html, string $at, ?string $reply = null) => [
            'id' => "https://social.example.org/users/ann/statuses/$n/activity", 'type' => 'Create', 'published' => $at,
            'object' => ['id' => "https://social.example.org/users/ann/statuses/$n", 'type' => 'Note', 'published' => $at, 'inReplyTo' => $reply, 'content' => $html],
        ];

        return (string) json_encode(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => 'outbox.json', 'type' => 'OrderedCollection', 'orderedItems' => [
            $note('1', '<p>My first post &amp; a start.</p>', '2019-03-04T08:15:00Z'),
            $note('2', '<p>Two lines<br />here.</p><p>And a <a href="https://example.org/page">link</a>.</p>', '2021-11-20T17:45:30Z'),
            $note('3', '<p>An answer to somebody.</p>', '2022-01-01T00:00:00Z', 'https://social.example.org/users/bo/statuses/9'),
            ['id' => 'https://social.example.org/users/ann/statuses/4/activity', 'type' => 'Announce', 'published' => '2022-02-02T00:00:00Z', 'object' => 'https://social.example.org/users/bo/statuses/10'],
            $note('5', '<p>The newest old post.</p>', '2023-06-30T12:00:00+02:00'),
            $note('6', '', '2023-07-01T12:00:00Z'),
        ]]);
    }

    /** The posts in the person's home feed, newest first: [text, date]. */
    private function feedOf(User $reader): array
    {
        return array_map(fn ($p) => [$p['body'], substr((string) $p['at'], 0, 19)], $this->actingAs($reader)->getJson('/posts/feed?limit=50')->assertOk()->json('data'));
    }

    public function test_a_person_sends_the_export_file_on_the_posts_page_and_the_posts_show_in_the_feed_at_the_original_dates(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $this->actingAs($ann)->postJson('/posts', ['body' => 'Written here today', 'scope' => 'me'])->assertCreated();

        $send = fn (string $audience) => $this->actingAs($ann)->post('/posts/import', ['file' => UploadedFile::fake()->createWithContent('outbox.json', $this->outbox()), 'audience' => $audience], ['Accept' => 'application/json']);
        $send('me')->assertOk()->assertJson(['state' => 'ok', 'written' => 3, 'skipped' => 0, 'refused' => 1, 'left_out' => 2, 'more' => false]);

        // The feed of the person: the post written today first, then the posts of the file at the dates they were written.
        $this->assertSame([
            ['The newest old post.', '2023-06-30T10:00:00'],
            ["Two lines\nhere.\n\nAnd a link.", '2021-11-20T17:45:30'],
            ['My first post & a start.', '2019-03-04T08:15:00'],
        ], array_slice($this->feedOf($ann), 1));
        $this->assertSame('Written here today', $this->feedOf($ann)[0][0]);
        // The posts are for the person only. Another person reads none of them.
        $this->assertSame([], $this->feedOf($bo));
        $this->assertSame(3, DB::table('feed_posts')->where('author_id', $ann->id)->where('scope', 'me')->where('created_at', '<', '2024-01-01')->count());

        // The same file again writes nothing new.
        $send('me')->assertOk()->assertJson(['written' => 0, 'skipped' => 3]);
        $this->assertSame(4, DB::table('feed_posts')->count());
        // The run shows on the import page with its counts.
        $runs = app(ImportTools::class)->view($ann, false)['runs'];
        $this->assertSame(['posts', 'done', 3], [$runs[count($runs) - 1]['kind'], $runs[count($runs) - 1]['state'], $runs[count($runs) - 1]['written']]);

        // A file that is not an account export is refused, and an audience other than "me" or "everyone" is refused.
        $this->actingAs($ann)->post('/posts/import', ['file' => UploadedFile::fake()->createWithContent('other.json', '{"posts": []}'), 'audience' => 'me'], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJson(['state' => 'bad_file']);
        $send('household')->assertStatus(422);
        $this->assertSame(4, DB::table('feed_posts')->count());
        Http::assertNothingSent();
    }

    public function test_a_large_file_comes_in_over_several_sends_and_public_posts_carry_the_public_name(): void
    {
        config(['posts.import.posts_per_request' => 2]);
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $send = fn () => $this->actingAs($bo)->post('/posts/import', ['file' => UploadedFile::fake()->createWithContent('outbox.json', $this->outbox()), 'audience' => 'public'], ['Accept' => 'application/json']);

        $send()->assertOk()->assertJson(['written' => 2, 'more' => true]);
        $send()->assertOk()->assertJson(['written' => 1, 'skipped' => 2, 'more' => false]);
        $this->assertSame(3, DB::table('feed_posts')->count());
        // Everyone on this box reads them, at the original dates, under the public name and never the account name.
        $this->assertSame(['2023-06-30T10:00:00', '2021-11-20T17:45:30', '2019-03-04T08:15:00'], array_column($this->feedOf($cy), 1));
        $this->assertSame(0, DB::table('feed_posts')->where('author_display', 'Bo')->orWhereNull('author_display')->count());
    }

    public function test_the_line_on_the_box_brings_the_posts_in_once_and_a_dry_run_writes_nothing(): void
    {
        $ann = $this->person('ann@example.test');
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pim-src-'.Str::lower(Str::random(10));
        mkdir($dir, 0777, true);
        $this->folders[] = $dir;
        $file = realpath($dir).DIRECTORY_SEPARATOR.'outbox.json';
        file_put_contents($file, $this->outbox());

        $code = Artisan::call('import:posts', ['email' => 'ann@example.test', 'source' => $file, '--dry-run' => true]);
        $out = Artisan::output();
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('3 items would be written', $out);
        $this->assertSame(0, DB::table('feed_posts')->count());

        $this->assertSame(0, Artisan::call('import:posts', ['email' => 'ann@example.test', 'source' => $file]));
        $this->assertSame(['2019-03-04 08:15:00', '2021-11-20 17:45:30', '2023-06-30 10:00:00'],
            DB::table('feed_posts')->where('author_id', $ann->id)->orderBy('created_at')->pluck('created_at')->map(fn ($v) => substr((string) $v, 0, 19))->all());
        Artisan::call('import:posts', ['email' => 'ann@example.test', 'source' => $file]);
        $this->assertSame(3, DB::table('feed_posts')->count(), 'A second run writes nothing new.');
        // The import page lists the line.
        $this->assertContains('import:posts', array_column(ImportTools::COMMANDS, 'command'));
        $this->assertSame('', PostsImporter::plain('<p> </p>'));
        $this->assertNull(PostsImporter::date('2999-01-01T00:00:00Z'));
        Http::assertNothingSent();
    }
}

/** A box with no organizations and no communities. */
class PostImportTestScopes extends LocalScopes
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

class PostImportTestGate implements CommunityGate
{
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        return ['thread_id' => null, 'post_id' => null, 'author_display' => 'Resident-test'];
    }
}
