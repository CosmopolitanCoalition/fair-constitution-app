<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\JudicialActor;
use App\Models\Advocate;
use App\Models\CaseAdvocateJoinder;
use App\Models\User;
use App\Services\Judiciary\AdvocateJoinders;

/**
 * F-IND-028: Advocate Joinder (operator ruling 2026-12-19, rubric advocate-files-on-any-case).
 *
 * The side of a party of the case, and of a judge of the case. `action` is:
 *   - `invite`: a party of the case invites the advocate `advocate_id`, registered with the
 *     court of the case. The advocate answers (F-ADV-005);
 *   - `accept` or `decline`: a party of the case, or a judge of the case, answers the request
 *     `joinder_id` of an advocate.
 *
 * The role list is wide (a resident, a judge, an advocate who is a party). The handler holds the
 * real rule: the actor is a party of THIS case, or a judge of THIS case for an answer.
 */
class AdvocateJoinder implements FormHandler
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
        return ['R-03', 'R-19', 'R-20', 'R-21'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(__('F-IND-028 is filed by a party of the case or by a judge of the case.'), 'Art. IV §4');
        }

        $case = JudicialActor::case($payload, 'F-IND-028');
        $action = (string) ($payload['action'] ?? '');

        if ($action === 'invite') {
            $advocate = Advocate::query()->whereKey((string) ($payload['advocate_id'] ?? ''))->whereNull('deleted_at')->first();

            if ($advocate === null) {
                throw new ConstitutionalViolation(__('F-IND-028 names the advocate the party invites.'), 'CGA Forms Catalog');
            }

            $joinder = $this->joinders->invite($case, $actor, $advocate, isset($payload['note']) ? (string) $payload['note'] : null);
        } elseif (in_array($action, ['accept', 'decline'], true)) {
            $joinder = CaseAdvocateJoinder::query()
                ->whereKey((string) ($payload['joinder_id'] ?? ''))
                ->where('case_id', (string) $case->id)
                ->where('origin', CaseAdvocateJoinder::ORIGIN_REQUEST)
                ->first();

            if ($joinder === null) {
                throw new ConstitutionalViolation(__('F-IND-028 answers the request of an advocate for this case. None is named.'), 'CGA Forms Catalog');
            }

            $joinder = $this->joinders->answer($joinder, $actor, $action === 'accept');
        } else {
            throw new ConstitutionalViolation(__('F-IND-028 invites an advocate, or accepts or declines the request of one.'), 'CGA Forms Catalog');
        }

        return [
            'case_id' => (string) $case->id,
            'joinder_id' => (string) $joinder->id,
            'advocate_id' => (string) $joinder->advocate_id,
            'action' => $action,
            'origin' => (string) $joinder->origin,
            'status' => (string) $joinder->status,
            'answered_as' => $joinder->answered_as,
        ];
    }
}
