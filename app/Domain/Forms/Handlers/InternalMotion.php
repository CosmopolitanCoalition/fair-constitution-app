<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Proceedings\BodyProceedings;

/**
 * F-ORG-012 Internal Motion (lane org-proceedings, W-0699). A member of an organization or a
 * household proposes a motion, the members who may vote vote on it, and the proposer or an officer
 * closes it. A household head also sets the household's decision rule and public choice here; an
 * organization sets its own through F-ORG-001 update_settings.
 *
 * Actions: propose, vote, close, set_household_rules. The R-01 gate only proves a signed-in person.
 * The real gate is in BodyProceedings: only a member proposes, only a member who may vote votes.
 * This is the body's own business. It holds no constitutional office and runs on no clock.
 */
class InternalMotion implements FormHandler
{
    public function __construct(private readonly BodyProceedings $proceedings) {}

    public function module(): string
    {
        return 'organizations';
    }

    public function event(): string
    {
        return 'org.internal_motion';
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
            throw new ConstitutionalViolation(__('A motion of a body is the act of one of its members.'), 'CGA Forms Catalog (F-ORG-012)');
        }
        $action = (string) ($payload['action'] ?? '');
        try {
            return ['action' => $action] + match ($action) {
                'propose' => $this->proceedings->propose($actor, (string) ($payload['body_type'] ?? ''), (string) ($payload['body_id'] ?? ''),
                    (string) ($payload['text'] ?? ''), isset($payload['meeting_id']) ? (string) $payload['meeting_id'] : null),
                'vote' => $this->proceedings->vote($actor, (string) ($payload['motion_id'] ?? ''), (string) ($payload['value'] ?? '')),
                'close' => $this->proceedings->close($actor, (string) ($payload['motion_id'] ?? '')),
                'set_household_rules' => $this->proceedings->setHouseholdRules($actor, (string) ($payload['body_id'] ?? ''),
                    (string) ($payload['motion_rule'] ?? ''), filter_var($payload['is_public'] ?? false, FILTER_VALIDATE_BOOLEAN)),
                default => throw new ConstitutionalViolation(__('Unknown F-ORG-012 action [:action].', ['action' => $action]), 'CGA Forms Catalog (F-ORG-012)'),
            };
        } catch (ConstitutionalViolation|\Illuminate\Database\QueryException $e) {
            // A refusal already in the engine's words, or a database fault, passes through unchanged.
            throw $e;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new ConstitutionalViolation($e->getMessage(), 'CGA Forms Catalog (F-ORG-012) · the body\'s own rules');
        }
    }
}
