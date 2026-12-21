<?php

namespace Tests\Feature\Flows;

use App\Services\Flows\Practice\PracticeProver;
use App\Services\Flows\Practice\RehearsalScan;
use App\Services\Flows\Practice\Scenarios;
use App\Services\Flows\Spoken\SpokenFlows;
use App\Services\Flows\Spoken\SpokenIntents;
use App\Services\Flows\Spoken\SpokenWords;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Flows\Concerns\RoleFlowSupport;
use Tests\Feature\Flows\Concerns\SpokenWalk;
use Tests\TestCase;

/**
 * Lane GF14: the proof walks of the five role flows (budget-act, department-report, file-case,
 * nominate-judge, schedule-election), on tables with their rules (foreign keys and the checks of the
 * baseline), and the same walks by voice. FlowPracticeProofTest and SpokenFlowsTest walk every other
 * practice flow and leave these to this test.
 */
class RoleFlowsProofTest extends TestCase
{
    use RoleFlowSupport;
    use SpokenWalk;

    // Wave V: judge-challenge (W-0886), union-vote (W-0888), sitting-member and sitting-clerk (W-0889, W-0890).
    public const WALKS = ['budget-act', 'department-report', 'file-case', 'judge-challenge', 'nominate-judge', 'schedule-election',
        'sitting-clerk', 'sitting-member', 'union-vote'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootRole();
    }

    protected function tearDown(): void
    {
        $this->dropCivic();
        parent::tearDown();
    }

    public function test_the_proof_walks_of_the_five_flows_run_and_leave_nothing(): void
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

    public function test_the_five_flows_are_walked_by_voice_to_their_end(): void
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
        // Each flow is named by its own words, and the names of the flows beside them stay their own.
        $flows = app(SpokenFlows::class)->spokenFlows();
        $words = app(SpokenWords::class);
        foreach (['file a case' => 'file-case', 'pass a budget' => 'budget-act', 'nominate a judge' => 'nominate-judge',
            'department report' => 'department-report', 'set the election dates' => 'schedule-election',
            'board of governors' => 'department-governors', 'hearing' => 'court-hearing', 'vote' => 'ranked-ballot',
            'stand for office' => 'stand-for-office'] as $name => $id) {
            $this->assertSame(['one', [$id]], SpokenIntents::resolve($name, $flows, $words), $name);
        }
    }
}
