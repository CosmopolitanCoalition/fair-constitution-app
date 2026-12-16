<?php

namespace App\Services\Setup\Steps;

use App\Models\User;
use Illuminate\Http\Request;

/**
 * Setup flow wave V1 (W-0766, W-0768): the contract of one step of the setup flow.
 *
 * A lane adds a step by adding the class App\Services\Setup\Steps\<slug>, where <slug> is the step
 * id with its dot written as an underscore (S1.2 -> S1_2). App\Support\SetupSteps::handler finds
 * it by that name. Extend BaseStepPage for the defaults.
 *
 * $ctx is the context of App\Support\SetupContext (real or rehearsal).
 */
interface StepPage
{
    /** The step id, for example S1.2. */
    public function id(): string;

    /** The Inertia page component, for example Setup/PersonalFirstRun. */
    public function component(): string;

    /** The part of the page component this step shows, for example kind. */
    public function part(): string;

    /**
     * True when this request may see and save the step. The controller asks this only after the
     * step list filter passed for the real context (SetupSteps::hiddenReason is null), so a box
     * step never reaches the handler of a later person.
     */
    public function authorize(Request $request, array $ctx): bool;

    /** Every prop the component needs except 'setup'. Reads only, never writes. */
    public function props(Request $request, array $ctx): array;

    /** The same prop shape as props(), with sample values. No database read. */
    public function sample(array $ctx): array;

    /** The Laravel validation rules of the answers. The real save and the rehearsal check both use them. */
    public function rules(Request $request, array $ctx): array;

    /**
     * Saves the answers. Real mode only; never called in the rehearsal. Safe to call twice.
     * A split step (scope 'both') saves only the halves SetupSteps::scopes($id, $ctx) gives:
     * a later person saves the person half, never the box half. rules() follow the same halves.
     *
     * @return array{next: ?string, summary: ?string, reload: bool} the summary holds no secret
     */
    public function save(Request $request, array $data, array $ctx): array;

    /** 'done', 'running', 'not_started', or null when the step has no probe. */
    public function probe(?User $user): ?string;
}
