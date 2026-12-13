<?php

namespace App\Services\Replication;

/**
 * The default allowance: a fixed amount per link when the operator set one, else a share of the
 * disk space the link could use: what is free right now plus what the link already holds. What the
 * link already holds counts against its share. A box with no readable disk figure lends nothing.
 */
class DiskShareAllowance implements HoldingAllowance
{
    public function room(object $link, int $heldBytes): int
    {
        $fixed = (int) config('replication.hold_bytes');
        if ($fixed > 0) {
            return max(0, $fixed - $heldBytes);
        }
        $root = (string) config('replication.root');
        $at = $root;
        while ($at !== '' && ! is_dir($at) && dirname($at) !== $at) {
            $at = dirname($at);
        }
        $free = (float) (@disk_free_space($at) ?: 0);
        $share = max(0.0, min(1.0, (float) config('replication.hold_share', 0.10)));

        return (int) max(0, floor(($free + $heldBytes) * $share) - $heldBytes);
    }
}
