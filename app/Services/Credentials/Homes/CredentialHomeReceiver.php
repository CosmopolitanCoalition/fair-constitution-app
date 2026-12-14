<?php

namespace App\Services\Credentials\Homes;

use App\Models\FederationPeer;
use App\Services\Mesh\PeerRefusals;
use Illuminate\Support\Str;

/**
 * Lane credential-homes (W-0681). Takes one signed message of the credential home channel.
 *
 * The signature, the linked node and the request limit are checked by VerifyPeerSignature before
 * this runs. The sender is the node the signature names, never a value in the body. Here:
 *   - the fields are checked for type before anything is read;
 *   - the message id is taken once only: the same message sent again changes nothing, and the
 *     replay is recorded where the mesh health page reads refusals;
 *   - each type is only taken in the direction it is meant for, and under the home it names:
 *       store, remove, ask    from the origin, to a node that holds copies
 *       pull, refreshed, use  from a home, to the origin
 */
class CredentialHomeReceiver
{
    private const TYPES = ['store', 'remove', 'ask', 'pull', 'refreshed', 'use'];

    public function __construct(
        private readonly HomeWire $wire,
        private readonly CredentialHomes $homes,
        private readonly HeldCredentials $held,
    ) {}

    /** @return array{0: int, 1: array<string, mixed>} the HTTP status and the answer */
    public function receive(FederationPeer $peer, array $body, string $path): array
    {
        if (! $this->homes->ready() || ! $this->held->ready()) {
            return [503, ['state' => 'not_ready']];
        }
        foreach (['type', 'msg_id', 'wire_id', 'owner', 'link', 'sealed_key', 'credential_id'] as $field) {
            if (isset($body[$field]) && ! is_string($body[$field])) {
                return [422, ['state' => 'invalid']];
            }
        }
        $server = strtolower((string) $peer->server_id);
        $type = (string) ($body['type'] ?? '');
        $msg = strtolower((string) ($body['msg_id'] ?? ''));
        $wire = strtolower((string) ($body['wire_id'] ?? ''));
        if (! in_array($type, self::TYPES, true) || ! Str::isUuid($msg) || ! Str::isUuid($wire) || ! Str::isUuid($server)) {
            return [422, ['state' => 'invalid']];
        }
        if (! $this->wire->claim($server, $msg, $wire, $type)) {
            PeerRefusals::record($server, 'replayed', $path, 'credential home message');

            return [200, ['state' => 'already']];
        }

        return match ($type) {
            'store' => $this->held->receiveStore($server, $body),
            'remove' => $this->held->receiveRemove($server, $body),
            'ask' => $this->held->receiveAsk($server, $body),
            'pull' => $this->homes->receivePull($server, $body),
            'refreshed' => $this->homes->receiveRefreshed($server, $body),
            'use' => $this->homes->receiveUses($server, $body),
        };
    }
}
