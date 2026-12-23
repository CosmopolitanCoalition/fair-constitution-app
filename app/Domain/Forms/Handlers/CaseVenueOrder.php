<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Jurisdictions\LayerClosure\CaseVenue;
use Illuminate\Support\Str;

/**
 * F-JDG-021 — Case Venue Order (lane middle-layer, W-0710; Art. IV §1, Art. V §8).
 *
 * A justice of a court that closed with its dissolved middle layer moves one waiting case to the
 * court of one former child of that layer. The case keeps its filings and history. Until this
 * order is filed the case waits; the closing job never moves a case itself.
 *
 * Role gate: none at the engine. The justice's seat ended with the closing, so the R-19/R-20 role
 * ended too. The handler checks the closing's own record of the ended seat (CaseVenue::mayOrder).
 */
class CaseVenueOrder implements FormHandler
{
    public function __construct(private readonly CaseVenue $venue) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.venue_moved';
    }

    public function requiredRoles(): array
    {
        return [];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $caseId = $payload['case_id'] ?? null;
        $to = $payload['to_jurisdiction_id'] ?? null;

        if (! is_string($caseId) || ! Str::isUuid($caseId) || ! is_string($to) || ! Str::isUuid($to)) {
            throw new ConstitutionalViolation(__('A venue order names the case and the place whose court receives it.'), 'Art. IV §1');
        }
        if ($actor === null) {
            throw new ConstitutionalViolation(__('A venue order is filed by a justice. The closing job never moves a case.'), 'Art. IV §1');
        }

        $reason = isset($payload['reason']) && is_string($payload['reason']) ? Str::limit($payload['reason'], 2000, '') : null;

        return $this->venue->move($actor, $caseId, $to, $reason) + ['reason' => $reason];
    }
}
