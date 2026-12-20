<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Personal\ChangeFeed;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The change feed of one person (W-0590): a save on one screen is seen by the person's other
 * screens. Runs on the sqlite fixture connection with a minimal users table.
 */
class ChangeFeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('person_change_feed');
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
        foreach ([
            '2026_11_02_120000_create_personal_workspace_tables', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_140000_create_user_integrations_table', '2026_12_12_140000_owned_credentials',
            '2026_12_12_160000_signin_providers_and_two_factor', '2026_12_13_120000_create_households',
            '2026_12_22_120000_create_person_change_feed',
        ] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
        Cache::flush();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** The feed rows of one person, oldest first. */
    private function feedRows(User $u): array
    {
        return DB::table('person_change_feed')->where('user_id', $u->id)->orderBy('seq')->get()->all();
    }

    public function test_a_task_added_on_one_screen_is_in_the_feed_of_the_same_person_and_not_of_another(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');

        // A second screen of the same person starts from the newest number.
        $start = $this->actingAs($a)->getJson('/workspace/changes')->assertOk()->json();
        $this->assertSame(['latest' => 0, 'rows' => [], 'more' => false, 'reset' => false], $start);

        $id = $this->actingAs($a)->postJson('/workspace/api/tasks', ['title' => 'Buy milk'])->assertCreated()->json('data.id');

        $seen = $this->actingAs($a)->getJson('/workspace/changes?since=0&kinds=task')->assertOk()->json();
        $this->assertCount(1, $seen['rows']);
        $this->assertSame(['kind' => 'task', 'id' => $id, 'act' => 'added'], array_intersect_key($seen['rows'][0], ['kind' => 1, 'id' => 1, 'act' => 1]));
        $this->assertSame($seen['rows'][0]['seq'], $seen['latest']);
        // A screen that shows notes only gets no row, and still moves past the task row.
        $notes = $this->actingAs($a)->getJson('/workspace/changes?since=0&kinds=note')->assertOk()->json();
        $this->assertSame([], $notes['rows']);
        $this->assertSame($seen['latest'], $notes['latest']);

        // Another person sees nothing of it.
        $other = $this->actingAs($b)->getJson('/workspace/changes?since=0')->assertOk()->json();
        $this->assertSame([], $other['rows']);
        $this->assertSame(0, $other['latest']);
        $this->assertSame([], $this->feedRows($b));
    }

    public function test_the_feed_needs_a_signed_in_session(): void
    {
        $this->getJson('/workspace/changes?since=0')->assertStatus(401);
    }

    public function test_changes_and_removals_of_tasks_notes_events_and_contacts_are_recorded_by_id_only(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a);

        $task = $this->postJson('/workspace/api/tasks', ['title' => 'Secret plan title'])->assertCreated()->json('data.id');
        $this->patchJson("/workspace/api/tasks/$task", ['status' => 'done'])->assertOk();
        $this->deleteJson("/workspace/api/tasks/$task")->assertNoContent();
        $note = $this->postJson('/workspace/api/notes', ['body' => 'Private note body'])->assertCreated()->json('data.id');
        $this->patchJson("/workspace/api/notes/$note", ['pinned' => true])->assertOk();
        $event = $this->postJson('/workspace/api/events', ['title' => 'Dentist visit', 'starts_at' => '2030-01-07T09:00:00Z', 'ends_at' => '2030-01-07T10:00:00Z'])->assertCreated()->json('data.id');
        $this->postJson("/workspace/api/events/$event/cancel")->assertOk();
        $contact = $this->postJson('/workspace/api/contacts', ['name' => 'Cy Example', 'email' => 'cy@example.test'])->assertCreated()->json('data.id');
        $this->patchJson("/workspace/api/contacts/$contact", ['organization' => 'Example Works'])->assertOk();

        $rows = array_map(fn ($r) => [$r->kind, $r->item_id, $r->act], $this->feedRows($a));
        $this->assertSame([
            ['task', $task, 'added'], ['task', $task, 'changed'], ['task', $task, 'removed'],
            ['note', $note, 'added'], ['note', $note, 'changed'],
            ['event', $event, 'added'], ['event', $event, 'changed'],
            ['contact', $contact, 'added'], ['contact', $contact, 'changed'],
        ], $rows);

        // The table has no place for content, and no content is in any row.
        $this->assertEqualsCanonicalizing(['seq', 'user_id', 'kind', 'item_id', 'act', 'created_at'], Schema::getColumnListing('person_change_feed'));
        $all = json_encode(DB::table('person_change_feed')->get()).$this->getJson('/workspace/changes?since=0')->assertOk()->getContent();
        foreach (['Secret plan', 'Private note', 'Dentist', 'Cy Example', 'cy@example.test', 'Example Works'] as $text) {
            $this->assertStringNotContainsString($text, $all);
        }
    }

    public function test_the_read_returns_at_most_one_page_and_the_next_read_goes_on_from_there(): void
    {
        $a = $this->person('ann@example.test');
        $feed = app(ChangeFeed::class);
        for ($i = 0; $i < ChangeFeed::PAGE + 50; $i++) {
            $this->assertTrue($feed->record($a->id, 'task', (string) Str::uuid(), 'added'));
        }

        $first = $this->actingAs($a)->getJson('/workspace/changes?since=0')->assertOk()->json();
        $this->assertCount(ChangeFeed::PAGE, $first['rows']);
        $this->assertTrue($first['more']);
        $this->assertSame($first['rows'][ChangeFeed::PAGE - 1]['seq'], $first['latest']);

        $second = $this->actingAs($a)->getJson('/workspace/changes?since='.$first['latest'])->assertOk()->json();
        $this->assertCount(50, $second['rows']);
        $this->assertFalse($second['more']);
        $this->assertGreaterThan($first['latest'], $second['rows'][0]['seq']);

        $this->actingAs($a)->getJson('/workspace/changes?since=-1')->assertStatus(422);
        $this->actingAs($a)->getJson('/workspace/changes?since=abc')->assertStatus(422);
    }

    public function test_the_feed_of_one_person_is_trimmed_to_a_fixed_length(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $feed = app(ChangeFeed::class);
        $feed->record($b->id, 'note', (string) Str::uuid(), 'added');
        $feed->record($a->id, 'task', (string) Str::uuid(), 'added');
        $early = $feed->latest($a->id);
        for ($i = 0; $i < ChangeFeed::KEEP + 20; $i++) {
            $feed->record($a->id, 'task', (string) Str::uuid(), 'changed');
        }

        $this->assertSame(ChangeFeed::KEEP, DB::table('person_change_feed')->where('user_id', $a->id)->count());
        $this->assertSame(1, DB::table('person_change_feed')->where('user_id', $b->id)->count(), 'The trim of one person leaves the rows of another person.');
        // A screen that was away past the trim is told to load its whole list.
        $away = $feed->since($a->id, $early);
        $this->assertTrue($away['reset']);
        $this->assertCount(ChangeFeed::PAGE, $away['rows']);
        // A screen that is up to date is not.
        $this->assertFalse($feed->since($a->id, $feed->latest($a->id))['reset']);
    }

    public function test_a_secret_store_never_writes_to_the_feed(): void
    {
        $a = $this->person('ann@example.test');
        $this->actingAs($a);

        // Saving a credential and making an access key write no feed row.
        $this->postJson('/connections/secrets', ['name' => 'door', 'provider' => 'x', 'value' => 'door-code-123456'])->assertCreated();
        $this->postJson('/connections/keys', ['name' => 'k', 'scopes' => ['tasks:read']]);
        $this->assertSame(0, DB::table('person_change_feed')->count());

        // The feed accepts four kinds and four acts. Every other word is refused.
        $feed = app(ChangeFeed::class);
        foreach (['secret', 'credential', 'password', 'key', 'token', 'pin', 'ballot', 'vote', 'message', ''] as $kind) {
            $this->assertFalse($feed->record($a->id, $kind, (string) Str::uuid(), 'added'), "kind $kind");
        }
        $this->assertFalse($feed->record($a->id, 'task', (string) Str::uuid(), 'door-code-123456'));
        // An item id is an id. Text in its place is refused, so content cannot ride in that column.
        $this->assertFalse($feed->record($a->id, 'task', 'door-code-123456', 'added'));
        $this->assertFalse($feed->record(null, 'task', (string) Str::uuid(), 'added'));
        $this->assertSame(0, DB::table('person_change_feed')->count());
        // Lane workout-mode (W-0628): the live workout session is the fifth kind.
        // Lane content-board (W-0639): a content project is the sixth kind.
        $this->assertSame(['task', 'note', 'event', 'contact', 'workout', 'media_project'], ChangeFeed::KINDS);

        // No file of the credential and key stores names the feed.
        $files = array_merge(glob(app_path('Services/Credentials/*.php')) ?: [], [
            app_path('Support/SecretVault.php'), app_path('Support/ApiKeys.php'),
            app_path('Http/Controllers/Personal/ConnectionsController.php'), app_path('Http/Controllers/Personal/SecurityController.php'),
        ]);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('ChangeFeed', (string) file_get_contents($file), basename($file));
        }
    }

    public function test_the_rows_go_with_the_account(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $feed = app(ChangeFeed::class);
        $feed->record($a->id, 'task', (string) Str::uuid(), 'added');
        $feed->record($b->id, 'task', (string) Str::uuid(), 'added');

        DB::table('users')->where('id', $a->id)->delete();

        $this->assertSame(0, DB::table('person_change_feed')->where('user_id', $a->id)->count());
        $this->assertSame(1, DB::table('person_change_feed')->where('user_id', $b->id)->count());
    }

    /**
     * W-0590: a note or a task a household owns reaches the screens of every active member, not only
     * the actor and the owner. An invited member and a person outside the household get no row.
     */
    public function test_a_household_item_reaches_every_active_member_and_nobody_else(): void
    {
        $ann = $this->person('ann@example.test');
        $bo = $this->person('bo@example.test');
        $cy = $this->person('cy@example.test');
        $dee = $this->person('dee@example.test');
        $home = (string) Str::uuid();
        DB::table('households')->insert(['id' => $home, 'name' => 'Home', 'created_by' => $ann->id, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([[$ann, 'head', 'active'], [$bo, 'adult', 'active'], [$cy, 'adult', 'invited']] as [$who, $role, $status]) {
            DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $home, 'user_id' => $who->id, 'role' => $role, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        }

        // Ann adds a household note: Bo's screens get the row.
        $note = $this->actingAs($ann)->postJson('/workspace/api/notes', ['body' => 'Bins go out on Tuesday', 'household_id' => $home])->assertCreated()->json('data.id');
        $this->assertSame([['note', $note, 'added']], array_map(fn ($r) => [$r->kind, $r->item_id, $r->act], $this->feedRows($bo)));
        // Bo changes it: Ann's screens get the row.
        $this->actingAs($bo)->patchJson('/workspace/api/notes/'.$note, ['body' => 'Bins go out on Wednesday'])->assertOk();
        $this->assertSame(['added', 'changed'], array_map(fn ($r) => $r->act, $this->feedRows($ann)));

        // A task on the household's task list reaches every active member.
        $list = (string) Str::uuid();
        DB::table('task_projects')->insert(['id' => $list, 'user_id' => $ann->id, 'name' => 'Chores', 'household_id' => $home, 'created_at' => now(), 'updated_at' => now()]);
        $task = $this->actingAs($bo)->postJson('/workspace/api/tasks', ['title' => 'Mow the lawn', 'project_id' => $list])->assertCreated()->json('data.id');
        $this->assertContains($task, array_map(fn ($r) => $r->item_id, $this->feedRows($ann)));
        $this->actingAs($ann)->deleteJson('/workspace/api/tasks/'.$task)->assertNoContent();
        $this->assertSame(['added', 'removed'], array_map(fn ($r) => $r->act, array_values(array_filter($this->feedRows($bo), fn ($r) => $r->item_id === $task))));

        // An invited member and a person outside the household get nothing.
        $this->assertSame([], $this->feedRows($cy));
        $this->assertSame([], $this->feedRows($dee));
    }
}
