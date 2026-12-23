<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\User;
use App\Services\Judiciary\DoubleJeopardyClaims;

/**
 * F-IND-029: Double Jeopardy Claim (operator ruling 2026-12-19, typed, rubric
 * double-jeopardy-claim, row W-0979).
 *
 * A party of a criminal case, or an advocate joined to it, claims to the court that the case (a
 * charge, or an appeal) tries a person again for an act a court already judged (Art. II §8). The
 * defense normally files it. The claim states its reason. The panel of the case decides it with
 * F-JDG-019. DoubleJeopardyClaims holds the rules.
 */
class DoubleJeopardyClaim implements FormHandler
{
    public function __construct(private readonly DoubleJeopardyClaims $claims) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.double_jeopardy_claimed';
    }

    public function requiredRoles(): array
    {
        // The association-standing gate of a case filing and of an appeal (F-IND-017, F-IND-027).
        // The handler holds the real rule: a party of the case, or an advocate joined to it.
        return ['R-03', 'R-21'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('F-IND-029 is filed by a party of the case, or by an advocate joined to the case.'), 'Art. II §8');
        }

        $case = JudicialActor::case($payload, 'F-IND-029');
        $claim = $this->claims->file($case, $actor, (string) ($payload['reason'] ?? ''));

        return [
            'claim_id' => (string) $claim->id,
            'case_id' => (string) $case->id,
            'docket_no' => (string) $case->docket_no,
            'filed_as' => $claim->advocate_id !== null ? 'advocate' : 'party',
            'status' => (string) $claim->status,
        ];
    }
}
