<?php

namespace App\Services\Mesh;

use App\Services\Federation\InstanceIdentityService;

/**
 * Lane linked-shares (W-0617): the signed and sealed answer one node gives another about what is
 * shared under a link.
 *
 * The answering node signs the payload with its node key. The data inside the payload is sealed
 * to the public key of the asking node, so only that node can open it, also when a relay carries
 * it. The asking node checks the signature with the key it pinned for the answering node, and
 * checks that the answer is for this exact question: the same link, the same kind of read, the
 * same item and the same one-time value. An answer that fails a check is never used.
 */
class LinkedShareWire
{
    public const PROTOCOL = 'cga-linked-shares';

    public const VERSION = 1;

    /** The path of the list of shared items, and of one shared file. */
    public const PATH = '/api/federation/linked-shares';

    public const FILE_PATH = '/api/federation/linked-shares/file';

    /** An answer dated this far from this node's clock, in seconds, is refused. */
    private const CLOCK_SLACK_SECONDS = 300;

    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    public function __construct(private readonly InstanceIdentityService $identity) {}

    /** A one-time value has 16 to 64 letters and digits. */
    public static function nonceOk(mixed $nonce): bool
    {
        return is_string($nonce) && preg_match('/^[A-Za-z0-9]{16,64}$/', $nonce) === 1;
    }

    /**
     * Seals one answer of this node for the node that asked.
     *
     * @param  array<string, mixed>  $data
     * @return array{protocol: string, version: int, server_id: string, payload: string, signature: string}
     */
    public function seal(string $toServerId, string $toPublicKey, string $link, string $what, ?string $id, string $nonce, array $data): array
    {
        $serverId = $this->identity->serverId();
        $payload = json_encode([
            'protocol' => self::PROTOCOL,
            'version' => self::VERSION,
            'server_id' => $serverId,
            'to' => $toServerId,
            'link' => $link,
            'what' => $what,
            'id' => $id,
            'nonce' => $nonce,
            'issued_at' => now()->timestamp,
            'sealed' => InstanceIdentityService::sealTo($toPublicKey, json_encode($data, self::JSON)),
        ], self::JSON);

        return [
            'protocol' => self::PROTOCOL,
            'version' => self::VERSION,
            'server_id' => $serverId,
            'payload' => $payload,
            'signature' => $this->identity->sign($payload),
        ];
    }

    /**
     * Opens an answer another node sent to this node. Returns the data, or the reason it was
     * refused: malformed, signature, wrong_box, mismatch, stale or sealed.
     *
     * @return array{data: array<string, mixed>|null, reason: string|null}
     */
    public function open(mixed $envelope, string $fromServerId, string $fromPublicKey, string $link, string $what, ?string $id, string $nonce): array
    {
        $no = fn (string $reason): array => ['data' => null, 'reason' => $reason];
        if (! is_array($envelope) || ($envelope['protocol'] ?? null) !== self::PROTOCOL
            || ! is_string($envelope['payload'] ?? null) || ! is_string($envelope['signature'] ?? null)) {
            return $no('malformed');
        }
        if ($fromPublicKey === '' || ! InstanceIdentityService::verify($fromPublicKey, $envelope['payload'], $envelope['signature'])) {
            return $no('signature');
        }
        $doc = json_decode($envelope['payload'], true);
        if (! is_array($doc) || ($doc['protocol'] ?? null) !== self::PROTOCOL || (int) ($doc['version'] ?? 0) !== self::VERSION || ! is_string($doc['sealed'] ?? null)) {
            return $no('malformed');
        }
        if (strtolower((string) ($doc['server_id'] ?? '')) !== strtolower($fromServerId)
            || strtolower((string) ($doc['to'] ?? '')) !== strtolower($this->identity->serverId())) {
            return $no('wrong_box');
        }
        if (($doc['link'] ?? null) !== $link || ($doc['what'] ?? null) !== $what || ($doc['id'] ?? null) !== $id
            || ! is_string($doc['nonce'] ?? null) || ! hash_equals($nonce, $doc['nonce'])) {
            return $no('mismatch');
        }
        if (abs(now()->timestamp - (int) ($doc['issued_at'] ?? 0)) > self::CLOCK_SLACK_SECONDS) {
            return $no('stale');
        }
        try {
            $data = json_decode($this->identity->openSealed($doc['sealed']), true);
        } catch (\Throwable) {
            return $no('sealed');
        }

        return is_array($data) ? ['data' => $data, 'reason' => null] : $no('malformed');
    }
}
