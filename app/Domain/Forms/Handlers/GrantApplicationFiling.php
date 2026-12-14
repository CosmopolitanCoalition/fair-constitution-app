<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\PublicFinance\GrantDesk;

/**
 * F-TRE-007 — Grant Application (lane public-finance, W-0703).
 *
 * A person applies for themself, or the agent of an organization applies for it, to an open
 * grant programme inside an enacted budget line. The money is paid to the applicant's own
 * account if the executive awards it.
 */
class GrantApplicationFiling implements FormHandler
{
    public function __construct(private readonly GrantDesk $desk) {}

    public function module(): string
    {
        return 'executive';
    }

    public function event(): string
    {
        return 'grant.applied';
    }

    public function requiredRoles(): array
    {
        return ['R-01'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A person files a grant application.'), 'CGA Forms Catalog (F-TRE-007)');
        }

        return $this->desk->apply(
            $actor,
            (string) ($payload['programme_id'] ?? ''),
            $payload['amount'] ?? '',
            (string) ($payload['purpose'] ?? ''),
            isset($payload['organization_id']) ? (string) $payload['organization_id'] : null,
        );
    }
}
