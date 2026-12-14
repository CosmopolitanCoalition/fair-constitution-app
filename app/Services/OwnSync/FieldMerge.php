<?php

namespace App\Services\OwnSync;

/**
 * Lane home-shares (W-0723): the merge rule for one field of one item, kept on two or more nodes
 * of the same person. Pure: no database, no clock of the machine.
 *
 * Each field carries a change clock. The clock is a small map: the server id of each node of the
 * person, and how many changes that node made to the field. A node that changes the field adds
 * one to its own count. Two clocks compare like this:
 *
 *   equal       the same history
 *   local       this node has seen everything the other node has, and more
 *   remote      the other node has seen everything this node has, and more
 *   concurrent  each node made a change the other has not seen
 *
 * The decision for one field:
 *
 *   agree     the values are the same. The clocks are joined.
 *   take      the other node's change is the later one. Its value is taken here.
 *   keep      this node's change is the later one, or the histories are equal. Nothing changes here.
 *   conflict  both nodes changed the field to different values during a gap. Both values are kept
 *             and the person chooses.
 */
final class FieldMerge
{
    public const AGREE = 'agree';

    public const TAKE = 'take';

    public const KEEP = 'keep';

    public const CONFLICT = 'conflict';

    /** The most nodes one clock names. A clock with more is not valid. */
    public const MAX_NODES = 32;

    /** The hash of a value, from its canonical JSON form. */
    public static function hash(mixed $value): string
    {
        return hash('sha256', (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * A clock read from stored or received text or data. Keys must be ids of the form of a server
     * id and counts positive whole numbers. Anything else gives null.
     *
     * @return array<string, int>|null
     */
    public static function clock(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }
        if (! is_array($raw) || count($raw) > self::MAX_NODES) {
            return null;
        }
        $out = [];
        foreach ($raw as $server => $count) {
            if (! is_string($server) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', strtolower($server)) !== 1) {
                return null;
            }
            if (! is_int($count) || $count < 1 || $count > PHP_INT_MAX - 1) {
                return null;
            }
            $out[strtolower($server)] = $count;
        }
        ksort($out);

        return $out;
    }

    /** One more change by this node. */
    public static function bump(array $clock, string $server): array
    {
        $server = strtolower($server);
        $clock[$server] = ($clock[$server] ?? 0) + 1;
        ksort($clock);

        return $clock;
    }

    /** The clock that has seen both histories: the larger count of each node. */
    public static function join(array $a, array $b): array
    {
        foreach ($b as $server => $count) {
            $a[$server] = max($a[$server] ?? 0, $count);
        }
        ksort($a);

        return $a;
    }

    /** equal, local, remote or concurrent. */
    public static function compare(array $local, array $remote): string
    {
        $localAhead = false;
        $remoteAhead = false;
        foreach (array_unique(array_merge(array_keys($local), array_keys($remote))) as $server) {
            $l = $local[$server] ?? 0;
            $r = $remote[$server] ?? 0;
            if ($l > $r) {
                $localAhead = true;
            } elseif ($r > $l) {
                $remoteAhead = true;
            }
        }

        return match (true) {
            $localAhead && $remoteAhead => 'concurrent',
            $localAhead => 'local',
            $remoteAhead => 'remote',
            default => 'equal',
        };
    }

    /**
     * The decision for one field. $local is null when this node has no such field yet.
     *
     * @param  array{hash: string, clock: array<string, int>}|null  $local
     * @param  array{hash: string, clock: array<string, int>}  $remote
     * @return array{action: string, clock: array<string, int>}  the clock this node keeps after the decision
     */
    public static function decide(?array $local, array $remote): array
    {
        if ($local === null) {
            return ['action' => self::TAKE, 'clock' => $remote['clock']];
        }
        if (hash_equals($local['hash'], $remote['hash'])) {
            return ['action' => self::AGREE, 'clock' => self::join($local['clock'], $remote['clock'])];
        }

        return match (self::compare($local['clock'], $remote['clock'])) {
            'remote' => ['action' => self::TAKE, 'clock' => self::join($local['clock'], $remote['clock'])],
            'local' => ['action' => self::KEEP, 'clock' => $local['clock']],
            // The same history with two values, or two changes neither node has seen: the person chooses.
            default => ['action' => self::CONFLICT, 'clock' => $local['clock']],
        };
    }
}
