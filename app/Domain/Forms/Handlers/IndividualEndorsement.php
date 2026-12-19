<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Engine\ConstitutionalViolation;
use App\Domain\Forms\Contracts\FormHandler;
use App\Models\Candidacy;
use App\Models\Endorsement;
use App\Models\User;
use App\Services\Civic\CivicEndorsements;

/**
 * F-IND-025 — Individual Endorsement (R-04).
 *
 * A resident's own public act of support for a candidacy. Distinct from
 * two other things it is easy to confuse it with:
 *  - the SECRET approval vote (ApprovalService / approvals table), which is
 *    anonymous and writes no per-approval chain entry;
 *  - the ORGANIZATION endorsement handshake (F-CAN-002 → F-ORG-002), which
 *    is agent-granted, forced public, and the R-07 derivation source.
 * An individual endorsement confers R-07 on no one (R-07 derives from
 * organization endorsements only) and is DEFAULT PRIVATE — the endorser
 * opts in to the public record (my-record contract, D-3).
 *
 * Operator ruling 2026-12-19 (rubric org-endorses-unchecked, endorsement-withdraw-late):
 * any person may endorse any candidate at any time, and withdraw at any time.
 * The handler holds two rules only: the actor is a signed-in person, and the
 * actor is not the candidate. The election board check, the race, the
 * residency of the endorser and the status of the candidacy do not decide an
 * endorsement. One logical row is toggled: withdraw then re-endorse is the
 * same row (D-2).
 */
class IndividualEndorsement implements FormHandler
{
    public function module(): string
    {
        return 'elections';
    }

    public function event(): string
    {
        return 'endorsement.filed';
    }

    public function requiredRoles(): array
    {
        // Ruling 2026-12-19: any person with an account. No residency role is needed.
        return ['R-01'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        if ($actor === null) {
            throw new ConstitutionalViolation(
                'An individual endorsement is a resident\'s own act; it has no system-filed form.',
                'CGA Forms Catalog (F-IND-025)'
            );
        }

        // Lane civic-endorse (W-0700): a payload that names a subject_type endorses a bill, a law,
        // a referendum, a petition or a chamber vote. CivicEndorsements holds those rules.
        if (isset($payload['subject_type']) && ! isset($payload['candidacy_id'])) {
            return app(CivicEndorsements::class)->endorse($actor, $payload);
        }

        $candidacy = Candidacy::query()->findOrFail($payload['candidacy_id'] ?? null);
        $actorId = (string) $actor->getKey();

        // A candidate cannot endorse their own candidacy.
        if ((string) $candidacy->user_id === $actorId) {
            throw new ConstitutionalViolation(
                'You cannot endorse your own candidacy.',
                'Art. II §2 · CGA Forms Catalog (F-IND-025)'
            );
        }

        $isPublic = (bool) ($payload['is_public'] ?? false);

        $endorsement = Endorsement::recordFor($candidacy, Endorsement::ENDORSER_USER, $actorId, [
            'statement'    => isset($payload['statement']) ? (string) $payload['statement'] : null,
            'endorsed_at'  => now(),
            'withdrawn_at' => null,
            'is_active'    => true,
            'is_public'    => $isPublic,
        ]);

        return [
            'endorsement_id' => (string) $endorsement->id,
            'candidacy_id'   => (string) $candidacy->id,
            'election_id'    => (string) $candidacy->election_id,
            'is_public'      => $isPublic,
            'withdrawn'      => false,
        ];
    }
}
