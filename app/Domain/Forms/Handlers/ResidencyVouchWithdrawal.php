<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Models\User;
use App\Services\Residency\ResidentVerification;

/**
 * F-IND-032 — Residency Vouch Withdrawal (work row W-1069).
 *
 * The voucher takes back their own vouch. This is possible until the vouchers reach the number.
 * A vouch that was counted stays in the record.
 *
 * The rule is in ResidentVerification, the one owner of who verifies a resident. A verification
 * removes the wait for the confirmation of a home. It is never a condition of the vote or of
 * candidacy (Art. I).
 */
class ResidencyVouchWithdrawal implements FormHandler
{
    public function module(): string
    {
        return 'residency';
    }

    public function event(): string
    {
        return 'residency.vouch_withdrawn';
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
        return app(ResidentVerification::class)->withdraw($actor, $payload);
    }
}
