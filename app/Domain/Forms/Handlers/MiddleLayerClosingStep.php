<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Jurisdictions\LayerClosure\LayerClosureSteps;
use Illuminate\Support\Str;

/**
 * F-LEG-048 — Middle Layer Closing Step (lane middle-layer, W-0710; Art. V §8).
 *
 * System-filed only. After a disintermediation passes, the closing job files this form once per
 * batch. One filing runs one bounded batch of one step: close the legislature, the executive or the
 * court; end the judges' appointments; give a former child its copies of the closed layer's
 * records; or list the open cases for their justices. The batch and its audit entry commit together.
 */
class MiddleLayerClosingStep implements FormHandler
{
    public function __construct(private readonly LayerClosureSteps $steps) {}

    public function module(): string
    {
        return 'jurisdictions';
    }

    public function event(): string
    {
        return 'layer_closing.step';
    }

    public function requiredRoles(): array
    {
        return [];
    }

    public function systemOnly(): bool
    {
        return true;
    }

    public function handle(?User $actor, array $payload): array
    {
        $closureId = $payload['closure_id'] ?? null;
        $stepKey = $payload['step_key'] ?? null;

        if (! is_string($closureId) || ! Str::isUuid($closureId) || ! is_string($stepKey) || $stepKey === '') {
            throw new ConstitutionalViolation(__('A closing step names its closing and its step.'), 'Art. V §8');
        }

        return $this->steps->runBatch($closureId, $stepKey);
    }
}
