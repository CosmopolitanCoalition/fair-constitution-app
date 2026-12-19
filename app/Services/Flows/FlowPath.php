<?php

namespace App\Services\Flows;

/**
 * Lane GF1: the path of a flow on the server, the twin of resources/js/flows/engine.js. Which steps
 * show, Next, Back, resume and the progress. The server keeps the position, so it decides with the
 * same rules the page uses.
 */
final class FlowPath
{
    /** True when the step shows in this run. */
    public static function isShown(array $step, array $answers, array $facts): bool
    {
        if (! empty($step['overlay']) || ! empty($step['planned'])) {
            return false;
        }
        $variants = $step['variants'] ?? null;
        if (is_array($variants) && ! in_array($facts['variant'] ?? null, $variants, true)) {
            return false;
        }

        return Condition::evaluate($step['when'] ?? null, ['answers' => $answers, 'facts' => $facts]);
    }

    /** @return list<string> */
    public static function path(array $def, array $answers, array $facts): array
    {
        $out = [];
        foreach ($def['steps'] as $s) {
            if (self::isShown($s, $answers, $facts)) {
                $out[] = $s['id'];
            }
        }

        return $out;
    }

    public static function first(array $def, array $answers, array $facts): ?string
    {
        return self::path($def, $answers, $facts)[0] ?? null;
    }

    public static function next(array $def, ?string $id, array $answers, array $facts): ?string
    {
        $steps = $def['steps'];
        $at = self::index($def, $id);
        for ($i = $at + 1; $i < count($steps); $i++) {
            if (self::isShown($steps[$i], $answers, $facts)) {
                return $steps[$i]['id'];
            }
        }

        return null;
    }

    public static function prev(array $def, ?string $id, array $answers, array $facts): ?string
    {
        $steps = $def['steps'];
        for ($i = self::index($def, $id) - 1; $i >= 0; $i--) {
            if (self::isShown($steps[$i], $answers, $facts)) {
                return $steps[$i]['id'];
            }
        }

        return null;
    }

    /** The kept position when it still shows; else the next shown step after it; else the first. */
    public static function resumeAt(array $def, ?string $at, array $answers, array $facts): ?string
    {
        $step = self::step($def, $at);
        if ($step !== null && self::isShown($step, $answers, $facts)) {
            return $at;
        }
        if ($step !== null && ($next = self::next($def, $at, $answers, $facts)) !== null) {
            return $next;
        }

        return self::first($def, $answers, $facts);
    }

    public static function canGoOn(array $def, string $id, array $answers, array $facts): bool
    {
        $step = self::step($def, $id);

        return $step === null || Condition::evaluate($step['valid'] ?? null, ['answers' => $answers, 'facts' => $facts]);
    }

    public static function step(array $def, ?string $id): ?array
    {
        if ($id === null) {
            return null;
        }
        foreach ($def['steps'] as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }

        return null;
    }

    private static function index(array $def, ?string $id): int
    {
        foreach ($def['steps'] as $i => $s) {
            if ($s['id'] === $id) {
                return $i;
            }
        }

        return -1;
    }
}
