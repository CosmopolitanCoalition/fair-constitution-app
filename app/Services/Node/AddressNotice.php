<?php

namespace App\Services\Node;

use App\Models\FederationPeer;
use App\Services\Federation\FederationClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0613 - tells the linked nodes where this node answers now.
 *
 * Sending: after the outside address changes on the reach page, this node posts its fresh signed
 * reach document to every trusted peer, at the address it holds for that peer. The request is
 * signed as every node message is (FederationClient).
 *
 * Receiving: a trusted peer posts its signed reach document. The document is opened with the key
 * this node pinned for that peer (ReachDocument::open). A document that passes every check is
 * kept (ReachDocument::remember), and the peer's stored address follows the address it names.
 */
class AddressNotice
{
    /** The path on the other node that takes one reach document. */
    public const WIRE_PATH = '/api/federation/reach-notice';

    /** The peer table holds boxes, not people. The send pass is capped all the same. */
    private const MAX_PEERS = 500;

    public function __construct(
        private readonly ReachDocument $reach,
        private readonly FederationClient $client,
    ) {}

    /**
     * Posts the fresh signed document of this node to every trusted peer once.
     *
     * @return array{told: int, failed: int, skipped: string|null}
     */
    public function tellPeers(): array
    {
        if (! $this->linksOn()) {
            return ['told' => 0, 'failed' => 0, 'skipped' => 'links_off'];
        }
        try {
            $this->reach->forgetEnvelope();
            $envelope = $this->reach->cachedEnvelope();
            $peers = FederationPeer::query()->orderBy('created_at')->limit(self::MAX_PEERS)->get();
        } catch (\Throwable) {
            return ['told' => 0, 'failed' => 0, 'skipped' => 'no_document'];
        }

        $told = 0;
        $failed = 0;
        foreach ($peers as $peer) {
            if (! $peer->isTrusted() || trim((string) $peer->public_key) === '' || trim((string) $peer->url) === '') {
                continue;
            }
            try {
                $ok = $this->client->post((string) $peer->url, self::WIRE_PATH, $envelope)->successful();
            } catch (\Throwable) {
                $ok = false;
            }
            $ok ? $told++ : $failed++;
        }

        return ['told' => $told, 'failed' => $failed, 'skipped' => null];
    }

    /**
     * Opens a document a trusted peer posted and keeps it. Returns the HTTP status and the answer.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function receive(FederationPeer $peer, mixed $envelope): array
    {
        $result = $this->reach->open($envelope, (string) $peer->server_id, (string) $peer->public_key);
        if ($result['document'] === null) {
            return [422, ['state' => 'refused', 'reason' => $result['reason']]];
        }
        $this->reach->remember((string) $peer->server_id, $result['document']);

        return [200, ['state' => 'kept']];
    }

    /** True when links (the node channel) are on for this node. */
    private function linksOn(): bool
    {
        try {
            if (! Schema::hasTable('instance_settings') || ! Schema::hasColumn('instance_settings', 'federation_enabled')
                || ! Schema::hasTable('federation_peers')) {
                return false;
            }

            return (bool) DB::table('instance_settings')->whereNull('deleted_at')->value('federation_enabled');
        } catch (\Throwable) {
            return false;
        }
    }
}
