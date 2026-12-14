<?php

namespace App\Services\Node;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0613 - the one answer to "at which address does this node say it is reached".
 *
 * The outside address saved on the reach page (node_public_access.public_host) comes first. A node
 * with no saved address states the address in its settings file (FEDERATION_SELF_URL). The reach
 * document, the handshake, the identity answer and the join messages all read this class, so the
 * address a peer is told is the same everywhere.
 *
 * This class also decides whether a peer may move its own address to a new one, after its signed
 * reach document named the new one.
 */
class SelfAddress
{
    /** The longest address the peer table holds. */
    public const MAX_URL = 255;

    /** The outside address saved on the reach page, as a web address, or null when none is saved. */
    public static function saved(): ?string
    {
        try {
            if (! Schema::hasTable('node_public_access')) {
                return null;
            }
            // The table holds one row. The newest row wins when an old box holds more.
            $host = DB::table('node_public_access')->orderByDesc('created_at')->value('public_host');
        } catch (\Throwable) {
            return null;
        }
        $host = PublicAccess::host((string) $host);

        return $host === null ? null : 'https://'.$host;
    }

    /** The address this node states to other nodes, or null when it has none. */
    public static function url(): ?string
    {
        $saved = self::saved();
        if ($saved !== null) {
            return $saved;
        }
        $file = trim((string) config('cga.federation_self_url'));

        return $file === '' ? null : $file;
    }

    /**
     * The address a peer is reached at, read from the addresses its signed document gave:
     * the first https address, else the first http address. Null when the list has neither.
     *
     * @param  list<array{transport: string, url: string}>  $addresses
     */
    public static function firstWebAddress(array $addresses): ?string
    {
        foreach (['#^https://#i', '#^http://#i'] as $pattern) {
            foreach ($addresses as $address) {
                $url = is_array($address) && is_string($address['url'] ?? null) ? rtrim(trim($address['url']), '/') : '';
                if ($url !== '' && preg_match($pattern, $url) === 1) {
                    return $url;
                }
            }
        }

        return null;
    }

    /**
     * May a peer stored at $current move to $next? The new address must be a web address that
     * fits the peer table. A peer stored at a public address may only move to another public
     * address, so a signed document cannot point this node at its own machine or its own network.
     * A peer that already sits on this network (a test mesh at home) may move inside it.
     * No peer moves to this machine itself or to this node's own stated address.
     */
    public static function mayMove(string $current, string $next): bool
    {
        if ($next === '' || strlen($next) > self::MAX_URL || preg_match('#^https?://[^/\s]+#i', $next) !== 1) {
            return false;
        }
        if (parse_url($next, PHP_URL_USER) !== null || parse_url($next, PHP_URL_PASS) !== null) {
            return false;
        }
        if (self::isPublic($current) && ! self::isPublic($next)) {
            return false;
        }
        // No peer is ever moved to this machine itself, or to the address this node states as its
        // own. A document that names such an address would point the link back at this node.
        if (self::isThisMachine($next)) {
            return false;
        }
        $own = self::url();
        if ($own !== null && strtolower(rtrim($own, '/')) === strtolower($next)) {
            return false;
        }

        return true;
    }

    /** Is this an address of the machine that asks: "localhost" or a loopback number? */
    public static function isThisMachine(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }
        // Lane sec-hostile-node (W-0658): a number written in another form ("2130706433", "0x7f.1",
        // "0177.0.0.1") is not a normal address. The web client reads such forms as this machine, so
        // each one counts as this machine. A loopback number inside an IPv6 address counts too.
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return preg_match('/^(0x[0-9a-f]*|[0-9]+)(\.(0x[0-9a-f]*|[0-9]+)){0,3}\.?$/', $host) === 1;
        }
        if (str_contains($host, ':') && preg_match('/^(::ffff:|::ffff:0:|::)(\d+\.\d+\.\d+\.\d+)$/', $host, $m) === 1) {
            $host = $m[2];
        }

        return str_starts_with($host, '127.') || str_starts_with($host, '0.') || in_array($host, ['0.0.0.0', '::1', '::'], true);
    }

    /**
     * Is this the address of a box on the public internet? The check reads the text of the
     * address. It does not look the name up.
     */
    public static function isPublic(string $url): bool
    {
        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        if ($host === '') {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        // A name with one label is a machine on this network, for example a container name.
        if (! str_contains($host, '.')) {
            return false;
        }
        foreach (['.localhost', '.local', '.internal', '.lan', '.home.arpa'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return true;
    }
}
