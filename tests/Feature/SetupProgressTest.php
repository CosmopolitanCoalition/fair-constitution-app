<?php

namespace Tests\Feature;

use App\Http\Middleware\BoundPageWork;
use App\Http\Middleware\EnforceNodeKits;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepCarLayout;
use App\Http\Middleware\RedirectIfSetupIncomplete;
use App\Http\Middleware\ScopeSharedDisplay;
use App\Http\Middleware\ServeSiteHost;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ShortLinkAddress;
use App\Http\Middleware\TrackSignedInSession;
use App\Models\User;
use App\Services\AchievementService;
use App\Services\JourneyService;
use App\Services\Setup\SetupProgress;
use App\Services\Setup\Steps\BaseStepPage;
use App\Support\SetupSteps;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** A step handler for the progress tests. Its probe answer is set by the test. */
class FakeProgressStep extends BaseStepPage
{
    public ?string $probeResult = null;

    public int $saves = 0;

    public function __construct(private readonly string $stepId) {}

    public function id(): string
    {
        return $this->stepId;
    }

    public function props(Request $request, array $ctx): array
    {
        return [];
    }

    public function rules(Request $request, array $ctx): array
    {
        return ['name' => ['required', 'string', 'max:40']];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        $this->saves++;

        return ['next' => null, 'summary' => 'Name saved', 'reload' => false];
    }

    public function probe(?User $user): ?string
    {
        return $this->probeResult;
    }
}

/**
 * Setup flow wave V1 (W-0774): the progress store, the probes, GET /api/setup/steps and
 * POST /api/setup/steps/{step}/state. Runs on the sqlite fixture connection with a step list of
 * test steps and the new migration file.
 */
class SetupProgressTest extends TestCase
{
    private const MIGRATION = 'database/migrations/2026_12_16_120000_create_setup_progress.php';

    private FakeProgressStep $probed;

    private FakeProgressStep $saving;

    protected function setUp(): void
    {
        parent::setUp();
        if (! config('app.key')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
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
        $this->makeSettingsTable();
        Schema::dropIfExists('setup_progress');
        $this->migrate();

        config(['cga.setup_steps' => [
            'stages' => ['T1', 'T2'],
            'variants' => ['owner_full'],
            'devices' => ['phone', 'tablet', 'desktop', 'tv', 'car'],
            'steps' => [
                $this->row('T1.1', ['kind' => 'required', 'asked' => ['person'], 'scope' => 'person']),
                $this->row('T1.2', ['kind' => 'required']),
                $this->row('T1.3', ['kind' => 'offered', 'asked' => ['person'], 'scope' => 'person']),
                $this->row('T1.4', ['kind' => 'offered', 'asked' => ['box'], 'scope' => 'box']),
                $this->row('T2.1', ['stage' => 'T2', 'kind' => 'deeper', 'asked' => ['box'], 'scope' => 'box']),
            ],
        ]]);
        $this->probed = new FakeProgressStep('T1.2');
        $this->saving = new FakeProgressStep('T1.1');
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_2', $this->probed);
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_1', $this->saving);

        $this->withoutVite();
        $this->withoutMiddleware([
            RedirectIfSetupIncomplete::class, ValidateCsrfToken::class, HandleInertiaRequests::class, EnforceNodeKits::class,
            TrackSignedInSession::class, ScopeSharedDisplay::class, KeepCarLayout::class, SetLocale::class, ServeSiteHost::class,
            BoundPageWork::class, ShortLinkAddress::class,
        ]);
    }

    private function makeSettingsTable(): void
    {
        Schema::dropIfExists('instance_settings');
        Schema::create('instance_settings', function ($t) {
            $t->uuid('id')->primary();
            $t->string('instance_name')->nullable();
            $t->string('setup_mode')->nullable();
            $t->timestampTz('setup_completed_at')->nullable();
            $t->timestampsTz();
            $t->softDeletesTz();
        });
    }

    private function migrate(): void
    {
        (require base_path(self::MIGRATION))->up();
    }

    private function row(string $id, array $with = []): array
    {
        return array_merge(['id' => $id, 'stage' => 'T1', 'kind' => 'required', 'asked' => ['box', 'person'], 'box_kinds' => ['full', 'satellite'],
            'light' => true, 'devices' => ['phone', 'tablet', 'desktop', 'tv', 'car'], 'repeat' => 'yes', 'page' => null,
            'terminal' => false, 'person' => null, 'choices' => 0, 'scope' => 'both', 'flow' => 'setup',
            'later_devices' => ['phone', 'tablet', 'desktop'], 'hidden_for' => [], 'needs_online' => false], $with);
    }

    private function person(bool $operator): User
    {
        $id = (string) Str::uuid();
        DB::table('users')->insert(['id' => $id, 'name' => 'Sam Rivera', 'email' => $id.'@example.org', 'password' => 'x',
            'is_operator' => $operator, 'created_at' => now(), 'updated_at' => now()]);

        return User::query()->findOrFail($id);
    }

    /** @return array<string, string> step id => state, from the answer of the index */
    private function states(array $json): array
    {
        $out = [];
        foreach ($json['stages'] as $stage) {
            foreach ($stage['steps'] as $step) {
                $out[$step['id']] = $step['state'];
            }
        }

        return $out;
    }

    public function test_record_upserts_and_counts_runs(): void
    {
        $owner = $this->person(true);
        $progress = app(SetupProgress::class);
        $progress->record('T1.1', 'person', (string) $owner->id, 'done', 'Name saved');
        $progress->record('T1.1', 'person', (string) $owner->id, 'done', 'Name saved again');
        $progress->record('T1.4', 'box', null, 'done', null);

        $this->assertSame(2, DB::table('setup_progress')->count());
        $person = DB::table('setup_progress')->where('step_id', 'T1.1')->first();
        $this->assertSame('person', $person->scope);
        $this->assertSame((string) $owner->id, $person->subject);
        $this->assertSame(2, (int) $person->run_count);
        $this->assertSame('Name saved again', $person->summary);
        $this->assertNotNull($person->done_at);
        $box = DB::table('setup_progress')->where('step_id', 'T1.4')->first();
        $this->assertSame('box', $box->subject);
        $this->assertSame(1, (int) $box->run_count);

        // A mark never deletes or overwrites a done row.
        $this->assertFalse($progress->mark('T1.4', 'box', null, 'parked'));
        $this->assertFalse($progress->mark('T1.4', 'box', null, 'not_started'));
        $this->assertSame('done', $progress->storedState('T1.4', 'box', null));

        // A mark changes the state of an open row with no run counted. A person row with no
        // person, an unknown step and an unknown state write nothing and never throw.
        $progress->record('T2.1', 'box', null, 'running');
        $this->assertTrue($progress->mark('T2.1', 'box', null, 'parked'));
        $this->assertSame(1, (int) DB::table('setup_progress')->where('step_id', 'T2.1')->value('run_count'));
        $this->assertSame('parked', DB::table('setup_progress')->where('step_id', 'T2.1')->value('state'));
        $progress->record('T1.1', 'person', null);
        $progress->record('NO.1', 'box', null);
        $progress->record('T1.4', 'box', null, 'finished');
        $this->assertSame(3, DB::table('setup_progress')->count());
        $this->assertTrue($progress->mark('T2.1', 'box', null, 'not_started'));
        $this->assertSame(2, DB::table('setup_progress')->count());
        $this->assertNull($progress->storedState('T2.1', 'box', null));
        $this->assertNull($progress->storedState('T1.1', 'person', null));
    }

    public function test_the_probe_wins_over_the_stored_tick(): void
    {
        $owner = $this->person(true);
        $progress = app(SetupProgress::class);
        $progress->record('T1.2', 'box', null, 'done');
        $progress->record('T1.2', 'person', (string) $owner->id, 'done');

        $this->probed->probeResult = 'not_started';
        $this->assertSame('not_started', app(SetupProgress::class)->state('T1.2', $owner));

        // No row, and the probe says done.
        DB::table('setup_progress')->delete();
        $this->probed->probeResult = 'done';
        $this->assertSame('done', app(SetupProgress::class)->state('T1.2', $owner));

        // A mark on a step that reads done is refused.
        $this->assertFalse($progress->mark('T1.2', 'box', null, 'skipped'));
        $this->assertNull($progress->storedState('T1.2', 'box', null));

        // A choice to skip stays when the probe says not started.
        $this->probed->probeResult = 'not_started';
        $this->assertTrue($progress->mark('T1.2', 'box', null, 'skipped'));
        $this->assertTrue($progress->mark('T1.2', 'person', (string) $owner->id, 'skipped'));
        $this->assertSame('skipped', app(SetupProgress::class)->state('T1.2', $owner));

        // No probe: the stored state.
        $this->probed->probeResult = null;
        $progress->record('T1.2', 'box', null, 'running');
        $this->assertSame('running', app(SetupProgress::class)->state('T1.2', $owner));
    }

    public function test_an_owner_gets_box_rows_and_own_rows(): void
    {
        $owner = $this->person(true);
        $other = $this->person(false);
        app(SetupProgress::class)->record('T1.3', 'person', (string) $owner->id, 'done');
        app(SetupProgress::class)->record('T1.3', 'person', (string) $other->id, 'parked');
        app(SetupProgress::class)->record('T1.4', 'box', null, 'done');

        $json = $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk()->json();
        $this->assertTrue($json['built']);
        $this->assertTrue($json['is_owner']);
        $this->assertFalse($json['personal_done']);
        $this->assertFalse($json['community_done']);
        $this->assertSame(['T1', 'T2'], array_column($json['stages'], 'id'));
        $states = $this->states($json);
        $this->assertSame(['T1.1', 'T1.2', 'T1.3', 'T1.4', 'T2.1'], array_keys($states));
        $this->assertSame('done', $states['T1.3']); // own row, never the other person's
        $this->assertSame('done', $states['T1.4']);
        $this->assertSame('not_started', $json['stages'][1]['state']);
        // T1.1 has a handler with no page, so Continue opens its stage card page.
        $this->assertSame('/setup/stage/T1.1', $json['continue']);
        $step = $json['stages'][0]['steps'][0];
        $this->assertSame(['id', 'state', 'kind', 'asked', 'repeat', 'summary', 'built', 'href'], array_keys($step));
        $this->assertSame('/setup/stage/T1.1', $step['href']);
        // Lane F2: the one count of setup progress. The box half (T1.2, T1.4, T2.1) and the person
        // half (T1.1, T1.2, T1.3), each closed over total. The This box home reads the same box count.
        $this->assertSame(['closed' => 1, 'total' => 3, 'done' => false], $json['progress']['box']);
        $this->assertSame(['closed' => 1, 'total' => 3, 'done' => false], $json['progress']['person']);
    }

    public function test_the_tally_counts_done_and_skipped_as_closed(): void
    {
        $this->assertSame(['closed' => 0, 'total' => 0, 'done' => false], SetupProgress::tally([]));
        $this->assertSame(['closed' => 2, 'total' => 3, 'done' => false], SetupProgress::tally(['done', 'skipped', 'parked']));
        $this->assertSame(['closed' => 2, 'total' => 2, 'done' => true], SetupProgress::tally(['done', 'skipped']));
    }

    public function test_a_later_person_gets_own_rows_only(): void
    {
        $this->person(true);
        $later = $this->person(false);
        app(SetupProgress::class)->record('T1.4', 'box', null, 'done');
        app(SetupProgress::class)->record('T1.3', 'person', (string) $later->id, 'parked');

        $json = $this->actingAs($later)->getJson('/api/setup/steps')->assertOk()->json();
        $this->assertFalse($json['is_owner']);
        $states = $this->states($json);
        $this->assertSame(['T1.1', 'T1.2', 'T1.3'], array_keys($states)); // no box row
        $this->assertSame('parked', $states['T1.3']);
        $this->assertSame(['T1'], array_column($json['stages'], 'id'));
        $this->assertSame('parked', $json['stages'][0]['state']);
        // Lane F2: a later person has no box half; the person half counts own rows only.
        $this->assertSame(['closed' => 0, 'total' => 0, 'done' => false], $json['progress']['box']);
        $this->assertSame(['closed' => 0, 'total' => 3, 'done' => false], $json['progress']['person']);
    }

    public function test_mark_refuses_a_required_step_and_stores_skipped_for_an_offered_step(): void
    {
        $owner = $this->person(true);
        $this->actingAs($owner)->postJson('/api/setup/steps/T1.1/state', ['state' => 'skipped'])
            ->assertStatus(422)->assertJson(['error' => 'step_required']);
        $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => 'finished'])
            ->assertStatus(422)->assertJson(['error' => 'state_unknown']);
        $this->assertSame(0, DB::table('setup_progress')->count());

        $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => 'skipped'])
            ->assertOk()->assertJson(['ok' => true, 'step' => 'T1.3', 'state' => 'skipped']);
        $row = DB::table('setup_progress')->where('step_id', 'T1.3')->first();
        $this->assertSame('skipped', $row->state);
        $this->assertSame('person', $row->scope);
        $this->assertSame((string) $owner->id, $row->subject);
        $this->assertSame(0, (int) $row->run_count);

        // A later person may not mark a box step. An unknown step answers 404.
        $later = $this->person(false);
        $this->actingAs($later)->postJson('/api/setup/steps/T1.4/state', ['state' => 'skipped'])->assertForbidden();
        $this->actingAs($later)->postJson('/api/setup/steps/NO.1/state', ['state' => 'skipped'])->assertNotFound();

        // not_started clears the choice.
        $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => 'not_started'])
            ->assertOk()->assertJson(['state' => 'not_started']);
        $this->assertSame(0, DB::table('setup_progress')->count());
    }

    public function test_the_migration_fills_the_community_stamp_only_for_a_box_that_is_not_personal(): void
    {
        Schema::dropIfExists('setup_progress');
        $this->makeSettingsTable();
        $at = '2026-12-01 10:00:00';
        $rows = [
            'old' => ['setup_mode' => null, 'setup_completed_at' => $at],
            'solo' => ['setup_mode' => 'solo', 'setup_completed_at' => $at],
            'personal' => ['setup_mode' => 'personal', 'setup_completed_at' => $at],
            'open' => ['setup_mode' => null, 'setup_completed_at' => null],
        ];
        foreach ($rows as $name => $values) {
            DB::table('instance_settings')->insert($values + ['id' => (string) Str::uuid(), 'instance_name' => $name]);
        }
        $this->migrate();

        $stamps = DB::table('instance_settings')->pluck('community_setup_completed_at', 'instance_name')->all();
        $this->assertNotNull($stamps['old']);
        $this->assertNotNull($stamps['solo']);
        $this->assertNull($stamps['personal']);
        $this->assertNull($stamps['open']);
        $this->assertTrue(Schema::hasTable('setup_progress'));

        // The model reads the stamp.
        $settings = \App\Models\InstanceSettings::query()->where('instance_name', 'solo')->first();
        $this->assertTrue($settings->isCommunitySetupComplete());
        $this->assertFalse(\App\Models\InstanceSettings::query()->where('instance_name', 'personal')->first()->isCommunitySetupComplete());

        // A second run changes nothing and does not fail.
        $this->migrate();
        $this->assertSame(4, DB::table('instance_settings')->count());
    }

    public function test_a_save_through_the_one_save_address_writes_one_row(): void
    {
        $owner = $this->person(true);
        $this->actingAs($owner)->postJson('/api/setup/step/T1.1', ['name' => 'Sam'])->assertOk();
        $this->assertSame(1, $this->saving->saves);
        $this->assertSame(1, DB::table('setup_progress')->count());
        $row = DB::table('setup_progress')->first();
        $this->assertSame('T1.1', $row->step_id);
        $this->assertSame('person', $row->scope);
        $this->assertSame((string) $owner->id, $row->subject);
        $this->assertSame('done', $row->state);
        $this->assertSame('Name saved', $row->summary);
        $this->assertSame(1, (int) $row->run_count);
    }

    public function test_a_stage_is_done_when_its_required_steps_are_closed(): void
    {
        // Design S1.4: after the first run stage 1 is done, and its offered step stays on the card.
        $owner = $this->person(true);
        $this->probed->probeResult = 'done';
        app(SetupProgress::class)->record('T1.1', 'person', (string) $owner->id, 'done');

        $json = $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk()->json();
        $states = $this->states($json);
        $this->assertSame('done', $json['stages'][0]['state']);
        $this->assertSame('not_started', $states['T1.3']);
        $this->assertSame('/setup/stage/T1.3', $json['stages'][0]['continue']);
        $this->assertSame('/setup/stage/T1.3', $json['continue']);
        // A stage with no required step reads all its steps.
        $this->assertSame('not_started', $json['stages'][1]['state']);
        app(SetupProgress::class)->mark('T2.1', 'box', null, 'skipped');
        $json = $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk()->json();
        $this->assertSame('done', $json['stages'][1]['state']);

        $this->assertSame('done', SetupProgress::stageState(['done', 'not_started'], ['required', 'offered']));
        $this->assertSame('done', SetupProgress::stageState(['skipped', 'parked'], ['fixed', 'deeper']));
        $this->assertSame('running', SetupProgress::stageState(['running', 'done'], ['required', 'offered']));
        $this->assertSame('not_started', SetupProgress::stageState(['not_started'], ['offered']));
        $this->assertSame('done', SetupProgress::stageState(['skipped', 'done'], ['offered', 'deeper']));
        $this->assertSame('not_started', SetupProgress::stageState(['done', 'not_started']));
        $this->assertSame('not_started', SetupProgress::stageState([]));
    }

    public function test_the_setup_medals_come_from_the_server_only(): void
    {
        // A hand tick on the general journey address is refused for both setup journeys.
        foreach ([SetupProgress::BOX_JOURNEY, SetupProgress::PERSON_JOURNEY] as $journeyId) {
            $this->assertSame('awarded', config('cga.journeys.'.$journeyId.'.status'));
            try {
                app(JourneyService::class)->markStep($this->person(false), $journeyId, 0);
                $this->fail('a hand tick on '.$journeyId.' was accepted');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }

        Schema::dropIfExists('journey_progress');
        Schema::create('journey_progress', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('journey_id', 64);
            $t->json('steps_done')->default('[]');
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
        });
        $owner = $this->person(true);
        $later = $this->person(false);
        $awarded = [];
        $this->mock(AchievementService::class, function ($mock) use (&$awarded) {
            $mock->shouldReceive('awardSelf')->andReturnUsing(function (User $user, string $key) use (&$awarded) {
                $awarded[] = [(string) $user->id, $key];

                return true;
            });
        });

        // Setup open: no medal.
        $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk();
        $this->assertSame([], $awarded);

        // Every row closed for the owner: both medals, once each, however often the card loads.
        $this->probed->probeResult = 'done';
        $progress = app(SetupProgress::class);
        $progress->record('T1.1', 'person', (string) $owner->id, 'done');
        $progress->mark('T1.3', 'person', (string) $owner->id, 'skipped');
        $progress->mark('T1.4', 'box', null, 'skipped');
        $progress->mark('T2.1', 'box', null, 'skipped');
        $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk();
        $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk();
        $this->assertSame([[(string) $owner->id, SetupProgress::BOX_JOURNEY], [(string) $owner->id, SetupProgress::PERSON_JOURNEY]], $awarded);
        $rows = DB::table('journey_progress')->where('user_id', (string) $owner->id)->get();
        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertNotNull($row->completed_at);
            $this->assertSame([0], json_decode($row->steps_done, true));
        }

        // A later person with own rows closed gets the person medal only, never the box medal.
        $awarded = [];
        $progress->record('T1.1', 'person', (string) $later->id, 'done');
        $progress->mark('T1.3', 'person', (string) $later->id, 'skipped');
        $this->actingAs($later)->getJson('/api/setup/steps')->assertOk();
        $this->assertSame([[(string) $later->id, SetupProgress::PERSON_JOURNEY]], $awarded);

        // award() ignores a journey that is not a setup medal.
        $progress->award($later, 'election');
        $this->assertSame(0, DB::table('journey_progress')->where('journey_id', 'election')->count());
    }

    public function test_a_mark_on_a_done_step_answers_409_and_keeps_the_row(): void
    {
        $owner = $this->person(true);
        $progress = app(SetupProgress::class);
        $progress->record('T1.3', 'person', (string) $owner->id, 'done', 'Name saved');
        $progress->record('T2.1', 'box', null, 'done');

        foreach (['skipped', 'parked', 'not_started'] as $state) {
            $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => $state])
                ->assertStatus(409)
                ->assertJson(['error' => 'step_done', 'message' => 'This step is done. It cannot be skipped or put off now.']);
            $this->actingAs($owner)->postJson('/api/setup/steps/T2.1/state', ['state' => $state])->assertStatus(409);
        }
        // No delete and no overwrite: both rows stay done with their run and summary.
        $this->assertSame(2, DB::table('setup_progress')->count());
        $row = DB::table('setup_progress')->where('step_id', 'T1.3')->first();
        $this->assertSame('done', $row->state);
        $this->assertSame('Name saved', $row->summary);
        $this->assertSame(1, (int) $row->run_count);
        $this->assertSame('done', DB::table('setup_progress')->where('step_id', 'T2.1')->value('state'));

        // A row that is not done can still be marked and cleared.
        $progress->mark('T2.1', 'box', null, 'skipped'); // refused: done
        DB::table('setup_progress')->where('step_id', 'T2.1')->update(['state' => 'running']);
        $this->actingAs($owner)->postJson('/api/setup/steps/T2.1/state', ['state' => 'parked'])
            ->assertOk()->assertJson(['state' => 'parked']);
        $this->actingAs($owner)->postJson('/api/setup/steps/T2.1/state', ['state' => 'not_started'])->assertOk();
        $this->assertSame(0, DB::table('setup_progress')->where('step_id', 'T2.1')->count());
    }

    public function test_a_stale_done_row_does_not_block_a_mark(): void
    {
        // An offered person step with a probe. The person saved it once (done row), and later the
        // real fact went away (the probe now reads not_started), like leaving the household after
        // S2.1. The card shows it open with Skip, so the mark must close it.
        $step = new FakeProgressStep('T1.3');
        $this->app->instance(SetupSteps::HANDLER_NAMESPACE.'T1_3', $step);
        $owner = $this->person(true);
        $progress = app(SetupProgress::class);
        $progress->record('T1.3', 'person', (string) $owner->id, 'done', 'Name saved');

        // While the probe reads done, the mark is refused.
        $step->probeResult = 'done';
        $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => 'skipped'])->assertStatus(409);
        $this->assertSame('done', $progress->storedState('T1.3', 'person', (string) $owner->id));

        // The probe reads not_started: the card shows the step open.
        $step->probeResult = 'not_started';
        $this->assertSame('not_started', $progress->state('T1.3', $owner));
        $card = $this->actingAs($owner)->getJson('/api/setup/steps')->assertOk()->json();
        $states = [];
        foreach ($card['stages'] as $stage) {
            foreach ($stage['steps'] as $one) {
                $states[$one['id']] = $one['state'];
            }
        }
        $this->assertSame('not_started', $states['T1.3']);

        // Not now on the stale row: answers ok, keeps the row, the state reads not_started.
        $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => 'not_started'])
            ->assertOk()->assertJson(['state' => 'not_started']);
        $this->assertSame(1, DB::table('setup_progress')->where('step_id', 'T1.3')->count());

        // Skip on the stale row: the step closes, the done record (done_at, run_count) stays.
        $this->actingAs($owner)->postJson('/api/setup/steps/T1.3/state', ['state' => 'skipped'])
            ->assertOk()->assertJson(['state' => 'skipped']);
        $row = DB::table('setup_progress')->where('step_id', 'T1.3')->first();
        $this->assertSame('skipped', $row->state);
        $this->assertNotNull($row->done_at);
        $this->assertSame(1, (int) $row->run_count);
        $this->assertSame('skipped', $progress->state('T1.3', $owner));

        // Park on it again works too; the service call with only the id loads the person.
        $this->assertTrue($progress->mark('T1.3', 'person', (string) $owner->id, 'parked'));
        $this->assertSame('parked', $progress->state('T1.3', $owner));
    }
}
