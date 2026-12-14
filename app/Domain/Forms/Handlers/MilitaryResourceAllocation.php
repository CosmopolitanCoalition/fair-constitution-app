<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\Powers\MilitaryAllocations;

/**
 * F-LEG-046 — Military Resource Allocation (powers-age lane, W-0715).
 *
 * Art. V §5: "Encompassing Jurisdictions can institute and allocate resources for military
 * forces for a period not to exceed a regular Legislative term." A serving member drafts the
 * allocation as a budget line with a last day. The filing is refused below the encompassing
 * level, and when the last day falls after the end of the current legislative term. The money
 * is appropriated when the chamber enacts the budget (F-LEG-039), and the allocation ends by
 * itself on its last day (powers:end-allocations).
 */
class MilitaryResourceAllocation implements FormHandler
{
    public function __construct(private readonly MilitaryAllocations $allocations) {}

    public function module(): string
    {
        return 'legislature';
    }

    public function event(): string
    {
        return 'military_allocation.drafted';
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
        $legislature = ChamberActor::legislature($payload, 'F-LEG-046');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-046');

        return $this->allocations->file($legislature, $member, $payload);
    }
}
