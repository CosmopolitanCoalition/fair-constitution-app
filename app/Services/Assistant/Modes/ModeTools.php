<?php

namespace App\Services\Assistant\Modes;

use Illuminate\Support\Facades\Cache;

/**
 * W-0733 - the toolkits of a person's current mode come first in the tool list of a turn.
 *
 * The mode of the display a person last used names its toolkits. Those tools are put at the front
 * of the list the assistant reads, in their own order. The rest keep their order. Nothing is
 * switched on or off here: the tool catalog and the permission check decide that, as before.
 */
class ModeTools
{
    /** Keeps the toolkits of the mode a person just entered, for as long as the mode can last. */
    public static function remember(string $userId, array $toolkits, int $idleMinutes): void
    {
        $seconds = $idleMinutes > 0 ? $idleMinutes * 60 : 86400;
        Cache::put(self::key($userId), array_values(array_filter($toolkits, 'is_string')), $seconds);
    }

    /** @return list<string> the toolkits tried first for this person now */
    public static function preferred(?string $userId): array
    {
        if ($userId === null || $userId === '') {
            return [];
        }
        $list = Cache::get(self::key($userId), []);

        return is_array($list) ? array_values($list) : [];
    }

    /**
     * The same tools with the mode's toolkits first. A stable order: tools of one rank keep theirs.
     *
     * @param  list<array<string, mixed>>  $tools
     * @return list<array<string, mixed>>
     */
    public static function first(?string $userId, array $tools): array
    {
        $first = self::preferred($userId);
        if ($first === [] || $tools === []) {
            return $tools;
        }
        $rank = array_flip($first);
        $front = [];
        $rest = [];
        foreach ($tools as $t) {
            if (isset($rank[(string) ($t['toolkit'] ?? '')])) {
                $front[$rank[(string) $t['toolkit']]][] = $t;
            } else {
                $rest[] = $t;
            }
        }
        ksort($front);
        $out = [];
        foreach ($front as $group) {
            foreach ($group as $t) {
                $out[] = $t;
            }
        }

        return array_merge($out, $rest);
    }

    private static function key(string $userId): string
    {
        return 'amd:first:'.$userId;
    }
}
