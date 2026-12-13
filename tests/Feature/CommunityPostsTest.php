<?php

namespace Tests\Feature;

use App\Domain\Engine\ConstitutionalViolation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Feed\CommunityGate;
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
 * W-0541 - posts with a chosen audience: each audience, a smaller audience, replies, paging,
 * hide and report, and a person outside the audience who guesses an id.
 * Runs on the sqlite fixture connection with a minimal users table. Households are the real ones.
 * Organizations and communities come from a stand-in reader, and the community door is a stand-in
 * that records what was filed.
 */
class CommunityPostsTest extends TestCase
{
    private PostsTestGate $gate;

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
            '2026_12_18_140000_create_feed_posts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);

        PostsTestScopes::$organizations = [];
        PostsTestScopes::$communities = [];
        PostsTestScopes::$managers = [];
        $this->app->instance(ScopeReader::class, new PostsTestScopes);
        $this->gate = new PostsTestGate;
        $this->app->instance(CommunityGate::class, $this->gate);
    }

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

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

    /** Writes a post as $by and returns its id. */
    private function write(User $by, string $body, string $scope, ?string $ref = null): string
    {
        return (string) $this->actingAs($by)->postJson('/posts', ['body' => $body, 'scope' => $scope, 'scope_ref' => $ref])->assertCreated()->json('post.id');
    }

    /** The bodies in the person's home feed. */
    private function feedOf(User $reader): array
    {
        return array_column($this->actingAs($reader)->getJson('/posts/feed?limit=50')->assertOk()->json('data'), 'body');
    }

    public function test_each_audience_reads_its_own_posts_and_an_outsider_reads_none_by_id(): void
    {
        [$ann, $bo, $cy, $dee] = [$this->person('ann@example.test'), $this->person('bo@example.test'), $this->person('cy@example.test'), $this->person('dee@example.test')];
        $home = $this->household($ann, $bo);
        [$org, $town] = [(string) Str::uuid(), (string) Str::uuid()];
        PostsTestScopes::$organizations = [(string) $ann->id => [$org => 'Chess club'], (string) $bo->id => [$org => 'Chess club']];
        PostsTestScopes::$communities = [(string) $ann->id => [$town => 'Old Town'], (string) $cy->id => [$town => 'Old Town']];
        $circle = (string) $this->actingAs($ann)->postJson('/posts/circles', ['name' => 'Close friends'])->assertOk()->json('data.0.id');
        $this->actingAs($ann)->postJson("/posts/circles/$circle/members", ['email' => 'nobody@example.test'])->assertStatus(422);
        $this->actingAs($ann)->postJson("/posts/circles/$circle/members", ['email' => $cy->email])->assertOk()->assertJsonPath('data.0.members.0.name', 'Cy');

        $ids = [
            'me' => $this->write($ann, 'for me', 'me'),
            'household' => $this->write($ann, 'for home', 'household', $home),
            'organization' => $this->write($ann, 'for the club', 'organization', $org),
            'circle' => $this->write($ann, 'for friends', 'circle', $circle),
            'community' => $this->write($ann, 'for the town', 'community', $town),
            'public' => $this->write($ann, 'for everyone', 'public'),
        ];

        // Only the community post passed the community door. Private audiences file nothing.
        $this->assertCount(1, $this->gate->filed);
        $this->assertSame([$town, 'for the town', null], $this->gate->filed[0]);

        $this->assertEqualsCanonicalizing(['for me', 'for home', 'for the club', 'for friends', 'for the town', 'for everyone'], $this->feedOf($ann));
        $this->assertEqualsCanonicalizing(['for home', 'for the club', 'for everyone'], $this->feedOf($bo));
        $this->assertEqualsCanonicalizing(['for friends', 'for the town', 'for everyone'], $this->feedOf($cy));
        $this->assertSame(['for everyone'], $this->feedOf($dee));

        // A person outside the audience who knows the id gets "not found". The community's commons is open.
        foreach (['me', 'household', 'organization', 'circle'] as $scope) {
            $this->actingAs($dee)->getJson("/posts/{$ids[$scope]}")->assertNotFound();
            $this->actingAs($dee)->postJson("/posts/{$ids[$scope]}/replies", ['body' => 'hello'])->assertNotFound();
            $this->actingAs($dee)->postJson("/posts/{$ids[$scope]}/react", ['kind' => 'like'])->assertNotFound();
            $this->actingAs($dee)->postJson("/posts/{$ids[$scope]}/hide")->assertNotFound();
            $this->actingAs($dee)->postJson("/posts/{$ids[$scope]}/report", ['reason' => 'x'])->assertNotFound();
        }
        $this->actingAs($dee)->getJson("/posts/{$ids['public']}")->assertOk()->assertJsonPath('post.body', 'for everyone');
        $this->actingAs($dee)->getJson("/posts/{$ids['community']}")->assertOk();
        $this->actingAs($bo)->getJson("/posts/{$ids['household']}")->assertOk()->assertJsonPath('post.scope_name', 'Ann household');
        $this->actingAs($bo)->getJson("/posts/{$ids['circle']}")->assertNotFound();
        // The name of a circle is shown to the person who made it only.
        $this->actingAs($cy)->getJson("/posts/{$ids['circle']}")->assertOk()->assertJsonPath('post.scope_name', null);
        $this->actingAs($ann)->getJson("/posts/{$ids['circle']}")->assertOk()->assertJsonPath('post.scope_name', 'Close friends');

        // Nobody posts to a group they are not in, or to another person's circle.
        $this->actingAs($dee)->postJson('/posts', ['body' => 'x', 'scope' => 'household', 'scope_ref' => $home])->assertStatus(422);
        $this->actingAs($dee)->postJson('/posts', ['body' => 'x', 'scope' => 'organization', 'scope_ref' => $org])->assertStatus(422);
        $this->actingAs($cy)->postJson('/posts', ['body' => 'x', 'scope' => 'circle', 'scope_ref' => $circle])->assertStatus(422);
        $this->actingAs($cy)->postJson('/posts', ['body' => 'x', 'scope' => 'nowhere'])->assertStatus(422);

        // A person removed from the circle stops reading its posts.
        $this->actingAs($ann)->deleteJson("/posts/circles/$circle/members/{$cy->id}")->assertOk();
        $this->actingAs($cy)->getJson("/posts/{$ids['circle']}")->assertNotFound();
        $this->assertNotContains('for friends', $this->feedOf($cy));
    }

    public function test_a_refused_community_filing_writes_no_post(): void
    {
        $ann = $this->person('ann@example.test');
        $this->gate->refuse = true;
        $this->actingAs($ann)->postJson('/posts', ['body' => 'hello town', 'scope' => 'community', 'scope_ref' => (string) Str::uuid()])->assertStatus(422);
        $this->assertSame(0, DB::table('feed_posts')->count());
    }

    public function test_the_author_makes_the_audience_smaller_and_never_larger(): void
    {
        [$ann, $bo, $cy] = [$this->person('ann@example.test'), $this->person('bo@example.test'), $this->person('cy@example.test')];
        $home = $this->household($ann, $bo);
        $id = $this->write($ann, 'news', 'public');
        $this->actingAs($cy)->postJson("/posts/$id/replies", ['body' => 'nice'])->assertCreated();

        // Only the author changes the audience.
        $this->actingAs($bo)->patchJson("/posts/$id", ['scope' => 'me'])->assertNotFound();
        // A post is never moved into a community, and never into a household the author is not in.
        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'community', 'scope_ref' => (string) Str::uuid()])->assertStatus(422);
        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'household', 'scope_ref' => (string) Str::uuid()])->assertStatus(422);

        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'household', 'scope_ref' => $home])->assertOk()->assertJsonPath('post.scope', 'household');
        $this->actingAs($bo)->getJson("/posts/$id")->assertOk();
        $this->actingAs($cy)->getJson("/posts/$id")->assertNotFound();
        $this->assertNotContains('news', $this->feedOf($cy));
        // The reply went with the post.
        $this->assertSame(['household'], DB::table('feed_posts')->where('parent_id', $id)->pluck('scope')->all());

        // Wider, or as wide, is refused.
        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'public'])->assertStatus(422);
        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'household', 'scope_ref' => $home])->assertStatus(422);
        $this->assertSame('household', DB::table('feed_posts')->where('id', $id)->value('scope'));

        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'me'])->assertOk();
        $this->actingAs($bo)->getJson("/posts/$id")->assertNotFound();
        $this->assertSame(['news'], $this->feedOf($ann));
        $this->assertSame(0, count($this->gate->filed));
    }

    public function test_a_reply_and_a_reaction_have_the_audience_of_the_post(): void
    {
        [$ann, $bo, $dee] = [$this->person('ann@example.test'), $this->person('bo@example.test'), $this->person('dee@example.test')];
        $home = $this->household($ann, $bo);
        $id = $this->write($ann, 'dinner at six', 'household', $home);

        // A reply cannot ask for a wider audience than its post.
        $this->actingAs($bo)->postJson("/posts/$id/replies", ['body' => 'ok', 'scope' => 'public'])->assertStatus(422);
        $this->assertSame(0, DB::table('feed_posts')->whereNotNull('parent_id')->count());
        $thread = $this->actingAs($bo)->postJson("/posts/$id/replies", ['body' => 'ok'])->assertCreated()->json();
        $reply = (string) $thread['replies'][0]['id'];
        $this->assertSame('household', DB::table('feed_posts')->where('id', $reply)->value('scope'));
        $this->assertSame($home, (string) DB::table('feed_posts')->where('id', $reply)->value('scope_ref'));
        // A reply is not a post of the feed.
        $this->assertSame(['dinner at six'], $this->feedOf($bo));

        // The outsider reads neither the reply nor a reaction on it.
        $this->actingAs($dee)->getJson("/posts/$reply")->assertNotFound();
        $this->actingAs($dee)->postJson("/posts/$reply/react", ['kind' => 'like'])->assertNotFound();
        $this->actingAs($bo)->postJson("/posts/$id/react", ['kind' => 'shout'])->assertStatus(422);
        $this->actingAs($bo)->postJson("/posts/$id/react", ['kind' => 'like'])->assertOk()->assertJsonPath('post.reactions.like', 1)->assertJsonPath('post.my_reaction', 'like');
        $this->actingAs($ann)->postJson("/posts/$id/react", ['kind' => 'thanks'])->assertOk()->assertJsonPath('post.reactions.like', 1)->assertJsonPath('post.reactions.thanks', 1);
        $this->actingAs($bo)->postJson("/posts/$id/react", ['kind' => ''])->assertOk()->assertJsonPath('post.my_reaction', null);
        $this->actingAs($ann)->getJson("/posts/$id")->assertOk()->assertJsonPath('post.replies', 1)->assertJsonPath('replies.0.body', 'ok');

        // When the post becomes private, the reply goes with it.
        $this->actingAs($ann)->patchJson("/posts/$id", ['scope' => 'me'])->assertOk();
        $this->actingAs($bo)->getJson("/posts/$reply")->assertNotFound();
        $this->assertSame('me', DB::table('feed_posts')->where('id', $reply)->value('scope'));

        // A reply to a community post passes the community door, in the thread of the post.
        $town = (string) Str::uuid();
        $public = $this->write($ann, 'market on Sunday', 'community', $town);
        $this->actingAs($dee)->postJson("/posts/$public/replies", ['body' => 'see you there'])->assertCreated();
        $this->assertCount(2, $this->gate->filed);
        $this->assertSame([$town, 'see you there', 'thread-1'], $this->gate->filed[1]);
    }

    public function test_the_feed_pages_newest_first_without_gaps_or_repeats(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        foreach (['one', 'two', 'three', 'four', 'five'] as $body) {
            $this->write($ann, $body, 'public');
            $this->travel(1)->seconds();
        }
        $first = $this->actingAs($bo)->getJson('/posts/feed?limit=2')->assertOk()->json();
        $this->assertSame(['five', 'four'], array_column($first['data'], 'body'));
        $this->assertNotNull($first['next']);
        $second = $this->actingAs($bo)->getJson('/posts/feed?limit=2&after='.$first['next'])->assertOk()->json();
        $this->assertSame(['three', 'two'], array_column($second['data'], 'body'));
        $third = $this->actingAs($bo)->getJson('/posts/feed?limit=2&after='.$second['next'])->assertOk()->json();
        $this->assertSame(['one'], array_column($third['data'], 'body'));
        $this->assertNull($third['next']);
        // A cursor that is not one starts from the newest post.
        $this->assertSame(['five', 'four'], array_column($this->actingAs($bo)->getJson('/posts/feed?limit=2&after=nonsense')->assertOk()->json('data'), 'body'));

        // Posts written in the same second still page one by one, each once.
        DB::table('feed_posts')->delete();
        foreach (['a', 'b', 'c'] as $body) {
            $this->write($ann, $body, 'public');
        }
        $seen = [];
        $after = null;
        for ($i = 0; $i < 5; $i++) {
            $page = $this->actingAs($bo)->getJson('/posts/feed?limit=1'.($after ? '&after='.$after : ''))->assertOk()->json();
            $seen = array_merge($seen, array_column($page['data'], 'body'));
            $after = $page['next'];
            if ($after === null) {
                break;
            }
        }
        $this->assertEqualsCanonicalizing(['a', 'b', 'c'], $seen);
        $this->assertCount(3, $seen);
    }

    public function test_hide_report_take_down_and_delete(): void
    {
        [$ann, $bo, $cy, $dee] = [$this->person('ann@example.test'), $this->person('bo@example.test'), $this->person('cy@example.test'), $this->person('dee@example.test')];
        $op = $this->person('op@example.test', true);
        $home = $this->household($ann, $bo, $cy);
        $id = $this->write($bo, 'loud words', 'household', $home);

        // Hide changes the feed of the person who hides, and nothing else.
        $this->actingAs($cy)->postJson("/posts/$id/hide")->assertOk();
        $this->assertSame([], $this->feedOf($cy));
        $this->assertSame(['loud words'], $this->feedOf($ann));
        $this->actingAs($cy)->getJson("/posts/$id")->assertOk();
        $this->actingAs($cy)->deleteJson("/posts/$id/hide")->assertOk();
        $this->assertSame(['loud words'], $this->feedOf($cy));

        // A report reaches the head of the household. It reaches nobody else.
        $this->actingAs($bo)->postJson("/posts/$id/report", ['reason' => 'mine'])->assertStatus(422);
        $this->actingAs($cy)->postJson("/posts/$id/report", ['reason' => 'unkind'])->assertOk();
        $this->actingAs($cy)->postJson("/posts/$id/report", ['reason' => 'very unkind'])->assertOk();
        $this->assertSame(1, DB::table('feed_reports')->count());
        $this->assertSame([], $this->actingAs($cy)->getJson('/posts/reports')->assertOk()->json('data'));
        $this->assertSame([], $this->actingAs($op)->getJson('/posts/reports')->assertOk()->json('data'));
        $report = $this->actingAs($ann)->getJson('/posts/reports')->assertOk()->assertJsonPath('data.0.reason', 'very unkind')->json('data.0.id');
        $this->actingAs($dee)->postJson("/posts/reports/$report", ['action' => 'take_down'])->assertNotFound();
        $this->actingAs($op)->postJson("/posts/reports/$report", ['action' => 'take_down'])->assertNotFound();
        $this->actingAs($ann)->postJson("/posts/reports/$report", ['action' => 'take_down'])->assertOk()->assertJsonPath('data', []);
        // After the take-down the author alone reads the post.
        $this->actingAs($cy)->getJson("/posts/$id")->assertNotFound();
        $this->assertSame([], $this->feedOf($cy));
        $this->actingAs($bo)->getJson("/posts/$id")->assertOk()->assertJsonPath('post.taken_down', true);

        // The node operator handles a report of a public post. A community post is never taken down here.
        $open = $this->write($bo, 'to all', 'public');
        $town = $this->write($bo, 'to the town', 'community', (string) Str::uuid());
        $this->actingAs($cy)->postJson("/posts/$open/report", ['reason' => 'spam'])->assertOk();
        $this->actingAs($cy)->postJson("/posts/$town/report", ['reason' => 'spam'])->assertOk();
        $this->assertSame([], $this->actingAs($ann)->getJson('/posts/reports')->json('data'));
        $rows = collect($this->actingAs($op)->getJson('/posts/reports')->assertOk()->json('data'))->keyBy('post_id');
        $this->assertCount(2, $rows);
        $this->actingAs($op)->postJson('/posts/reports/'.$rows[$town]['id'], ['action' => 'take_down'])->assertStatus(422);
        $this->actingAs($cy)->getJson("/posts/$town")->assertOk();
        $this->actingAs($op)->postJson('/posts/reports/'.$rows[$town]['id'], ['action' => 'dismiss'])->assertOk();
        $this->actingAs($op)->postJson('/posts/reports/'.$rows[$open]['id'], ['action' => 'take_down'])->assertOk()->assertJsonPath('data', []);
        $this->actingAs($cy)->getJson("/posts/$open")->assertNotFound();

        // Only the author deletes a post. A deleted post is gone for everyone.
        $last = $this->write($bo, 'short lived', 'household', $home);
        $this->actingAs($cy)->postJson("/posts/$last/replies", ['body' => 'hm'])->assertCreated();
        $this->actingAs($cy)->deleteJson("/posts/$last")->assertNotFound();
        $this->actingAs($bo)->deleteJson("/posts/$last")->assertOk();
        $this->actingAs($bo)->getJson("/posts/$last")->assertNotFound();
        $this->actingAs($ann)->getJson("/posts/$last")->assertNotFound();
        $this->assertSame(0, DB::table('feed_posts')->where(fn ($w) => $w->where('id', $last)->orWhere('parent_id', $last))->whereNull('deleted_at')->count());
    }

    public function test_a_guest_must_sign_in(): void
    {
        $this->getJson('/posts/feed')->assertUnauthorized();
        $this->postJson('/posts', ['body' => 'x', 'scope' => 'public'])->assertUnauthorized();
        $this->assertSame(0, DB::table('feed_posts')->count());
    }
}

/** Households are read from the fixture. Organizations and communities are what the test sets. */
class PostsTestScopes extends LocalScopes
{
    /** @var array<string, array<string, string>> user id => [organization id => name] */
    public static array $organizations = [];

    /** @var array<string, array<string, string>> user id => [community id => name] */
    public static array $communities = [];

    /** @var array<string, string> organization id => the user id of its manager */
    public static array $managers = [];

    public function organizations(string $userId): array
    {
        return self::$organizations[$userId] ?? [];
    }

    public function communities(string $userId): array
    {
        return self::$communities[$userId] ?? [];
    }

    public function stewards(string $userId, string $scope, string $ref): bool
    {
        return $scope === 'organization' ? (self::$managers[$ref] ?? null) === $userId : parent::stewards($userId, $scope, $ref);
    }
}

/** A community door that records each filing and can refuse. */
class PostsTestGate implements CommunityGate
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

        return ['thread_id' => 'thread-'.count($this->filed), 'post_id' => 'post-'.count($this->filed), 'author_display' => 'Resident-test'];
    }
}
