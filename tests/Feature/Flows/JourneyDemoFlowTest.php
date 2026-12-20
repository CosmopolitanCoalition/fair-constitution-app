<?php

namespace Tests\Feature\Flows;

use App\Models\User;
use App\Services\Demo\DemoSessionService;
use App\Services\Flows\FlowRegistry;
use App\Services\Flows\FlowRuns;
use App\Services\JourneyService;
use App\Services\RoleService;
use App\Support\DemoMode;
use App\Support\InstanceClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\LivePgConnection;
use Tests\TestCase;

/**
 * Work row W-0850: a guided flow runs in demo mode on a scale_demo box, and its acts are removed
 * with the demo session.
 *
 * On the live box inside a rolled-back transaction (the DemoSessionVoidTest posture: the capture
 * trigger is PostgreSQL only). The box reads as scale_demo. A resident walks the guided flow
 * start-organization for real through the flow API. The engine files F-IND-012 inside the demo
 * session, the organization lands, and the journey start-org is brought up to the record. Then the
 * demo session ends: the organization is soft-deleted, the journey's record is empty again, and
 * the saved journey progress and its medal are removed with the session.
 */
class JourneyDemoFlowTest extends TestCase
{
    use LivePgConnection;

    private const LIVE_CONNECTION = 'pgsql_journey_demo_flow';

    public function test_a_guided_flow_runs_in_demo_mode_and_its_acts_leave_with_the_demo_session(): void
    {
        $this->onLivePg(function (): void {
            // The box must hold the tables of the guided flows and of demo mode, and one place.
            foreach (['flow_runs', 'journey_progress', 'achievements', 'demo_sessions', 'demo_session_writes'] as $table) {
                if (! Schema::hasTable($table)) {
                    $this->markTestSkipped('The live box has not run its database update: it holds no table '.$table.'.');
                }
            }
            $place = DB::table('jurisdictions')->whereNull('deleted_at')->orderBy('id')->value('id');
            if ($place === null) {
                $this->markTestSkipped('The live box holds no place.');
            }
            $place = (string) $place;

            DB::table('instance_settings')->whereNull('deleted_at')->update(['instance_class' => InstanceClass::SCALE_DEMO]);
            InstanceClass::flush();
            $this->assertTrue(DemoMode::active(), 'the box reads as scale_demo inside the transaction');

            $user = User::factory()->create();
            DB::table('residency_confirmations')->insert(['id' => (string) Str::uuid(), 'user_id' => $user->id, 'jurisdiction_id' => $place,
                'days_confirmed' => 30, 'confirmed_at' => now(), 'voting_right_active' => true, 'candidacy_right_active' => true,
                'is_active' => true, 'depth' => 0, 'created_at' => now(), 'updated_at' => now()]);
            app(RoleService::class)->flush();
            $this->actingAs($user);
            $name = 'Demo club '.Str::random(6);

            $at = $this->walk('start-organization', [
                'kind' => ['value' => 'informal'],
                'name' => ['name' => $name, 'purpose' => 'It reads books.'],
                'seats' => ['owner_seats' => 3],
                'check' => ['values' => ['need' => 'residency', 'board' => 'vacant', 'workers' => 'settings', 'cgc' => 'chamber']],
            ]);
            $this->assertSame('', $at, 'the walk finished');

            $org = DB::table('organizations')->where('name', $name)->first();
            $this->assertNotNull($org, 'the act landed for real');
            $this->assertNull($org->deleted_at);
            // The chain holds two entries of this form by this person: the engine's own entry of the
            // filing (organization.registered) and the entry of its public record (records, published).
            // The filing is the first. It names the demo session.
            $filing = DB::table('audit_log')->where('ref', 'F-IND-012')->where('event', 'organization.registered')
                ->where('actor_user_id', $user->id)->where('rejected', false)->first();
            $this->assertNotNull($filing, 'the engine entry of the filing is on the chain');
            $demoId = json_decode((string) $filing->payload, true)['_demo']['session'] ?? null;
            $this->assertNotNull($demoId, 'the filing belongs to a demo session');
            $this->assertSame((string) $user->id, (string) DB::table('demo_sessions')->where('id', $demoId)->value('user_id'), 'the demo session is the person\'s');
            $this->assertGreaterThan(0, (int) DB::table('demo_session_writes')->where('demo_session_id', $demoId)
                ->where('table_name', 'organizations')->where('op', 'INSERT')->count(), 'the organization is captured against the demo session');

            $steps = count(config('cga.journeys.start-org.steps'));
            $this->assertSame(range(0, $steps - 1), app(JourneyService::class)->recordedSteps($user, 'start-org'));
            $this->assertNotNull(DB::table('journey_progress')->where('user_id', $user->id)->where('journey_id', 'start-org')->value('completed_at'));

            // The demo session ends (logout or expiry): every demo session of this person is voided.
            foreach (DB::table('demo_sessions')->where('user_id', $user->id)->pluck('id') as $id) {
                app(DemoSessionService::class)->void((string) $id, 'logout');
            }

            $this->assertNotNull(DB::table('organizations')->where('id', $org->id)->value('deleted_at'), 'the organization left with the session');
            $this->assertSame([], app(JourneyService::class)->recordedSteps($user, 'start-org'), 'the act is off the record');
            $this->assertNull(DB::table('journey_progress')->where('user_id', $user->id)->where('journey_id', 'start-org')->value('completed_at'),
                'the saved progress left with the session');
            $this->assertSame(0, (int) DB::table('achievements')->where('user_id', $user->id)->where('award_key', 'start-org')->whereNull('deleted_at')->count(),
                'the medal left with the session');
        });
    }

    /** Walks the flow from its first step to its end in real mode, as the page does. Answers the last step id ('' when finished). */
    private function walk(string $flow, array $answers): string
    {
        $def = app(FlowRegistry::class)->get($flow);
        $base = '/api/flows/'.$flow.'/';
        $kinds = array_column($def['steps'], 'kind', 'id');
        $at = (string) $def['steps'][0]['id'];
        for ($i = 0; $i < 40; $i++) {
            if (array_key_exists($at, $answers)) {
                $this->putJson($base.'answer', ['step' => $at, 'answer' => $answers[$at]])->assertOk();
            }
            if ($kinds[$at] === 'act') {
                $this->postJson($base.'acts/'.$at)->assertOk();
            }
            $next = $this->postJson($base.'next', ['from' => $at])->assertOk()->json();
            if (($next['finished'] ?? false) === true) {
                return '';
            }
            $at = (string) $next['at'];
        }

        return $at;
    }

    private function onLivePg(callable $body): void
    {
        $this->withoutMiddleware([\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class, \App\Http\Middleware\RedirectIfSetupIncomplete::class]);
        $conn = $this->livePg(self::LIVE_CONNECTION);
        $original = DB::getDefaultConnection();
        DB::setDefaultConnection(self::LIVE_CONNECTION);
        FlowRuns::forget();
        app(RoleService::class)->flush();
        $conn->beginTransaction();

        try {
            $body();
        } finally {
            while ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
            DB::setDefaultConnection($original);
            InstanceClass::flush();
            FlowRuns::forget();
            app(RoleService::class)->flush();
        }
    }
}
