<?php

namespace App\Services\PrivateNetwork;

/**
 * W-1112 - the access rules of the private network, made from the links between the boxes.
 *
 * Every box has one tag. A box reaches another box only when BOTH boxes say that they are linked, and only
 * on the mesh port. A box that comes in through a linked box is also reached by that box on the entry port,
 * where its own TLS service answers. A personal device reaches only the web pages of its own box and of the boxes
 * whose owners let the devices of that box in. It reaches the internet through a box only when the owner of that
 * box switched that on. No box reaches a device. Everything that is not named here is refused: with no grant at
 * all, nothing passes.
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

    /** The tag of one phone or computer of a household. */
    public static function deviceTag(string $deviceId): string
    {
        return 'tag:h-'.strtolower($deviceId);
    }

    /** The server id in a tag of a box, or null. */
    public static function serverOf(string $tag): ?string
    {
        return preg_match('/^tag:n-([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/', $tag, $m) === 1 ? $m[1] : null;
    }

    /** The device id in a tag of a phone or computer, or null. */
    public static function deviceOf(string $tag): ?string
    {
        return preg_match('/^tag:h-([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/', $tag, $m) === 1 ? $m[1] : null;
    }

    /**
     * @param  array<string, list<string>>  $links  box => the boxes it says it is linked with
     * @param  array<string, list<string>>  $devices  device => the boxes it may open
     * @param  array<string, string>  $ways  box => the box it comes in through, as it says itself
     * @param  list<string>  $exits  the boxes that carry the internet traffic of the devices that may open them
     * @return array{tagOwners: object, autoApprovers?: array{exitNode: list<string>}, grants: list<array{src: list<string>, dst: list<string>, ip: list<string>, via?: list<string>}>}
     */
    public static function build(array $links, array $devices = [], array $ways = [], array $exits = []): array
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
        $out = [];
        foreach ($devices as $device => $boxes) {
            $own = array_values(array_filter(array_unique(array_map(fn ($b) => strtolower((string) $b), $boxes)), fn ($b) => isset($known[$b])));
            sort($own);
            $tag = self::deviceTag((string) $device);
            $owners[$tag] = [];
            if ($own !== []) {
                $grants[] = ['src' => [$tag], 'dst' => array_map(self::tag(...), $own), 'ip' => array_map(fn ($p) => 'tcp:'.(int) $p, (array) config('private_network.device_ports'))];
            }
            foreach ($own as $box) {
                $out[$box][] = $tag;
            }
        }
        $through = [];
        foreach (array_unique(array_map(fn ($b) => strtolower((string) $b), $exits)) as $box) {
            if (isset($known[$box])) {
                $through[] = self::tag($box);
                if (isset($out[$box])) {
                    // The internet, not the home network behind the box: Headscale leaves out every private range.
                    $grants[] = ['src' => $out[$box], 'dst' => ['autogroup:internet'], 'ip' => ['*'], 'via' => [self::tag($box)]];
                }
            }
        }
        sort($through);

        return ['tagOwners' => (object) $owners] + ($through === [] ? [] : ['autoApprovers' => ['exitNode' => $through]]) + ['grants' => $grants];
    }

    /** The same rules give the same text, so an unchanged policy is not sent again. */
    public static function text(array $policy): string
    {
        return (string) json_encode($policy, JSON_UNESCAPED_SLASHES);
    }
}
