<?php

namespace Tests\Feature\FirstStart\Concerns;

use App\Services\FirstStart\FirstStart;
use App\Services\Flows\FlowRuns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

/**
 * Lane GF7: the first start runs on the guided-flow engine. Its tests talk to the flow API
 * (/api/flows/first-start/...) and read its runs from flow_runs (flow_id 'first-start').
 *
 *   fsTables()            makes flow_runs from its migration (the columns of lane GF7 included)
 *   fsState()             GET  the run
 *   fsData($step)         GET  the lists a server step shows
 *   fsAnswer($step, $v)   PUT  the answer of a step; the kept answer is at answers.<step>
 *   fsAt($step)           PUT  the position
 *   fsNext($from, $skip)  POST Next (or "Skip for now")
 *   fsFinish()            POST the end of the run; answers { next }
 *   fsBoxListRunOf($id)   a person's own run on the box list (what the hand-over gives the first owner)
 *   fsRun($holder)        the row of a holder ('box' or 'person:<id>'), or null
 *   fsSecondDevice()      the next requests come from another device: no session, no cookie
 */
trait OnTheFlowEngine
{
    protected const FS = '/api/flows/first-start';

    protected function fsTables(): void
    {
        Schema::dropIfExists('first_start_runs');
        Schema::dropIfExists('flow_runs');
        (require base_path('database/migrations/2027_01_13_100000_create_flow_runs_table.php'))->up();
        FirstStart::forget();
    }

    protected function fsDropTables(): void
    {
        Schema::dropIfExists('flow_runs');
        Schema::dropIfExists('first_start_runs');
        FirstStart::forget();
    }

    protected function fsState(): TestResponse
    {
        return $this->getJson(self::FS);
    }

    protected function fsData(string $step): TestResponse
    {
        return $this->getJson(self::FS.'/steps/'.$step);
    }

    protected function fsAnswer(string $step, array $values): TestResponse
    {
        return $this->putJson(self::FS.'/answer', ['step' => $step, 'answer' => (object) $values]);
    }

    protected function fsAt(string $step): TestResponse
    {
        return $this->putJson(self::FS.'/position', ['at' => $step]);
    }

    protected function fsNext(string $from, bool $skip = false): TestResponse
    {
        return $this->postJson(self::FS.'/next', ['from' => $from] + ($skip ? ['skip' => true] : []));
    }

    protected function fsFinish(): TestResponse
    {
        return $this->postJson(self::FS.'/finish');
    }

    protected function fsRun(string $holder): ?object
    {
        return DB::table(FlowRuns::TABLE)->where('flow_id', FirstStart::FLOW)->where('holder', $holder)->first();
    }

    /**
     * Gives a person the run the hand-over gives the first owner: their own row on the box list.
     * For a test that starts after the Who screen.
     */
    protected function fsBoxListRunOf(string $userId, array $answers = [], string $at = 'welcome'): void
    {
        DB::table(FlowRuns::TABLE)->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'flow_id' => FirstStart::FLOW, 'flow_version' => 1,
            'holder' => 'person:'.$userId, 'user_id' => $userId, 'mode' => 'real', 'subject_ref' => '', 'variant' => FirstStart::MODE_BOX,
            'at' => $at, 'answers' => json_encode((object) $answers), 'acts' => json_encode(new \stdClass), 'pass' => 1,
            'finished_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The next requests come from another device: it has no session and no cookie of the first one. */
    protected function fsSecondDevice(): void
    {
        $this->flushSession();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        auth()->forgetGuards();
    }
}
