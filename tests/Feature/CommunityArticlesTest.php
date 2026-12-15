<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Articles\CommunityArticles;
use App\Services\Feed\CommunityGate;
use App\Services\Feed\ScopeReader;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane age-and-article (W-0749, operator ruling 2026-12-14, article-community): a person publishes
 * their own article to a community they belong to. Before the publish the person confirms. After
 * it the article is filed in the community's public square and is fixed: the server refuses an
 * edit, an unpublish and a delete. An article to any other audience stays editable. Runs on the
 * sqlite fixture connection. The communities come from a stand-in reader and the community door
 * is a stand-in that records each filing.
 */
class CommunityArticlesTest extends TestCase
{
    private CommunityArticlesTestGate $gate;

    private string $town;

    private string $other;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['article_mail_sends', 'article_mail_readers', 'article_followers', 'feed_remote_posts', 'feed_circle_links', 'feed_post_files',
            'feed_reports', 'feed_hides', 'feed_reactions', 'feed_posts', 'feed_circle_members', 'feed_circles',
            'site_hosts', 'site_files', 'site_pages', 'sites', 'user_integrations', 'org_staff_grants', 'org_memberships', 'organizations', 'jurisdictions', 'users'] as $table) {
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
            $t->uuid('jurisdiction_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        // The registered place of an organization is a jurisdiction: the community its articles may go to.
        Schema::create('jurisdictions', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->uuid('parent_id')->nullable();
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
        foreach (['2026_12_18_140000_create_feed_posts', '2026_12_26_150000_create_post_files_and_reach', '2026_12_31_100000_create_sites',
            '2026_12_31_110000_create_long_posts', '2027_01_08_120000_add_community_fixed_to_feed_posts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Storage::fake('local');
        Queue::fake();
        config(['mail.default' => 'array', 'mail.from.address' => 'node@example.test']);

        $this->town = (string) Str::uuid();
        $this->other = (string) Str::uuid();
        CommunityArticlesTestScopes::$communities = [];
        CommunityArticlesTestScopes::$households = [];
        $this->app->instance(ScopeReader::class, new CommunityArticlesTestScopes);
        $this->gate = new CommunityArticlesTestGate;
        $this->app->instance(CommunityGate::class, $this->gate);
    }

    private function person(string $email, ?string $display = null): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'display_name' => $display, 'email' => $email,
            'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Makes the person a member of the town community. */
    private function inTown(User $u): void
    {
        CommunityArticlesTestScopes::$communities[(string) $u->id] = [$this->town => 'Riverside'];
    }

    /** Starts an article of the person with a summary and one block. Returns the editor data. */
    private function article(User $u, string $title, array $extra = []): array
    {
        $a = $this->actingAs($u)->postJson('/settings/articles', ['writer_type' => 'user', 'writer_id' => $u->id, 'title' => $title])->assertOk()->json();

        return $this->actingAs($u)->putJson("/settings/articles/{$a['id']}", [
            'summary' => 'A short summary.',
            'blocks' => [['kind' => 'text', 'data' => ['source' => 'The body of the article.']]],
        ] + $extra)->assertOk()->json();
    }

    /** Every change the server must refuse for a fixed article. */
    private function assertRefusesChanges(User $u, string $id): void
    {
        $this->actingAs($u)->putJson("/settings/articles/$id", ['title' => 'A new title'])->assertStatus(422)
            ->assertJsonPath('message', CommunityArticles::FIXED);
        $this->actingAs($u)->putJson("/settings/articles/$id", ['scope' => 'public'])->assertStatus(422);
        $this->actingAs($u)->postJson("/settings/articles/$id/unpublish")->assertStatus(422)
            ->assertJsonPath('message', CommunityArticles::FIXED);
        $this->actingAs($u)->deleteJson("/settings/articles/$id")->assertStatus(422);
        // The posts routes refuse too: no smaller audience and no delete through the feed.
        $this->actingAs($u)->patchJson("/posts/$id", ['scope' => 'me'])->assertStatus(422);
        $this->actingAs($u)->deleteJson("/posts/$id")->assertStatus(422);

        $row = DB::table('feed_posts')->where('id', $id)->first();
        $this->assertNull($row->deleted_at);
        $this->assertNotSame('me', (string) $row->scope);
        $this->assertNotSame('A new title', (string) $row->title);
    }

    public function test_an_article_to_a_community_needs_a_confirmation_and_is_fixed_after_the_publish(): void
    {
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $bob = $this->person('bob@example.test');
        $this->inTown($ann);
        $this->inTown($bob);

        // The community is offered as an audience on the articles page.
        $this->actingAs($ann)->getJson('/settings/articles/data')->assertOk()
            ->assertJsonPath('audiences.communities.0.id', $this->town);

        $a = $this->article($ann, 'Market day', ['scope' => 'community', 'scope_ref' => $this->town]);
        $this->assertSame('community', $a['scope']);
        $this->assertFalse($a['fixed']);

        // Without the confirmation the server refuses, and nothing is filed.
        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/publish")->assertStatus(422)
            ->assertJsonPath('message', CommunityArticles::CONFIRM_FIRST);
        $this->assertSame([], $this->gate->filed);
        $this->assertSame('me', (string) DB::table('feed_posts')->where('id', $a['id'])->value('scope'));

        $done = $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/publish", ['confirm_fixed' => true])->assertOk()
            ->assertJsonPath('published', true)->assertJsonPath('fixed', true)->assertJsonPath('scope', 'community')->json();
        $this->assertFalse($done['mail_queued'], 'An article to a community is not mailed.');

        // It is filed in the community's public square, the title on the first line.
        $this->assertCount(1, $this->gate->filed);
        [$community, $body] = $this->gate->filed[0];
        $this->assertSame($this->town, $community);
        $this->assertStringStartsWith('Market day', $body);
        $this->assertStringContainsString('/articles/market-day', $body);
        $row = DB::table('feed_posts')->where('id', $a['id'])->first();
        $this->assertNotNull($row->civic_thread_id);
        $this->assertNotNull($row->community_fixed_at);
        $this->assertSame($this->town, (string) $row->community_fixed_ref);

        // The list shows it as fixed, and the server refuses every change.
        $mine = $this->actingAs($ann)->getJson('/settings/articles/data')->assertOk()->json('articles');
        $this->assertTrue(collect($mine)->firstWhere('id', $a['id'])['fixed']);
        $this->assertRefusesChanges($ann, $a['id']);

        // A member of the community reads it in the feed and on its page.
        $feed = $this->actingAs($bob)->getJson('/posts/feed')->assertOk()->json('data');
        $this->assertNotNull(collect($feed)->firstWhere('id', $a['id']));
        $this->actingAs($bob)->get('/articles/market-day')->assertOk()->assertSee('Market day');
    }

    public function test_a_person_outside_the_community_cannot_publish_to_it(): void
    {
        $ann = $this->person('ann@example.test');
        $cat = $this->person('cat@example.test');
        $this->inTown($ann);

        // Cat belongs to no community: the audience is refused as a draft choice and at the publish.
        $c = $this->article($cat, 'Not my town');
        $this->actingAs($cat)->putJson("/settings/articles/{$c['id']}", ['scope' => 'community', 'scope_ref' => $this->town])->assertStatus(422);
        $this->actingAs($cat)->postJson("/settings/articles/{$c['id']}/publish", ['scope' => 'community', 'scope_ref' => $this->town, 'confirm_fixed' => true])
            ->assertStatus(422);
        // Ann belongs to the town and not to the other community.
        $a = $this->article($ann, 'Elsewhere');
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['scope' => 'community', 'scope_ref' => $this->other])->assertStatus(422);
        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/publish", ['scope' => 'community', 'scope_ref' => $this->other, 'confirm_fixed' => true])
            ->assertStatus(422);

        // Nothing was filed and nothing was published.
        $this->assertSame([], $this->gate->filed);
        $this->assertSame(0, DB::table('feed_posts')->where('kind', 'article')->where('scope', '!=', 'me')->count());
    }

    public function test_an_article_to_a_household_stays_editable(): void
    {
        $ann = $this->person('ann@example.test');
        $this->inTown($ann);
        $home = (string) Str::uuid();
        CommunityArticlesTestScopes::$households = [(string) $ann->id => [$home => 'Home']];

        $a = $this->article($ann, 'Family plans', ['scope' => 'household', 'scope_ref' => $home]);
        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/publish")->assertOk()
            ->assertJsonPath('published', true)->assertJsonPath('fixed', false)->assertJsonPath('scope', 'household');

        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['title' => 'Family plans for spring'])->assertOk()
            ->assertJsonPath('title', 'Family plans for spring');
        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/unpublish")->assertOk()->assertJsonPath('published', false);
        // A published article cannot be moved to a community by a save: the publish with its confirmation does that.
        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/publish")->assertOk();
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['scope' => 'community', 'scope_ref' => $this->town])->assertStatus(422);
        $this->assertSame([], $this->gate->filed);
        $this->actingAs($ann)->deleteJson("/settings/articles/{$a['id']}")->assertOk();
    }

    public function test_an_article_published_elsewhere_goes_to_a_community_later_and_is_fixed_from_then(): void
    {
        $ann = $this->person('ann@example.test', 'Ann Gardens');
        $this->inTown($ann);
        $home = (string) Str::uuid();
        CommunityArticlesTestScopes::$households = [(string) $ann->id => [$home => 'Home']];

        // A public article: editable, then sent to the community. It keeps its public audience.
        $p = $this->article($ann, 'Open letter');
        $this->actingAs($ann)->postJson("/settings/articles/{$p['id']}/publish")->assertOk()->assertJsonPath('fixed', false);
        $this->actingAs($ann)->putJson("/settings/articles/{$p['id']}", ['summary' => 'A changed summary.'])->assertOk();
        $this->actingAs($ann)->postJson("/settings/articles/{$p['id']}/publish", ['scope' => 'community', 'scope_ref' => $this->town])->assertStatus(422)
            ->assertJsonPath('message', CommunityArticles::CONFIRM_FIRST);
        $this->actingAs($ann)->postJson("/settings/articles/{$p['id']}/publish", ['scope' => 'community', 'scope_ref' => $this->town, 'confirm_fixed' => true])
            ->assertOk()->assertJsonPath('fixed', true)->assertJsonPath('scope', 'public');
        $this->assertRefusesChanges($ann, $p['id']);
        $this->signOutHere();
        $this->get('/articles/open-letter')->assertOk()->assertSee('Open letter');

        // A household article moves to the community, so its members can read what the square links to.
        $h = $this->article($ann, 'Home news', ['scope' => 'household', 'scope_ref' => $home]);
        $this->actingAs($ann)->postJson("/settings/articles/{$h['id']}/publish")->assertOk();
        $this->actingAs($ann)->postJson("/settings/articles/{$h['id']}/publish", ['scope' => 'community', 'scope_ref' => $this->town, 'confirm_fixed' => true])
            ->assertOk()->assertJsonPath('fixed', true)->assertJsonPath('scope', 'community');
        $this->assertRefusesChanges($ann, $h['id']);

        // A second publish to a community is refused: the article is already fixed.
        $this->actingAs($ann)->postJson("/settings/articles/{$h['id']}/publish", ['scope' => 'community', 'scope_ref' => $this->town, 'confirm_fixed' => true])
            ->assertStatus(422);
        $this->assertCount(2, $this->gate->filed);
    }

    public function test_an_organization_article_goes_to_the_community_of_its_registered_place_by_an_authorized_person(): void
    {
        // Operator correction 2026-12-14: an organization's article may go to a community too, published by a
        // person authorized to act for the organization. The same warning and the same fixed rule apply.
        $agent = $this->person('agent@example.test');
        $staff = $this->person('staff@example.test');
        $stranger = $this->person('stranger@example.test');
        DB::table('jurisdictions')->insert([['id' => $this->town, 'name' => 'Riverside'], ['id' => $this->other, 'name' => 'Hilltop']]);
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'River Trust', 'status' => 'active', 'agent_user_id' => $agent->id,
            'jurisdiction_id' => $this->town, 'created_at' => now(), 'updated_at' => now()]);

        // The community offered is the organization's registered place. Nobody here belongs to a community as a person.
        $a = $this->actingAs($agent)->postJson('/settings/articles', ['writer_type' => 'organization', 'writer_id' => $org, 'title' => 'Town cleanup'])->assertOk()->json();
        $a = $this->actingAs($agent)->putJson("/settings/articles/{$a['id']}", [
            'summary' => 'Join us on Saturday.',
            'blocks' => [['kind' => 'text', 'data' => ['source' => 'Bring gloves.']]],
            'scope' => 'community', 'scope_ref' => $this->town,
        ])->assertOk()->assertJsonPath('scope', 'community')->assertJsonPath('communities.0.id', $this->town)->json();
        $this->assertCount(1, $a['communities']);
        // Another community is refused.
        $this->actingAs($agent)->putJson("/settings/articles/{$a['id']}", ['scope' => 'community', 'scope_ref' => $this->other])->assertStatus(422);

        // A person not authorized for the organization does not reach the article.
        $this->actingAs($stranger)->postJson("/settings/articles/{$a['id']}/publish", ['confirm_fixed' => true])->assertStatus(404);
        $this->assertSame([], $this->gate->filed);

        // A person the organization granted the profile task publishes it, after the same confirmation.
        DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $staff->id,
            'task' => 'profile', 'status' => 'active', 'granted_by_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($staff)->postJson("/settings/articles/{$a['id']}/publish")->assertStatus(422)
            ->assertJsonPath('message', CommunityArticles::CONFIRM_FIRST);
        $this->assertSame([], $this->gate->filed);
        $this->actingAs($staff)->postJson("/settings/articles/{$a['id']}/publish", ['confirm_fixed' => true])->assertOk()
            ->assertJsonPath('published', true)->assertJsonPath('fixed', true)->assertJsonPath('scope', 'community');

        // It is filed in the town's public square and carries the organization's name.
        $this->assertCount(1, $this->gate->filed);
        $this->assertSame($this->town, $this->gate->filed[0][0]);
        $row = DB::table('feed_posts')->where('id', $a['id'])->first();
        $this->assertSame('River Trust', (string) $row->author_display);
        $this->assertSame($this->town, (string) $row->community_fixed_ref);

        // Fixed after the publish, as a person's article.
        $this->assertRefusesChanges($agent, $a['id']);
    }

    public function test_a_refusal_of_the_community_door_leaves_the_article_unchanged(): void
    {
        $ann = $this->person('ann@example.test');
        $this->inTown($ann);
        $a = $this->article($ann, 'Refused', ['scope' => 'community', 'scope_ref' => $this->town]);
        $this->gate->refuse = true;

        $this->actingAs($ann)->postJson("/settings/articles/{$a['id']}/publish", ['confirm_fixed' => true])->assertStatus(422)
            ->assertJsonPath('message', 'The community refused this post.');
        $row = DB::table('feed_posts')->where('id', $a['id'])->first();
        $this->assertSame('me', (string) $row->scope);
        $this->assertNull($row->community_fixed_at);
        $this->actingAs($ann)->putJson("/settings/articles/{$a['id']}", ['title' => 'Still a draft'])->assertOk();
    }

    private function signOutHere(): void
    {
        app('auth')->forgetGuards();
    }
}

/** A stand-in reader of a person's groups: communities and households set by the test. */
class CommunityArticlesTestScopes implements ScopeReader
{
    /** @var array<string, array<string, string>> user id => [community id => name] */
    public static array $communities = [];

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
        return self::$communities[$userId] ?? [];
    }

    public function stewards(string $userId, string $scope, string $ref): bool
    {
        return false;
    }
}

/** A community door that records each filing and can refuse. */
class CommunityArticlesTestGate implements CommunityGate
{
    /** @var list<array{0: string, 1: string, 2: ?string}> community id, body, thread id */
    public array $filed = [];

    public bool $refuse = false;

    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        if ($this->refuse) {
            throw new ConstitutionalViolation('The community refused this post.', 'Art. I');
        }
        $this->filed[] = [$communityId, $body, $threadId];

        return ['thread_id' => (string) Str::uuid(), 'post_id' => (string) Str::uuid(), 'author_display' => 'Resident-test'];
    }
}
