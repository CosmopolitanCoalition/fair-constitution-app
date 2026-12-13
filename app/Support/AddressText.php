<?php

namespace App\Support;

/**
 * W-0495 - reads and writes the text of a mesh address. This class reads no table and no setting.
 * resources/js/lib/addressText.js holds the same rules for the browser.
 *
 * The left part of an address is a person or a group. The right part is a chain of places, read
 * from the right. The forms:
 *
 *   mailbox  Alex@rivers.meck.nc.usa.earth       a person or a group at a place, or at an own domain
 *            Alex+work@rivers.meck.nc.usa.earth  the same with a sub-profile
 *   web      Alex.rivers.meck.nc.usa.earth       the web profile: a dot in place of the @
 *   unique   Alex+7k3q-9f2m-x1b8+home@earth      a generated id, then an alias the holder chose
 *   place    @rivers.meck.nc.usa.earth           a place alone. One label with no @ is also a place
 *
 * A full address ends with the mesh root (for example worldofstatecraft.org). A short address
 * leaves the root out. A name, a sub-profile, an alias and a place are each one label: letters,
 * numbers and hyphens, at most 63 characters. The web form has no sub-profile, because a host
 * name cannot hold a plus sign.
 */
final class AddressText
{
    public const FORMS = ['mailbox', 'web', 'unique', 'place'];

    /** One label of a name or a place, in lower case. */
    public const LABEL = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    /** A generated id: three groups of four characters. The letters i, l, o and u are not used. */
    public const UNIQUE = '/^[0-9a-hjkmnp-tv-z]{4}-[0-9a-hjkmnp-tv-z]{4}-[0-9a-hjkmnp-tv-z]{4}$/';

    /** The characters of a generated id. */
    public const UNIQUE_ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

    /** The most places one chain can hold. The signed reach document uses the same limit. */
    public const MAX_LABELS = 12;

    /** The longest address text this class reads. */
    public const MAX_LENGTH = 320;

    /** One label in lower case, or null when the text is not a label. */
    public static function label(?string $text): ?string
    {
        $text = strtolower(trim((string) $text));

        return preg_match(self::LABEL, $text) === 1 ? $text : null;
    }

    /** A chain of places in its stored form: lower case, labels joined by dots. Null when it is not one. */
    public static function chain(?string $text): ?string
    {
        $text = strtolower(trim((string) $text, " \t\n\r\0\x0B."));
        if ($text === '' || strlen($text) > 255) {
            return null;
        }
        $labels = explode('.', $text);
        if (count($labels) > self::MAX_LABELS) {
            return null;
        }
        foreach ($labels as $label) {
            if (preg_match(self::LABEL, $label) !== 1) {
                return null;
            }
        }

        return $text;
    }

    /** Is this text a generated id? */
    public static function isUnique(?string $text): bool
    {
        return preg_match(self::UNIQUE, strtolower(trim((string) $text))) === 1;
    }

    /**
     * Takes the mesh root off the right end of a chain.
     *
     * @param  list<string>  $roots
     * @return array{0: string, 1: string|null} the chain without the root, and the root that was found
     */
    public static function stripRoot(string $chain, array $roots): array
    {
        foreach ($roots as $root) {
            $root = strtolower(trim((string) $root, " \t\n\r\0\x0B."));
            if ($root !== '' && str_ends_with($chain, '.'.$root)) {
                return [substr($chain, 0, -strlen('.'.$root)), $root];
            }
        }

        return [$chain, null];
    }

    /**
     * Reads an address text. Returns null when the text is not an address.
     *
     * `name` keeps the letter case the person typed. `local` is the same name in lower case.
     * `root` is the mesh root the text ended with, or null for a short address.
     *
     * @param  list<string>  $roots  the mesh roots a full address may end with
     * @return array{form: string, name: string|null, local: string|null, subs: list<string>, unique: string|null, alias: string|null, chain: string, labels: list<string>, root: string|null}|null
     */
    public static function parse(?string $text, array $roots = []): ?array
    {
        $text = trim((string) $text);
        if ($text === '' || strlen($text) > self::MAX_LENGTH) {
            return null;
        }

        $at = strrpos($text, '@');
        if ($at === false) {
            return self::parseDotted($text, $roots);
        }

        $left = substr($text, 0, $at);
        [$right, $root] = self::stripRoot(strtolower(trim(substr($text, $at + 1), " \t\n\r\0\x0B.")), $roots);
        $chain = self::chain($right);
        if ($chain === null || str_contains($left, '@')) {
            return null;
        }
        if (trim($left) === '') {
            return self::parts('place', null, [], null, null, $chain, $root);
        }

        $pieces = array_map('trim', explode('+', $left));
        foreach ($pieces as $piece) {
            if (self::label($piece) === null) {
                return null;
            }
        }
        $name = $pieces[0];
        $rest = array_map('strtolower', array_slice($pieces, 1));

        if ($rest !== [] && self::isUnique($rest[0])) {
            if (count($rest) > 2) {
                return null;
            }

            return self::parts('unique', $name, [], $rest[0], $rest[1] ?? null, $chain, $root);
        }

        return self::parts('mailbox', $name, $rest, null, null, $chain, $root);
    }

    /**
     * Writes an address text from its parts. Returns null when a part the form needs is missing.
     * With a root the full address is written. With no root the short address is written.
     *
     * @param  array<string, mixed>  $parts  as parse() returns them
     */
    public static function print(array $parts, ?string $form = null, ?string $root = null): ?string
    {
        $form ??= (string) ($parts['form'] ?? 'mailbox');
        $chain = self::chain(is_string($parts['chain'] ?? null) ? $parts['chain'] : null);
        if ($chain === null || ! in_array($form, self::FORMS, true)) {
            return null;
        }
        $root = $root === null ? '' : strtolower(trim($root, " \t\n\r\0\x0B."));
        $right = $root === '' ? $chain : $chain.'.'.$root;
        if ($form === 'place') {
            // A place is written with a leading @, so it does not read back as a web profile.
            return '@'.$right;
        }

        $name = is_string($parts['name'] ?? null) ? trim($parts['name']) : '';
        if (self::label($name) === null) {
            return null;
        }
        if ($form === 'web') {
            return $name.'.'.$right;
        }
        if ($form === 'unique') {
            $unique = strtolower((string) ($parts['unique'] ?? ''));
            if (! self::isUnique($unique)) {
                return null;
            }
            $alias = self::label(is_string($parts['alias'] ?? null) ? $parts['alias'] : null);

            return $name.'+'.$unique.($alias === null ? '' : '+'.$alias).'@'.$right;
        }

        $left = $name;
        foreach ((array) ($parts['subs'] ?? []) as $sub) {
            $sub = self::label(is_string($sub) ? $sub : null);
            if ($sub === null) {
                return null;
            }
            $left .= '+'.$sub;
        }

        return $left.'@'.$right;
    }

    /** A text with no @: one label is a place. More labels are the web profile of the first label. */
    private static function parseDotted(string $text, array $roots): ?array
    {
        $typed = trim($text, " \t\n\r\0\x0B.");
        [$whole, $root] = self::stripRoot(strtolower($typed), $roots);
        $whole = self::chain($whole);
        if ($whole === null) {
            return null;
        }
        $labels = explode('.', $whole);
        if (count($labels) === 1) {
            return self::parts('place', null, [], null, null, $whole, $root);
        }

        // The name keeps the letter case that was typed. The rest is stored in lower case.
        $name = substr($typed, 0, strlen($labels[0]));

        return self::parts('web', $name, [], null, null, implode('.', array_slice($labels, 1)), $root);
    }

    /** @param list<string> $subs */
    private static function parts(string $form, ?string $name, array $subs, ?string $unique, ?string $alias, string $chain, ?string $root): array
    {
        return [
            'form' => $form,
            'name' => $name,
            'local' => $name === null ? null : strtolower($name),
            'subs' => array_values($subs),
            'unique' => $unique,
            'alias' => $alias,
            'chain' => $chain,
            'labels' => explode('.', $chain),
            'root' => $root,
        ];
    }
}
