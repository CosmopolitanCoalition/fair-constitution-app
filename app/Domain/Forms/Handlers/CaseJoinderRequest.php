<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\CaseAdvocateJoinder;
use App\Models\User;
use App\Services\Judiciary\AdvocateJoinders;

/**
 * F-ADV-005: Case Joinder Request (operator ruling 2026-12-19, rubric advocate-files-on-any-case).
 *
 * Actor R-21 (an advocate registered with the court of the case). `action` is:
 *   - `request` (the default): the advocate asks to join the case, for the party `party_id` names
 *     when it names one. A party of the case or a judge of the case answers (F-IND-028);
 *   - `accept` or `decline`: the advocate answers the invitation `joinder_id` of a party.
 */
class CaseJoinderRequest implements FormHandler
{
    public function __construct(private readonly AdvocateJoinders $joinders) {}

    public function module(): string
    {
        return 'judiciary';
    }

    public function event(): string
    {
        return 'case.advocate_joinder';
    }

    public function requiredRoles(): array
    {
        return ['R-21'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $case = JudicialActor::case($payload, 'F-ADV-005');
        $advocate = JudicialActor::advocate($actor, (string) $case->judiciary_id, 'F-ADV-005');
        $action = (string) ($payload['action'] ?? 'request');

        if ($action === 'request') {
            $joinder = $this->joinders->request(
                $case,
                $advocate,
                isset($payload['party_id']) ? (string) $payload['party_id'] : null,
                isset($payload['note']) ? (string) $payload['note'] : null,
            );
        } elseif (in_array($action, ['accept', 'decline'], true)) {
            $joinder = CaseAdvocateJoinder::query()
                ->whereKey((string) ($payload['joinder_id'] ?? ''))
                ->where('case_id', (string) $case->id)
                ->where('origin', CaseAdvocateJoinder::ORIGIN_INVITATION)
                ->first();

            if ($joinder === null) {
                throw new ConstitutionalViolation(__('F-ADV-005 answers an invitation of this case. None is named.'), 'CGA Forms Catalog');
            }

            $joinder = $this->joinders->answer($joinder, $actor, $action === 'accept');
        } else {
            throw new ConstitutionalViolation(__('F-ADV-005 asks to join a case, or accepts or declines an invitation.'), 'CGA Forms Catalog');
        }

        return [
            'case_id' => (string) $case->id,
            'joinder_id' => (string) $joinder->id,
            'advocate_id' => (string) $advocate->id,
            'action' => $action,
            'origin' => (string) $joinder->origin,
            'status' => (string) $joinder->status,
        ];
    }
}
