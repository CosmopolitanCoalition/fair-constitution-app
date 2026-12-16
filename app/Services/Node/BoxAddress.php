<?php

namespace App\Services\Node;

use Illuminate\Http\Request;

/**
 * W-0777 (lane address). The one answer to "at which address does a link this box hands out start".
 *
 * An invite link, a household link, a pairing address and a QR code must open on another device.
 * A page opened at localhost must not hand out a localhost link when the box knows a better address.
 * The order is:
 *
 *   1. reach    the outside address saved on the reach page (SelfAddress::saved()).
 *   2. lan      the home-network address the installer wrote (config cga.lan_url, CGA_LAN_URL),
 *               when it is a web address of another machine.
 *   3. request  the root of the page request, when its host is not this machine.
 *   4. localhost the root of the page request. This link works on this computer only.
 *
 * A saved address always wins, so no link is built from a Host header while one exists.
 * The base never ends with a slash.
 */
final class BoxAddress
{
    public const SOURCES = ['reach', 'lan', 'request', 'localhost'];

    public const NOTE_LAN = 'lan';

    public const NOTE_LOCALHOST_ONLY = 'localhost_only';

    /** The address every handed-out link starts with. No trailing slash. */
    public static function base(?Request $request = null): string
    {
        return self::pick($request)[0];
    }

    /** A handed-out link: the base address and the path. */
    public static function link(string $path, ?Request $request = null): string
    {
        return self::base($request).'/'.ltrim($path, '/');
    }

    /** Where the base came from: reach, lan, request or localhost. */
    public static function source(?Request $request = null): string
    {
        return self::pick($request)[1];
    }

    /**
     * The note shown beside a link. 'lan' when the page is open at this machine and the link uses the
     * home-network address. 'localhost_only' when the page is open at this machine and no other address
     * is known. Null otherwise.
     */
    public static function note(?Request $request = null): ?string
    {
        [, $source, $root] = self::pick($request);
        if (! SelfAddress::isThisMachine($root)) {
            return null;
        }

        return match ($source) {
            'lan' => self::NOTE_LAN,
            'localhost' => self::NOTE_LOCALHOST_ONLY,
            default => null,
        };
    }

    /**
     * The home-network address from the installer, as scheme://host[:port], or null when it is empty,
     * not a web address, or an address of this machine itself.
     */
    public static function lan(): ?string
    {
        $value = config('cga.lan_url');
        if (! is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > SelfAddress::MAX_URL || preg_match('#^https?://[^/\s?\#]+(/[^\s]*)?$#i', $value) !== 1) {
            return null;
        }
        $parts = parse_url($value);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $host = (string) $parts['host'];
        $hostOnly = trim($host, '[]');
        if (filter_var($hostOnly, FILTER_VALIDATE_IP) === false && PublicAccess::host($hostOnly) === null && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/i', $hostOnly) !== 1) {
            return null;
        }
        $base = strtolower((string) $parts['scheme']).'://'.strtolower($host).(isset($parts['port']) ? ':'.(int) $parts['port'] : '');
        if (SelfAddress::isThisMachine($base)) {
            return null;
        }

        return $base;
    }

    /** @return array{0: string, 1: string, 2: string} the base, its source, and the request root */
    private static function pick(?Request $request): array
    {
        $root = self::root($request);
        $saved = SelfAddress::saved();
        if ($saved !== null) {
            return [rtrim($saved, '/'), 'reach', $root];
        }
        $lan = self::lan();
        if ($lan !== null) {
            return [$lan, 'lan', $root];
        }

        return [$root, SelfAddress::isThisMachine($root) ? 'localhost' : 'request', $root];
    }

    /** The root of the request, or of the application address when no request is given. */
    private static function root(?Request $request): string
    {
        $root = $request !== null ? $request->root() : url('/');

        return rtrim((string) $root, '/');
    }
}
