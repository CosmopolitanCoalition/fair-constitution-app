<?php

namespace Tests\Feature\Flows;

use App\Services\JourneyService;
use App\Support\MediaMeta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Flows\Concerns\ExoFlowSupport;
use Tests\TestCase;

/**
 * Work row W-0850: the journey "Starting an organization" (start-org) opens the guided flow
 * start-organization, and its steps are marked from the filed record when the flow files its act.
 *
 *   - the journey page names the flow it opens (real and practice) and marks no step for a person
 *     with nothing on the record;
 *   - a practice walk of the flow marks no step;
 *   - a resident walks the flow for real: the engine accepts F-IND-012 and F-ORG-003, the run
 *     finishes, and the journey is brought up to the record by the flow itself (every step, the
 *     arc complete). No hand mark is sent.
 *
 * Runs on the sqlite fixture connection (Concerns/CivicFlowFixture).
 */
class JourneyFlowRecordTest extends TestCase
{
    use ExoFlowSupport;

    private const ARC = 'start-org';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootExo();
        $this->pgTables(['journey_progress', 'achievements']);
        // The page frame asks once whether the film-assignment table exists (SurfaceMeta); answered here.
        MediaMeta::surfaceOverride('fixture');
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_journey_page_opens_its_flow_and_the_real_walk_marks_the_steps_from_the_record(): void
    {
        $ann = $this->person('Ann');
        $this->actingAs($ann);

        $this->get('/journeys/'.self::ARC)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Civic/Journey')
            ->where('journey.flow', ['id' => 'start-organization', 'href' => '/flows/start-organization', 'practice' => '/flows/start-organization?mode=practice'])
            ->where('progress.stepsDone', []));

        // Practice marks nothing.
        $this->walk('start-organization', '?mode=practice', [
            'kind' => ['value' => 'informal'],
            'name' => ['name' => 'Reading club', 'purpose' => 'It reads books.'],
            'seats' => ['owner_seats' => 3],
            // Work row W-0894: the founder names no helper and passes the helper steps.
            'helper' => ['value' => 'later'],
            'check' => ['values' => ['need' => 'residency', 'board' => 'vacant', 'workers' => 'settings', 'cgc' => 'chamber']],
        ]);
        $this->assertSame([], app(JourneyService::class)->recordedSteps($ann, self::ARC));
        $this->assertSame(0, DB::table('journey_progress')->count());

        // A resident walks it for real.
        $place = (string) Str::uuid();
        DB::table('jurisdictions')->insert(['id' => $place, 'name' => 'Riverton', 'slug' => 'riverton-'.Str::lower(Str::random(6)),
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $ann->id, 'jurisdiction_id' => $place,
            'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true,
            'is_active' => true, 'depth' => 0, 'created_at' => now(), 'updated_at' => now()]);
        app(\App\Services\RoleService::class)->flush();

        $walk = $this->walk('start-organization', '', [
            'kind' => ['value' => 'informal'],
            'name' => ['name' => 'Reading club', 'purpose' => 'It reads books.'],
            'seats' => ['owner_seats' => 3],
            // Work row W-0894: the founder names no helper and passes the helper steps.
            'helper' => ['value' => 'later'],
            'check' => ['values' => ['need' => 'residency', 'board' => 'vacant', 'workers' => 'settings', 'cgc' => 'chamber']],
        ]);
        $this->assertSame('', $walk['at'], 'the walk finished');
        $this->assertSame('accepted', $walk['acts']['found']['status'], $this->told($walk['acts']['found']));
        $this->assertSame(1, DB::table('audit_log')->where('ref', 'F-IND-012')->where('event', 'organization.registered')->where('actor_user_id', $ann->id)->where('rejected', false)->count());

        $steps = count(config('cga.journeys.'.self::ARC.'.steps'));
        $row = DB::table('journey_progress')->where('user_id', $ann->id)->where('journey_id', self::ARC)->first();
        $this->assertNotNull($row, 'the finished flow brought the journey up to the record');
        $this->assertSame(range(0, $steps - 1), json_decode($row->steps_done, true));
        $this->assertNotNull($row->completed_at);

        $this->get('/journeys/'.self::ARC)->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('progress.stepsDone', range(0, $steps - 1))
            ->where('progress.completedAt', fn ($at) => $at !== null));
    }

    public function test_a_hand_mark_is_refused_and_a_retired_arc_opens_no_flow(): void
    {
        $bo = $this->person('Bo');
        $this->actingAs($bo);
        $this->postJson('/journeys/'.self::ARC.'/steps', ['step' => 0])->assertStatus(422)
            ->assertJsonPath('errors.step.0', JourneyService::NOT_ON_RECORD);
        $this->deleteJson('/journeys/'.self::ARC.'/steps', ['step' => 0])->assertStatus(422);
        $this->assertSame(0, DB::table('journey_progress')->count());

        $this->get('/journeys/mutual-aid')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('journey.status', 'retired')
            ->where('journey.flow', null));
        $this->postJson('/journeys/mutual-aid/steps')->assertStatus(422);
    }
}
