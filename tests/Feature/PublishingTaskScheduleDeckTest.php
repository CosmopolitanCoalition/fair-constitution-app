<?php

namespace Tests\Feature;

use App\Domain\Organizations\StaffTask;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Broadcast\BroadcastSchedules;
use App\Services\Matrix\MatrixPostingGateService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lane post-org-join (W-0645, W-0646 follow-up). The publishing task schedules an organization's
 * broadcast, a schedule that overlaps another one in the same room is refused, and removing a deck asks
 * for a confirmation and removes its slides in the same act.
 *
 * Runs on the sqlite fixture connection with hand-made users and organization tables. No outside service
 * is called.
 */
class PublishingTaskScheduleDeckTest extends TestCase
{
    private const CONCEPT = "Neighbours share tools.\nA shed with a booking list.";

    protected function setUp(): void
    {
        parent::setUp();
        config(['room_broadcast.secret' => 'test-stream-server-secret', 'room_broadcast.quality' => '720', 'room_broadcast.pipes' => sys_get_temp_dir().'/poj-'.Str::random(6)]);
        foreach (['media_deck_slides', 'media_jobs', 'media_project_items', 'media_projects', 'media_worker_switch', 'organization_files', 'organization_media_libraries',
            'org_staff_grants', 'org_memberships', 'organizations', 'matrix_rooms', 'social_spaces', 'users'] as $table) {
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
            '2026_12_12_140000_owned_credentials', '2026_12_13_110000_create_room_broadcasts_table', '2026_12_13_120000_create_households',
            '2026_12_18_100000_create_item_audiences', '2026_12_24_100000_organizations_own_assets', '2026_12_29_100000_create_media_worker_and_content_projects',
            '2026_12_30_130000_create_broadcast_schedules', '2026_12_30_140000_create_media_deck_slides'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The owner of a private room is read from these two tables.
        Schema::create('matrix_rooms', function ($t) {
            $t->uuid('id')->primary();
            $t->string('matrix_room_id');
            $t->string('entity_type')->nullable();
            $t->uuid('entity_id')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('owner_user_id')->nullable();
        });
        // The organization tables, with only the columns the delegation and ownership rules read.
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
        Storage::fake('local');
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake();
        // Every room named "!open..." admits the person. The room gate has its own tests.
        $this->app->bind(MatrixPostingGateService::class, fn () => new class extends MatrixPostingGateService
        {
            public function __construct() {}

            public function assertMayAccessPrivateRoom(User $actor, string $matrixRoomId): void
            {
                if (! str_starts_with($matrixRoomId, '!open')) {
                    throw new \RuntimeException('no');
                }
            }
        });
    }

    // ── Helpers ──────────────────────────────────────────────────────────────────────────────

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'),
            'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function organization(User $agent): string
    {
        $id = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $id, 'name' => 'Tool Club', 'status' => 'active', 'agent_user_id' => $agent->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function member(string $org, User $u, ?string $task = null): void
    {
        DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        if ($task !== null) {
            DB::table('org_staff_grants')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'grantee_user_id' => $u->id, 'task' => $task,
                'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Plans a broadcast of a room on this node only, from $from to $to hours after a whole hour at least one hour ahead. */
    private function schedule(User $u, string $room, float $from, float $to, array $extra = []): \Illuminate\Testing\TestResponse
    {
        $base = now()->addHours(2)->startOfHour();

        return $this->actingAs($u)->postJson('/broadcasts/schedules', $extra + [
            'room' => $room, 'title' => 'Town hall', 'on_node' => true, 'accounts' => [],
            'starts_at' => $base->copy()->addMinutes((int) round($from * 60))->toIso8601String(),
            'ends_at' => $base->copy()->addMinutes((int) round($to * 60))->toIso8601String(),
        ]);
    }

    // ── Tests ────────────────────────────────────────────────────────────────────────────────

    public function test_a_schedule_that_overlaps_another_in_the_same_room_is_refused(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $first = (string) $this->schedule($ann, '!open:hall', 0, 1)->assertStatus(201)->json('schedule.id');

        // The same room at an overlapping time is refused with a plain sentence, for the same person and for another.
        $this->schedule($ann, '!open:hall', 0.5, 1.5)->assertStatus(422)
            ->assertJsonPath('message', 'Another broadcast is already scheduled in this room at that time. Choose a time that does not overlap it.');
        $this->schedule($bo, '!open:hall', -0.5, 2)->assertStatus(422);
        $this->assertSame(1, DB::table('broadcast_schedules')->count());

        // Another room at the same time, and the same room right after the end, are allowed.
        $this->schedule($ann, '!open:yard', 0, 1)->assertStatus(201);
        $this->schedule($ann, '!open:hall', 1, 2)->assertStatus(201);

        // A cancelled schedule frees its time.
        $this->actingAs($ann)->postJson('/broadcasts/schedules/'.$first.'/cancel')->assertOk();
        $this->schedule($bo, '!open:hall', 0.25, 0.75)->assertStatus(201);
        $this->assertSame(15, Carbon::parse(DB::table('broadcast_schedules')->where('user_id', $bo->id)->value('starts_at'))->minute);
    }

    public function test_the_publishing_task_schedules_an_organization_broadcast(): void
    {
        $agent = $this->person('agent@example.test');
        $pub = $this->person('pub@example.test');
        $prof = $this->person('prof@example.test');
        $org = $this->organization($agent);
        $this->member($org, $pub, StaffTask::PUBLISHING);
        $this->member($org, $prof, StaffTask::PROFILE);
        $this->assertSame(StaffTask::PUBLISHING, BroadcastSchedules::ORG_TASK);

        $forOrg = ['owner_type' => 'organization', 'owner_id' => $org];
        $this->schedule($prof, '!open:hall', 0, 1, $forOrg)->assertForbidden();
        $this->schedule($pub, '!open:hall', 0, 1, $forOrg)->assertStatus(201)->assertJsonPath('schedule.owner', 'Tool Club');
        $this->schedule($agent, '!open:stage', 0, 1, $forOrg)->assertStatus(201);
    }

    public function test_removing_a_deck_asks_first_and_removes_its_slides(): void
    {
        $agent = $this->person('agent@example.test');
        $pub = $this->person('pub@example.test');
        $doc = $this->person('doc@example.test');
        $org = $this->organization($agent);
        $this->member($org, $pub, StaffTask::PUBLISHING);
        $this->member($org, $doc, StaffTask::DOCUMENTS);
        $pid = (string) $this->actingAs($agent)->postJson('/workspace/content', ['name' => 'Spring pitch', 'organization_id' => $org])->assertOk()->json('id');

        // A member with the publishing task builds a deck. A member with another task cannot.
        $this->actingAs($doc)->postJson("/workspace/content/$pid/decks", ['concept' => self::CONCEPT])->assertStatus(422);
        $deck = (string) $this->actingAs($pub)->postJson("/workspace/content/$pid/decks", ['concept' => self::CONCEPT])->assertOk()->json('id');
        $other = (string) $this->actingAs($pub)->postJson("/workspace/content/$pid/decks", ['concept' => 'A second deck.'])->assertOk()->json('id');
        $this->assertSame(6, DB::table('media_deck_slides')->where('deck_id', $deck)->count());

        // The item list of the project does not take a deck away without its slides.
        $this->actingAs($agent)->deleteJson("/workspace/content/$pid/items/$deck")->assertStatus(422)
            ->assertJsonPath('message', 'Remove a deck with the remove button of the deck. It asks first and removes its slides too.');
        // Without the confirmation nothing changes.
        $this->actingAs($pub)->deleteJson("/workspace/content/$pid/decks/$deck")->assertStatus(422)
            ->assertJsonPath('message', 'Confirm first. Removing the deck also removes its slides, and it cannot be undone.');
        $this->assertSame(6, DB::table('media_deck_slides')->where('deck_id', $deck)->count());
        // A member without the publishing task cannot remove it.
        $this->actingAs($doc)->deleteJson("/workspace/content/$pid/decks/$deck", ['confirm' => true])->assertStatus(422);
        $this->assertSame(6, DB::table('media_deck_slides')->where('deck_id', $deck)->count());

        // Confirmed: the deck and all its slides go in one act. The other deck stays.
        $res = $this->actingAs($pub)->deleteJson("/workspace/content/$pid/decks/$deck", ['confirm' => true])->assertOk();
        $this->assertSame(0, DB::table('media_deck_slides')->where('deck_id', $deck)->count());
        $this->assertNotNull(DB::table('media_project_items')->where('id', $deck)->value('deleted_at'));
        $this->assertSame([$other], array_column($res->json('decks.decks'), 'id'));
        $this->assertSame(6, DB::table('media_deck_slides')->where('deck_id', $other)->count());
        $this->actingAs($pub)->getJson("/workspace/content/$pid/decks/$deck/data")->assertNotFound();
    }
}
