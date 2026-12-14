<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Proceedings\BodyProceedings;

/**
 * F-ORG-014 Internal Dispute (lane org-proceedings, W-0699). A member files a dispute inside an
 * organization or a household. An officer names members to hear it. A named hearer records the
 * outcome for the body.
 *
 * This is NOT a court. It creates no court case, no panel and no judgement. Its outcome has no
 * power outside the body. A member keeps every right to file a real case in the courts.
 *
 * Actions: file, name_hearers, decide.
 */
class InternalDispute implements FormHandler
{
    public function __construct(private readonly BodyProceedings $proceedings) {}

    public function module(): string
    {
        return 'organizations';
    }

    public function event(): string
    {
        return 'org.internal_dispute';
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
            throw new ConstitutionalViolation(__('An internal dispute is filed and heard by members of the body.'), 'CGA Forms Catalog (F-ORG-014)');
        }
        $action = (string) ($payload['action'] ?? '');
        try {
            return ['action' => $action] + match ($action) {
                'file' => $this->proceedings->fileCase($actor, (string) ($payload['body_type'] ?? ''), (string) ($payload['body_id'] ?? ''),
                    (string) ($payload['title'] ?? ''), (string) ($payload['statement'] ?? ''),
                    isset($payload['against_user_id']) ? (string) $payload['against_user_id'] : null),
                'name_hearers' => $this->proceedings->nameHearers($actor, (string) ($payload['case_id'] ?? ''),
                    array_values(array_map('strval', (array) ($payload['hearers'] ?? [])))),
                'decide' => $this->proceedings->decideCase($actor, (string) ($payload['case_id'] ?? ''), (string) ($payload['outcome'] ?? '')),
                default => throw new ConstitutionalViolation(__('Unknown F-ORG-014 action [:action].', ['action' => $action]), 'CGA Forms Catalog (F-ORG-014)'),
            };
        } catch (ConstitutionalViolation|\Illuminate\Database\QueryException $e) {
            // A refusal already in the engine's words, or a database fault, passes through unchanged.
            throw $e;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new ConstitutionalViolation($e->getMessage(), 'CGA Forms Catalog (F-ORG-014) · the body\'s own rules');
        }
    }
}
