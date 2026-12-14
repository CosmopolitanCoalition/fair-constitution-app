<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Jobs\SendArticleMail;
use App\Mail\ArticleMailConfirm;
use App\Mail\NewArticleMail;
use App\Models\User;
use App\Services\Feed\ScopeReader;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane long-posts (W-0749): articles with the audience rules of posts, the blog block of a site,
 * followers, and new public articles by mail with a confirmed address. Runs on the sqlite fixture
 * connection with small hand-made users and organization tables.
 */
class LongPostsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['article_mail_sends', 'article_mail_readers', 'article_followers', 'feed_remote_posts', 'feed_circle_links', 'feed_post_files',
            'feed_reports', 'feed_hides', 'feed_reactions', 'feed_posts', 'feed_circle_members', 'feed_circles',
            'site_hosts', 'site_files', 'site_pages', 'sites', 'user_integrations', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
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
            $t->string('status')->default('active');
            $t->uuid('agent_user_id')->nullable();
            $t->uuid('parent_organization_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('org_memberships', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('organization_id');
            $t->uuid('user_id');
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
            $t->uuid('granted_by_user_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('user_integrations', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('provider', 24);
            $t->text('config')->nullable();
            $t->uuid('secret_id')->nullable();
            $t->boolean('enabled')->default(true);
            $t->string('last_status', 12)->nullable();
            $t->string('last_message', 200)->nullable();
            $t->timestampTz('last_checked_at')->nullable();
            $t->timestampsTz();
            $t->unique(['user_id', 'provider']);
        });
        foreach (['2026_12_18_140000_create_feed_posts', '2026_12_26_150000_create_post_files_and_reach', '2026_12_31_100000_create_sites', '2026_12_31_110000_create_long_posts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        LongPostsTestScopes::$households = [];
        $this->app->instance(ScopeReader::class, new LongPostsTestScopes);
        config(['mail.default' => 'array', 'mail.from.address' => 'node@example.test']);
    }

    private function person(string $email, ?string $display = null): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'display_name' => $display, 'email' => $email,
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function signOut(): void
    {
        app('auth')->forgetGuards();
    }

    /** Starts an article of the person, saves its words and blocks, and returns the editor data. */
    private function article(User $u, string $title, string $summary, array $extra = []): array
    {
        $a = $this->actingAs($u)->postJson('/settings/articles', ['writer_type' => 'user', 'writer_id' => $u->id, 'title' => $title])->assertOk()->json();
        $this->assertFalse($a['published']);

        return $this->actingAs($u)->putJson("/settings/articles/{$a['id']}", [
            'summary' => $summary,
            'blocks' => [
                ['kind' => 'heading', 'data' => ['text' => 'Why it works', 'level' => 2]],
                ['kind' => 'text', 'data' => ['source' => "Beans like **cold** nights.\n\nThey grow slowly."]],
                ['kind' => 'quote', 'data' => ['text' => 'Plant early, wait long.', 'source' => 'An old gardener']],
                ['kind' => 'divider', 'data' => []],
            ],
        ] + $extra)->assertOk()->json();
    }

    private function publishArticle(User $u, array $a): array
    {
        return $this->actingAs($u)->postJson("/settings/articles/{$a['id']}/publish")->assertOk()->assertJsonPath('published', true)->json();
    }

    /** A published site of the person with one blog block on its front page. */
    private function blogSite(User $u, string $slug): void
    {
        $id = $this->actingAs($u)->postJson('/settings/sites', ['owner_type' => 'user', 'owner_id' => $u->id, 'slug' => $slug, 'title' => 'Notes'])->assertOk()->json('id');
        $site = $this->actingAs($u)->getJson("/settings/sites/$id/data")->assertOk()->json();
        $this->actingAs($u)->putJson("/settings/sites/$id/pages/{$site['front_page_id']}", ['blocks' => [['kind' => 'blog', 'data' => ['title' => 'My articles', 'count' => 5]]]])->assertOk();
        $this->actingAs($u)->postJson("/settings/sites/$id/publish")->assertOk();
    }

    /** A reader asks for mail while signed out and opens the confirmation link. Returns the reader id. */
    private function confirmedReader(string $slug, string $email): string
    {
        $this->signOut();
        $this->post("/articles/$slug/mail", ['email' => $email])->assertRedirect("/articles/$slug");
        $confirm = Mail::sent(ArticleMailConfirm::class, fn ($m) => $m->hasTo($email))->last();
        $this->assertNotNull($confirm, 'A confirmation mail goes to the address.');
        $this->get($confirm->confirmUrl)->assertOk()->assertSee('Confirm my address');
        $this->post($confirm->confirmUrl)->assertOk()->assertSee('Your address is confirmed');

        return (string) DB::table('article_mail_readers')->whereNotNull('confirmed_at')->latest('updated_at')->value('id');
    }

    public function test_an_article_is_written_published_and_shows_on_the_blog_block_and_in_a_followers_feed(): void
    {
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $bob = $this->person('bob@example.test');
        $a = $this->article($ann, 'Beans in winter', 'How beans live through the cold.');
        $this->assertSame('/articles/beans-in-winter', $a['address']);

        // A draft is read by its author only.
        $this->actingAs($ann)->get('/articles/beans-in-winter')->assertOk()->assertSee('Draft. Only you read this');
        $this->actingAs($bob)->get('/articles/beans-in-winter')->assertNotFound();
        $this->signOut();
        $this->get('/articles/beans-in-winter')->assertNotFound();

        $this->actingAs($bob)->postJson('/settings/articles/follow', ['writer_type' => 'user', 'writer_id' => $ann->id])->assertOk()
            ->assertJsonPath('following.0.name', 'Ann Gardens');
        $this->publishArticle($ann, $a);

        // A signed-out visitor reads the public article. Every value is escaped and no script is loaded.
        $this->signOut();
        $page = $this->get('/articles/beans-in-winter')->assertOk()->assertSee('Beans in winter')->assertSee('By Ann Gardens')
            ->assertSee('Plant early, wait long.')->assertSee('An old gardener')->assertSee('<strong>cold</strong>', false)
            ->assertDontSee('(edited');
        $this->assertStringContainsString("script-src 'none'", (string) $page->headers->get('Content-Security-Policy'));

        // The blog block of the writer's site lists it, with a link to the article page.
        $this->blogSite($ann, 'ann-notes');
        $this->signOut();
        $this->get('/site/ann-notes')->assertOk()->assertSee('My articles')->assertSee('Beans in winter')
            ->assertSee('/articles/beans-in-winter', false)->assertSee('How beans live through the cold.');

        // The follower sees it on the articles page and in the home feed.
        $this->actingAs($bob)->getJson('/settings/articles/following')->assertOk()
            ->assertJsonPath('articles.0.title', 'Beans in winter')->assertJsonPath('articles.0.writer', 'Ann Gardens');
        $feed = $this->actingAs($bob)->getJson('/posts/feed')->assertOk()->json('data');
        $this->assertSame('Beans in winter', collect($feed)->firstWhere('id', $a['id'])['article']['title'] ?? null);

        // The writer sees the count and the names of the followers on this node.
        $this->actingAs($ann)->getJson('/settings/articles/followers?writer_type=user&writer_id='.$ann->id)->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('people.0.name', 'Bob');
        $this->actingAs($bob)->getJson('/settings/articles/followers?writer_type=user&writer_id='.$ann->id)->assertNotFound();

        // Unpublished, the article is gone for every reader but its author.
        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/unpublish")->assertOk()->assertJsonPath('published', false);
        $this->signOut();
        $this->get('/articles/beans-in-winter')->assertNotFound();
        $this->get('/site/ann-notes')->assertOk()->assertDontSee('Beans in winter');
        $this->actingAs($bob)->getJson('/settings/articles/following')->assertOk()->assertJsonCount(0, 'articles');
    }

    public function test_a_household_only_article_is_not_on_the_public_blog(): void
    {
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $cat = $this->person('cat@example.test');
        $dan = $this->person('dan@example.test');
        $home = (string) Str::uuid();
        LongPostsTestScopes::$households = [(string) $ann->id => [$home => 'Home'], (string) $cat->id => [$home => 'Home']];

        $a = $this->article($ann, 'Family plans', 'Only for the house.', ['scope' => 'household', 'scope_ref' => $home]);
        $this->assertSame('household', $a['scope']);
        $this->publishArticle($ann, $a);
        $this->blogSite($ann, 'ann-notes');

        $this->signOut();
        $this->get('/site/ann-notes')->assertOk()->assertDontSee('Family plans')->assertSee('No articles yet.');
        $this->get('/articles/family-plans')->assertNotFound();
        $this->actingAs($dan)->get('/articles/family-plans')->assertNotFound();
        $this->actingAs($cat)->get('/articles/family-plans')->assertOk()->assertSee('Family plans')->assertDontSee('New articles by mail');

        // A person outside the household cannot be the audience, and a published article cannot reach more people.
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['scope' => 'public'])->assertStatus(422);
        $other = $this->article($ann, 'Second plan', 'More.');
        $this->actingAs($ann)->putJson("/settings/articles/{$other['id']}", ['scope' => 'household', 'scope_ref' => (string) Str::uuid()])->assertStatus(422);
    }

    public function test_a_confirmed_reader_gets_one_mail_with_an_unsubscribe_link_and_an_unconfirmed_address_gets_nothing(): void
    {
        Mail::fake();
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $first = $this->publishArticle($ann, $this->article($ann, 'Beans in winter', 'How beans live.'));

        $this->signOut();
        $this->get('/articles/beans-in-winter')->assertOk()->assertSee('New articles by mail')->assertDontSee('Mail is not available');
        $readerId = $this->confirmedReader('beans-in-winter', 'reader@example.test');
        // A second address asks and never confirms.
        $this->post('/articles/beans-in-winter/mail', ['email' => 'quiet@example.test'])->assertRedirect('/articles/beans-in-winter');
        $this->assertSame(2, DB::table('article_mail_readers')->count());
        // The first article was published before the readers asked, so it is not mailed.
        $this->assertSame(0, DB::table('article_mail_sends')->where('post_id', $first['id'])->count());

        $second = $this->article($ann, 'Peas in spring', 'Peas want the sun.');
        $this->assertTrue($this->publishArticle($ann, $second)['mail_queued']);

        $sends = DB::table('article_mail_sends')->where('post_id', $second['id'])->get();
        $this->assertCount(1, $sends);
        $this->assertSame($readerId, (string) $sends[0]->reader_id);
        $this->assertSame('sent', $sends[0]->status);
        Mail::assertSent(NewArticleMail::class, 1);
        Mail::assertSent(NewArticleMail::class, fn ($m) => $m->hasTo('reader@example.test')
            && str_contains($m->unsubscribeUrl, '/article-mail/'.$readerId.'/stop') && str_contains($m->articleUrl, '/articles/peas-in-spring'));
        Mail::assertNotSent(NewArticleMail::class, fn ($m) => $m->hasTo('quiet@example.test'));

        // The text of the mail carries the unsubscribe link.
        $mail = Mail::sent(NewArticleMail::class)->first();
        $text = view('mail.article-new', ['writer' => $mail->writer, 'articleTitle' => $mail->articleTitle, 'summary' => $mail->summary,
            'articleUrl' => $mail->articleUrl, 'unsubscribeUrl' => $mail->unsubscribeUrl])->render();
        $this->assertStringContainsString($mail->unsubscribeUrl, $text);

        // Publishing again after an unpublish mails nobody a second time.
        $this->actingAs($ann)->postJson("/settings/articles/{$second['id']}/unpublish")->assertOk();
        $this->publishArticle($ann, $second);
        Mail::assertSent(NewArticleMail::class, 1);
    }

    public function test_unsubscribe_stops_mail(): void
    {
        Mail::fake();
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $this->publishArticle($ann, $this->article($ann, 'Beans in winter', 'How beans live.'));
        $this->confirmedReader('beans-in-winter', 'reader@example.test');
        $this->publishArticle($ann, $this->article($ann, 'Peas in spring', 'Peas want the sun.'));
        $mail = Mail::sent(NewArticleMail::class)->first();

        $this->signOut();
        $this->get($mail->unsubscribeUrl)->assertOk()->assertSee('The mail is stopped');
        $row = DB::table('article_mail_readers')->first();
        $this->assertNotNull($row->unsubscribed_at);
        $this->assertSame('', (string) $row->email);
        // A link with a changed signature does nothing.
        $this->get(preg_replace('/signature=[0-9a-f]+/', 'signature=0', $mail->unsubscribeUrl))->assertForbidden();

        $this->publishArticle($ann, $this->article($ann, 'Corn in summer', 'Corn is tall.'));
        Mail::assertSent(NewArticleMail::class, 1);
    }

    public function test_the_writer_cannot_read_a_mail_readers_address(): void
    {
        Mail::fake();
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $this->publishArticle($ann, $this->article($ann, 'Beans in winter', 'How beans live.'));
        $this->confirmedReader('beans-in-winter', 'reader@example.test');

        $followers = $this->actingAs($ann)->getJson('/settings/articles/followers?writer_type=user&writer_id='.$ann->id)->assertOk()
            ->assertJsonPath('mail_readers', 1)->assertJsonPath('count', 0);
        $this->assertStringNotContainsString('reader@example.test', $followers->getContent());
        $this->assertStringNotContainsString('reader@example.test', $this->actingAs($ann)->getJson('/settings/articles/data')->assertOk()->getContent());
        $this->assertStringNotContainsString('reader@example.test', $this->actingAs($ann)->get('/articles/beans-in-winter')->assertOk()->getContent());
        // The address is not stored as plain text.
        $this->assertStringNotContainsString('reader@example.test', (string) DB::table('article_mail_readers')->value('email'));
    }

    public function test_with_no_mail_line_the_page_says_so_and_nothing_is_queued(): void
    {
        config(['mail.default' => 'log']);
        Mail::fake();
        Queue::fake();
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $a = $this->publishArticle($ann, $this->article($ann, 'Beans in winter', 'How beans live.'));
        $this->assertFalse($a['mail_queued']);

        $this->signOut();
        $this->get('/articles/beans-in-winter')->assertOk()->assertSee('Mail is not available on this node.')->assertDontSee('Ask for mail');
        $this->post('/articles/beans-in-winter/mail', ['email' => 'reader@example.test'])->assertRedirect('/articles/beans-in-winter');
        $this->assertSame(0, DB::table('article_mail_readers')->count());
        $this->assertNull(DB::table('feed_posts')->where('id', $a['id'])->value('mail_queued_at'));
        Queue::assertNotPushed(SendArticleMail::class);
        Mail::assertNothingSent();
        $this->actingAs($ann)->getJson('/settings/articles/data')->assertOk()->assertJsonPath('mail_available', false);
    }

    public function test_an_edit_shows_the_edited_mark(): void
    {
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $bob = $this->person('bob@example.test');
        $a = $this->publishArticle($ann, $this->article($ann, 'Beans in winter', 'How beans live.'));
        $this->assertNull($a['edited_at']);

        // A save that changes nothing is no edit.
        $same = $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['title' => 'Beans in winter', 'summary' => 'How beans live.', 'blocks' => $a['blocks']])->assertOk()->json();
        $this->assertNull($same['edited_at']);
        $this->signOut();
        $this->get('/articles/beans-in-winter')->assertOk()->assertDontSee('(edited');

        $edited = $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['summary' => 'How beans live through a hard winter.'])->assertOk()->json();
        $this->assertNotNull($edited['edited_at']);
        $this->signOut();
        $this->get('/articles/beans-in-winter')->assertOk()->assertSee('(edited')->assertSee('How beans live through a hard winter.');
        $feed = $this->actingAs($bob)->getJson('/posts/feed')->assertOk()->json('data');
        $this->assertTrue(collect($feed)->firstWhere('id', $a['id'])['article']['edited'] ?? false);
        // A draft that is changed before its first publish carries no edited mark.
        $draft = $this->article($ann, 'Peas in spring', 'Peas want the sun.');
        $this->assertNull($draft['edited_at']);
    }

    public function test_an_article_refuses_a_block_kind_it_does_not_use_and_a_picture_from_elsewhere(): void
    {
        $ann = $this->person('ann@example.test');
        $a = $this->article($ann, 'Beans in winter', 'How beans live.');
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['blocks' => [['kind' => 'button', 'data' => ['label' => 'Go', 'href' => 'https://example.org']]]])->assertStatus(422);
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['blocks' => [['kind' => 'picture', 'data' => ['file' => (string) Str::uuid(), 'alt' => '']]]])
            ->assertStatus(422)->assertJsonPath('message', 'Block 1: That picture is not in this article. Add it to the article first.');
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['cover_file_id' => (string) Str::uuid()])->assertStatus(422);
        // Another person cannot open or change the article.
        $bob = $this->person('bob@example.test');
        $this->actingAs($bob)->getJson("/settings/articles/{$a['id']}")->assertNotFound();
        $this->actingAs($bob)->putJson("/settings/articles/{$a['id']}", ['title' => 'Mine now'])->assertNotFound();
    }
}

/** The groups of each person, set by the test. */
class LongPostsTestScopes implements ScopeReader
{
    /** @var array<string, array<string, string>> user id => [household id => name] */
    public static array $households = [];

    public function households(string $userId, bool $writable = false): array
    {
        return self::$households[$userId] ?? [];
    }

    public function organizations(string $userId): array
    {
        return [];
    }

    public function communities(string $userId): array
    {
        return [];
    }

    public function stewards(string $userId, string $scope, string $ref): bool
    {
        return false;
    }
}
