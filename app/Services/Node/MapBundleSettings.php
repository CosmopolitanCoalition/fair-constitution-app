<?php

namespace App\Services\Node;

use App\Services\Federation\BaselineFiles;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0779 - the one owner of what this box does with the map data and communities files: one row of
 * map_bundle_settings. A value nobody chose on the page is null here, and the settings file or the
 * choice of the installer answers (config/cga/baseline.php).
 */
final class MapBundleSettings
{
    public const TABLE = 'map_bundle_settings';

    /** The two answers of the installer: the box holds the files, or they were left out. */
    public const HOLD = 'hold';

    public const LEFT_OUT = 'leave_out';

    public static function available(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    public static function row(): ?object
    {
        if (! self::available()) {
            return null;
        }

        return DB::table(self::TABLE)->orderBy('created_at')->first();
    }

    /** @param  array<string, mixed>  $values */
    public static function save(array $values): void
    {
        $row = self::row();
        if ($row === null) {
            DB::table(self::TABLE)->insert($values + ['id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        DB::table(self::TABLE)->where('id', $row->id)->update($values + ['updated_at' => now()]);
    }

    /** The address chosen on the page, or null when none was chosen there. */
    public static function savedUrl(): ?string
    {
        $url = trim((string) (self::row()->bundle_url ?? ''));

        return $url === '' ? null : $url;
    }

    /** What the installer was told: hold, leave_out, or null when it said nothing. */
    public static function installed(): ?string
    {
        $value = strtolower(trim((string) config('cga.baseline.map_data', '')));

        return in_array($value, [self::HOLD, self::LEFT_OUT], true) ? $value : null;
    }

    /** Does this box get missing files by itself? The page wins, then the installer's answer. */
    public static function auto(): bool
    {
        $chosen = self::row()->auto_fetch ?? null;

        return $chosen === null ? self::installed() === self::HOLD : (bool) $chosen;
    }

    /** Does a box whose map came another way also keep the files? */
    public static function keepsFiles(): bool
    {
        return (bool) (self::row()->keep_files ?? false);
    }

    public static function shares(): bool
    {
        return (bool) (self::row()->share_public ?? false);
    }

    /** The file the last check found damaged, while the box still holds the same files. */
    public static function damaged(): ?string
    {
        $row = self::row();
        if ($row === null || $row->publish_state !== 'failed' || ! in_array($row->publish_error, ['checksum', 'size'], true)) {
            return null;
        }
        $path = BaselineFiles::outDir().'/'.$row->publish_file;
        // A file that was written after the check is another file. Only a new check can judge it.
        clearstatcache(true, $path);
        if (is_file($path) && $row->publish_at !== null && filemtime($path) > strtotime((string) $row->publish_at)) {
            return null;
        }

        return (string) $row->publish_file;
    }

    /**
     * The sources that failed: key => {fails, until, run}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function failures(): array
    {
        $all = json_decode((string) (self::row()->sources ?? '[]'), true);

        return is_array($all) ? $all : [];
    }

    /** Writes one failure of a source. The wait doubles from ten minutes up to one day. */
    public static function failed(string $key, ?string $run = null): void
    {
        $all = self::failures();
        if ($run !== null && ($all[$key]['run'] ?? null) === $run) {
            return;
        }
        $fails = min(8, (int) ($all[$key]['fails'] ?? 0) + 1);
        $all[$key] = ['fails' => $fails, 'run' => $run, 'until' => now()->addSeconds(min(86400, 600 * (2 ** ($fails - 1))))->getTimestamp()];
        // Only the newest are kept: a source nobody names any more leaves the list.
        uasort($all, fn ($a, $b) => (int) $b['until'] <=> (int) $a['until']);
        self::save(['sources' => json_encode(array_slice($all, 0, 32, true), JSON_UNESCAPED_SLASHES)]);
    }

    public static function waiting(string $key): bool
    {
        return (int) (self::failures()[$key]['until'] ?? 0) > now()->getTimestamp();
    }
}
