<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\AchievementService;
use App\Services\Flows\FlowRegistry;
use App\Services\JourneyService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Work row W-0850: journey pages use the guided flow engine.
 *
 *   - every arc of config/cga/journeys.php opens a guided flow file, or is retired (or is the
 *     community-walk medal, whose walk is setup step S8.6);
 *   - a journey step is marked from the person's filed record (audit_log), never by hand;
 *   - a filing of a voided demo session is not on the record, so its step is not done;
 *   - a real run of the arc's flow that finished, with an accepted filing of a form of that flow,
 *     marks every step; a practice run marks none.
 *
 * Runs on an in-memory sqlite connection with the few tables the service reads. The medal writer
 * (AchievementService) is a mock: its own ledger and chain are pinned in JourneysTest on PostgreSQL.
 */
final class JourneyFromRecordTest extends TestCase
{
    private const ARC = 'become-a-resident';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.journey_record_fixture' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
        ]]);
        DB::setDefaultConnection('journey_record_fixture');
        Schema::create('audit_log', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestampTz('occurred_at');
            $t->uuid('actor_user_id')->nullable();
            $t->string('module', 64)->default('individual');
            $t->string('ref', 24)->nullable();
            $t->text('payload')->nullable();
            $t->boolean('rejected')->default(false);
        });
        Schema::create('flow_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('flow_id', 40);
            $t->uuid('user_id')->nullable();
            $t->string('mode', 10)->default('real');
            $t->text('acts')->nullable();
            $t->timestampTz('finished_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('journey_progress', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('journey_id', 64);
            $t->text('steps_done')->nullable();
            $t->timestampTz('completed_at')->nullable();
            $t->timestampsTz();
        });
        Schema::create('demo_sessions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->timestampTz('voided_at')->nullable();
            $t->timestampTz('void_started_at')->nullable();
        });
    }

    public function test_every_arc_opens_its_guided_flow_or_is_retired(): void
    {
        $flows = app(FlowRegistry::class);
        $open = [];
        foreach ((array) config('cga.journeys') as $id => $arc) {
            $flow = $arc['flow'] ?? null;
            if ($arc['status'] === 'retired') {
                $this->assertNull($flow, "{$id}: a retired arc opens no flow");
                continue;
            }
            if ($id === 'community-walk') {
                // The medal of setup step S8.6; its walk is /setup/walk/S8.6, not a flow file.
                $this->assertSame('awarded', $arc['status']);
                continue;
            }
            $this->assertIsString($flow, "{$id}: a live arc names its guided flow");
            $this->assertNotNull($flows->get($flow), "{$id}: resources/flows/{$flow}.json exists");
            $open[] = $id;
        }
        // Each live arc that opens a flow files at least one form through that flow, so the record can mark it.
        foreach ($open as $id) {
            if (config("cga.journeys.{$id}.status") === 'live') {
                $this->assertNotSame([], JourneyService::flowForms((string) config("cga.journeys.{$id}.flow")), "{$id}: its flow files a form");
            }
        }
        $this->assertSame(['mutual-aid', 'public-service', 'stipend-and-tax', 'two-governments'], array_keys(array_filter(
            (array) config('cga.journeys'), fn ($a) => $a['status'] === 'retired'
        )));
    }

    public function test_a_step_is_done_from_the_filed_record_and_a_hand_mark_is_refused(): void
    {
        $service = $this->service(awards: 0);
        $ann = $this->person();

        // Nothing on the record: no step, and a hand mark is refused with the reason.
        $this->assertSame([], $service->recordedSteps($ann, self::ARC));
        try {
            $service->markStep($ann, self::ARC, 1);
            $this->fail('a step with no record was marked by hand');
        } catch (ValidationException $e) {
            $this->assertSame([JourneyService::NOT_ON_RECORD], $e->errors()['step']);
        }

        // Ann declares her home (F-IND-003): step 1 of the arc. A rejected filing and another
        // person's filing do not count.
        $this->file($ann, 'F-IND-003');
        $this->file($ann, 'F-IND-005', rejected: true);
        $this->file($this->person(), 'F-IND-001');
        $this->assertSame([1], $service->recordedSteps($ann, self::ARC));

        $progress = $service->markStep($ann, self::ARC, 1);
        $this->assertSame([1], $progress->steps_done);
        $this->assertNull($progress->completed_at);

        // Un-marking by hand is refused too.
        $this->expectException(ValidationException::class);
        $service->unmarkStep($ann, self::ARC, 1);
    }

    public function test_a_voided_demo_filing_is_not_on_the_record(): void
    {
        $service = $this->service(awards: 0);
        $ann = $this->person();
        $live = (string) Str::uuid();
        $gone = (string) Str::uuid();
        DB::table('demo_sessions')->insert([['id' => $live, 'voided_at' => null], ['id' => $gone, 'voided_at' => now()]]);

        $this->file($ann, 'F-IND-003', demo: $gone);
        $this->assertSame([], $service->recordedSteps($ann, self::ARC), 'the act left with its demo session');

        // The public record of that act has its own entry (module records, same form, same person,
        // no demo session). It is not a filing: it does not keep the voided act on the record.
        $this->file($ann, 'F-IND-003', module: 'records');
        $this->assertSame([], $service->recordedSteps($ann, self::ARC), 'the entry of the public record is not a filing');

        $this->file($ann, 'F-IND-001', demo: $live);
        $this->assertSame([0], $service->recordedSteps($ann, self::ARC), 'an open demo session counts');

        // The saved progress follows the record: a step whose act was voided leaves it.
        DB::table('journey_progress')->insert([
            'id' => (string) Str::uuid(), 'user_id' => (string) $ann->id, 'journey_id' => self::ARC,
            'steps_done' => json_encode([0, 1]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame([0], $service->syncFromRecord($ann, self::ARC)->steps_done);
    }

    public function test_a_finished_real_run_of_the_flow_marks_every_step_and_earns_the_medal_once(): void
    {
        $service = $this->service(awards: 1);
        $ann = $this->person();
        $steps = count(config('cga.journeys.'.self::ARC.'.steps'));

        // A practice run that finished marks nothing, and neither does a real run whose act was refused.
        $this->flowRun($ann, 'become-resident', 'practice', 'accepted');
        $this->file($ann, 'F-IND-003');
        $this->assertSame([1], $service->recordedSteps($ann, self::ARC));
        $refused = $this->flowRun($ann, 'become-resident', 'real', 'refused');
        $this->assertSame([1], $service->recordedSteps($ann, self::ARC));

        // A real run that finished with its act accepted, and the declaration on the record: every step.
        DB::table('flow_runs')->where('id', $refused)->delete();
        $this->flowRun($ann, 'become-resident', 'real', 'accepted');
        $this->assertSame(range(0, $steps - 1), $service->recordedSteps($ann, self::ARC));

        $service->syncForFlow($ann, 'become-resident');
        $row = DB::table('journey_progress')->where('user_id', (string) $ann->id)->where('journey_id', self::ARC)->first();
        $this->assertNotNull($row->completed_at);
        $this->assertSame(range(0, $steps - 1), json_decode($row->steps_done, true));

        // Frozen: a second sync awards nothing more (the mock holds exactly one call).
        $service->syncForFlow($ann, 'become-resident');
    }

    public function test_a_retired_arc_is_never_marked(): void
    {
        $service = $this->service(awards: 0);
        $ann = $this->person();
        $this->file($ann, 'F-IND-022');
        $this->assertSame([], $service->recordedSteps($ann, 'mutual-aid'));
        $this->expectException(ValidationException::class);
        $service->syncFromRecord($ann, 'mutual-aid');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function service(int $awards): JourneyService
    {
        $medals = $this->createMock(AchievementService::class);
        $medals->expects(self::exactly($awards))->method('awardSelf')->willReturn(true);
        $this->app->instance(AchievementService::class, $medals);

        return $this->app->make(JourneyService::class);
    }

    private function person(): User
    {
        $user = new User;
        $user->id = (string) Str::uuid();

        return $user;
    }

    private function file(User $user, string $form, bool $rejected = false, ?string $demo = null, string $module = 'individual'): void
    {
        DB::table('audit_log')->insert([
            'id' => (string) Str::uuid(),
            'occurred_at' => now(),
            'actor_user_id' => (string) $user->id,
            'module' => $module,
            'ref' => $form,
            'payload' => json_encode($demo !== null ? ['_demo' => ['session' => $demo, 'bypassed' => []]] : []),
            'rejected' => $rejected,
        ]);
    }

    private function flowRun(User $user, string $flow, string $mode, string $status): string
    {
        $id = (string) Str::uuid();
        $act = ['status' => $status, 'pass' => 1] + ($mode === 'practice' ? ['practice' => true] : []);
        DB::table('flow_runs')->insert([
            'id' => $id, 'flow_id' => $flow, 'user_id' => (string) $user->id, 'mode' => $mode,
            'acts' => json_encode(['declare' => $act]), 'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }
}
