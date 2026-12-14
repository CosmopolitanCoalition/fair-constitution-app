<?php

namespace App\Services\Sites;

/**
 * Lane sites (W-0748): the one check for a link on a site.
 *
 * A link is a web address (http or https, with a host name) or an email address (mailto). A link
 * to another page of the same site is written page:<page name>. Every other form is refused,
 * so a javascript, data or file address never reaches a page.
 */
final class SafeLink
{
    public const MAX = 500;

    /** The cleaned link, or null when the link is refused. */
    public static function clean(?string $text): ?string
    {
        $t = trim((string) $text);
        // Spaces, control characters, quotes, angle brackets and backslashes are never part of a link here.
        if ($t === '' || strlen($t) > self::MAX || preg_match('/[\x00-\x20\x7F<>"\'`\\\\]/', $t) === 1) {
            return null;
        }
        if (preg_match('/^page:([a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?)$/', $t, $m) === 1) {
            return 'page:'.$m[1];
        }
        if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $t, $m) !== 1) {
            return null;
        }
        $scheme = strtolower($m[1]);
        $rest = substr($t, strlen($m[1]) + 1);
        if ($scheme === 'mailto') {
            return filter_var($rest, FILTER_VALIDATE_EMAIL) !== false ? 'mailto:'.$rest : null;
        }
        if (! in_array($scheme, ['http', 'https'], true) || ! str_starts_with($rest, '//')) {
            return null;
        }
        $parts = parse_url($scheme.':'.$rest);
        if (! is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $scheme.':'.$rest;
    }

    /** Does the link leave the site? */
    public static function external(string $href): bool
    {
        return str_starts_with($href, 'http://') || str_starts_with($href, 'https://');
    }
}
