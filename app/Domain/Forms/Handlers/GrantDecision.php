<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\PublicFinance\GrantDesk;

/**
 * F-TRE-008 — Grant Programme and Decision (lane public-finance, W-0703).
 *
 *   open_programme   open a grant programme inside one enacted budget line
 *   close_programme  stop taking applications
 *   award            award an application, never above what remains on the line
 *   decline          decline an application with a reason
 *   disburse         pay an award from the treasury, never above the award
 *
 * Filed by a seated member of the executive that administers the line (GrantDesk checks it).
 */
class GrantDecision implements FormHandler
{
    public function __construct(private readonly GrantDesk $desk) {}

    public function module(): string
    {
        return 'executive';
    }

    public function event(): string
    {
        return 'grant.decision';
    }

    public function requiredRoles(): array
    {
        return ['R-14', 'R-15', 'R-16'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A seated executive member files this form.'), 'CGA Forms Catalog (F-TRE-008)');
        }

        $application = (string) ($payload['application_id'] ?? '');

        return match ((string) ($payload['action'] ?? '')) {
            'open_programme'  => $this->desk->openProgramme($actor, (string) ($payload['appropriation_id'] ?? ''), (string) ($payload['name'] ?? ''), isset($payload['description']) ? (string) $payload['description'] : null),
            'close_programme' => $this->desk->closeProgramme($actor, (string) ($payload['programme_id'] ?? '')),
            'award'           => $this->desk->award($actor, $application),
            'decline'         => $this->desk->decline($actor, $application, (string) ($payload['reason'] ?? '')),
            'disburse'        => $this->desk->disburse($actor, $application, $payload['amount'] ?? ''),
            default           => throw new ConstitutionalViolation(__('Unknown action.'), 'CGA Forms Catalog (F-TRE-008)'),
        };
    }
}
