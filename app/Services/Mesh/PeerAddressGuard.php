<?php

namespace App\Services\Mesh;

use App\Services\Node\SelfAddress;

/**
 * W-0658 (lane sec-hostile-node) - the addresses another node gives for itself in a handshake.
 *
 * This node later sends messages to those addresses. A linked node that gives the address of this
 * machine, or of a box on this network while it sat on the public internet before, would make this
 * node send its messages there. The same rule as the signed reach document applies here:
 * SelfAddress::mayMove. An address that fails it is not kept; the address kept before stays.
 * A node this node already reaches on this machine (two test nodes on one computer) is not
 * limited: there is no network behind it to protect.
 */
class PeerAddressGuard
{
    /** The address to keep for a node: the new one when mayMove allows it, else the current one. */
    public static function url(?string $current, mixed $next): ?string
    {
        $current = $current !== null ? rtrim(trim($current), '/') : null;
        $next = is_string($next) ? rtrim(trim($next), '/') : '';
        if ($next === '' || $next === $current) {
            return $current !== '' ? $current : null;
        }
        if (self::onThisMachine($current) || SelfAddress::mayMove((string) $current, $next)) {
            return $next;
        }

        return $current !== '' ? $current : null;
    }

    /**
     * The transports to keep from a handshake. A transport that is dialled (every one but the
     * offline bundle) keeps only an address that mayMove allows from the current address.
     *
     * @return list<array<string, mixed>>
     */
    public static function transports(?string $current, mixed $endpoints): array
    {
        $current = $current !== null ? rtrim(trim($current), '/') : '';
        $free = self::onThisMachine($current);
        $out = [];
        foreach (is_array($endpoints) ? array_values($endpoints) : [] as $ep) {
            if (! is_array($ep) || ! is_string($ep['url'] ?? null) || ! is_string($ep['transport'] ?? null)) {
                continue;
            }
            $url = rtrim(trim($ep['url']), '/');
            if (! $free && $ep['transport'] !== 'sneakernet' && $url !== $current && ! SelfAddress::mayMove($current, $url)) {
                continue;
            }
            $out[] = $ep;
        }

        return $out;
    }

    private static function onThisMachine(?string $current): bool
    {
        return $current !== null && $current !== '' && SelfAddress::isThisMachine($current);
    }
}
