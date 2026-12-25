<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\OutsideArchive;
use App\Services\Publishing\FakePlatformAdapter;
use App\Services\Publishing\PlatformAdapters;
use App\Services\Publishing\PostDraft;
use App\Services\Publishing\PostFiles;
use App\Services\Publishing\PostSender;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-1114, lane 2: the repost of an archived post or a feed post. It shows what each platform cuts or
 * leaves out, makes one draft for each chosen account, and sends nothing without an approval.
 */
class RepostsTest extends TestCase
{
    use OutsideArchiveFixture;

    private FakePlatformAdapter $mastodon;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootArchive();
        foreach (['2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials', '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_22_120000_create_person_change_feed',
            '2026_12_24_100000_organizations_own_assets', '2026_12_29_100000_create_media_worker_and_content_projects', '2026_12_29_140000_add_published_at_to_media_projects', '2026_12_30_100000_create_org_accounts',
            '2026_12_30_110000_create_outside_posts', '2026_12_31_110000_create_long_posts', '2026_12_31_130000_add_post_kinds', '2027_02_02_150000_create_outside_archive_accounts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->mastodon = new FakePlatformAdapter('mastodon');
        $this->app->instance(PlatformAdapters::class, (new PlatformAdapters)->with($this->mastodon)->with(new FakePlatformAdapter('x'))->with(new FakePlatformAdapter('instagram'))->with(new FakePlatformAdapter('reddit')));
        $this->travelTo(Carbon::parse('2026-06-10 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        $this->clearArchive();
        parent::tearDown();
    }

    private function connect(User $u, string ...$services): void
    {
        foreach ($services as $s) {
            DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $s, 'config' => json_encode(['base_url' => 'https://social.example.org', '_account' => 'ann']), 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A post in the archive with files that are on the box. Returns its id. */
    private function archived(string $owner, array $more = [], array $files = [], string $ownerType = 'user', string $platform = 'x'): string
    {
        app(OutsideArchive::class)->keep($ownerType, $owner, $platform, new ArchivedPost(...$more + ['basis' => Str::random(8), 'at' => Carbon::parse('2019-05-04 10:00:00', 'UTC'), 'text' => 'The boat is ready.', 'media' => array_map(fn ($n) => ['path' => $n], $files)]));
        $id = (string) DB::table('outside_archive_posts')->orderByDesc('rowid')->value('id');
        foreach ($files as $i => $name) {
            $media = DB::table('outside_archive_media')->where('post_id', $id)->where('position', $i)->value('id');
            $rel = OutsideArchive::place($owner, (string) $media);
            Storage::disk('oatest')->put($rel, 'bytes of '.$name);
            DB::table('outside_archive_media')->where('id', $media)->update(['state' => 'kept', 'path' => $rel, 'name' => $name, 'kind' => str_ends_with($name, 'mp4') ? 'video' : 'picture', 'mime' => 'x/y', 'bytes' => 20]);
        }

        return $id;
    }

    private function look(User $u, string $source, string $post): array
    {
        $j = $this->actingAs($u)->getJson("/posts/repost?source=$source&post=$post")->assertOk()->json();

        return [collect($j['targets'])->keyBy('platform')->all(), $j];
    }

    private function to(string ...$services): array
    {
        return array_map(fn ($s) => ['account_kind' => 'connection', 'account_ref' => $s], $services);
    }

    public function test_the_preview_shows_what_each_platform_cuts_or_leaves_out_and_saves_nothing(): void
    {
        $ann = $this->person('ann');
        $this->connect($ann, 'mastodon', 'x', 'instagram', 'reddit');
        $long = trim(str_repeat('sailing ', 50)).' https://example.org/a-long-address'; // 434 characters
        $id = $this->archived($ann->id, ['text' => $long, 'title' => 'Our boat', 'audience' => 'private'], ['a.png', 'b.mp4', 'c.jpg']);
        [$to, $j] = $this->look($ann, 'archive', $id);

        $this->assertSame([$long, null, 3], [$to['mastodon']['text'], $to['mastodon']['text_cut'], count($to['mastodon']['files'])]);
        $this->assertSame([], $to['mastodon']['left_out']);
        $this->assertSame([], $to['mastodon']['problems']);
        $this->assertNull($to['mastodon']['repeat']);
        // X takes 280 characters and one kind of file in a post: the text ends at a whole word, the video stays out.
        $this->assertLessThanOrEqual(280, mb_strlen($to['x']['text']));
        $this->assertStringEndsWith('sailing…', $to['x']['text']);
        $this->assertSame(['from' => 434, 'to' => mb_strlen($to['x']['text'])], $to['x']['text_cut']);
        $this->assertSame(['b.mp4'], array_column($to['x']['left_out'], 'name'));
        $this->assertStringContainsString('one kind of file', $to['x']['left_out'][0]['why'][0]);
        $this->assertSame([], $to['x']['problems']);
        // The post came from X, so it may stand there already.
        $this->assertSame('origin', $to['x']['repeat']['state']);
        // Instagram takes no PNG.
        $this->assertSame(['a.png'], array_column($to['instagram']['left_out'], 'name'));
        $this->assertStringContainsString('.png', $to['instagram']['left_out'][0]['why'][0]);
        // Reddit needs a community, which the person fills in. The title comes with the post.
        $this->assertSame('Our boat', $to['reddit']['fields']['title']);
        $this->assertStringContainsString('subreddit', $to['reddit']['problems'][0]);
        // Fewer people could read the post, and the page says so.
        $this->assertStringContainsString('Fewer people', $j['notes'][0]);
        $this->assertSame(0, DB::table('outside_posts')->count());
        $this->assertSame(0, DB::table('outside_archive_reposts')->count());

        // A text with no blank is cut inside, and a letter of more than one byte stays whole.
        $id = $this->archived($ann->id, ['text' => str_repeat('船', 400)]);
        $this->assertSame(str_repeat('船', 279).'…', $this->look($ann, 'archive', $id)[0]['x']['text']);
    }

    public function test_a_repost_makes_drafts_that_wait_for_an_approval_and_goes_out_with_its_picture(): void
    {
        $ann = $this->person('ann');
        $this->connect($ann, 'mastodon', 'x');
        $id = $this->archived($ann->id, ['sharedLink' => 'https://example.org/news'], ['a.jpg']);
        $made = $this->actingAs($ann)->postJson('/posts/repost', ['source' => 'archive', 'post' => $id, 'targets' => $this->to('mastodon'), 'publish_at' => '2026-06-10T13:00:00Z'])->assertOk()->json('posts');
        $this->assertCount(1, $made);
        $this->assertSame(['draft', "The boat is ready.\n\nhttps://example.org/news", [], '2026-06-10T13:00:00Z'], [$made[0]['state'], $made[0]['body'], $made[0]['problems'], $made[0]['publish_at']]);
        $this->assertSame(['archive', 'a.jpg', 'image'], [$made[0]['attachments'][0]['source'], $made[0]['attachments'][0]['name'], $made[0]['attachments'][0]['kind']]);

        // Its time comes with no approval: nothing goes out.
        $this->travel(2)->hours();
        app(PostSender::class)->due();
        $this->assertSame(0, $this->mastodon->calls);
        // The outside posts page saves the draft again with the same file, then the person approves it.
        $post = $made[0]['id'];
        $this->patchJson("/workspace/posts/$post", ['body' => 'Ready!', 'attachments' => [['source' => 'archive', 'item_id' => $made[0]['attachments'][0]['item_id']]]])->assertOk()->assertJsonPath('post.problems', []);
        $this->postJson("/workspace/posts/$post/approve")->assertOk();
        $draft = PostDraft::fromRow(DB::table('outside_posts')->where('id', $post)->first());
        $this->assertSame('bytes of a.jpg', file_get_contents((string) app(PostFiles::class)->fullPath('user', $ann->id, $draft->attachments[0])));
        app(PostSender::class)->sendOne($post);
        $this->assertSame([1, 1], [$this->mastodon->calls, $this->mastodon->sent[0]['files']]);
        $this->assertSame('sent', DB::table('outside_posts')->where('id', $post)->value('state'));
        Http::assertNothingSent();

        // A file that left the archive is no longer sent.
        $this->deleteJson("/posts/archive/$id")->assertOk();
        $this->assertNull(app(PostFiles::class)->fullPath('user', $ann->id, $draft->attachments[0]));
    }

    public function test_a_second_repost_to_the_same_account_needs_a_clear_yes(): void
    {
        $ann = $this->person('ann');
        $this->connect($ann, 'mastodon', 'x', 'instagram');
        $id = $this->archived($ann->id, [], ['a.jpg']);
        $send = fn (array $more = [], string $source = 'archive', ?string $post = null) => $this->actingAs($ann)->postJson('/posts/repost', $more + ['source' => $source, 'post' => $post ?? $id, 'targets' => $this->to('mastodon')]);
        $first = $send()->assertOk()->json('posts.0.id');
        $r = $send(['targets' => $this->to('instagram', 'mastodon', 'mastodon')])->assertStatus(409);
        $this->assertSame([['mastodon', 'queued', $first]], array_map(fn ($x) => [$x['account_ref'], $x['state'], $x['post_id']], $r->json('repeats')));
        $this->assertSame(1, DB::table('outside_posts')->count()); // not the other account either

        // The same post opened in the home feed is the same post.
        $this->app->instance(\App\Services\Feed\ScopeReader::class, new RepostsTestScopes);
        $this->putJson("/posts/archive/$id", ['visibility' => 'public'])->assertOk();
        $feed = (string) DB::table('outside_archive_posts')->where('id', $id)->value('feed_post_id');
        [$to, $j] = $this->look($ann, 'feed', $feed);
        $this->assertSame(['queued', 'origin', null, []], [$to['mastodon']['repeat']['state'], $to['x']['repeat']['state'], $to['instagram']['repeat'], $j['notes']]);
        $this->assertSame(1, count($to['mastodon']['files']));
        $send([], 'feed', $feed)->assertStatus(409);

        // The yes makes it. A cancelled draft is no repeat, a sent one is named first.
        DB::table('outside_posts')->where('id', $first)->update(['state' => 'cancelled']);
        $this->assertNull($this->look($ann, 'archive', $id)[0]['mastodon']['repeat']);
        DB::table('outside_posts')->where('id', $first)->update(['state' => 'sent', 'sent_at' => now(), 'outside_url' => 'https://social.example.org/1']);
        $second = $send(['again' => true])->assertOk()->json('posts.0.id');
        $this->assertNotSame($first, $second);
        $this->assertSame(['sent', 'https://social.example.org/1'], array_values(array_intersect_key($this->look($ann, 'archive', $id)[0]['mastodon']['repeat'], ['state' => 1, 'url' => 1])));
    }

    public function test_only_own_posts_go_out_and_only_to_the_accounts_of_their_owner(): void
    {
        $ann = $this->person('ann');
        $bo = $this->person('bo');
        $this->connect($ann, 'mastodon');
        $this->connect($bo, 'mastodon');
        $get = fn (User $u, string $source, string $post) => $this->actingAs($u)->getJson("/posts/repost?source=$source&post=$post");
        $other = $this->archived($ann->id, ['byOther' => true, 'author' => 'Someone'], ['o.jpg']);
        $message = $this->archived($ann->id, ['kind' => 'message'], ['m.jpg']);
        foreach ([$other, $message] as $id) {
            $get($ann, 'archive', $id)->assertStatus(422);
            $this->postJson('/posts/repost', ['source' => 'archive', 'post' => $id, 'targets' => $this->to('mastodon'), 'again' => true])->assertStatus(422);
            // Its files cannot be attached by hand either.
            $file = (string) DB::table('outside_archive_media')->where('post_id', $id)->value('id');
            $this->assertCount(1, app(PostFiles::class)->fromInput('user', $ann->id, [['source' => 'archive', 'item_id' => $file]])['problems']);
        }
        $mine = $this->archived($ann->id, [], ['a.jpg']);
        $get($bo, 'archive', $mine)->assertNotFound();
        $file = (string) DB::table('outside_archive_media')->where('post_id', $mine)->value('id');
        $this->assertSame([], app(PostFiles::class)->fromInput('user', $bo->id, [['source' => 'archive', 'item_id' => $file]])['files']);
        $this->assertNull(app(PostFiles::class)->fullPath('user', $bo->id, ['source' => 'archive', 'item_id' => $file]));

        // A feed post of another person, an answer, a removed post: none of them.
        $post = function (User $u, array $more = []): string {
            DB::table('feed_posts')->insert($more + ['id' => $id = (string) Str::uuid(), 'author_id' => $u->id, 'scope' => 'public', 'body' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);

            return $more['id'] ?? $id;
        };
        $his = $post($bo);
        $get($ann, 'feed', $his)->assertNotFound();
        $get($ann, 'feed', $post($ann, ['parent_id' => $his]))->assertNotFound();
        $get($ann, 'feed', $post($ann, ['deleted_at' => now()]))->assertNotFound();
        $get($ann, 'feed', $post($ann, ['taken_down_at' => now()]))->assertNotFound();
        $this->assertStringContainsString('Fewer people', $get($ann, 'feed', $post($ann, ['scope' => 'household', 'scope_ref' => (string) Str::uuid()]))->assertOk()->json('notes.0'));
        // An article goes out as its title, its summary and its address, once it is published for everyone.
        $article = ['kind' => 'article', 'title' => 'On boats', 'summary' => 'A short look.', 'article_slug' => 'on-boats', 'article_scope' => 'public', 'body' => 'On boats'];
        $get($ann, 'feed', $post($ann, $article))->assertStatus(422);
        config(['app.url' => 'https://node.example.org']);
        $this->assertSame("On boats\n\nA short look.\n\nhttps://node.example.org/articles/on-boats-2", $get($ann, 'feed', $post($ann, ['article_slug' => 'on-boats-2', 'published_at' => now()] + $article))->assertOk()->json('source.text'));

        // An organization's post goes to the organization's accounts, by the word of a person who publishes for it.
        $org = $this->organization($ann, $bo);
        $theirs = $this->archived($org, [], [], 'organization');
        $get($bo, 'archive', $theirs)->assertNotFound();
        $this->assertSame([], $get($ann, 'archive', $theirs)->assertOk()->json('targets'));
        $this->postJson('/posts/repost', ['source' => 'archive', 'post' => $theirs, 'targets' => $this->to('mastodon')])->assertStatus(422);
        DB::table('outside_archive_posts')->where('id', $theirs)->update(['visibility' => 'public']);
        $get($bo, 'archive', $theirs)->assertNotFound(); // a reader is not a publisher
        $this->assertSame(0, DB::table('outside_posts')->count());
    }
}

class RepostsTestScopes extends \App\Services\Feed\LocalScopes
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
