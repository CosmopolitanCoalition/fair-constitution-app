<?php

namespace App\Services\NodeMail\Hosted;

use App\Support\AddressText;

/**
 * W-0508: the text of a hosted address.
 *
 * A person holds a name in a place, for example "alex" in "arivers.mecklenburg.nc.usa.earth".
 * Each place above can host an inbox for that person. The places between the host and the person
 * are written behind the name, lowest first:
 *
 *   alex+arivers@mecklenburg.nc.usa.earth
 *   alex+arivers+mecklenburg@nc.usa.earth
 *   alex+arivers+mecklenburg+nc+usa+earth@the-mesh-root
 */
class HostedAddress
{
    /** The longest name part of a mail address. */
    private const MAX_NAME = 64;

    /**
     * The places between a host place and the home place of a person, with dots, lowest first.
     * Null when the home place is not below the host place. A mesh root is above every place.
     *
     * @param  list<string>  $roots
     */
    public static function between(string $home, string $place, array $roots = []): ?string
    {
        if ($home === '' || $place === '' || $home === $place) {
            return null;
        }
        if (str_ends_with($home, '.'.$place)) {
            return substr($home, 0, -strlen('.'.$place));
        }

        return in_array($place, $roots, true) ? $home : null;
    }

    /** The hosted address of a name, or null when it cannot be written as an address. */
    public static function text(string $local, string $chain, string $place): ?string
    {
        $name = $local.'+'.str_replace('.', '+', $chain);
        if (strlen($name) > self::MAX_NAME) {
            return null;
        }
        $parts = AddressText::parse($name.'@'.$place, []);

        // A place whose name looks like a generated id would be read as another kind of address.
        return $parts !== null && $parts['form'] === 'mailbox' && $parts['local'] === $local && implode('.', $parts['subs']) === $chain ? $name.'@'.$place : null;
    }
}
