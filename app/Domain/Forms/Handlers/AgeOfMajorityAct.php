<?php

namespace App\Domain\Forms\Handlers;

use App\Domain\Forms\Contracts\FormHandler;
use App\Domain\Forms\Support\ChamberActor;
use App\Models\User;
use App\Services\Powers\AgeOfMajority;
use App\Services\Powers\ReservedPowerActs;

/**
 * F-LEG-047 — Age of Consent and Majority Act (powers-age lane, W-0716).
 *
 * Art. V §5: "Encompassing Jurisdictions can set a fixed and uniform universal age of consent
 * and majority for all purposes except for voting or standing for office". A serving member
 * proposes a value. The filing is refused below the encompassing level, and when the value is
 * not a whole number of years that the column can hold (no fixed policy bound, ruling
 * 2026-12-14). Otherwise it opens a chamber vote; the value is written only
 * when the vote is adopted in every chamber lane (ReservedPowerActs::adopt). The setting
 * register shows it with the other amendable settings.
 */
class AgeOfMajorityAct implements FormHandler
{
    public function __construct(private readonly ReservedPowerActs $acts) {}

    public function module(): string
    {
        return 'settings';
    }

    public function event(): string
    {
        return 'age_of_majority.proposed';
    }

    public function requiredRoles(): array
    {
        return ['R-09'];
    }

    public function systemOnly(): bool
    {
        return false;
    }

    public function handle(?User $actor, array $payload): array
    {
        $legislature = ChamberActor::legislature($payload, 'F-LEG-047');
        $member = ChamberActor::member($actor, (string) $legislature->id, 'F-LEG-047');
        $years = AgeOfMajority::assertInBounds($payload['value'] ?? null);

        $opened = $this->acts->proposeAge($legislature, $member, $years);

        return [
            'action' => 'age_of_majority_proposed',
            'legislature_id' => (string) $legislature->id,
            'jurisdiction_id' => (string) $legislature->jurisdiction_id,
            'setting_key' => AgeOfMajority::KEY,
            'proposed_value' => $years,
            'applied' => false,
            'note' => __('A chamber vote is open. The age applies only when every chamber adopts it.'),
        ] + $opened;
    }
}
