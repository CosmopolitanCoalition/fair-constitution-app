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
use App\Services\Node\NodeKits;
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
 * W-0541 - a post with a chosen privacy scope reaches the right audience on a household node and
 * on a community node, with both boxes in one test (MeshBoxes).
 *
 * Ash box holds the household of Bo and is a community. Birch box is the box of Kim, a member of
 * that household who lives elsewhere, and it joined the community of Ash box. Every message
 * between the boxes is the real signed request, answered by the real route on the other box.
 */
class PostScopesTwoBoxTest extends TestCase
{
    use MeshBoxes {
        useBox as private useBoxDatabase;
    }

    private User $bo;

    private User $ada;

    private User $kim;

    private User $lee;

    private User $max;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(AuditService::class, function ($m) {
            $m->shouldReceive('append')->andReturnUsing(fn () => new AuditEntry);
        });
        $this->app->instance(ScopeReader::class, new PostScopesTwoBoxTestScopes);
        $this->app->instance(CommunityGate::class, new PostScopesTwoBoxTestGate);
        $this->mock(NodeKits::class, function ($m) {
            $m->shouldReceive('storeOn')->andReturn(true);
        });
        Storage::fake('disk_a');
        Storage::fake('disk_b');
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, ThrottleRequests::class]);
        $this->makeBoxes(['a' => ['Ash box', 'https://box-a.example.test'], 'b' => ['Birch box', 'https://box-b.example.test']]);
        $this->boxesKnowEachOther('a', 'b');
        $this->bo = $this->person('a', 'bo@example.test');
        $this->ada = $this->person('a', 'ada@example.test', true);
        $this->kim = $this->person('b', 'kim@example.test');
        $this->lee = $this->person('b', 'lee@example.test');
        $this->max = $this->person('b', 'max@example.test', true);
        $this->home = (string) $this->on('a', function () {
            $id = (string) Str::uuid();
            DB::table('households')->insert(['id' => $id, 'name' => 'Home of Bo', 'created_by' => $this->bo->id, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $id, 'user_id' => $this->bo->id, 'role' => 'head',
                'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });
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

    /**
     * A person on Birch box asks for a link to a target on Ash box. A person on Ash box approves
     * it and shares one store over it. Returns the link id on each box.
     *
     * @return array{a: string, b: string}
     */
    private function link(User $asks, string $kind, string $target, User $approves, string $store): array
    {
        $this->on('b', fn () => $this->actingAs($asks)->postJson('/node/links/requests', ['kind' => $kind, 'peer_id' => $this->boxIds['a']['peer_id'],
            'target' => $target, 'scopes' => ['datastore']])->assertOk());
        $a = (string) $this->on('a', function () use ($approves, $store, $kind) {
            $request = (string) DB::table('join_requests')->where('direction', 'incoming')->where('status', 'pending')->where('kind', $kind)->value('id');
            $this->actingAs($approves)->postJson("/node/links/requests/$request/decide", ['approve' => true])->assertOk();
            $link = (string) DB::table('peer_links')->where('status', 'active')->where('kind', $kind)->value('id');
            $this->actingAs($approves)->postJson('/settings/sharing', ['link_id' => $link, 'what_type' => 'store', 'what_id' => $store, 'verbs' => ['read'], 'days' => null])->assertOk();

            return $link;
        });
        $b = (string) $this->on('b', fn () => DB::table('peer_links')->where('status', 'active')->where('kind', $kind)->value('id'));
        $this->assertNotSame('', $b, "the $kind link is on Birch box");

        return ['a' => $a, 'b' => $b];
    }

    private function write(User $by, string $body, string $scope, ?string $ref = null): string
    {
        return (string) $this->on('a', fn () => $this->actingAs($by)->postJson('/posts', ['body' => $body, 'scope' => $scope, 'scope_ref' => $ref])->assertCreated()->json('post.id'));
    }

    /** What one person on Birch box reads from linked boxes, after Birch box asked again: the texts, in order of the alphabet. */
    private function reads(User $reader, bool $pull = true): array
    {
        return $this->on('b', function () use ($reader, $pull) {
            if ($pull) {
                $this->artisan('posts:reach-pull')->assertSuccessful();
            }
            $bodies = array_column($this->actingAs($reader)->getJson('/posts/linked')->assertOk()->json('posts'), 'body');
            sort($bodies);

            return $bodies;
        });
    }

    public function test_a_household_post_reaches_only_the_member_on_the_other_box_and_follows_a_narrower_scope(): void
    {
        // Kim on Birch box is a member of Bo's household who lives elsewhere. Bo approves and shares the household posts.
        $this->link($this->kim, 'household', 'bo@example.test', $this->bo, 'household_posts');

        $forHome = $this->write($this->bo, 'for the household', 'household', $this->home);
        $this->write($this->bo, 'for me only', 'me');
        $this->write($this->bo, 'for everyone', 'public');
        // The household post carries a picture.
        $file = (string) $this->on('a', function () use ($forHome) {
            $files = $this->actingAs($this->bo)->post("/posts/$forHome/files", ['file' => UploadedFile::fake()->createWithContent('photo.jpg', 'the family picture')], ['Accept' => 'application/json'])
                ->assertCreated()->json('post.files');

            return (string) end($files)['id'];
        });

        // The right audience on the household node: Kim reads the household post and only that one.
        $this->assertSame(['for the household'], $this->reads($this->kim));
        // Lee and the operator of Birch box are not in the household. They read nothing.
        $this->assertSame([], $this->reads($this->lee, false));
        $this->assertSame([], $this->reads($this->max, false));
        // The copy is marked with its source box and its scope.
        $copy = $this->on('b', fn () => DB::table('feed_remote_posts')->first());
        $this->assertSame(['household', $this->boxIds['a']['server_id']], [(string) $copy->scope, (string) $copy->source_server_id]);
        // Media: Kim opens the picture. Lee is refused.
        $url = "/posts/linked/{$copy->id}/files/$file";
        $this->on('b', function () use ($url) {
            $answer = $this->actingAs($this->kim)->get($url);
            $this->assertSame(200, $answer->getStatusCode());
            $this->assertSame('the family picture', $answer->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $answer->streamedContent() : (string) $answer->getContent());
            $this->actingAs($this->lee)->get($url)->assertNotFound();
        });

        // Bo makes the post smaller: only he reads it. At the next contact Kim's copy is gone.
        $this->on('a', fn () => $this->actingAs($this->bo)->patchJson("/posts/$forHome", ['scope' => 'me'])->assertOk());
        $this->assertSame([], $this->reads($this->kim));
        $this->assertSame(0, $this->on('b', fn () => DB::table('feed_remote_posts')->count()));
    }

    public function test_a_community_post_reaches_every_person_of_a_box_that_joined_the_community_and_nothing_else_does(): void
    {
        // Birch box joins the community of Ash box. The operator of Ash box approves and shares the community record.
        $links = $this->link($this->max, 'community', '', $this->ada, 'community_record');

        $this->write($this->bo, 'for the community', 'community', (string) Str::uuid());
        $this->write($this->bo, 'for the household', 'household', $this->home);
        $this->write($this->bo, 'for me only', 'me');
        $this->write($this->bo, 'for everyone', 'public');

        // The right audience on the community node: every signed-in person of the box that joined, not the operator alone.
        foreach ([$this->max, $this->kim, $this->lee] as $n => $reader) {
            $this->assertSame(['for the community'], $this->reads($reader, $n === 0), $reader->name.' reads the community post');
        }
        // The community post carries the public name the door gave, never the account name.
        $this->assertSame('Resident-test', (string) $this->on('b', fn () => DB::table('feed_remote_posts')->value('author_name')));

        // The source box does not answer for a long time. The copy it cannot confirm any more is removed.
        $this->boxDown['a'] = true;
        $this->assertSame(['for the community'], $this->reads($this->kim), 'a short silence keeps the copy');
        $this->travel((int) config('posts.reach.unconfirmed_days') + 1)->days();
        $this->assertSame([], $this->reads($this->kim));
        $this->travelBack();

        // The box answers again: the post is back. The community ends the link: the next contact removes every copy.
        $this->boxDown['a'] = false;
        $this->assertSame(['for the community'], $this->reads($this->lee));
        $this->on('a', fn () => $this->actingAs($this->ada)->postJson("/node/links/{$links['a']}/end")->assertOk());
        $this->assertSame([], $this->reads($this->lee));
        $this->assertSame(0, $this->on('b', fn () => DB::table('feed_remote_posts')->count()));
    }

    public function test_media_sharing_and_publishing_options_exist(): void
    {
        // Media: the posts page names the file limits a post accepts, and the routes that add and read a file are there.
        $limits = $this->on('a', fn () => $this->actingAs($this->bo)->getJson('/posts/linked')->assertOk()->json('limits'));
        $this->assertNotEmpty($limits);
        // Publishing: the routes that send a post to an outside platform are there (PlatformPostsTest proves each platform).
        foreach (['posts.files.store', 'posts.files.show', 'posts.linked.file', 'workspace.posts.store', 'workspace.posts.approve'] as $name) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($name), $name);
        }
    }
}

/** Households are read from the fixture. A box has no organizations here. */
class PostScopesTwoBoxTestScopes extends LocalScopes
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

/** A community door that files nothing and names the author with a public name. */
class PostScopesTwoBoxTestGate implements CommunityGate
{
    public function file(User $actor, string $communityId, string $body, ?string $threadId): array
    {
        return ['thread_id' => null, 'post_id' => null, 'author_display' => 'Resident-test'];
    }
}
