<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\Maps\InstitutionMaps;

/**
 * F-LEG-054 Institution Map Act (work row W-0711). A serving member moves a map of the court, of the
 * legislature or of a municipal area of the place. A chamber vote opens. A court map takes two thirds of
 * all serving members in each chamber (operator ruling 2026-12-23). A map of the legislature or of a
 * municipal area takes the ordinary majority of all serving members in each chamber. The map holds when
 * the vote is adopted (InstitutionMaps::adopt).
 */
class InstitutionMapAct implements FormHandler
{
    public function __construct(private readonly InstitutionMaps $maps) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'institution_map.proposed';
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
        $legislature = ChamberActor::legislature($payload, 'F-LEG-054');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-054');

        return [
            'action' => 'institution_map_proposed',
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
        ] + $this->maps->propose($legislature, $member, [
            'holder_type' => $payload['holder_type'] ?? null,
            'holder_id' => $payload['holder_id'] ?? null,
            'purpose' => $payload['purpose'] ?? null,
            'name' => $payload['name'] ?? null,
            'description' => $payload['description'] ?? null,
            'areas' => $payload['areas'] ?? null,
        ]);
    }
}
