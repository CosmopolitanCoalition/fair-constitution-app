<?php

namespace App\Services\Mesh;

use App\Models\FederationPeer;
use App\Models\User;

/**
 * One step of the two-node check that another lane owns. TwoNodeCheck looks for the class named
 * in TwoNodeCheck::PROBES. When the class is not on this node, the step reports "not installed".
 *
 * A probe uses the service classes of its own feature against the named linked node, as the
 * owner of this node. It removes every row it made before it returns. It never changes a row it
 * did not make.
 */
interface TwoNodeProbe
{
    /**
     * Runs the step once. `ok` true means seen working. `ok` false means a fault, and `detail`
     * says what was wrong in one or two plain sentences. `skipped` true means the step could not
     * run here (for example nothing to read), and `detail` says why. `detail` is stored and read by
     * people of any language, so it is made with App\Support\StoredText::of(), not with __().
     *
     * @return array{ok: bool, detail: string, skipped?: bool}
     */
    public function probe(FederationPeer $peer, User $by): array;
}
