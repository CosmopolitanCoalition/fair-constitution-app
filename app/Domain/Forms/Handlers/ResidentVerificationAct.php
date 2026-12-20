<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Residency\ResidentVerification;

/**
 * F-IND-030 — Resident Verification (work row W-1069).
 *
 * The owner of a box verifies a person of that box. The first owner of a box verifies their own
 * account once: that is the act of first start, because a fresh box has no other person to ask.
 *
 * The rule is in ResidentVerification, the one owner of who verifies a resident. A verification
 * removes the wait for the confirmation of a home. It is never a condition of the vote or of
 * candidacy (Art. I).
 */
class ResidentVerificationAct implements FormHandler
{
    public function module(): string
    {
        return 'residency';
    }

    public function event(): string
    {
        return 'residency.person_verified';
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
        return app(ResidentVerification::class)->ownerVerifies($actor, $payload);
    }
}
