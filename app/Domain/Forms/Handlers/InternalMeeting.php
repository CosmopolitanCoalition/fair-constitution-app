<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Proceedings\BodyProceedings;

/**
 * F-ORG-013 Internal Meeting (lane org-proceedings, W-0699). A member of an organization or a
 * household opens a recorded meeting with an agenda. Motions are held in it. The member who opened
 * it or an officer closes it, and the minutes are written from the record. No constitutional clock.
 *
 * Actions: open, close.
 */
class InternalMeeting implements FormHandler
{
    public function __construct(private readonly BodyProceedings $proceedings) {}

    public function module(): string
    {
        return 'organizations';
    }

    public function event(): string
    {
        return 'org.internal_meeting';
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
            throw new ConstitutionalViolation(__('A meeting of a body is held by one of its members.'), 'CGA Forms Catalog (F-ORG-013)');
        }
        $action = (string) ($payload['action'] ?? '');
        try {
            return ['action' => $action] + match ($action) {
                'open' => $this->proceedings->openMeeting($actor, (string) ($payload['body_type'] ?? ''), (string) ($payload['body_id'] ?? ''),
                    (string) ($payload['title'] ?? ''), array_values(array_map('strval', (array) ($payload['agenda'] ?? [])))),
                'close' => $this->proceedings->closeMeeting($actor, (string) ($payload['meeting_id'] ?? '')),
                default => throw new ConstitutionalViolation(__('Unknown F-ORG-013 action [:action].', ['action' => $action]), 'CGA Forms Catalog (F-ORG-013)'),
            };
        } catch (ConstitutionalViolation|\Illuminate\Database\QueryException $e) {
            // A refusal already in the engine's words, or a database fault, passes through unchanged.
            throw $e;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            throw new ConstitutionalViolation($e->getMessage(), 'CGA Forms Catalog (F-ORG-013) · the body\'s own rules');
        }
    }
}
