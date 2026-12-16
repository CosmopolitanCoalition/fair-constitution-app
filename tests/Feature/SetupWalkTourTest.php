<?php

namespace Tests\Feature;

use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\S8_6;
use Illuminate\Support\Facades\DB;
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
}
