<?php

namespace App\Services\Replication;

use App\Services\Consent\ConsentLedger;
use App\Services\Node\ResourceOffers;
use Illuminate\Support\Facades\DB;

/**
 * How much more this box holds for one link, read from the accepted resource offers (W-0506).
 *
 * When this node has made an offer of storage or backup space, the offers are the limit. A link
 * gets room only while all of these hold, checked at each part:
 *
 *   1. the link is approved and allows storage (ResourceOffers::granted asks JoinLinks),
 *   2. an accepted use of an offer that is on stands on the link (ResourceOffers::granted),
 *   3. a live grant of this node's storage to the other side stands in the consent ledger,
 *   4. the measured spare disk, lowered by the owner's own limit, has room for the part.
 *
 * The room is the accepted amount less what the box already holds for the link. Switching the
 * offer off, ending the use or withdrawing the grant gives zero room for the next part.
 *
 * A node that never made an offer of storage keeps the older rule: a share of the free disk
 * (DiskShareAllowance).
 *
 * After a refusal, reason() names why, as a short code. The holder sends the code, never text.
 */
class OfferAllowance implements HoldingAllowance
{
    /** The codes reason() can give. The owner's box turns each into its own sentence. */
    public const REASONS = ['no_offer', 'no_grant', 'offer_used', 'host_full'];

    private ?string $reason = null;

    public function __construct(
        private readonly ResourceOffers $offers,
        private readonly ConsentLedger $ledger,
        private readonly DiskShareAllowance $fallback,
    ) {}

    public function room(object $link, int $heldBytes): int
    {
        $this->reason = null;
        if (! $this->usesOffers()) {
            return $this->fallback->room($link, $heldBytes);
        }
        $linkId = (string) $link->id;
        $granted = $this->offers->granted($linkId, 'storage') + $this->offers->granted($linkId, 'backup');
        if ($granted <= 0) {
            $this->reason = 'no_offer';

            return 0;
        }
        if (! $this->grantStands($link)) {
            $this->reason = 'no_grant';

            return 0;
        }
        $room = max(0, $granted - $heldBytes);
        $this->reason = 'offer_used';
        $spare = $this->offers->spare()['disk'] ?? null;
        if ($spare !== null && (int) $spare < $room) {
            $room = max(0, (int) $spare);
            $this->reason = 'host_full';
        }

        return $room;
    }

    /** Why the last call gave too little room, as one of REASONS, or null. */
    public function reason(): ?string
    {
        return $this->reason;
    }

    /** True when this node has made an offer of storage or backup space. Then the offers are the limit. */
    private function usesOffers(): bool
    {
        try {
            return $this->offers->ready() && DB::table(ResourceOffers::OFFERS)->whereIn('resource', ['storage', 'backup'])->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** Does a live grant of this node's storage to the other side of the link stand in the consent ledger? */
    private function grantStands(object $link): bool
    {
        if ($link->peer_server_id === null || ! $this->ledger->ready()) {
            return false;
        }
        $nodeKind = in_array((string) $link->kind, ['community', 'organization'], true);
        $grantee = ConsentLedger::party($nodeKind ? 'node' : 'person', null, (string) $link->peer_server_id);

        return $this->ledger->allowed($grantee, 'storage', 'sync', ConsentLedger::node());
    }
}
