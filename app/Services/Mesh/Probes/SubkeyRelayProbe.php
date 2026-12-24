<?php

namespace App\Services\Mesh\Probes;

use App\Models\FederationPeer;
use App\Models\User;
use App\Services\Assistant\SubkeyRelay;
use App\Services\Mesh\TwoNodeProbe;
use App\Support\StoredText;
use Illuminate\Support\Facades\DB;

/**
 * The subkey_relay step of the two-node check (W-0620). It looks for a model key share between
 * this node and the named node, in either direction, with the classes of lane subkeys (W-0530).
 *
 * The step is meant to read the counts of that share from the other node over the signed path,
 * with no model call. SubkeyRelay has three messages on that path: "call", "notice" and "release".
 * A "call" sends a prompt to the model and spends tokens. A "notice" pushes the counts of this
 * node to the other node and changes the row of the share here. A "release" ends the share. The
 * other node signs no answer. So no call reads the counts without a model call, and the step
 * reports "not run" with that reason. It sends nothing to the other node and makes no row.
 */
class SubkeyRelayProbe implements TwoNodeProbe
{
    /** The most share rows read in each direction. The tables hold shares, not uses. */
    private const LIMIT = 20;

    public function __construct(private readonly SubkeyRelay $relay) {}

    public function probe(FederationPeer $peer, User $by): array
    {
        try {
            return $this->check($peer);
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => StoredText::of('The step stopped with an error of kind :error while it looked for a shared model key.', ['error' => class_basename($e)])];
        }
    }

    private function check(FederationPeer $peer): array
    {
        if (! $this->relay->ready()) {
            return ['ok' => false, 'skipped' => true, 'detail' => StoredText::of('This node has no tables for model keys shared across nodes yet.')];
        }
        $server = (string) $peer->server_id;
        $forms = array_values(array_unique([$server, strtolower($server)]));

        // Shares this node issued to that node. Only a live share counts.
        $issued = DB::table('assistant_subkeys')->whereIn('receiver_server_id', $forms)->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('created_at')->limit(self::LIMIT)->get()
            ->filter(fn ($s) => $this->relay->stateOf($s) === 'live')->count();

        // Shares that node issued to this node, offered or accepted.
        $received = DB::table('assistant_peer_subkeys')->whereIn('peer_server_id', $forms)->whereIn('status', ['offered', 'live'])
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')->limit(self::LIMIT)->get(['id'])->count();

        if ($issued === 0 && $received === 0) {
            return ['ok' => false, 'skipped' => true, 'detail' => StoredText::of('No live model key is shared between this node and the other node, so there are no counts to read.')];
        }

        return ['ok' => false, 'skipped' => true, 'detail' => StoredText::of($issued === 1
            ? 'This node shares 1 live model key with the other node and holds :received from it. The subkey lane has no signed call that reads the counts without a model call, so the step sent nothing and spent no tokens.'
            : 'This node shares :issued live model keys with the other node and holds :received from it. The subkey lane has no signed call that reads the counts without a model call, so the step sent nothing and spent no tokens.', ['issued' => $issued, 'received' => $received])];
    }
}
