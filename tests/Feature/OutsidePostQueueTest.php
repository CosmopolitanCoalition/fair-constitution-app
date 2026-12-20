<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Publishing\FakePlatformAdapter;
use App\Services\Publishing\PlatformAdapters;
use App\Services\Publishing\PostSender;
use App\Support\CredentialVault;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane post-queue (W-0642, W-0644): the queue of outside posts and the check before sending.
 *
 * Three drafts with times wait for their approvals. Only an approved one goes out, at its time,
 * through the fake platform. An edit after approval removes the approval. The check names a text
 * that is too long and a refused file format at once, and nothing is sent. A member of an
 * organization with no task cannot approve its post. A failed send is tried again up to the limit
 * and then stops. The published mark of a content project is set when its item goes out.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables. No outside
 * service is called: every send goes to a fake adapter and stray HTTP calls are refused.
 */
class OutsidePostQueueTest extends TestCase
{
    private string $media;

    private FakePlatformAdapter $mastodon;

    private FakePlatformAdapter $x;

    private FakePlatformAdapter $instagram;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['outside_platform_rules', 'outside_post_events', 'outside_posts', 'person_change_feed', 'media_jobs', 'media_project_items', 'media_projects',
            'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table', '2026_12_03_140000_create_user_integrations_table',
            '2026_12_12_140000_owned_credentials', '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences',
            '2026_12_22_120000_create_person_change_feed', '2026_12_24_100000_organizations_own_assets', '2026_12_29_100000_create_media_worker_and_content_projects',
            '2026_12_29_140000_add_published_at_to_media_projects', '2026_12_30_110000_create_outside_posts'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The organization tables, with only the columns the ownership facts read.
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        // The work folder has no built front end: the page renders without the Vite manifest.
        $this->withoutVite();
        Cache::flush();
        // No test reaches a real service.
        Http::preventStrayRequests();
        Http::fake();

        $this->mastodon = new FakePlatformAdapter('mastodon');
        $this->x = new FakePlatformAdapter('x');
        $this->instagram = new FakePlatformAdapter('instagram');
        $this->app->instance(PlatformAdapters::class, (new PlatformAdapters)->with($this->mastodon)->with($this->x)->with($this->instagram));

        // A media folder on this box, with a few files.
        $this->media = sys_get_temp_dir().DIRECTORY_SEPARATOR.'opq-'.Str::random(8);
        @mkdir($this->media.DIRECTORY_SEPARATOR.'Projects', 0775, true);
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'Projects'.DIRECTORY_SEPARATOR.'clip.mp4', str_repeat('v', 1000));
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'photo.bmp', str_repeat('b', 500));
        file_put_contents($this->media.DIRECTORY_SEPARATOR.'photo.png', str_repeat('p', 500));
    }

    protected function tearDown(): void
    {
        foreach (['Projects/clip.mp4', 'photo.bmp', 'photo.png'] as $f) {
            @unlink($this->media.DIRECTORY_SEPARATOR.$f);
        }
        @rmdir($this->media.DIRECTORY_SEPARATOR.'Projects');
        @rmdir($this->media);
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email, bool $operator = false): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** A connection of the person, with no secret: the fake platform needs none. */
    private function connect(User $u, string $key, array $config = []): void
    {
        DB::table('user_integrations')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'provider' => $key, 'config' => json_encode($config),
            'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** The person's media folder is the test folder. */
    private function mediaFolder(User $u): void
    {
        $this->connect($u, 'media', ['root_path' => $this->media]);
    }

    /** A content project of the person with one video item. Returns [project id, item id]. */
    private function projectWithClip(User $u): array
    {
        $pid = (string) Str::uuid();
        $iid = (string) Str::uuid();
        DB::table('media_projects')->insert(['id' => $pid, 'user_id' => $u->id, 'name' => 'Launch', 'status' => 'active', 'folder' => 'Projects',
            'created_by' => $u->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('media_project_items')->insert(['id' => $iid, 'project_id' => $pid, 'kind' => 'cut', 'name' => 'clip.mp4', 'path' => 'Projects/clip.mp4',
            'bytes' => 1000, 'facts' => json_encode(['seconds' => 30]), 'created_at' => now(), 'updated_at' => now()]);

        return [$pid, $iid];
    }

    private function draft(User $u, array $body): string
    {
        return (string) $this->actingAs($u)->postJson('/workspace/posts', $body)->assertOk()->json('id');
    }

    private function postRow(string $id): object
    {
        return DB::table('outside_posts')->where('id', $id)->first();
    }

    private function due(): int
    {
        return app(PostSender::class)->due();
    }

    // ── The queue ────────────────────────────────────────────────────────────────────────────

    public function test_three_drafts_wait_and_only_the_approved_one_goes_out_at_its_time(): void
    {
        $this->travelTo(now()->startOfMinute());
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'mastodon');
        $this->mediaFolder($ann);
        [$pid, $iid] = $this->projectWithClip($ann);
        $at = fn (int $h) => now()->addHours($h)->utc()->format('Y-m-d\TH:i:s\Z');

        $one = $this->draft($ann, ['platform' => 'mastodon', 'account_kind' => 'connection', 'account_ref' => 'mastodon', 'body' => 'First post', 'publish_at' => $at(1)]);
        $two = $this->draft($ann, ['platform' => 'mastodon', 'account_kind' => 'connection', 'account_ref' => 'mastodon', 'body' => 'Second post with the clip',
            'attachments' => [['source' => 'project', 'item_id' => $iid]], 'publish_at' => $at(2)]);
        $three = $this->draft($ann, ['platform' => 'mastodon', 'account_kind' => 'connection', 'account_ref' => 'mastodon', 'body' => 'Third post', 'publish_at' => $at(3)]);
        foreach ([$one, $two, $three] as $id) {
            $this->assertSame('draft', $this->postRow($id)->state);
            $this->assertSame([], json_decode($this->postRow($id)->problems, true));
        }

        // The queue lists the three posts with their state.
        $queue = $this->actingAs($ann)->getJson('/workspace/posts/data')->assertOk()->json('queue');
        $this->assertSame(['draft', 'draft', 'draft'], array_column($queue['posts'], 'state'));
        $this->assertSame('mastodon', $queue['accounts'][0]['ref']);
        $this->actingAs($ann)->get('/workspace/posts')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Personal/OutsidePosts')->where('queue.owner', 'me'));

        // Only the second post is approved. The first is forced into "approved" with no approval: the sender must refuse it.
        $this->actingAs($ann)->postJson("/workspace/posts/$two/approve")->assertOk()->assertJsonPath('post.state', 'approved');
        $this->assertSame($ann->id, $this->postRow($two)->approved_by);
        $this->assertNotNull($this->postRow($two)->approved_at);
        DB::table('outside_posts')->where('id', $one)->update(['state' => 'approved']);

        // Before its time nothing goes out.
        $this->travelTo(now()->addHours(2)->subMinute());
        $this->due();
        $this->assertSame('skipped', app(PostSender::class)->sendOne($one));
        $this->assertSame(0, $this->mastodon->calls);

        // At its time the approved post goes out through the fake platform, and only that one.
        $this->travelTo(now()->addHours(2));
        $this->due();
        $this->assertSame('skipped', app(PostSender::class)->sendOne($one));
        $this->assertSame(1, $this->mastodon->calls);
        $this->assertSame($two, $this->mastodon->sent[0]['id']);
        $this->assertSame(1, $this->mastodon->sent[0]['files']);
        $sent = $this->postRow($two);
        $this->assertSame('sent', $sent->state);
        $this->assertSame('fake-1', $sent->outside_id);
        $this->assertNotSame('sent', $this->postRow($one)->state);
        $this->assertSame('draft', $this->postRow($three)->state);
        // The content project of the clip has its published mark.
        $this->assertNotNull(DB::table('media_projects')->where('id', $pid)->value('published_at'));
        $this->assertTrue(DB::table('outside_post_events')->where('post_id', $two)->where('act', 'approved')->where('actor_id', $ann->id)->exists());
        $this->assertTrue(DB::table('outside_post_events')->where('post_id', $two)->where('act', 'sent')->exists());

        // A sent post cannot be changed or sent again.
        $this->actingAs($ann)->patchJson("/workspace/posts/$two", ['body' => 'Changed'])->assertStatus(422);
        $this->due();
        $this->assertSame(1, $this->mastodon->calls);
    }

    public function test_an_edit_after_approval_removes_the_approval_and_the_sender_refuses_a_changed_post(): void
    {
        $this->travelTo(now()->startOfMinute());
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'mastodon');
        $when = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');
        $id = $this->draft($ann, ['platform' => 'mastodon', 'account_kind' => 'connection', 'account_ref' => 'mastodon', 'body' => 'Hello', 'publish_at' => $when]);
        $this->actingAs($ann)->postJson("/workspace/posts/$id/approve")->assertOk();

        // An edit removes the approval. The post waits again.
        $this->actingAs($ann)->patchJson("/workspace/posts/$id", ['body' => 'Hello again'])->assertOk()->assertJsonPath('post.state', 'waiting');
        $row = $this->postRow($id);
        $this->assertNull($row->approved_by);
        $this->assertNull($row->approved_at);
        $this->assertTrue(DB::table('outside_post_events')->where('post_id', $id)->where('act', 'approval_removed')->exists());
        $this->travelTo(now()->addHours(2));
        $this->due();
        $this->assertSame(0, $this->mastodon->calls);

        // A change written straight into the table after an approval does not match the approval: the sender refuses it.
        $this->actingAs($ann)->postJson("/workspace/posts/$id/approve")->assertOk();
        DB::table('outside_posts')->where('id', $id)->update(['body' => 'Something nobody approved']);
        $this->due();
        $this->assertSame(0, $this->mastodon->calls);
        $row = $this->postRow($id);
        $this->assertSame('waiting', $row->state);
        $this->assertNull($row->approved_by);

        // A rule changed after the approval stops the post in the sender, and nothing is sent.
        DB::table('outside_posts')->where('id', $id)->update(['body' => 'Hello again']);
        $this->actingAs($ann)->postJson("/workspace/posts/$id/approve")->assertOk();
        $op = $this->person('op@example.test', true);
        $this->actingAs($op)->postJson('/workspace/posts/rules/mastodon', ['rules' => ['text_max' => 5]])->assertOk();
        $this->due();
        $this->assertSame(0, $this->mastodon->calls);
        $this->assertSame('failed', $this->postRow($id)->state);
        $this->assertStringContainsString('The text has 11 characters. Mastodon takes at most 5.', (string) $this->postRow($id)->failure);
        // Only the node operator changes the rules.
        $this->actingAs($ann)->postJson('/workspace/posts/rules/mastodon', ['rules' => ['text_max' => 900]])->assertForbidden();
    }

    public function test_the_check_names_a_too_long_text_and_a_refused_file_format_and_nothing_is_sent(): void
    {
        $this->travelTo(now()->startOfMinute());
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'x');
        $this->connect($ann, 'instagram');
        $this->mediaFolder($ann);
        $when = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');

        // Too long for X.
        $long = $this->draft($ann, ['platform' => 'x', 'account_kind' => 'connection', 'account_ref' => 'x', 'body' => str_repeat('a', 300), 'publish_at' => $when]);
        // A format Instagram refuses.
        $png = $this->draft($ann, ['platform' => 'instagram', 'account_kind' => 'connection', 'account_ref' => 'instagram', 'body' => 'A photo',
            'attachments' => [['source' => 'folder', 'path' => 'photo.png']], 'publish_at' => $when]);

        $a = $this->actingAs($ann)->postJson("/workspace/posts/$long/approve")->assertStatus(422)->json('problems');
        $this->assertContains('The text has 300 characters. X takes at most 280.', $a);
        $b = $this->actingAs($ann)->postJson("/workspace/posts/$png/approve")->assertStatus(422)->json('problems');
        $this->assertContains('Instagram does not take the file format .png (photo.png). It takes: jpg, jpeg, mp4, mov.', $b);

        // One post with both problems names both at once.
        $both = $this->actingAs($ann)->postJson('/workspace/posts/check', ['platform' => 'x', 'account_kind' => 'connection', 'account_ref' => 'x',
            'body' => str_repeat('b', 290), 'attachments' => [['source' => 'folder', 'path' => 'photo.bmp']], 'publish_at' => $when])->assertOk()->json('problems');
        $this->assertContains('The text has 290 characters. X takes at most 280.', $both);
        $this->assertContains('X does not take the file format .bmp (photo.bmp). It takes: jpg, jpeg, png, gif, webp, mp4, mov.', $both);

        // A problem is kept on the saved draft, and the draft cannot be approved.
        $this->assertContains('The text has 300 characters. X takes at most 280.', json_decode($this->postRow($long)->problems, true));
        $this->assertSame('draft', $this->postRow($long)->state);
        $this->assertSame('draft', $this->postRow($png)->state);
        $this->travelTo(now()->addHours(2));
        $this->due();
        $this->assertSame(0, $this->x->calls);
        $this->assertSame(0, $this->instagram->calls);
    }

    /** W-0644 done-when: one post, too long for X, with a file Instagram refuses. The check names both and nothing is sent or saved. */
    public function test_one_post_checked_for_two_platforms_names_the_problem_of_each(): void
    {
        $this->travelTo(now()->startOfMinute());
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'x');
        $this->connect($ann, 'instagram');
        $this->mediaFolder($ann);
        $when = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');

        $out = $this->actingAs($ann)->postJson('/workspace/posts/check', [
            'body' => str_repeat('c', 300), 'attachments' => [['source' => 'folder', 'path' => 'photo.png']], 'publish_at' => $when,
            'targets' => [
                ['platform' => 'x', 'account_kind' => 'connection', 'account_ref' => 'x'],
                ['platform' => 'instagram', 'account_kind' => 'connection', 'account_ref' => 'instagram'],
            ],
        ])->assertOk()->json();
        $this->assertContains('The text has 300 characters. X takes at most 280.', $out['problems']);
        $this->assertContains('Instagram does not take the file format .png (photo.png). It takes: jpg, jpeg, mp4, mov.', $out['problems']);
        $this->assertSame(['x', 'instagram'], array_column($out['targets'], 'platform'));
        $this->assertContains('The text has 300 characters. X takes at most 280.', $out['targets'][0]['problems']);
        $this->assertNotContains('Instagram does not take the file format .png (photo.png). It takes: jpg, jpeg, mp4, mov.', $out['targets'][0]['problems']);
        $this->assertContains('Instagram does not take the file format .png (photo.png). It takes: jpg, jpeg, mp4, mov.', $out['targets'][1]['problems']);

        // The check saves nothing and sends nothing.
        $this->assertSame(0, DB::table('outside_posts')->count());
        $this->travelTo(now()->addHours(2));
        $this->due();
        $this->assertSame(0, $this->x->calls);
        $this->assertSame(0, $this->instagram->calls);
    }

    public function test_an_organization_post_is_approved_only_by_an_officer(): void
    {
        $this->travelTo(now()->startOfMinute());
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => 'Garden Club', 'status' => 'active', 'agent_user_id' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $bo->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        // The organization's own outside account: an owned credential.
        $cred = (string) Str::uuid();
        DB::table('user_secrets')->insert(CredentialVault::seal('organization', $org, $cred, 'test-value-not-a-real-token') + [
            'id' => $cred, 'user_id' => $ann->id, 'name' => 'Club account', 'provider' => 'mastodon', 'kind' => 'api_key',
            'owner_type' => 'organization', 'owner_id' => $org, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $when = now()->addHour()->utc()->format('Y-m-d\TH:i:s\Z');

        // A member writes the post and asks for approval.
        $id = $this->draft($bo, ['owner' => $org, 'platform' => 'mastodon', 'account_kind' => 'credential', 'account_ref' => $cred, 'body' => 'Plant sale on Saturday', 'publish_at' => $when]);
        $this->actingAs($bo)->postJson("/workspace/posts/$id/ask")->assertOk()->assertJsonPath('post.state', 'waiting');
        // A member with no task cannot approve it. A stranger does not see it.
        $this->actingAs($bo)->postJson("/workspace/posts/$id/approve")->assertForbidden();
        $this->actingAs($cy)->postJson("/workspace/posts/$id/approve")->assertNotFound();
        $this->actingAs($cy)->getJson('/workspace/posts/data?owner='.$org)->assertNotFound();
        $this->assertSame('waiting', $this->postRow($id)->state);
        $this->assertNull($this->postRow($id)->approved_by);
        $this->travelTo(now()->addHours(2));
        $this->due();
        $this->assertSame(0, $this->mastodon->calls);

        // The agent approves. The post goes out through the organization's account.
        $this->actingAs($ann)->postJson("/workspace/posts/$id/approve")->assertOk();
        $this->due();
        $this->assertSame(1, $this->mastodon->calls);
        $this->assertSame($cred, $this->mastodon->sent[0]['account']);
        $this->assertSame('sent', $this->postRow($id)->state);
        $this->assertSame($ann->id, $this->postRow($id)->approved_by);
    }

    public function test_a_failed_send_retries_up_to_the_limit_and_then_stops(): void
    {
        config(['outside_posts.max_attempts' => 3, 'outside_posts.retry_minutes' => 5]);
        $this->travelTo(now()->startOfMinute());
        $ann = $this->person('ann@example.test');
        $this->connect($ann, 'mastodon');
        $this->mastodon->failTimes(10);
        $id = $this->draft($ann, ['platform' => 'mastodon', 'account_kind' => 'connection', 'account_ref' => 'mastodon', 'body' => 'Try me',
            'publish_at' => now()->addMinute()->utc()->format('Y-m-d\TH:i:s\Z')]);
        $this->actingAs($ann)->postJson("/workspace/posts/$id/approve")->assertOk();

        $this->travelTo(now()->addMinutes(2));
        $this->due();
        $this->assertSame(1, $this->mastodon->calls);
        $row = $this->postRow($id);
        $this->assertSame('approved', $row->state);
        $this->assertSame(1, (int) $row->attempts);
        $this->assertStringContainsString('Try 1 of 3', (string) $row->failure);

        // The next try waits for its time.
        $this->due();
        $this->assertSame(1, $this->mastodon->calls);
        $this->travelTo(now()->addMinutes(6));
        $this->due();
        $this->assertSame(2, $this->mastodon->calls);
        $this->travelTo(now()->addMinutes(11));
        $this->due();
        $this->assertSame(3, $this->mastodon->calls);
        $row = $this->postRow($id);
        $this->assertSame('failed', $row->state);
        $this->assertSame('The post did not go after 3 tries: The test platform did not answer.', $row->failure);

        // Then it stops.
        $this->travelTo(now()->addDay());
        $this->due();
        $this->assertSame(3, $this->mastodon->calls);
        $this->assertSame([], $this->mastodon->sent);
    }
}
