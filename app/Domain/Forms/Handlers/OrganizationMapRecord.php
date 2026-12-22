<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Maps\InstitutionMaps;

/**
 * F-ORG-015 Organization Map (work row W-0711). The agent of an organization records the map of the areas
 * where the organization works. It holds at once and takes the place of the earlier map of the same purpose.
 */
class OrganizationMapRecord implements FormHandler
{
    public function __construct(private readonly InstitutionMaps $maps) {}

    public function module(): string
    {
        return 'organizations';
    }

    public function event(): string
    {
        return 'organization_map.recorded';
    }

    public function requiredRoles(): array
    {
        return ['R-23'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('Only the agent of the organization records its map.'), 'CGA Forms Catalog (F-ORG-015)');
        }

        return ['action' => 'organization_map_recorded', 'organization_id' => (string) ($payload['organization_id'] ?? '')] + $this->maps->record($actor, [
            'organization_id' => $payload['organization_id'] ?? null,
            'purpose' => $payload['purpose'] ?? null,
            'name' => $payload['name'] ?? null,
            'description' => $payload['description'] ?? null,
            'areas' => $payload['areas'] ?? null,
        ]);
    }
}
