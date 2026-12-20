<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Residency\ResidentVerification;

/**
 * F-IND-031 — Residency Vouch (work row W-1069).
 *
 * A verified resident of a place vouches for a person who claims a home in the same place. When
 * the vouchers reach the setting residency_vouchers_required, the person is verified. One vouch
 * for each voucher and person. Nobody vouches for themselves.
 *
 * The rule is in ResidentVerification, the one owner of who verifies a resident. A verification
 * removes the wait for the confirmation of a home. It is never a condition of the vote or of
 * candidacy (Art. I).
 */
class ResidencyVouch implements FormHandler
{
    public function module(): string
    {
        return 'residency';
    }

    public function event(): string
    {
        return 'residency.vouched';
    }

    public function requiredRoles(): array
    {
        return ['R-04'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        return app(ResidentVerification::class)->vouch($actor, $payload);
    }
}
