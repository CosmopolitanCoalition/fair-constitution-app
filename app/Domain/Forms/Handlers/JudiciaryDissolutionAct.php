<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\Judiciary\JudiciaryActService;

/**
 * F-LEG-044 — Judiciary Dissolution Act (W-0687, lane court-paths).
 *
 * A serving member of the legislature that created the court proposes to dissolve it. The
 * proposal rides the reserved `judiciary_dissolution` kind and opens under the vote type of
 * the creation act (F-LEG-017), so adoption needs the same threshold and the same chambers.
 * On adoption CourtDissolutionService applies the effect. Payload: legislature_id,
 * reason_text.
 */
class JudiciaryDissolutionAct implements FormHandler
{
    public function __construct(
        private readonly JudiciaryActService $acts,
    ) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'judiciary.dissolution_filed';
    }

    public function requiredRoles(): array
    {
        return ['R-09'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $legislature = ChamberActor::legislature($payload, 'F-LEG-044');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-044');

        $result = $this->acts->proposeDissolution(
            $legislature,
            $member,
            trim((string) ($payload['reason_text'] ?? '')),
            filled($payload['judiciary_id'] ?? null) ? (string) $payload['judiciary_id'] : null, // W-0711: one court of the place
        );

        return [
            'action' => 'propose',
            'legislature_id' => (string) $legislature->id,
            'proposed_by' => (string) $member->id,
        ] + $result;
    }
}
