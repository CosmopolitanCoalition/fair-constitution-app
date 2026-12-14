<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\DB;

/**
 * The touch settings of this node's displays (W-0740, lane display-box): how wide the edge band of a
 * swipe is, as a share of the shorter side of the screen, and how long a press must last to open the
 * menu of an open app. The operator sets them. With no stored value the default applies. The page
 * turns the share into pixels from the size of each screen (resources/js/lib/touchGestures.js).
 */
class TouchSettings
{
    public const DEFAULTS = ['edge_pct' => 4, 'long_press_ms' => 600];

    public const LIMITS = ['edge_pct' => [1, 15], 'long_press_ms' => [300, 2000]];

    /** @return array{edge_pct: int, long_press_ms: int} */
    public function get(): array
    {
        // The settings table is absent on a box that has not migrated yet. The defaults still apply.
        $stored = rescue(fn () => DB::table('display_settings')->whereIn('key', ['touch_edge_pct', 'touch_long_press_ms'])->pluck('value', 'key')->all(), [], false);
        $out = [];
        foreach (self::DEFAULTS as $name => $default) {
            $v = $stored['touch_'.$name] ?? null;
            [$lo, $hi] = self::LIMITS[$name];
            $out[$name] = is_numeric($v) ? max($lo, min($hi, (int) $v)) : $default;
        }

        return $out;
    }

    /** @param  array{edge_pct?: int, long_press_ms?: int}  $values */
    public function set(array $values, string $byUserId): array
    {
        foreach (self::DEFAULTS as $name => $default) {
            if (! array_key_exists($name, $values)) {
                continue;
            }
            [$lo, $hi] = self::LIMITS[$name];
            $key = 'touch_'.$name;
            $row = ['value' => (string) max($lo, min($hi, (int) $values[$name])), 'updated_by' => $byUserId, 'updated_at' => now()];
            DB::table('display_settings')->where('key', $key)->exists()
                ? DB::table('display_settings')->where('key', $key)->update($row)
                : DB::table('display_settings')->insert($row + ['key' => $key, 'created_at' => now()]);
        }

        return $this->get();
    }
}
