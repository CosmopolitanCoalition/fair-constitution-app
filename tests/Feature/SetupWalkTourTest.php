<?php

namespace Tests\Feature;

use App\Models\SocialSpace;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\S8_6;
use App\Services\Social\PrivateRoomService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\Stage8Fixtures;
use Tests\TestCase;

/**
 * Setup flow S8.6 (W-0788): the community walk and the guided tour keep their progress on the
 * server, in setup_progress with the other steps. Runs on the sqlite fixture connection with the
 * real step list. The walk pages themselves (COMMUNITY_WALK, a subset of the tour stops) are
 * pinned by tests/js/tourMode.test.mjs.
 */
class SetupWalkTourTest extends TestCase
{
    use Stage8Fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStage8();
    }

    public function test_the_walk_page_opens_on_the_asked_page_from_the_person_place(): void
    {
        $this->person(true);
        $person = $this->person(false, 'Ana Rivera');
        $this->settingsRow();
        $town = $this->place('Riverside', 2);
        $this->claim($person, $town, 'active', 30);

        $this->actingAs($person)->get('/setup/walk/S8.6?page=2')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/Steps/Stage8', false)
                ->where('part', 'walk')
                ->where('page', 2)
                ->where('pages', 3)
                ->where('place', ['id' => $town, 'name' => 'Riverside', 'slug' => 'riverside'])
                ->where('progress_url', '/api/setup/walk/progress'));

        $this->actingAs($person)->get('/setup/walk/S8.6?page=9')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('page', 3));
    }

    public function test_walk_and_tour_progress_is_stored_and_finish_closes_the_step(): void
    {
        $person = $this->person(true);
        $this->settingsRow();

        $this->actingAs($person)->postJson('/api/setup/walk/progress', [])->assertStatus(422);
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['page' => 4])->assertStatus(422);

        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['page' => 2])
            ->assertOk()->assertJson(['ok' => true, 'state' => 'running', 'summary' => 'Page 2 of 3']);
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['page' => 2])->assertOk();
        $row = DB::table('setup_progress')->where('step_id', 'S8.6')->first();
        $this->assertSame('running', $row->state);
        $this->assertSame((string) $person->id, $row->subject);
        $this->assertSame(1, (int) $row->run_count, 'a reload of the same page wrote a second run');
        $this->assertSame('running', app(SetupProgress::class)->state('S8.6', $person));

        // The guided tour reports its stops to the same row.
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['stop' => 7])->assertOk()->assertJson(['summary' => 'Tour stop 7']);
        $this->assertSame('Tour stop 7', DB::table('setup_progress')->where('step_id', 'S8.6')->value('summary'));

        // Finish goes through the one save address and ends on the home page.
        $this->actingAs($person)->postJson('/api/setup/step/S8.6', [])->assertStatus(422);
        $this->actingAs($person)->postJson('/api/setup/step/S8.6', ['finished' => true])
            ->assertOk()->assertJson(['ok' => true, 'next' => '/workspace']);
        $this->assertSame('done', app(SetupProgress::class)->state('S8.6', $person));

        // A finished walk stays finished when the tour goes on.
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['stop' => 9])->assertOk()->assertJson(['state' => 'done']);
        $this->assertSame('done', DB::table('setup_progress')->where('step_id', 'S8.6')->value('state'));
    }

    public function test_a_finished_walk_journey_reads_done_and_a_guest_stores_nothing(): void
    {
        $person = $this->person(false);
        $this->settingsRow();
        $this->assertNull((new S8_6)->probe($person));
        DB::table('journey_progress')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => (string) $person->id,
            'journey_id' => S8_6::JOURNEY, 'steps_done' => '[]', 'completed_at' => now()]);
        $this->assertSame('done', (new S8_6)->probe($person));

        auth()->logout();
        $this->postJson('/api/setup/walk/progress', ['page' => 1])->assertUnauthorized();
        $this->assertSame(0, DB::table('setup_progress')->count());
    }

    public function test_finish_gives_the_medal_of_the_community_walk(): void
    {
        $this->assertSame('awarded', config('cga.journeys.'.S8_6::JOURNEY.'.status'));
        $person = $this->person(true);
        $this->settingsRow();
        $achievements = $this->mock(AchievementService::class);
        $achievements->shouldReceive('awardSelf')->once()
            ->withArgs(fn (User $user, string $key) => (string) $user->id === (string) $person->id && $key === S8_6::JOURNEY)
            ->andReturnTrue();

        $this->actingAs($person)->postJson('/api/setup/step/S8.6', ['finished' => true])->assertOk()->assertJson(['ok' => true]);
        $this->assertNotNull(DB::table('journey_progress')->where('user_id', (string) $person->id)
            ->where('journey_id', S8_6::JOURNEY)->value('completed_at'));
        $this->assertSame('done', (new S8_6)->probe($person));
    }

    public function test_a_page_change_counts_no_new_run_and_a_tour_stop_keeps_a_skipped_walk_closed(): void
    {
        $person = $this->person(true);
        $this->settingsRow();
        $runs = fn () => (int) DB::table('setup_progress')->where('step_id', 'S8.6')->value('run_count');

        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['page' => 1])->assertOk();
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['page' => 2])->assertOk()->assertJson(['summary' => 'Page 2 of 3']);
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['stop' => 7])->assertOk()->assertJson(['summary' => 'Tour stop 7']);
        $this->assertSame(1, $runs(), 'a new page of the same walk counted a second run');
        $this->assertSame('Tour stop 7', DB::table('setup_progress')->where('step_id', 'S8.6')->value('summary'));

        // The person skips the walk. The guided tour goes on and does not open it again.
        $this->assertTrue(app(SetupProgress::class)->mark('S8.6', 'person', (string) $person->id, 'skipped', $person));
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['stop' => 8])->assertOk()->assertJson(['state' => 'skipped']);
        $this->assertSame('skipped', DB::table('setup_progress')->where('step_id', 'S8.6')->value('state'));
        $this->assertSame(1, $runs());

        // Opening the walk page itself starts the walk again: one more run.
        $this->actingAs($person)->postJson('/api/setup/walk/progress', ['page' => 1])->assertOk()->assertJson(['state' => 'running']);
        $this->assertSame('running', DB::table('setup_progress')->where('step_id', 'S8.6')->value('state'));
        $this->assertSame(2, $runs());
    }

    public function test_walk_page_two_offers_invite_a_guest_and_join_as_a_guest_when_the_owner_allows_it(): void
    {
        $person = $this->person(true);
        $this->settingsRow();
        (require base_path('database/migrations/2027_01_09_110100_add_guest_call_box_settings.php'))->up();
        Schema::dropIfExists('legislatures');
        Schema::create('legislatures', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id');
            $t->string('status')->default('active');
            $t->timestampsTz();
            $t->softDeletesTz();
        });
        $town = $this->place('Riverside', 2);
        $this->claim($person, $town, 'active', 30);
        $chamber = (string) Str::uuid();
        DB::table('legislatures')->insert(['id' => $chamber, 'jurisdiction_id' => $town, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        config(['matrix.livekit.api_key' => 'key', 'matrix.livekit.api_secret' => 'secret']);

        // The owner has not allowed walk-in guests: no 'Join as a guest'.
        $this->actingAs($person)->get('/setup/walk/S8.6?page=2')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('guests.calls_ready', true)
                ->where('guests.room_url', S8_6::GUEST_ROOM_URL)
                ->where('guests.walk_in_href', null));

        DB::table('instance_settings')->update(['guest_walk_in' => true]);
        $this->actingAs($person)->get('/setup/walk/S8.6?page=2')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('guests.walk_in_href', '/guest-call/walk-in/legislature/'.$chamber));

        // A dissolved chamber has no meeting to join.
        DB::table('legislatures')->update(['status' => 'dissolved']);
        $this->actingAs($person)->get('/setup/walk/S8.6?page=2')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('guests.walk_in_href', null));

        $vue = file_get_contents(resource_path('js/Pages/Setup/Steps/Stage8.vue'));
        $this->assertStringContainsString("t('c_setupstage8.walk_invite_guest')", $vue);
        $this->assertStringContainsString("t('c_setupstage8.walk_join_guest')", $vue);
    }

    public function test_invite_a_guest_opens_the_call_room_of_the_person_and_makes_it_once(): void
    {
        $person = $this->person(true);
        $this->settingsRow();
        Schema::dropIfExists('social_spaces');
        Schema::create('social_spaces', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('jurisdiction_id')->nullable();
            $t->uuid('owner_user_id')->nullable();
            $t->string('title')->nullable();
            $t->string('space_type')->default('group');
            $t->string('status')->default('open');
            $t->boolean('is_private')->default(true);
            $t->timestampsTz();
            $t->softDeletesTz();
        });

        config(['matrix.livekit.api_key' => '', 'matrix.livekit.api_secret' => '']);
        $this->actingAs($person)->postJson(S8_6::GUEST_ROOM_URL)->assertStatus(409)->assertJson(['ok' => false]);

        config(['matrix.livekit.api_key' => 'key', 'matrix.livekit.api_secret' => 'secret']);
        $made = (string) Str::uuid();
        $rooms = $this->mock(PrivateRoomService::class);
        $rooms->shouldReceive('create')->once()->andReturnUsing(function (User $owner, string $title) use ($made) {
            DB::table('social_spaces')->insert(['id' => $made, 'owner_user_id' => (string) $owner->id, 'title' => $title,
                'space_type' => SocialSpace::TYPE_GROUP, 'status' => SocialSpace::STATUS_OPEN, 'is_private' => true,
                'created_at' => now(), 'updated_at' => now()]);

            return SocialSpace::query()->findOrFail($made);
        });
        $this->actingAs($person)->postJson(S8_6::GUEST_ROOM_URL)->assertOk()->assertJson(['ok' => true, 'href' => '/civic/rooms/'.$made.'?guests=1']);
        // The second press opens the same room: create is not called again.
        $this->actingAs($person)->postJson(S8_6::GUEST_ROOM_URL)->assertOk()->assertJson(['href' => '/civic/rooms/'.$made.'?guests=1']);
    }
}
