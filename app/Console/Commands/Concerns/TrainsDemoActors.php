<?php

namespace App\Console\Commands\Concerns;

use App\Models\User;
use App\Services\Education\SeatedMemberTrainingService;

/**
 * W-0788: the demo commands train each actor before a role act. A fresh box gets its Learn
 * tracks at install, so the training gate is armed before a demo command runs. The demo people
 * take a seat and then act; seated members are trained (operator ruling Option A), so the
 * command files their training first. On a box with no live tracks this writes nothing.
 */
trait TrainsDemoActors
{
    protected function trainDemoActor(User $actor, string $canonicalId): void
    {
        app(SeatedMemberTrainingService::class)->trainForAct($actor, $canonicalId);
    }
}
