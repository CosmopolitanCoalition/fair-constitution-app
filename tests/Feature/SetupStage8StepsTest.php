<?php

namespace Tests\Feature;

use App\Models\InstanceCapability;
use App\Services\Education\EducationCatalogService;
use App\Services\Federation\CapabilityService;
use App\Services\Federation\InstanceIdentityService;
use App\Services\Identity\MeshRoleGrantService;
use App\Services\ResidencyService;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\S8_1;
use App\Support\SetupContext;
use App\Support\SetupSteps;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\Concerns\Stage8Fixtures;
use Tests\TestCase;

/**
 * Setup flow stage 8 (W-0788, design rows S8.1 to S8.6): the step handlers of stage 8, on the
 * sqlite fixture connection with the real step list.
 */
class SetupStage8StepsTest extends TestCase
{
    use Stage8Fixtures;

    private const PARTS = ['S8.1' => 'data', 'S8.2' => 'rules', 'S8.3' => 'roles', 'S8.4' => 'home', 'S8.5' => 'host', 'S8.6' => 'walk'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStage8();
    }

    public function test_every_step_of_stage_8_has_a_handler_and_a_sample_that_reads_no_database(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        foreach (self::PARTS as $id => $part) {
            $handler = SetupSteps::handler($id);
            $this->assertNotNull($handler, "$id has no handler");
            $this->assertSame($id, $handler->id());
            $this->assertSame(S8_1::COMPONENT, $handler->component());
            $this->assertSame($part, $handler->part());
            foreach (['owner_full', 'invited', 'satellite'] as $variant) {
                $sample = $handler->sample(SetupContext::forVariant($variant));
                $this->assertSame($part, $sample['part'], "$id sample");
            }
        }
        $this->assertSame(0, $queries, 'a sample read the database');
        $this->assertFileExists(resource_path('js/Pages/Setup/Steps/Stage8.vue'));
    }

    public function test_the_host_steps_refuse_a_later_person_and_open_for_the_owner(): void
    {
        $owner = $this->person(true);
        $later = $this->person(false, 'Ana Rivera');
        $this->settingsRow();
        $this->place('Earth');
        $this->place('Riverside', 2);

        foreach (['S8.1', 'S8.2', 'S8.3', 'S8.5'] as $id) {
            $this->actingAs($later)->get('/setup/walk/'.$id)->assertForbidden();
            $this->actingAs($later)->postJson('/api/setup/step/'.$id, [])->assertForbidden();
        }

        $this->actingAs($owner)->get('/setup/walk/S8.1')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/Steps/Stage8', false)
                ->where('part', 'data')
                ->where('state', 'ready')
                ->where('counts.places', 2)
                ->where('setup.step', 'S8.1'));
        // The data alone does not close the step.
        $this->assertNotSame('done', app(SetupProgress::class)->state('S8.1', $owner));
        // The Learn tracks of the install seed do not close it either: the owner's save does.
        DB::table('education_tracks')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'key' => 'civics', 'title' => 'Civics']);
        $this->assertNotSame('done', (new SetupProgress)->state('S8.1', $owner));
        $catalog = Mockery::mock(EducationCatalogService::class);
        $catalog->shouldReceive('publish')->never();
        $this->app->instance(EducationCatalogService::class, $catalog);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.1', [])->assertOk();
        $this->assertSame('done', (new SetupProgress)->state('S8.1', $owner));
    }

    public function test_community_data_waits_while_the_download_runs_and_seeds_learn_once(): void
    {
        $owner = $this->person(true);
        $this->settingsRow();
        app(SetupProgress::class)->record('S4.1', 'box', null, 'running');

        $this->actingAs($owner)->get('/setup/walk/S8.1')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'running')->where('counts.places', 0));
        // No save without the data: a record would close the step before the Learn seed.
        $this->actingAs($owner)->postJson('/api/setup/step/S8.1', [])->assertStatus(422);
        $this->assertNull(DB::table('setup_progress')->where('step_id', 'S8.1')->value('state'));

        $this->place('Earth');
        $catalog = Mockery::mock(EducationCatalogService::class);
        $catalog->shouldReceive('publish')->once()->andReturn(['tracks' => 1, 'modules' => 1, 'questions' => 1]);
        $this->app->instance(EducationCatalogService::class, $catalog);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.1', [])->assertOk()->assertJson(['ok' => true]);

        // A box that has Learn tracks is not seeded again.
        DB::table('education_tracks')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'key' => 'civics', 'title' => 'Civics']);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.1', [])->assertOk();
    }

    public function test_founding_rules_show_the_hard_rules_locked_and_keep_or_change(): void
    {
        $owner = $this->person(true);
        $this->settingsRow();
        $earth = $this->place('Earth');
        DB::table('constitutional_settings')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'jurisdiction_id' => $earth,
            'residency_confirmation_days' => 45, 'election_interval_months' => 48]);

        $this->actingAs($owner)->get('/setup/walk/S8.2')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('part', 'rules')
                ->where('editable', true)
                ->where('hard.0', ['id' => 'voting', 'value' => 'STV', 'locked' => true])
                ->where('hard.1', ['id' => 'district_seats', 'value' => '5-9', 'locked' => true])
                ->where('amendable.0', ['id' => 'election_interval_months', 'value' => 48, 'locked' => false])
                ->where('amendable.1', ['id' => 'residency_confirmation_days', 'value' => 45, 'locked' => false]));

        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'maybe'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'keep'])->assertOk()->assertJson(['next' => null]);
        $this->assertSame('Defaults kept', DB::table('setup_progress')->where('step_id', 'S8.2')->value('summary'));

        // 'Change before launch' edits on this page and writes the root row, inside the bounds.
        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'change'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'change', 'values' => ['election_interval_months' => 61]])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'change', 'values' => ['type_b_seats_per_child' => 1]])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'change',
            'values' => ['election_interval_months' => 36, 'residency_confirmation_days' => 45]])->assertOk()->assertJson(['next' => null]);
        $row = DB::table('constitutional_settings')->where('jurisdiction_id', $earth)->first();
        $this->assertSame(36, (int) $row->election_interval_months);
        $this->assertSame(45, (int) $row->residency_confirmation_days);
        $this->assertSame('1 rule changed before launch', DB::table('setup_progress')->where('step_id', 'S8.2')->value('summary'));
        $this->assertSame(['instant' => false, 'days' => 45], app(ResidencyService::class)->rule());

        // After the community stamp the rules change only by an act: the step is done and set once.
        DB::table('instance_settings')->update(['community_setup_completed_at' => now()]);
        $this->assertSame('done', SetupSteps::handler('S8.2')->probe($owner));
        $this->actingAs($owner)->postJson('/api/setup/step/S8.2', ['choice' => 'change'])->assertStatus(409);
    }

    public function test_founding_roles_turn_on_channels_through_the_founding_service_path(): void
    {
        $owner = $this->person(true);
        $this->settingsRow();
        $identity = Mockery::mock(InstanceIdentityService::class);
        $identity->shouldReceive('ensureIdentity')->once();
        $this->app->instance(InstanceIdentityService::class, $identity);
        $caps = Mockery::mock(CapabilityService::class);
        $caps->shouldReceive('registerSelf')->times(count(InstanceCapability::SELF_ASSERTED));
        $this->app->instance(CapabilityService::class, $caps);
        $grants = Mockery::mock(MeshRoleGrantService::class);
        $grants->shouldReceive('selfGrantFounding')->andThrow(new \RuntimeException('needs consent'));
        $this->app->instance(MeshRoleGrantService::class, $grants);

        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'some'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'some', 'capabilities' => ['nope']])->assertStatus(422);
        // After the personal part (setup_completed_at set) a governed channel cannot self-grant:
        // the page marks it locked, 'all' turns on the others, and naming one is refused.
        $this->actingAs($owner)->get('/setup/walk/S8.3')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('part', 'roles')->where('open', true));
        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'some', 'capabilities' => ['voice.sfu']])
            ->assertStatus(422)->assertJsonValidationErrors(['capabilities']);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'all'])->assertOk();
        $this->assertSame('3 of 9 channels on', DB::table('setup_progress')->where('step_id', 'S8.3')->value('summary'));

        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'skip'])->assertOk();
        $this->assertSame('The owner stays operator', DB::table('setup_progress')->where('step_id', 'S8.3')->value('summary'));

        // After the community stamp the founding window is closed.
        DB::table('instance_settings')->update(['community_setup_completed_at' => now()]);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'all'])->assertStatus(422);
    }

    public function test_founding_roles_name_every_channel_that_fails_on_the_page(): void
    {
        $owner = $this->person(true);
        // Founding: the personal part is not finished, so a governed channel may self-grant.
        $this->settingsRow(['setup_completed_at' => null]);
        $identity = Mockery::mock(InstanceIdentityService::class);
        $identity->shouldReceive('ensureIdentity');
        $this->app->instance(InstanceIdentityService::class, $identity);
        $caps = Mockery::mock(CapabilityService::class);
        $caps->shouldReceive('registerSelf')->times(count(InstanceCapability::SELF_ASSERTED));
        $this->app->instance(CapabilityService::class, $caps);
        $grants = Mockery::mock(MeshRoleGrantService::class);
        $grants->shouldReceive('selfGrantFounding')->times(count(InstanceCapability::GOVERNED))->andThrow(new \RuntimeException('needs consent'));
        $this->app->instance(MeshRoleGrantService::class, $grants);

        $this->actingAs($owner)->postJson('/api/setup/step/S8.3', ['mode' => 'all'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['capabilities'])
            ->assertJsonPath('errors.capabilities.0', fn (string $m) => str_starts_with($m, 'These channels did not turn on: ') && str_ends_with($m, 'The others are on.'));
        $this->assertNull(DB::table('setup_progress')->where('step_id', 'S8.3')->value('summary'));
    }

    public function test_home_answers_at_its_walk_address_for_a_later_person_and_states_the_rule(): void
    {
        $this->person(true);
        $later = $this->person(false, 'Ana Rivera');
        $this->settingsRow();

        $this->actingAs($later)->get('/setup/walk/S8.4')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Setup/Steps/Stage8', false)
                ->where('part', 'home')
                ->where('rule', ['instant' => false, 'days' => 30])
                ->where('check_in.state', 'none')
                ->where('declares_here', true)
                ->where('urls.locate', '/civic/residency/locate'));

        // Ruling 2026-12-19, night: the rule is instant for a person with an accepted identity proof only.
        DB::table('users')->where('id', $later->id)->update(['identity_verified_at' => now(), 'identity_verified_via' => 'bridge']);
        $later = $later->fresh();
        $this->actingAs($later)->get('/setup/walk/S8.4')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rule', ['instant' => true, 'days' => 0]));

        // Nobody signed in: the entry of the box.
        auth()->logout();
        $this->get('/setup/walk/S8.4')->assertRedirect('/login');
    }

    public function test_home_check_in_days_feed_the_probe_and_the_finish_card_row(): void
    {
        $person = $this->person(false);
        $this->settingsRow();
        $town = $this->place('Riverside', 2);
        $this->assertSame('not_started', SetupSteps::handler('S8.4')->probe($person));

        $this->claim($person, $town, 'ping_monitoring', 12);
        try { app(\App\Services\ResidencyService::class)->checkIn($person); } catch (\Throwable $e) { $this->fail('DEBUG '.get_class($e).': '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()); }
        $this->assertSame('running', SetupSteps::handler('S8.4')->probe($person));
        $this->actingAs($person)->getJson('/api/setup/checkin')->assertOk()->assertJson([
            'state' => 'waiting', 'place' => ['id' => $town, 'name' => 'Riverside'], 'days' => 12, 'window' => 30,
            'days_left' => 18, 'instant' => false, 'rule' => ['instant' => false, 'days' => 30],
        ]);

        DB::table('residency_claims')->update(['status' => 'active']);
        $this->assertSame('done', SetupSteps::handler('S8.4')->probe($person));
        $this->actingAs($person)->getJson('/api/setup/checkin')->assertJson(['state' => 'confirmed', 'days_left' => 0]);

        auth()->logout();
        $this->getJson('/api/setup/checkin')->assertUnauthorized();
    }

    public function test_home_save_declares_through_the_residency_service_and_asks_nothing_else(): void
    {
        $person = $this->person(false);
        $this->settingsRow();
        $town = $this->place('Riverside', 2);
        $residency = Mockery::mock(ResidencyService::class)->makePartial();
        $residency->shouldReceive('declareHome')->once()->withArgs(fn ($user, $id) => (string) $user->id === (string) $person->id && $id === $town)->andReturn(false);
        $this->app->instance(ResidencyService::class, $residency);

        $this->actingAs($person)->postJson('/api/setup/step/S8.4', ['jurisdiction_id' => $town])->assertStatus(422);
        $this->actingAs($person)->postJson('/api/setup/step/S8.4', ['jurisdiction_id' => 'riverside', 'ping_consent' => true])->assertStatus(422);
        $this->actingAs($person)->postJson('/api/setup/step/S8.4', ['jurisdiction_id' => $town, 'ping_consent' => true])->assertOk();
        $row = DB::table('setup_progress')->where('step_id', 'S8.4')->first();
        $this->assertSame('person', $row->scope);
        $this->assertSame((string) $person->id, $row->subject);
        $this->assertSame('Home declared. Check in from home to confirm it.', $row->summary);
    }

    public function test_host_for_other_boxes_stores_the_policy(): void
    {
        $owner = $this->person(true);
        $this->settingsRow();
        $this->assertNull(SetupSteps::handler('S8.5')->probe($owner));
        $this->actingAs($owner)->get('/setup/walk/S8.5')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('part', 'host')->where('policy', 'approve'));

        $this->actingAs($owner)->postJson('/api/setup/step/S8.5', ['policy' => 'anyone'])->assertStatus(422);
        $this->actingAs($owner)->postJson('/api/setup/step/S8.5', ['policy' => 'open'])->assertOk();
        $run = json_decode((string) DB::table('instance_settings')->value('first_run'), true);
        $this->assertSame('open', $run['host_join']);
        $this->assertSame('done', SetupSteps::handler('S8.5')->probe($owner));
    }
}
