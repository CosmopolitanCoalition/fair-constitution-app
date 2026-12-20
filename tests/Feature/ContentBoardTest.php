<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Media\Board\ContentBoard;
use App\Services\Media\Board\ContentBoardFeed;
use App\Services\Media\Board\ContentStages;
use App\Services\Media\Worker\FakeMediaRunner;
use App\Services\Media\Worker\MediaRunner;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Lane content-board (W-0639): the content board.
 *
 * The stage of a card follows the items its project holds, and the published mark comes first.
 * A member of an organization sees its board and a stranger does not. The board of an owner with
 * many projects is read with the same few queries as the board of an owner with two. A change of
 * a project writes a row in the change feed of the people who see it.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables.
 * No outside program runs.
 */
class ContentBoardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach (['person_change_feed', 'media_jobs', 'media_project_items', 'media_projects', 'media_worker_switch', 'organization_files', 'organization_media_libraries', 'org_staff_grants', 'org_memberships', 'organizations', 'users'] as $table) {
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
            '2026_12_13_120000_create_households', '2026_12_18_100000_create_item_audiences', '2026_12_22_120000_create_person_change_feed',
            '2026_12_24_100000_organizations_own_assets', '2026_12_29_100000_create_media_worker_and_content_projects',
            '2026_12_29_140000_add_published_at_to_media_projects'] as $m) {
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
        $this->withoutVite();
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Queue::fake();
        $this->app->instance(MediaRunner::class, new FakeMediaRunner);
        Cache::flush();
    }

    protected function tearDown(): void
    {
        ContentStages::forget();
        putenv('CGA_CONTENT_BOARD_FEED_SECONDS');
        parent::tearDown();
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(string $name, User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => $name, 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function join(string $organizationId, User $u): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $organizationId, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Adds an item of this kind to a project, straight into the table. Returns its id. */
    private function item(string $projectId, string $kind): string
    {
        $id = (string) Str::uuid();
        DB::table('media_project_items')->insert(['id' => $id, 'project_id' => $projectId, 'kind' => $kind, 'name' => $kind.'.file', 'path' => 'Projects/'.$id,
            'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** Adds a job of a person's project, straight into the table. Returns its id. */
    private function jobFor(string $projectId, User $owner, string $state, int $done, int $total): string
    {
        $id = (string) Str::uuid();
        DB::table('media_jobs')->insert(['id' => $id, 'kind' => 'master', 'owner_kind' => 'person', 'owner_id' => $owner->id, 'project_id' => $projectId,
            'input' => '{}', 'state' => $state, 'steps_done' => $done, 'steps_total' => $total, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** The stage column that holds the card of this project on a board answer, or null. */
    private function cardStage(array $board, string $projectId): ?string
    {
        foreach ($board['columns'] as $col) {
            foreach ($col['cards'] as $card) {
                if ($card['id'] === $projectId) {
                    return $col['stage'];
                }
            }
        }

        return null;
    }

    private function boardOf(User $u, string $owner = 'me'): array
    {
        $url = $owner === 'me' ? '/workspace/content/board/data' : '/workspace/content/board/data?owner='.$owner;

        return $this->actingAs($u)->getJson($url)->assertOk()->json('board');
    }

    // ── The stage ────────────────────────────────────────────────────────────────────────────

    public function test_the_stage_follows_the_items(): void
    {
        $ann = $this->person('ann@example.test');
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Spring talk'])->assertOk()->json('id');

        // No items yet: the project waits for a recording.
        $this->assertSame('recording', $this->cardStage($this->boardOf($ann), $pid));
        $this->item($pid, 'recording');
        $this->item($pid, 'master');
        $this->assertSame('recording', $this->cardStage($this->boardOf($ann), $pid));
        $this->item($pid, 'cut');
        $this->assertSame('cut', $this->cardStage($this->boardOf($ann), $pid));
        $this->item($pid, 'captions');
        $this->assertSame('captions', $this->cardStage($this->boardOf($ann), $pid));
        $translated = $this->item($pid, 'translated_captions');
        $board = $this->boardOf($ann);
        $this->assertSame('translated', $this->cardStage($board, $pid));
        $this->assertSame(['recording', 'cut', 'captions', 'translated', 'published'], array_column($board['columns'], 'stage'));

        // An item taken off the project takes its stage with it.
        DB::table('media_project_items')->where('id', $translated)->update(['deleted_at' => now()]);
        $this->assertSame('captions', $this->cardStage($this->boardOf($ann), $pid));

        // The published mark comes before every item.
        DB::table('media_projects')->where('id', $pid)->update(['published_at' => now()]);
        $this->assertSame('published', $this->cardStage($this->boardOf($ann), $pid));

        // An archived project is not on the board.
        DB::table('media_projects')->where('id', $pid)->update(['status' => 'archived']);
        $this->assertNull($this->cardStage($this->boardOf($ann), $pid));
    }

    public function test_another_lane_gives_a_new_item_kind_a_stage(): void
    {
        $this->assertSame('recording', ContentStages::derive([]));
        $this->assertSame('recording', ContentStages::derive(['chapters']));
        ContentStages::extend('chapters', 'cut');
        $this->assertSame('cut', ContentStages::derive(['recording', 'chapters']));
        $this->assertSame('translated', ContentStages::derive(['chapters', 'translated_captions']));
        $this->assertSame('published', ContentStages::derive(['recording'], '2026-12-29 10:00:00'));

        // Only the published mark publishes a project.
        $this->expectException(\InvalidArgumentException::class);
        ContentStages::extend('release', 'published');
    }

    // ── Who sees a board ─────────────────────────────────────────────────────────────────────

    public function test_a_member_sees_the_organization_board_and_a_stranger_does_not(): void
    {
        $agent = $this->person('agent@example.test');
        $mo = $this->person('mo@example.test');
        $cy = $this->person('cy@example.test');
        $org = $this->organization('Film Club', $agent);
        $this->join($org, $mo);
        $pid = $this->actingAs($agent)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertOk()->json('id');
        $this->item($pid, 'cut');

        // The member sees the board of the organization, and reads it only.
        $board = $this->boardOf($mo, $org);
        $this->assertSame('cut', $this->cardStage($board, $pid));
        $this->assertSame('Film Club', $board['owner_name']);
        $this->assertFalse($board['can_manage']);
        $this->assertContains($org, array_column(app(ContentBoard::class)->owners($mo), 'owner'));
        // The project of the organization is not on the member's own board.
        $this->assertNull($this->cardStage($this->boardOf($mo), $pid));
        // The officer may change it.
        $this->assertTrue($this->boardOf($agent, $org)['can_manage']);

        // A stranger does not see the board, and the page shows the stranger's own board instead.
        $this->actingAs($cy)->getJson('/workspace/content/board/data?owner='.$org)->assertNotFound();
        $this->actingAs($cy)->getJson('/workspace/content/board/data?owner=not-an-id')->assertNotFound();
        $this->assertNull($this->cardStage($this->boardOf($cy), $pid));
        $this->assertNotContains($org, array_column(app(ContentBoard::class)->owners($cy), 'owner'));
        $this->actingAs($cy)->get('/workspace/content/board?owner='.$org)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Personal/ContentBoard')->where('board.owner', 'me')->where('board.owner_kind', 'person'));
        $this->assertNull(app(ContentBoard::class)->board($cy, $org));

        // A member who leaves loses sight at once.
        DB::table('org_memberships')->where('user_id', $mo->id)->update(['status' => 'ended']);
        $this->actingAs($mo)->getJson('/workspace/content/board/data?owner='.$org)->assertNotFound();
    }

    // ── One bounded query set ────────────────────────────────────────────────────────────────

    public function test_the_board_of_an_owner_with_many_projects_is_one_bounded_query_set(): void
    {
        $ann = $this->person('ann@example.test');
        $make = function (int $n) use ($ann): array {
            $ids = [];
            for ($i = 0; $i < $n; $i++) {
                $pid = (string) Str::uuid();
                DB::table('media_projects')->insert(['id' => $pid, 'user_id' => $ann->id, 'name' => "Project $i", 'status' => 'active', 'folder' => "Projects/P $i",
                    'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
                $this->item($pid, 'recording');
                $this->item($pid, $i % 2 === 0 ? 'cut' : 'captions');
                $this->jobFor($pid, $ann, 'running', 3, 10);
                $this->jobFor($pid, $ann, 'failed', 1, 4);
                $ids[] = $pid;
            }

            return $ids;
        };

        $make(2);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $small = app(ContentBoard::class)->board($ann);
        $fewQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $many = $make(40);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $large = app(ContentBoard::class)->board($ann);
        $manyQueries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(2, $small['count']);
        $this->assertSame(42, $large['count']);
        $this->assertSame($fewQueries, $manyQueries, 'The number of queries does not grow with the number of cards.');
        $this->assertLessThanOrEqual(12, $manyQueries);

        // Each card shows the running job and its steps, not the failed one.
        $card = null;
        foreach ($large['columns'] as $col) {
            foreach ($col['cards'] as $c) {
                if ($c['id'] === $many[0]) {
                    $card = $c;
                }
            }
        }
        $this->assertNotNull($card);
        $this->assertSame('cut', $card['stage']);
        $this->assertSame(2, $card['items']);
        $this->assertSame('running', $card['job']['state']);
        $this->assertSame(3, $card['job']['progress']['steps_done']);
        $this->assertSame(10, $card['job']['progress']['steps_total']);
        $this->assertArrayNotHasKey('path', $card);
    }

    public function test_a_card_shows_a_failure_only_while_no_later_job_repaired_it(): void
    {
        $ann = $this->person('ann@example.test');
        $pid = $this->actingAs($ann)->postJson('/workspace/content', ['name' => 'Talk'])->assertOk()->json('id');
        $card = function () use ($ann, $pid): ?array {
            foreach ($this->boardOf($ann)['columns'] as $col) {
                foreach ($col['cards'] as $c) {
                    if ($c['id'] === $pid) {
                        return $c;
                    }
                }
            }

            return null;
        };

        $failed = $this->jobFor($pid, $ann, 'failed', 1, 4);
        DB::table('media_jobs')->where('id', $failed)->update(['created_at' => now()->subMinutes(10)]);
        $this->assertSame('failed', $card()['job']['state']);

        // A later job that finished repairs the failure: the card shows no job.
        $done = $this->jobFor($pid, $ann, 'done', 4, 4);
        DB::table('media_jobs')->where('id', $done)->update(['created_at' => now()->subMinutes(5)]);
        $this->assertNull($card()['job']);

        // An open job is shown before any finished one.
        $this->jobFor($pid, $ann, 'queued', 0, 3);
        $this->assertSame('queued', $card()['job']['state']);
    }

    // ── The change feed ──────────────────────────────────────────────────────────────────────

    public function test_a_change_of_a_project_reaches_the_feed_of_the_people_who_see_it(): void
    {
        $agent = $this->person('agent@example.test');
        $mo = $this->person('mo@example.test');
        $cy = $this->person('cy@example.test');
        $org = $this->organization('Film Club', $agent);
        $this->join($org, $mo);
        $pid = $this->actingAs($agent)->postJson('/workspace/content', ['name' => 'Club film', 'organization_id' => $org])->assertOk()->json('id');

        $feed = fn (User $u) => DB::table('person_change_feed')->where('user_id', $u->id)->where('kind', 'media_project')->where('item_id', $pid)->count();
        $this->assertSame(1, $feed($agent));
        $this->assertSame(1, $feed($mo));
        $this->assertSame(0, $feed($cy));

        // A rename by the officer reaches the member's screens.
        $this->actingAs($agent)->patchJson("/workspace/content/$pid", ['name' => 'Club film 2027'])->assertOk();
        $this->assertSame(2, $feed($mo));
        $rows = $this->actingAs($mo)->getJson('/workspace/changes?since=0&kinds=media_project')->assertOk()->json('rows');
        $this->assertSame([$pid, $pid], array_column($rows, 'id'));

        // A job step writes one row per project in the spacing time; a job that ends always writes one.
        putenv('CGA_CONTENT_BOARD_FEED_SECONDS=60');
        $jid = $this->jobFor($pid, $agent, 'running', 1, 5);
        $boardFeed = app(ContentBoardFeed::class);
        $this->assertSame(2, $boardFeed->jobMoved($jid, true));
        $this->assertSame(0, $boardFeed->jobMoved($jid, true));
        $this->assertSame(2, $boardFeed->jobMoved($jid));
        $this->assertSame(4, $feed($mo));
        $this->assertSame(0, $feed($cy));

        // A person's own project reaches only that person.
        $own = $this->actingAs($cy)->postJson('/workspace/content', ['name' => 'Diary'])->assertOk()->json('id');
        $this->assertSame(1, DB::table('person_change_feed')->where('item_id', $own)->count());
        $this->assertSame((string) $cy->id, (string) DB::table('person_change_feed')->where('item_id', $own)->value('user_id'));
    }
}
