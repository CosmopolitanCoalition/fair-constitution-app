<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\Credentials\AssetOwners;

/**
 * Lane pay-connections (W-0750): the "support" block of an owner, for a profile or a site.
 *
 * Another page or a site builder calls support() with the viewer and the owner. It gets only what
 * this viewer may see: the handles open to the viewer, and the active pay buttons the owner chose to
 * show. It holds no id of a handle, no key, no member list and no email address the owner did not
 * publish as a handle. A visitor who is not signed in passes null.
 */
class PaymentSupport
{
    public function __construct(
        private readonly PaymentHandles $handles,
        private readonly PaymentButtons $buttons,
    ) {}

    /**
     * @return array{handles: list<array{kind: string, label: string, text: string, url: ?string}>, buttons: list<array<string, mixed>>}
     */
    public function support(?User $viewer, string $ownerType, string $ownerId): array
    {
        if (! in_array($ownerType, AssetOwners::TYPES, true) || $ownerId === '' || mb_strlen($ownerId) > 64) {
            return ['handles' => [], 'buttons' => []];
        }

        return [
            'handles' => $this->handles->visibleTo($viewer, $ownerType, $ownerId),
            'buttons' => $this->buttons->forOwner($ownerType, $ownerId, true),
        ];
    }
}
