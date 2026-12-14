<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Feed\LocalScopes;
use App\Services\Feed\ScopeReader;
use App\Services\Household\Households;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane feed-sources (W-0752): the feed by source.
 *
 * One source alone, two together, a source with a kind, leaving an organization, a place source at
 * one level of the residence chain, the person's last choice, the words for a quiet source, and a
 * query count that does not grow with the number of posts.
 *
 * Runs on the sqlite fixture connection with a minimal users table. Households are the real ones.
 * Organizations and places come from a test reader whose lists the test changes, the way a person
 * joins, leaves or moves.
 */
class FeedSourcesTest extends TestCase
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
        foreach (['feed_source_choices', 'feed_post_files', 'feed_circle_links', 'feed_remote_posts', 'feed_reports', 'feed_hides', 'feed_reactions', 'feed_posts', 'feed_circle_members', 'feed_circles', 'social_follows'] as $table) {
            Schema::dropIfExists($table);
        }
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_13_120000_create_households',
            '2026_12_18_140000_create_feed_posts', '2026_12_26_150000_create_post_files_and_reach', '2026_12_31_130000_add_post_kinds',
            '2026_12_31_140000_create_feed_source_choices'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The follow table of the profile pages, in the shape of the baseline schema.
        Schema::create('social_follows', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('follower_user_id')->index();
            $t->string('target_type', 20);
            $t->uuid('target_id')->index();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        FeedSourcesTestScopes::$organizations = [];
        FeedSourcesTestScopes::$places = [];
        $this->app->instance(ScopeReader::class, new FeedSourcesTestScopes);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** Writes a post row directly. $minutesAgo sets its time, so the order is known. */
    private function seedRows(User $by, string $body, string $scope, ?string $ref = null, int $minutesAgo = 1, string $kind = 'text'): string
    {
        $id = (string) Str::uuid();
        $at = now()->subMinutes($minutesAgo);
        DB::table('feed_posts')->insert(['id' => $id, 'author_id' => (string) $by->id, 'parent_id' => null, 'scope' => $scope, 'scope_ref' => $ref,
            'body' => $body, 'kind' => $kind, 'created_at' => $at, 'updated_at' => $at]);

        return $id;
    }

    private function joinOrganization(User $u, string $orgId, string $name): void
    {
        FeedSourcesTestScopes::$organizations[(string) $u->id][$orgId] = $name;
    }

    private function circle(User $owner, string $name, User ...$members): string
    {
        $id = (string) Str::uuid();
        DB::table('feed_circles')->insert(['id' => $id, 'owner_id' => (string) $owner->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $m) {
            DB::table('feed_circle_members')->insert(['id' => (string) Str::uuid(), 'circle_id' => $id, 'user_id' => (string) $m->id, 'created_at' => now()]);
        }

        return $id;
    }

    /** The answer of the feed for these sources, and an optional view of the page. */
    private function feedFor(User $reader, string $source, ?string $kind = null): array
    {
        $q = '/posts/feed?limit=50&source='.urlencode($source).($kind !== null ? '&kind='.$kind : '');

        return $this->actingAs($reader)->getJson($q)->assertOk()->json();
    }

    private function bodies(array $answer): array
    {
        return array_column($answer['data'], 'body');
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    public function test_one_source_alone_shows_only_its_posts(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $org = (string) Str::uuid();
        $this->joinOrganization($ann, $org, 'Garden Club');
        $this->joinOrganization($ben, $org, 'Garden Club');

        $this->seedRows($ben, 'Club meeting on Friday', 'organization', $org, 3);
        $this->seedRows($ben, 'Hello everyone', 'public', null, 2);

        $answer = $this->feedFor($ann, "organization:$org");
        $this->assertSame(['Club meeting on Friday'], $this->bodies($answer));
        $this->assertSame(["organization:$org"], $answer['data'][0]['sources']);
        $this->assertSame(["organization:$org"], $answer['sources']);

        $this->assertSame(['Hello everyone'], $this->bodies($this->feedFor($ann, 'public')));
        // With no source the feed is the whole home feed, as before.
        $this->assertSame(['Hello everyone', 'Club meeting on Friday'], array_column($this->actingAs($ann)->getJson('/posts/feed?limit=50')->assertOk()->json('data'), 'body'));
    }

    public function test_two_sources_together_and_a_circle_of_friends(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $friends = $this->circle($ann, 'Old friends', $ben);
        $home = (string) app(Households::class)->home((string) $ann->id)->id;

        $this->seedRows($ben, 'Ben says hi', 'public', null, 5);
        $this->seedRows($cy, 'Cy says hi', 'public', null, 4);
        $this->seedRows($ann, 'Dinner at seven', 'household', $home, 3);
        $this->seedRows($ann, 'Note to old friends', 'circle', $friends, 2);
        $this->seedRows($dee, 'Dee writes for the club', 'public', null, 1);
        DB::table('social_follows')->insert(['id' => (string) Str::uuid(), 'follower_user_id' => (string) $ann->id, 'target_type' => 'user', 'target_id' => (string) $dee->id, 'created_at' => now(), 'updated_at' => now()]);

        // The circle reads the posts of its people and the owner's own posts to it. Not a stranger's post.
        $this->assertSame(['Note to old friends', 'Ben says hi'], $this->bodies($this->feedFor($ann, "circle:$friends")));
        $this->assertSame(['Dee writes for the club'], $this->bodies($this->feedFor($ann, 'following')));

        $two = $this->feedFor($ann, "household:$home,circle:$friends");
        $this->assertSame(['Note to old friends', 'Dinner at seven', 'Ben says hi'], $this->bodies($two));
        $this->assertSame(["household:$home"], $two['data'][1]['sources']);
        $this->assertSame(["circle:$friends"], $two['data'][2]['sources']);

        // Ben is taken out of the circle: his posts leave the circle source at the next read.
        $this->actingAs($ann)->deleteJson("/posts/circles/$friends/members/{$ben->id}")->assertOk();
        $this->assertSame(['Note to old friends'], $this->bodies($this->feedFor($ann, "circle:$friends")));
    }

    public function test_a_source_combines_with_the_kind_of_post(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $org = (string) Str::uuid();
        $this->joinOrganization($ann, $org, 'Garden Club');

        $this->seedRows($ben, 'Club pictures', 'organization', $org, 4, 'pictures');
        $this->seedRows($ben, 'Club words', 'organization', $org, 3, 'text');
        $this->seedRows($ben, 'Public pictures', 'public', null, 2, 'pictures');

        $this->assertSame(['Club pictures'], $this->bodies($this->feedFor($ann, "organization:$org", 'pictures')));
        $this->assertSame(['Public pictures', 'Club pictures'], $this->bodies($this->feedFor($ann, "organization:$org,public", 'pictures')));
        $this->assertSame(['Club words'], $this->bodies($this->feedFor($ann, "organization:$org", 'text')));
    }

    public function test_a_person_who_leaves_an_organization_stops_seeing_its_member_posts_at_once(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $org = (string) Str::uuid();
        $this->joinOrganization($ann, $org, 'Garden Club');
        $this->seedRows($ben, 'Members only', 'organization', $org, 2);

        $this->assertSame(['Members only'], $this->bodies($this->feedFor($ann, "organization:$org")));
        $this->actingAs($ann)->putJson('/posts/sources', ['sources' => ["organization:$org", 'public'], 'view' => 'all'])->assertOk();

        // Ann leaves. The very next read answers without the post, from the source and from the home feed.
        unset(FeedSourcesTestScopes::$organizations[(string) $ann->id][$org]);
        $after = $this->feedFor($ann, "organization:$org");
        $this->assertSame([], $after['data']);
        $this->assertSame(["organization:$org"], $after['dropped']);
        $this->assertNotContains('Members only', array_column($this->actingAs($ann)->getJson('/posts/feed?limit=50')->assertOk()->json('data'), 'body'));

        // The kept choice no longer names the organization, and its chip is gone.
        $list = $this->actingAs($ann)->getJson('/posts/sources')->assertOk()->json();
        $this->assertSame(['public'], $list['choice']['sources']);
        $this->assertNotContains("organization:$org", array_column($list['data'], 'key'));
    }

    public function test_a_place_source_shows_its_own_level_and_not_a_sibling_place(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $region = (string) Str::uuid();
        $townA = (string) Str::uuid();
        $townB = (string) Str::uuid();
        // Ann resides in Town A, and so in its region. Ben resides in Town B of the same region.
        FeedSourcesTestScopes::$places[(string) $ann->id] = [$region => 'North Region', $townA => 'Town A'];
        FeedSourcesTestScopes::$places[(string) $ben->id] = [$region => 'North Region', $townB => 'Town B'];

        $this->seedRows($ben, 'Region news', 'community', $region, 3);
        $this->seedRows($ann, 'Town A market', 'community', $townA, 2);
        $this->seedRows($ben, 'Town B market', 'community', $townB, 1);

        $this->assertSame(['Town A market'], $this->bodies($this->feedFor($ann, "place:$townA")));
        $this->assertSame(['Region news'], $this->bodies($this->feedFor($ann, "place:$region")));
        // A place the person does not reside in is not a source of theirs.
        $this->assertSame(["place:$townB"], $this->feedFor($ann, "place:$townB")['dropped']);

        // Each level is a chip with the place's name.
        $chips = collect($this->actingAs($ann)->getJson('/posts/sources')->assertOk()->json('data'))->where('type', 'place')->pluck('name')->sort()->values()->all();
        $this->assertSame(['North Region', 'Town A'], $chips);

        // Ann moves to Town B. The next read follows the move.
        FeedSourcesTestScopes::$places[(string) $ann->id] = [$region => 'North Region', $townB => 'Town B'];
        $this->assertSame(['Town B market'], $this->bodies($this->feedFor($ann, "place:$townB")));
        $this->assertSame(["place:$townA"], $this->feedFor($ann, "place:$townA")['dropped']);
    }

    public function test_the_choice_is_kept_and_a_quiet_source_says_so(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $org = (string) Str::uuid();
        $this->joinOrganization($ann, $org, 'Garden Club');
        $this->seedRows($ben, 'An old club post', 'organization', $org, 60 * 24 * 30);
        $this->seedRows($ben, 'Fresh public post', 'public', null, 5);

        $this->actingAs($ann)->putJson('/posts/sources', ['sources' => ["organization:$org", 'public', 'circle:'.Str::uuid()], 'view' => 'pictures'])
            ->assertOk()->assertJsonPath('choice.sources', ["organization:$org", 'public'])->assertJsonPath('choice.view', 'pictures');
        $this->actingAs($ann)->getJson('/posts/sources')->assertOk()->assertJsonPath('choice.view', 'pictures');

        $answer = $this->feedFor($ann, "organization:$org,public");
        $this->assertSame(["organization:$org"], $answer['quiet']);
        $this->assertSame(['Fresh public post', 'An old club post'], $this->bodies($answer));
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_posts(): void
    {
        $ann = $this->person('ann@example.test');
        $ben = $this->person('ben@example.test');
        $org = (string) Str::uuid();
        $this->joinOrganization($ann, $org, 'Garden Club');
        $friends = $this->circle($ann, 'Friends', $ben);
        $source = "organization:$org,circle:$friends,following,public";
        $count = function () use ($ann, $source) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->feedFor($ann, $source);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };

        for ($i = 0; $i < 3; $i++) {
            $this->seedRows($ben, "Post $i", $i % 2 ? 'public' : 'organization', $i % 2 ? null : $org, 100 - $i);
        }
        $count(); // The first read fills the caches of the framework.
        $few = $count();
        for ($i = 3; $i < 30; $i++) {
            $this->seedRows($ben, "Post $i", $i % 2 ? 'public' : 'organization', $i % 2 ? null : $org, 100 - $i);
        }
        $this->assertSame($few, $count());
    }
}

/** Households are read from the fixture. Organizations and places are lists the test changes. */
class FeedSourcesTestScopes extends LocalScopes
{
    /** @var array<string, array<string, string>> person id => [organization id => name] */
    public static array $organizations = [];

    /** @var array<string, array<string, string>> person id => [place id => name] */
    public static array $places = [];

    public function organizations(string $userId): array
    {
        return self::$organizations[$userId] ?? [];
    }

    public function communities(string $userId): array
    {
        return self::$places[$userId] ?? [];
    }
}
