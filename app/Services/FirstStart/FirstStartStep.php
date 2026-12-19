<?php

namespace App\Services\FirstStart;

/**
 * Lane S1: the server half of one first-start step. A step that changes a real setting has one
 * class that implements this, registered in FirstStart::HANDLERS under the step id of the flow
 * file (resources/flows/first-start.json, the step says `server: true`). FirstStartHost calls it.
 *
 *   GET /api/flows/first-start/steps/{id}             answers data($ctx)   (the lists the step shows)
 *   PUT /api/flows/first-start/answer {step, answer}  validates rules($ctx), then apply()  (the real setting)
 *
 * apply() returns the answer to keep in the run. The engine stores it under answers[{id}], so a
 * reload shows the same choice. When the first person of a box is made, FirstStart::adopt() calls
 * apply() again with a person context and the answer the box kept, so the person gets the same
 * settings. apply() must therefore be safe to call twice with the same answer.
 */
interface FirstStartStep
{
    /** @return array<string, mixed> what the step needs to draw its choices */
    public function data(FirstStartContext $ctx): array;

    /** @return array<string, mixed> Laravel validation rules for the PUT body */
    public function rules(FirstStartContext $ctx): array;

    /**
     * Makes the choice real and returns the answer to keep.
     *
     * @param  array<string, mixed>  $values  the validated body
     * @return array<string, mixed>
     */
    public function apply(FirstStartContext $ctx, array $values): array;
}
