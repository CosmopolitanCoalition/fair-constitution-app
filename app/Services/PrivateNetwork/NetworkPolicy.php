<?php

namespace App\Services\PrivateNetwork;

/**
 * W-1112 - the access rules of the private network, made from the links between the boxes.
 *
 * Every box has one tag. A box reaches another box only when BOTH boxes say that they are linked, and only
 * on the mesh port. A box that comes in through a linked box is also reached by that box on the entry port,
 * where its own TLS service answers. A personal device reaches only the boxes of its own household. Everything that is not
 * named here is refused: with no grant at all, nothing passes.
 *
 * The text is the policy of Headscale. This class reads nothing and changes nothing.
 */
class NetworkPolicy
{
    /** The tag of a box. The first character after "tag:" must be a letter. */
    public static function tag(string $serverId): string
    {
        return 'tag:n-'.strtolower($serverId);
    }

    /** The tag of the devices of one household. */
    public static function deviceTag(string $householdId): string
    {
        return 'tag:h-'.strtolower($householdId);
    }

    /** The server id in a tag of a box, or null. */
    public static function serverOf(string $tag): ?string
    {
        return preg_match('/^tag:n-([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/', $tag, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param  array<string, list<string>>  $links  box => the boxes it says it is linked with
     * @param  array<string, list<string>>  $devices  household => its own boxes
     * @param  array<string, string>  $ways  box => the box it comes in through, as it says itself
     * @return array{tagOwners: object, grants: list<array{src: list<string>, dst: list<string>, ip: list<string>}>}
     */
    public static function build(array $links, array $devices = [], array $ways = []): array
    {
        $known = [];
        foreach ($links as $id => $others) {
            $known[strtolower((string) $id)] = array_fill_keys(array_map(fn ($o) => strtolower((string) $o), $others), true);
        }
        ksort($known);
        $owners = $grants = [];
        $mesh = ['tcp:'.(int) config('private_network.mesh_port')];
        foreach (array_keys($known) as $to) {
            $to = (string) $to;
            $owners[self::tag($to)] = [];
            $from = [];
            foreach ($known as $other => $theirs) {
                // Both sides must say it. One box alone cannot open a way to another box.
                if ((string) $other !== $to && isset($theirs[$to], $known[$to][$other])) {
                    $from[] = self::tag((string) $other);
                }
            }
            if ($from !== []) {
                $grants[] = ['src' => $from, 'dst' => [self::tag($to)], 'ip' => $mesh];
            }
        }
        ksort($ways);
        foreach ($ways as $to => $through) {
            [$to, $through] = [strtolower((string) $to), strtolower($through)];
            if ($to !== $through && isset($known[$to][$through], $known[$through][$to])) {
                $grants[] = ['src' => [self::tag($through)], 'dst' => [self::tag($to)], 'ip' => ['tcp:'.(int) config('private_network.entry_port')]];
            }
        }
        ksort($devices);
        foreach ($devices as $household => $boxes) {
            $own = array_values(array_filter(array_unique(array_map(fn ($b) => strtolower((string) $b), $boxes)), fn ($b) => isset($known[$b])));
            sort($own);
            $tag = self::deviceTag((string) $household);
            $owners[$tag] = [];
            if ($own !== []) {
                $grants[] = ['src' => [$tag], 'dst' => array_map(self::tag(...), $own), 'ip' => array_map(fn ($p) => 'tcp:'.(int) $p, (array) config('private_network.device_ports'))];
            }
        }

        return ['tagOwners' => (object) $owners, 'grants' => $grants];
    }

    /** The same rules give the same text, so an unchanged policy is not sent again. */
    public static function text(array $policy): string
    {
        return (string) json_encode($policy, JSON_UNESCAPED_SLASHES);
    }
}
