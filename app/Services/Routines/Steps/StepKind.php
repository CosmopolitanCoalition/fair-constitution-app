<?php

namespace App\Services\Routines\Steps;

use App\Services\Routines\FlowRun;

/**
 * W-0755 - one kind of routine step.
 *
 * To add a step kind: write a class here that implements this interface (or extends BaseStep),
 * and add one row for it at the end of RoutineFlow::KINDS, after a comment that names the lane.
 *
 * The engine (Routines) owns the parts every step shares: id, kind, label, next, at. A kind owns
 * the rest of its fields, lists them in fields(), and checks them in clean().
 *
 * The result of run() and resume() is an array with these keys (RoutineFlow::result fills the rest):
 *   outcome  ran | ran_preapproved | approved | skipped | failed | waiting | dry | rejected | expired
 *   reason   a short word for a step that did not run, or null
 *   said     the words the step gives, '' for none
 *   input    what the step used, for the record (defaults to the step's own fields)
 *   output   what the step gave, read by later steps at steps.<id>.<field>
 *   next     a step id or "end" to go to instead of the usual next step, or null
 *   end      a run status to stop the run with (for example done), or null
 *   wait     null, or ['kind' => 'approval', 'id' => ...], ['kind' => 'question', 'id' => ...], ['kind' => 'time', 'until' => Carbon]
 */
interface StepKind
{
    /** @return list<string> the fields this kind keeps, beside the shared ones */
    public function fields(): array;

    /**
     * Checks a step before it is saved. Returns the kind's own fields as they are kept, or a sentence.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>|string
     */
    public function clean(string $userId, array $step): array|string;

    /**
     * Runs the step.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    public function run(FlowRun $run, array $step): array;

    /**
     * True while a step that waits must still wait. $runRow is the stored run.
     *
     * @param  array<string, mixed>  $step
     */
    public function pending(FlowRun $run, array $step, object $runRow): bool;

    /**
     * The result of a step that waited, once it no longer waits. An outcome of "waiting" puts the run back to wait.
     *
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    public function resume(FlowRun $run, array $step, object $runRow): array;
}
