<?php

namespace App\Services\FirstStart;

use App\Services\Node\FirstRun;
use Illuminate\Http\Request;

/**
 * Lane start-point (S3): who may use the start-point addresses of the first start.
 *
 *   first  the box has no account yet (FirstRun::firstVisitor) and the request comes from the home
 *          network. The first visitor of a fresh box holds the owner's rights, as on every other
 *          first-run page.
 *   owner  a signed-in node owner (is_operator). A restore over a box that has an owner also needs
 *          an explicit confirmation (StartPointController::restore).
 *
 * Anyone else gets nothing but the public identity of the box.
 *
 * "From the home network" is strict. The socket address, every address in X-Forwarded-For and
 * X-Real-IP must be private (RFC1918, loopback, IPv6 unique-local or link-local), and a request that
 * carries a Cloudflare header came through a tunnel from outside. The app trusts every proxy
 * (bootstrap/app.php), so Request::ip() alone could be set by the caller; this check reads them all.
 */
class StartPointAccess
{
    public const FIRST = 'first';

    public const OWNER = 'owner';

    /** Headers a tunnel or an outside proxy adds. A request with one of them is not from the home network. */
    private const OUTSIDE_HEADERS = ['CF-Connecting-IP', 'CF-Ray', 'True-Client-IP', 'CF-IPCountry'];

    /** first, owner, or null. */
    public static function actor(Request $request): ?string
    {
        if ((bool) $request->user()?->is_operator) {
            return self::OWNER;
        }
        // Lane GF7: while one device runs the box's first start, only that device is the first visitor.
        if ($request->user() === null && FirstRun::firstVisitor() && self::local($request) && FirstStart::deviceFree($request)) {
            return self::FIRST;
        }

        return null;
    }

    /** True when the request comes from the home network. */
    public static function local(Request $request): bool
    {
        foreach (self::OUTSIDE_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }
        $addresses = [(string) $request->server('REMOTE_ADDR', '')];
        foreach (explode(',', (string) $request->headers->get('X-Forwarded-For', '')) as $hop) {
            if (trim($hop) !== '') {
                $addresses[] = trim($hop);
            }
        }
        if (($real = trim((string) $request->headers->get('X-Real-IP', ''))) !== '') {
            $addresses[] = $real;
        }
        foreach ($addresses as $address) {
            if (! self::privateAddress($address)) {
                return false;
            }
        }

        return true;
    }

    /** RFC1918, loopback, IPv6 loopback, unique-local (fc00::/7) or link-local (fe80::/10). */
    public static function privateAddress(string $ip): bool
    {
        $ip = trim($ip, " []");
        if (str_starts_with(strtolower($ip), '::ffff:') && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ip = substr($ip, 7);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (str_starts_with($ip, '127.')) {
                return true;
            }

            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE) === false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = inet_pton($ip);
            if ($bin === false) {
                return false;
            }
            if ($bin === inet_pton('::1')) {
                return true;
            }
            $first = ord($bin[0]);
            $second = ord($bin[1]);

            return ($first & 0xFE) === 0xFC || ($first === 0xFE && ($second & 0xC0) === 0x80);
        }

        return false;
    }

    /** The private IPv4 address of the caller, for the subnet search, or null. */
    public static function callerIpv4(Request $request): ?string
    {
        $ip = trim((string) $request->server('REMOTE_ADDR', ''));
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $ip = substr($ip, 7);
        }
        $forwarded = array_values(array_filter(array_map('trim', explode(',', (string) $request->headers->get('X-Forwarded-For', '')))));
        if ($forwarded !== []) {
            $ip = $forwarded[0]; // the device itself; local() has checked that every hop is private
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && ! str_starts_with($ip, '127.') && self::privateAddress($ip) ? $ip : null;
    }
}
