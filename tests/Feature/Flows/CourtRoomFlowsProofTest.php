<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\FlowRegistry;
use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\CourtRoomFixture;
use Tests\Feature\Flows\Concerns\SpokenWalk;
use Tests\TestCase;

/**
 * Lane GF6-A: the proof walks of the four court room flows (jury-service, witness-testimony,
 * judge-verdict, file-appeal), on tables with their rules (foreign keys and the checks of the
 * baseline), and the same walks by voice. FlowPracticeProofTest and SpokenFlowsTest walk every other
 * practice flow and leave these to this test.
 */
class CourtRoomFlowsProofTest extends TestCase
{
    use CourtRoomFixture;
    use SpokenWalk;

    public const WALKS = ['file-appeal', 'first-live-room', 'judge-verdict', 'jury-service', 'witness-testimony'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCourtRoom(true);
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_proof_walks_of_the_court_room_flows_run_and_leave_nothing(): void
    {
        $ann = $this->person('Ann');
        $prover = app(PracticeProver::class);
        $this->assertSame([], $prover->guard());
        $flows = array_intersect_key($prover->practiceFlows(), array_flip(self::WALKS));
        ksort($flows);
        $this->assertSame(self::WALKS, array_keys($flows));
        $before = $this->everything();
        $head = $this->chainHead();
        $lines = [];
        foreach ($flows as $def) {
            $this->assertSame([], app(Scenarios::class)->validate(app(Scenarios::class)->get((string) $def['practice']), $def, app(RehearsalScan::class)), $def['id']);
            array_push($lines, ...$prover->flow($def, $ann));
        }
        $failed = array_values(array_filter($lines, fn ($l) => ! $l['ok']));
        $this->assertSame([], $failed, json_encode($failed, JSON_PRETTY_PRINT));
        $this->assertSame([], $this->reported);
        $this->assertSame($before, $this->everything(), 'A proof walk leaves no row.');
        $this->assertSame($head, $this->chainHead());
        $this->assertSame(0, DB::table('flow_runs')->count());
    }

    public function test_the_court_room_flows_are_walked_by_voice_to_their_end(): void
    {
        $ann = $this->person('Ann');
        $before = $this->everything();
        $head = $this->chainHead();
        $walked = $this->walkFlowsByVoice($ann, self::WALKS);
        fwrite(STDERR, "\n".$this->voiceTable($walked)."\n");
        $this->assertSame([], $this->reported);
        $this->assertSame($before, $this->everything(), 'a practice by voice leaves no row beside its run and its completion');
        $this->assertSame($head, $this->chainHead());
        $ends = [];
        foreach ($walked as $id => $walks) {
            $ends[$id] = array_values(array_unique(array_map(fn ($w) => $w['end'] === 'finished' ? 'finishes' : 'stops at '.$w['at'], $walks)));
        }
        $this->assertSame(array_fill_keys(self::WALKS, ['finishes']), $ends);
        foreach (self::WALKS as $id) {
            $this->assertSame(1, DB::table('flow_completions')->where('user_id', $ann->id)->where('flow_id', $id)->where('passed', true)->count(), $id.': passed by voice');
        }
        // Each flow is named by its own words, and the names of the court hearing stay its own.
        $flows = app(\App\Services\Flows\Spoken\SpokenFlows::class)->spokenFlows();
        $words = app(\App\Services\Flows\Spoken\SpokenWords::class);
        foreach (['jury service' => 'jury-service', 'a juror' => 'jury-service', 'a witness' => 'witness-testimony', 'testimony' => 'witness-testimony',
            'record a verdict' => 'judge-verdict', 'deliberate and decide' => 'judge-verdict', 'file an appeal' => 'file-appeal', 'appeal' => 'file-appeal',
            'hearing' => 'court-hearing', 'court case' => 'court-hearing'] as $name => $id) {
            $this->assertSame(['one', [$id]], \App\Services\Flows\Spoken\SpokenIntents::resolve($name, $flows, $words), $name);
        }
    }
}
