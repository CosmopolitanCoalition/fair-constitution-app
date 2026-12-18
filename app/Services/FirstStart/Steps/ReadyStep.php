<?php

namespace App\Services\FirstStart\Steps;

use App\Models\InstanceSettings;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\Node\FirstRun;

/**
 * Lane S5, step "ready" (Your box is ready). The summary comes from WhoWhere::summary
 * (POST /first-start/summary). Going on from this screen ends the box setup through the one owner
 * of that act, FirstRun::finish, the same as setup step S1.4. The extras after it (accounts, people,
 * reach, organization, community) then open the pages of a finished box.
 *
 * When the box is missing a part of the setup (no kind, no owner, no name), nothing is finished and
 * the answer names the missing part, so the screen can say it.
 */
class ReadyStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        $settings = FirstRun::available() ? FirstRun::peek() : null;

        return ['setup_complete' => $settings !== null && $settings->isSetupComplete(),
            'missing' => $this->missing($settings)];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return [];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        if (! $ctx->setsBox() || ! FirstRun::available() || FirstRun::wizardRunning()) {
            return ['setup' => 'unchanged'];
        }
        $settings = InstanceSettings::current();
        if ($settings->isSetupComplete()) {
            return ['setup' => 'done'];
        }
        $missing = $this->missing($settings);
        if ($missing !== null) {
            return ['setup' => 'missing', 'missing' => $missing];
        }
        app(FirstRun::class)->finish($settings);

        return ['setup' => 'done'];
    }

    /** The part of the box setup that is not done yet: kind, account or null. */
    private function missing(?InstanceSettings $settings): ?string
    {
        if ($settings === null || $settings->isSetupComplete() || ! FirstRun::available()) {
            return null;
        }
        $step = app(FirstRun::class)->step($settings);

        return $step === 'finish' ? null : $step;
    }
}
