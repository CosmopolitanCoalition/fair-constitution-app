<?php

namespace App\Services\Replication;

/**
 * How much more this box will hold for one link (W-0505).
 *
 * The record of offers and grants between parties belongs to the consent ledger. Replication asks
 * through this interface only. The default (DiskShareAllowance) lends a share of the free disk.
 * A ledger that knows the granted amount binds its own answer here.
 */
interface HoldingAllowance
{
    /**
     * Bytes that may still be added for this link. Zero refuses.
     *
     * @param  object  $link  the peer_links row on this box
     * @param  int  $heldBytes  what this box already holds for the link
     */
    public function room(object $link, int $heldBytes): int;
}
