<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Models\User;
use App\Services\Assistant\ScreenContext;
use App\Services\Assistant\SpokenTasks;
use App\Services\Assistant\VoiceCommands;
use App\Services\Household\HouseholdFiles;
use App\Services\Household\SharedDisplay;
use App\Services\Routines\Routines;
use App\Services\Sharing\Audience;
use App\Services\Sharing\AudienceClasses;
use App\Support\ApiKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * W-0504 - the classes of a person's data. A ring on a class opens every item of the class, the
 * default is nobody, a class opens only to the rings its list names, busy times show no details,
 * and the read paths of the assistant and of the household files ask the same audience class.
 * Runs on the sqlite fixture connection with a minimal users table.
 */
class AudienceClassesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('household_files');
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
        foreach (['2026_11_02_120000_create_personal_workspace_tables', '2026_11_04_200000_create_node_choices_table', '2026_12_03_120000_create_personal_notes_table',
            '2026_12_03_130000_create_assistant_conversations_and_questions', '2026_12_13_120000_create_households', '2026_12_14_110000_create_household_files',
            '2026_12_16_110000_create_assistant_refusals_table', '2026_12_17_170000_create_join_requests_and_peer_links', '2026_12_18_100000_create_item_audiences'] as $m) {
            (require base_path("database/migrations/$m.php"))->up();
        }
        // The two organization tables, with only the columns the membership fact reads.
        Schema::dropIfExists('org_memberships');
        Schema::dropIfExists('organizations');
        Schema::create('organizations', function ($t) {
            $t->uuid('id')->primary();
            $t->string('name');
            $t->string('status')->default('active');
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
        $this->withoutMiddleware([RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function person(string $email): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => ucfirst(strtok($email, '@')), 'email' => $email, 'password' => Hash::make('pw'), 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    private function key(User $u): array
    {
        return ['Authorization' => 'Bearer '.ApiKeys::issue($u->id, 't', ['calendar:read', 'tasks:read', 'notes:read', 'crm:read'])['key'], 'Accept' => 'application/json'];
    }

    private function join(string $household, User $u, string $role): void
    {
        DB::table('household_members')->insert(['id' => (string) Str::uuid(), 'household_id' => $household, 'user_id' => $u->id, 'role' => $role,
            'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** A household that $head heads. Returns its id. */
    private function household(User $head): string
    {
        $h = (string) Str::uuid();
        DB::table('households')->insert(['id' => $h, 'name' => 'Home', 'created_by' => $head->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->join($h, $head, 'head');

        return $h;
    }

    private function note(User $u, string $body, ?string $household = null): string
    {
        $id = (string) Str::uuid();
        DB::table('personal_notes')->insert(['id' => $id, 'user_id' => $u->id, 'household_id' => $household, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /** A calendar of $u with one event that starts after $startsIn minutes and lasts $minutes. Returns [calendar id, event id]. */
    private function event(User $u, string $title, int $startsIn = 60, int $minutes = 60, ?string $calendar = null): array
    {
        $cal = $calendar ?? (string) Str::uuid();
        if ($calendar === null) {
            DB::table('personal_calendars')->insert(['id' => $cal, 'user_id' => $u->id, 'name' => 'Calendar', 'created_at' => now(), 'updated_at' => now()]);
        }
        $id = (string) Str::uuid();
        DB::table('personal_events')->insert(['id' => $id, 'user_id' => $u->id, 'calendar_id' => $cal, 'title' => $title,
            'starts_at' => now()->utc()->addMinutes($startsIn)->format('Y-m-d H:i:s'), 'ends_at' => now()->utc()->addMinutes($startsIn + $minutes)->format('Y-m-d H:i:s'),
            'created_at' => now(), 'updated_at' => now()]);

        return [$cal, $id];
    }

    /** A task list of $u with one open task on it. Returns the list id. */
    private function taskList(User $u, string $name, string $task): string
    {
        $list = (string) Str::uuid();
        DB::table('task_projects')->insert(['id' => $list, 'user_id' => $u->id, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $u->id, 'project_id' => $list, 'title' => $task, 'created_at' => now(), 'updated_at' => now()]);

        return $list;
    }

    private function organization(string $name, User ...$members): string
    {
        $org = (string) Str::uuid();
        DB::table('organizations')->insert(['id' => $org, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        foreach ($members as $u) {
            DB::table('org_memberships')->insert(['id' => (string) Str::uuid(), 'organization_id' => $org, 'user_id' => $u->id, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        return $org;
    }

    /** The owner sets the rings of one class through the settings address. */
    private function open(User $owner, string $class, array $rings)
    {
        return $this->actingAs($owner)->putJson('/settings/audience/item', ['kind' => 'data_class', 'id' => Audience::classKey($owner->id, $class), 'rings' => $rings]);
    }

    public function test_every_class_starts_closed_and_only_its_owner_sets_it(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $aud = app(Audience::class);

        foreach (array_keys(Audience::CLASSES) as $class) {
            $this->assertTrue($aud->mayClass($a->id, $a->id, $class), "The owner sees their own {$class}.");
            $this->assertFalse($aud->mayClass($b->id, $a->id, $class), "Another person does not see {$class} by default.");
            $this->assertFalse($aud->mayClass(null, $a->id, $class), "A person who is not signed in does not see {$class}.");
        }
        $this->assertFalse($aud->mayClass($a->id, $a->id, 'passwords'), 'An unknown class answers no.');
        $this->assertSame([], $aud->classesOpenTo($b->id));

        // Bo cannot read or set a class of Ann.
        $id = Audience::classKey($a->id, 'profile');
        $this->actingAs($b)->getJson("/settings/audience/item?kind=data_class&id=$id")->assertNotFound();
        $this->actingAs($b)->putJson('/settings/audience/item', ['kind' => 'data_class', 'id' => $id, 'rings' => [['ring' => 'public']]])->assertStatus(422);
        $this->assertSame(0, DB::table('item_audiences')->count());

        // The settings page lists every class. Mail, files and messages have no choice.
        $page = $this->actingAs($a)->get('/settings/audience', ['X-Inertia' => 'true'])->assertOk()->json('props');
        $this->assertSame(array_keys(Audience::CLASSES), array_column($page['classes'], 'class'));
        $fixed = array_column(array_filter($page['classes'], fn ($c) => $c['fixed']), 'class');
        $this->assertEqualsCanonicalizing(['mail', 'files', 'room_messages'], $fixed);
        $this->assertSame([], array_filter(array_column($page['classes'], 'shared')));
        $this->assertSame([], $page['shared']);
    }

    public function test_a_class_opens_only_to_the_rings_its_list_names(): void
    {
        $a = $this->person('ann@example.test');
        $h = $this->household($a);
        $org = $this->organization('River Cooperative', $a);

        // Mail is never opened to anybody.
        foreach ([['ring' => 'household', 'ring_id' => $h], ['ring' => 'organization', 'ring_id' => $org], ['ring' => 'public']] as $ring) {
            $this->open($a, 'mail', [$ring])->assertStatus(422);
            $this->open($a, 'files', [$ring])->assertStatus(422);
            $this->open($a, 'room_messages', [$ring])->assertStatus(422);
        }
        // Notes, tasks, calendar details and contacts never go to an organization, the community or everyone as a whole class.
        foreach (['notes', 'tasks', 'calendar', 'contacts'] as $class) {
            $this->open($a, $class, [['ring' => 'organization', 'ring_id' => $org]])->assertStatus(422);
            $this->open($a, $class, [['ring' => 'public']])->assertStatus(422);
            $this->open($a, $class, [['ring' => 'household', 'ring_id' => $h]])->assertOk();
        }
        // Busy times go to an organization. They never go to everyone.
        $this->open($a, 'free_busy', [['ring' => 'organization', 'ring_id' => $org]])->assertOk();
        $this->open($a, 'free_busy', [['ring' => 'public']])->assertStatus(422);
        // The choices the control offers follow the same list.
        $options = $this->actingAs($a)->getJson('/settings/audience/item?kind=data_class&id='.Audience::classKey($a->id, 'notes'))->assertOk()->json('data.options');
        $this->assertSame([], $options['organizations']);
        $this->assertFalse($options['public']);
        $this->assertSame([$h], array_column($options['households'], 'id'));

        // A row that names a closed ring opens nothing, however it got there.
        $b = $this->person('bo@example.test');
        DB::table('item_audiences')->insert(['id' => (string) Str::uuid(), 'kind' => 'data_class', 'item_id' => Audience::classKey($a->id, 'mail'), 'owner_user_id' => $a->id,
            'ring' => 'public', 'ring_id' => null, 'guests' => false, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse(app(Audience::class)->mayClass($b->id, $a->id, 'mail'));
        $this->assertFalse(app(Audience::class)->mayClass(null, $a->id, 'mail'));
    }

    public function test_a_class_ring_opens_every_item_of_the_class_and_follows_the_membership(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $g = $this->person('gus@example.test');
        $c = $this->person('cy@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        $this->join($h, $g, 'guest');
        $aud = app(Audience::class);
        $first = $this->note($a, 'Shopping list');
        $second = $this->note($a, 'Packing list');
        [$cal, $event] = $this->event($a, 'Dentist');
        $list = $this->taskList($a, 'Chores', 'Take out the bins');
        DB::table('personal_tasks')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'title' => 'Private errand', 'created_at' => now(), 'updated_at' => now()]);

        // A guests flag sent for a class is not kept. A whole class is never opened to guests.
        $this->open($a, 'notes', [['ring' => 'household', 'ring_id' => $h, 'guests' => true]])->assertOk();
        $this->assertSame(0, DB::table('item_audiences')->where('guests', true)->count());
        $this->open($a, 'calendar', [['ring' => 'household', 'ring_id' => $h]])->assertOk();
        $this->open($a, 'tasks', [['ring' => 'household', 'ring_id' => $h]])->assertOk();

        foreach ([['note', $first], ['note', $second], ['calendar', $cal], ['event', $event], ['task_list', $list]] as [$kind, $id]) {
            $this->assertTrue($aud->may($b->id, $kind, $id), "A full member sees the {$kind}.");
            $this->assertFalse($aud->may($g->id, $kind, $id), "A guest does not see the {$kind}.");
            $this->assertFalse($aud->may($c->id, $kind, $id), "A person outside does not see the {$kind}.");
            $this->assertFalse($aud->may(null, $kind, $id));
            $this->assertFalse($aud->mayGuest($h, $kind, $id), 'The shared display with a guest does not show it.');
        }
        $this->assertSame([], app(SharedDisplay::class)->shared($h)['notes']);
        $this->assertEqualsCanonicalizing([$first, $second], $aud->readable($b->id, 'note'));
        $this->assertSame(['notes', 'tasks', 'calendar'], $aud->classesOpenTo($b->id)[$a->id]);
        $this->assertSame([], $aud->classesOpenTo($g->id));

        // Each list page of Bo gives the same answer. A task on no list stays with Ann.
        app('auth')->forgetGuards();
        [$kb, $kc] = [$this->key($b), $this->key($c)];
        $this->assertEqualsCanonicalizing(['Shopping list', 'Packing list'], array_column($this->getJson('/api/v1/notes', $kb)->assertOk()->json('data'), 'body'));
        $this->assertSame(['Dentist'], array_column($this->getJson('/api/v1/events', $kb)->assertOk()->json('data'), 'title'));
        $this->assertSame(['Take out the bins'], array_column($this->getJson('/api/v1/tasks', $kb)->assertOk()->json('data'), 'title'));
        $this->assertSame([], $this->getJson('/api/v1/notes', $kc)->assertOk()->json('data'));

        // The page of Bo names Ann and the classes she opened.
        $shared = $this->actingAs($b)->get('/settings/audience', ['X-Inertia' => 'true'])->assertOk()->json('props.shared');
        $this->assertSame([['id' => $a->id, 'name' => 'Ann', 'classes' => ['notes', 'tasks', 'calendar']]], $shared);

        // A new note of Ann is seen with no further step. A note the household owns is not part of her class.
        $third = $this->note($a, 'New idea');
        $this->assertTrue($aud->may($b->id, 'note', $third));

        // Bo leaves the household. He loses sight of the whole class at once.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertFalse($aud->may($b->id, 'note', $first));
        $this->assertFalse($aud->may($b->id, 'event', $event));
        $this->assertSame([], $aud->readable($b->id, 'note'));
        $this->assertSame([], $aud->classesOpenTo($b->id));
        app('auth')->forgetGuards();
        $this->assertSame([], $this->getJson('/api/v1/notes', $kb)->assertOk()->json('data'));

        // Ann closes the class again. Nothing is left open.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'active']);
        $this->assertTrue($aud->may($b->id, 'note', $first));
        $this->open($a, 'notes', [])->assertOk();
        $this->assertFalse($aud->may($b->id, 'note', $first));
        $this->assertTrue($aud->may($b->id, 'calendar', $cal), 'The other classes stay as they were.');
    }

    public function test_busy_times_show_the_start_and_the_end_and_nothing_else(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00', 'UTC'));
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $org = $this->organization('River Cooperative', $a, $b);
        [$cal] = $this->event($a, 'Dentist', 60, 60);
        // The second event overlaps the first. The two are given as one busy time.
        $this->event($a, 'Secret meeting', 90, 60, $cal);
        $this->event($a, 'Dinner', 600, 30, $cal);
        // A cancelled event and an event far ahead are not busy times in the next 7 days.
        [, $gone] = $this->event($a, 'Cancelled', 300, 30, $cal);
        DB::table('personal_events')->where('id', $gone)->update(['status' => 'cancelled']);
        $this->event($a, 'Next month', 60 * 24 * 20, 30, $cal);
        $classes = app(AudienceClasses::class);

        $this->assertNull($classes->busy($b->id, $a->id), 'Busy times are closed by default.');
        $this->actingAs($b)->getJson("/settings/audience/person/{$a->id}/busy")->assertNotFound();
        $this->open($a, 'free_busy', [['ring' => 'organization', 'ring_id' => $org]])->assertOk();

        $times = $this->actingAs($b)->getJson("/settings/audience/person/{$a->id}/busy")->assertOk()->json('data');
        $this->assertCount(2, $times);
        $this->assertSame([['starts_at', 'ends_at'], ['starts_at', 'ends_at']], array_map('array_keys', $times));
        $this->assertTrue(Carbon::parse($times[0]['starts_at'])->equalTo(now()->addMinutes(60)));
        $this->assertTrue(Carbon::parse($times[0]['ends_at'])->equalTo(now()->addMinutes(150)));
        $this->assertTrue(Carbon::parse($times[1]['starts_at'])->equalTo(now()->addMinutes(600)));
        $this->assertStringNotContainsString('Dentist', json_encode($times));
        $this->assertCount(3, $classes->busy($b->id, $a->id, 31));

        // Busy times do not open the calendar. Bo reads no event of Ann.
        $this->assertFalse(app(Audience::class)->may($b->id, 'calendar', $cal));
        app('auth')->forgetGuards();
        $this->assertSame([], $this->getJson('/api/v1/events', $this->key($b))->assertOk()->json('data'));
        // A person outside the organization, and a person who does not exist, both answer "not found".
        $this->actingAs($c)->getJson("/settings/audience/person/{$a->id}/busy")->assertNotFound();
        $this->actingAs($b)->getJson('/settings/audience/person/'.Str::uuid().'/busy')->assertNotFound();
        // Bo's membership ends. The next read is refused.
        DB::table('org_memberships')->where('user_id', $b->id)->update(['status' => 'ended']);
        $this->actingAs($b)->getJson("/settings/audience/person/{$a->id}/busy")->assertNotFound();
        $this->assertSame([], $this->actingAs($b)->get('/settings/audience', ['X-Inertia' => 'true'])->assertOk()->json('props.shared'));
    }

    public function test_the_profile_class_opens_every_profile_field(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $aud = app(Audience::class);

        $this->assertSame([], $aud->profile($b->id, $a->id));
        $this->open($a, 'profile', [['ring' => 'public']])->assertOk();
        $this->assertSame(['name' => 'Ann', 'email' => 'ann@example.test', 'timezone' => 'UTC'], $aud->profile($b->id, $a->id));
        $this->assertSame(['name' => 'Ann', 'email' => 'ann@example.test', 'timezone' => 'UTC'], $aud->profile(null, $a->id));
        $this->open($a, 'profile', [])->assertOk();
        $this->assertSame([], $aud->profile(null, $a->id));
    }

    public function test_the_assistant_read_paths_ask_the_audience_class(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00', 'UTC'));
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        $aud = app(Audience::class);
        $note = $this->note($a, 'Gate code');
        $private = $this->note($a, 'Diary');
        [$cal] = $this->event($a, 'Dentist', 60, 30);
        $list = $this->taskList($a, 'Chores', 'Take out the bins');
        $hidden = $this->taskList($a, 'Surprise', 'Buy a present');
        $this->assertNull($aud->set($a->id, 'note', $note, [['ring' => 'household', 'ring_id' => $h]]));
        $this->assertNull($aud->set($a->id, 'calendar', $cal, [['ring' => 'household', 'ring_id' => $h]]));
        $this->assertNull($aud->set($a->id, 'task_list', $list, [['ring' => 'household', 'ring_id' => $h]]));

        // The item in front of the person: a note opened to the household counts, a private note does not.
        $ctx = app(ScreenContext::class);
        $this->assertSame($note, $ctx->item($b->id, ['kind' => 'note', 'id' => $note])['id'] ?? null);
        $this->assertNull($ctx->item($b->id, ['kind' => 'note', 'id' => $private]));

        // Spoken tasks: the list opened to the household is read. The list that was not opened is not.
        $said = app(SpokenTasks::class)->due($b->id, 'all', 'UTC');
        $this->assertStringContainsString('Take out the bins', $said);
        $this->assertStringNotContainsString('Buy a present', $said);
        // A ring gives sight only. Bo cannot finish a task on a list that Ann only showed him.
        app(SpokenTasks::class)->handle($b->id, 'finish the task take out the bins', 'UTC');
        $this->assertSame('open', DB::table('personal_tasks')->where('title', 'Take out the bins')->value('status'));

        // Voice commands and routines: the calendars the person may see come from the audience class.
        $voice = (new \ReflectionClass(VoiceCommands::class))->newInstanceWithoutConstructor();
        $calendars = new \ReflectionMethod(VoiceCommands::class, 'sharedCalendars');
        $this->assertSame([$cal], $calendars->invoke($voice, $b->id));
        $routines = (new \ReflectionClass(Routines::class))->newInstanceWithoutConstructor();
        $events = new \ReflectionMethod(Routines::class, 'events');
        $this->assertStringContainsString('Dentist', $events->invoke($routines, $b->id, 'UTC'));

        // Bo leaves the household. Every one of these reads shows nothing of Ann.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertNull($ctx->item($b->id, ['kind' => 'note', 'id' => $note]));
        $this->assertStringNotContainsString('Take out the bins', app(SpokenTasks::class)->due($b->id, 'all', 'UTC'));
        $this->assertSame([], $calendars->invoke($voice, $b->id));
        $this->assertStringNotContainsString('Dentist', $events->invoke($routines, $b->id, 'UTC'));
    }

    public function test_a_household_file_is_read_through_the_audience_class(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $c = $this->person('cy@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'guest');
        $file = (string) Str::uuid();
        DB::table('household_files')->insert(['id' => $file, 'household_id' => $h, 'user_id' => $a->id, 'name' => 'Lease.pdf', 'mime' => 'application/pdf',
            'bytes' => 10, 'path' => "households/$h/$file", 'created_at' => now(), 'updated_at' => now()]);
        $aud = app(Audience::class);

        $this->assertTrue($aud->may($a->id, 'file', $file));
        $this->assertTrue($aud->may($b->id, 'file', $file), 'A guest of the household reads its files.');
        $this->assertFalse($aud->may($c->id, 'file', $file));
        $this->assertFalse($aud->may(null, 'file', $file));
        $this->assertSame(['Lease.pdf'], array_column(app(HouseholdFiles::class)->list($b->id, $h), 'name'));
        $this->assertSame([], app(HouseholdFiles::class)->list($c->id, $h));
        // Nobody sets another audience on a file. It belongs to the household.
        $this->assertTrue($this->actingAs($a)->getJson("/settings/audience/item?kind=file&id=$file")->assertOk()->json('data.fixed'));
        $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => 'file', 'id' => $file, 'rings' => [['ring' => 'public']]])->assertStatus(422);
        $this->actingAs($c)->get("/household/$h/files/$file")->assertNotFound();

        // Bo leaves. He reads no file of the household.
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertFalse($aud->may($b->id, 'file', $file));
        $this->assertSame([], app(HouseholdFiles::class)->list($b->id, $h));
        $this->actingAs($b)->get("/household/$h/files/$file")->assertNotFound();
        // A deleted file is seen by nobody.
        DB::table('household_files')->where('id', $file)->update(['deleted_at' => now()]);
        $this->assertFalse($aud->may($a->id, 'file', $file));
    }

    /**
     * Page 8 of the mesh diagram (docs/architecture/NODE_MESH_AND_DATA_SHARING.drawio, "8 Who sees what"):
     * the most each audience may get of each class. "none" is never opened. The audience "peers I chose"
     * is the named-people ring; its cell on the page is an encrypted copy and is not part of this table.
     */
    private const PAGE_8 = [
        'notes' => ['household' => 'full', 'organization' => 'none', 'community' => 'none', 'public' => 'none'],
        'tasks' => ['household' => 'full', 'organization' => 'none', 'community' => 'none', 'public' => 'none'],
        'calendar' => ['household' => 'full', 'organization' => 'summary', 'community' => 'none', 'public' => 'none'],
        'free_busy' => ['household' => 'full', 'organization' => 'full', 'community' => 'summary', 'public' => 'none'],
        'contacts' => ['household' => 'full', 'organization' => 'summary', 'community' => 'none', 'public' => 'none'],
        'mail' => ['household' => 'none', 'organization' => 'none', 'community' => 'none', 'public' => 'none'],
        'files' => ['household' => 'full', 'organization' => 'full', 'community' => 'summary', 'public' => 'full'],
        'room_messages' => ['household' => 'full', 'organization' => 'full', 'community' => 'full', 'public' => 'none'],
        'profile' => ['household' => 'full', 'organization' => 'full', 'community' => 'full', 'public' => 'full'],
    ];

    /** Wave V: one pin for each class on page 8. No class opens past its row, and each class starts at none. */
    public function test_each_class_on_page_8_starts_at_none_and_never_opens_past_its_row(): void
    {
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        $org = $this->organization('River Cooperative', $a, $b);
        $aud = app(Audience::class);
        // The test saves more often in one minute than a person does.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $ringOf = fn (string $audience) => match ($audience) {
            'household' => ['ring' => 'household', 'ring_id' => $h],
            'organization' => ['ring' => 'organization', 'ring_id' => $org],
            default => ['ring' => $audience],
        };

        // Every data class of the page has a class in the code.
        $this->assertSame([], array_values(array_diff(array_keys(self::PAGE_8), array_keys(Audience::CLASSES))));
        foreach (self::PAGE_8 as $class => $row) {
            // The default outside "me" is none: a member of the same household and organization sees nothing.
            $this->assertTrue($aud->mayClass($a->id, $a->id, $class), "$class: me, always");
            $this->assertFalse($aud->mayClass($b->id, $a->id, $class), "$class: none by default");
            $this->assertFalse($aud->mayClass(null, $a->id, $class), "$class: none by default for a person who is not signed in");
            foreach ($row as $audience => $most) {
                $said = $this->open($a, $class, [$ringOf($audience)]);
                if ($most === 'none') {
                    // A cell that says "none" is refused, and a row that got there another way opens nothing.
                    $said->assertStatus(422);
                    DB::table('item_audiences')->insert(['id' => (string) Str::uuid(), 'kind' => 'data_class', 'item_id' => Audience::classKey($a->id, $class), 'owner_user_id' => $a->id,
                        'ring' => $ringOf($audience)['ring'], 'ring_id' => $ringOf($audience)['ring_id'] ?? null, 'guests' => false, 'created_at' => now(), 'updated_at' => now()]);
                    $this->assertFalse($aud->mayClass($b->id, $a->id, $class), "$class to $audience: page 8 says none");
                    $this->assertFalse($aud->mayClass(null, $a->id, $class), "$class to $audience: page 8 says none");
                    DB::table('item_audiences')->where('item_id', Audience::classKey($a->id, $class))->delete();

                    continue;
                }
                // A ring the code offers is one the page allows. A ring the code does not offer stays closed.
                $offered = in_array($ringOf($audience)['ring'], Audience::CLASSES[$class]['rings'], true);
                $said->assertStatus($offered ? 200 : 422);
                if ($offered) {
                    // Bo is a member of the household and of the organization. Bo holds no resident role here, so
                    // the community ring opens nothing to Bo (AudienceRingsTest covers a resident).
                    $this->assertSame($audience !== 'community', $aud->mayClass($b->id, $a->id, $class), "$class to $audience: opened by its owner");
                    // The owner lowers it again.
                    $this->open($a, $class, [])->assertOk();
                }
                $this->assertFalse($aud->mayClass($b->id, $a->id, $class), "$class: closed again");
            }
        }
        $this->assertSame(0, DB::table('item_audiences')->count());

        // "Summary" for the calendar to an organization is the busy times: start and end, no title.
        [$cal] = $this->event($a, 'Dentist', 60, 30);
        $this->open($a, 'free_busy', [$ringOf('organization')])->assertOk();
        $busy = $this->actingAs($b)->getJson("/settings/audience/person/{$a->id}/busy")->assertOk();
        $this->assertCount(1, $busy->json('data'));
        $this->assertSame(['starts_at', 'ends_at'], array_keys($busy->json('data.0')));
        $this->assertStringNotContainsString('Dentist', $busy->getContent());
        $this->assertFalse($aud->may($b->id, 'calendar', $cal), 'the organization gets no calendar details');
        $this->assertStringNotContainsString('Dentist', $this->getJson('/workspace/api/events')->assertOk()->getContent());

        // Mail: the list of one person never holds the mail of another, whatever is opened elsewhere.
        DB::table('mail_messages')->insert(['id' => (string) Str::uuid(), 'user_id' => $a->id, 'account' => 'home', 'external_id' => 'x-1', 'subject' => 'Bank letter',
            'received_at' => now(), 'is_read' => false, 'is_flagged' => false, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['notes', 'tasks', 'calendar', 'contacts', 'profile'] as $class) {
            $this->open($a, $class, [$ringOf('household')])->assertOk();
        }
        $this->assertStringNotContainsString('Bank letter', $this->actingAs($b)->getJson('/workspace/api/mail/messages')->assertOk()->getContent());
        $this->assertStringContainsString('Bank letter', $this->actingAs($a)->getJson('/workspace/api/mail/messages')->assertOk()->getContent());

        // Mail, files and room messages are not a kind of item a ring can be put on, so no single item opens them either.
        foreach (['mail', 'mail_message', 'room_message', 'message'] as $kind) {
            $this->assertNotContains($kind, Audience::KINDS);
            $this->actingAs($a)->putJson('/settings/audience/item', ['kind' => $kind, 'id' => (string) Str::uuid(), 'rings' => [['ring' => 'public']]])->assertStatus(422);
        }
    }

    /** Wave V: the line of facts the assistant is given ("right now") names shared calendars and lists through the audience check. */
    public function test_the_right_now_line_of_the_assistant_asks_the_audience_class(): void
    {
        $source = (string) file_get_contents(app_path('Services/Assistant/AssistantService.php'));
        $start = (int) strpos($source, 'private function rightNow(');
        $body = substr($source, $start, (int) strpos($source, 'private function guide(') - $start);
        $this->assertStringContainsString("->readable(\$userId, 'calendar', \$agenda['households'])", $body);
        $this->assertStringContainsString("->readable(\$userId, 'task_list', \$tasks['households'])", $body);
        $this->assertStringNotContainsString("DB::table('personal_calendars')", $body, 'the line no longer reads household rows past the audience check');
        $this->assertStringNotContainsString("DB::table('task_projects')", $body);

        // The read it uses: a calendar Ann opened to the household is named for Bo. One she did not open is not. After Bo leaves, none is.
        Carbon::setTestNow(Carbon::parse('2026-12-24 12:00:00', 'UTC'));
        $a = $this->person('ann@example.test');
        $b = $this->person('bo@example.test');
        $h = $this->household($a);
        $this->join($h, $b, 'adult');
        [$open] = $this->event($a, 'Dentist', 60, 30);
        [$private] = $this->event($a, 'Surprise party', 90, 30);
        $list = $this->taskList($a, 'Chores', 'Take out the bins');
        $aud = app(Audience::class);
        $this->assertNull($aud->set($a->id, 'calendar', $open, [['ring' => 'household', 'ring_id' => $h]]));
        $this->assertNull($aud->set($a->id, 'task_list', $list, [['ring' => 'household', 'ring_id' => $h]]));
        $this->assertSame([$open], $aud->readable($b->id, 'calendar', [$h]));
        $this->assertSame([$list], $aud->readable($b->id, 'task_list', [$h]));
        $this->assertNotContains($private, $aud->readable($b->id, 'calendar', [$h]));
        DB::table('household_members')->where('user_id', $b->id)->update(['status' => 'left']);
        $this->assertSame([], $aud->readable($b->id, 'calendar', [$h]));
        $this->assertSame([], $aud->readable($b->id, 'task_list', [$h]));
    }
}
