<?php

namespace App\Services\Setup\Steps;

use App\Models\InstanceSettings;
use App\Models\User;
use App\Services\Assistant\NodeAssistant;
use App\Services\Node\FirstRun;
use App\Services\Node\NodeProfileService;
use App\Support\DisplaySession;
use App\Support\SetupRun;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * Setup flow S1.4 (W-0773): the end of the personal part. Set once.
 *
 * 'Your box is ready.' One button. Setup ends (setup_completed_at) and the browser opens step
 * S1.5, getting to know you (W-0776), when the box offers it. Else it opens /workspace, where the
 * 'Finish setting up' card lists the stages that follow.
 */
class S1_4 extends BaseStepPage
{
    public function authorize(Request $request, array $ctx): bool
    {
        return DisplaySession::operator($request);
    }

    public function props(Request $request, array $ctx): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return [
            'step' => 'finish',
            'steps' => FirstRun::STEPS,
            'node_name' => $settings !== null && FirstRun::named($settings) ? (string) $settings->instance_name : null,
            'kits_on' => app(NodeProfileService::class)->read()['hosted'],
            'links_on' => (bool) ($settings?->federation_enabled ?? false),
        ];
    }

    public function sample(array $ctx): array
    {
        return [
            'step' => 'finish',
            'steps' => FirstRun::STEPS,
            'node_name' => \App\Services\Setup\Rehearsal\SampleAnswers::box()['name'],
            'kits_on' => NodeProfileService::KITS,
            'links_on' => true,
        ];
    }

    public function save(Request $request, array $data, array $ctx): array
    {
        if (FirstRun::wizardRunning()) {
            throw new HttpResponseException(response()->json(['error' => __('The community setup is running on this box.')], 409));
        }
        $settings = InstanceSettings::current();
        if (! $settings->isSetupComplete()) {
            if (FirstRun::available() && app(FirstRun::class)->step($settings) !== 'finish') {
                throw new HttpResponseException(response()->json(['error' => __('Give the node a name first.')], 422));
            }
            app(FirstRun::class)->finish($settings);
        }

        return ['next' => self::nextAddress(), 'summary' => null, 'reload' => true];
    }

    /**
     * Step S1.5 when the box can keep its answers and offers it (the rule of the landing after
     * registration). Else the home page.
     */
    public static function nextAddress(): string
    {
        try {
            $node = app(NodeAssistant::class);

            return $node->ready() && $node->offersFirstStep() ? SetupRun::STEP_PATH.'S1.5' : SetupRun::DONE_URL;
        } catch (\Throwable) {
            // A box with no assistant tables goes home. Setup has ended either way.
            return SetupRun::DONE_URL;
        }
    }

    public function probe(?User $user): ?string
    {
        $settings = FirstRun::peek();

        return $settings !== null && $settings->isSetupComplete() ? 'done' : 'not_started';
    }
}
