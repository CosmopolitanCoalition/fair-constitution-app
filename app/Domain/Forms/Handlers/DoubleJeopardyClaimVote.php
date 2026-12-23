<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\DoubleJeopardyClaim as Claim;
use App\Models\User;
use App\Services\Judiciary\DoubleJeopardyClaims;

/**
 * F-JDG-019: Double Jeopardy Claim Vote (operator ruling 2026-12-19, typed, rubric
 * double-jeopardy-claim, row W-0979).
 *
 * Actor R-19/R-20, a judge seated on the PANEL of the case. Each judge of the panel votes once to
 * sustain or to refuse the claim. The app counts the votes with the rules of the judgment vote.
 * A sustained claim ends the case with a record; a refused claim leaves the case as it was.
 * `decision` is `sustain` or `refuse`. `claim_id` names the claim; without it the claim of the
 * case that waits is taken.
 */
class DoubleJeopardyClaimVote implements FormHandler
{
    public function __construct(private readonly DoubleJeopardyClaims $claims) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.double_jeopardy_vote';
    }

    public function requiredRoles(): array
    {
        return ['R-19', 'R-20'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $case = JudicialActor::case($payload, 'F-JDG-019');
        $seat = JudicialActor::seat($actor, (string) $case->judiciary_id, 'F-JDG-019');

        $decision = (string) ($payload['decision'] ?? '');

        if (! in_array($decision, ['sustain', 'refuse'], true)) {
            throw new ConstitutionalViolation(__('F-JDG-019 sustains or refuses the claim.'), 'CGA Forms Catalog');
        }

        $claimId = $payload['claim_id'] ?? null;
        $claim = is_string($claimId) && $claimId !== ''
            ? Claim::query()->whereKey($claimId)->where('case_id', (string) $case->id)->first()
            : DoubleJeopardyClaims::pending($case);

        if ($claim === null) {
            throw new ConstitutionalViolation(__('No double jeopardy claim on this case waits for the panel.'), 'Art. II §8');
        }

        $out = $this->claims->cast($claim, $case, $seat, $decision === 'sustain', isset($payload['reason']) && is_string($payload['reason']) ? $payload['reason'] : null);

        return ['case_id' => (string) $case->id, 'judicial_seat_id' => (string) $seat->id, 'decision' => $decision] + $out;
    }
}
