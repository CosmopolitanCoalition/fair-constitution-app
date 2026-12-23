<?php

namespace App\Services\Feed\Copies;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane media-copies (W-0754). The settings of the copy store: its size, how long a copy lives, how
 * long the yes of the owner's node for one reader lasts, and how old a copy may be before it is
 * checked again with the owner's node.
 *
 * The node operator sets the values on the settings page. A value nobody set comes from
 * config/posts.php (copies). The size with no value is derived from the disk that holds the store:
 * a share of the free space plus the space the store uses now, so the size does not shrink only
 * because the store grew. No size is fixed in code.
 */
class PostCopySettings
{
    public const TABLE = 'post_copy_settings';

    /** The folder of the copies on the copy disk. */
    public const FOLDER = 'post-copies';

    private const KEYS = ['max_mb', 'ttl_hours', 'permit_minutes', 'recheck_minutes'];

    /** The largest value the page accepts for each setting. A larger one is a typing error. */
    private const MAX = ['max_mb' => 10485760, 'ttl_hours' => 8760, 'permit_minutes' => 43200, 'recheck_minutes' => 43200];

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The values the operator set. A value is null when nobody set it.
     *
     * @return array<string, ?int>
     */
    public function stored(): array
    {
        $row = $this->ready() ? DB::table(self::TABLE)->orderBy('created_at')->first() : null;
        $out = [];
        foreach (self::KEYS as $key) {
            $out[$key] = $row !== null && $row->{$key} !== null ? (int) $row->{$key} : null;
        }

        return $out;
    }

    /** The disk the copies live on. */
    public function disk(): string
    {
        $disk = config('posts.copies.disk');

        return is_string($disk) && $disk !== '' ? $disk : (string) config('posts.files.disk', 'local');
    }

    /** The size of the copy store in bytes. $usedBytes is what the store holds now. */
    public function maxBytes(int $usedBytes = 0): int
    {
        $set = $this->stored()['max_mb'];
        if ($set !== null) {
            return $set * 1048576;
        }
        $mb = config('posts.copies.max_mb');
        if (is_numeric($mb) && (int) $mb > 0) {
            return (int) $mb * 1048576;
        }

        return $this->derivedBytes($usedBytes);
    }

    /** A share of the free space of the copy disk, plus what the store uses now. */
    public function derivedBytes(int $usedBytes = 0): int
    {
        $share = (float) config('posts.copies.share', 0.05);
        $share = $share >= 0.01 && $share <= 0.5 ? $share : 0.05;
        $free = false;
        try {
            $root = Storage::disk($this->disk())->path('');
            $free = @disk_free_space($root !== '' ? $root : '.');
        } catch (\Throwable) {
            $free = false;
        }
        if ($free === false) {
            return 0;
        }

        return (int) floor(($free + max(0, $usedBytes)) * $share);
    }

    public function ttlHours(): int
    {
        return $this->value('ttl_hours', 168);
    }

    public function permitMinutes(): int
    {
        return $this->value('permit_minutes', 720);
    }

    public function recheckMinutes(): int
    {
        return $this->value('recheck_minutes', 60);
    }

    /** The slow schedule: a copy not checked for this long is checked by the next run. */
    public function checkHours(): int
    {
        return max(1, (int) config('posts.copies.check_hours', 6));
    }

    /**
     * The size of one range read from the owner's node. Derived from the memory limit of PHP when
     * no value is set: a sixteenth of it, from 256 KB to 8 MB.
     */
    public function chunkBytes(): int
    {
        $set = config('posts.copies.chunk_bytes');
        if (is_numeric($set) && (int) $set > 0) {
            return (int) $set;
        }
        $limit = self::bytesOf((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return 8 * 1048576;
        }

        return max(262144, min(8 * 1048576, intdiv($limit, 16)));
    }

    /**
     * Saves the settings. A null value clears that setting. Only the node operator saves.
     * Returns null when it worked, or one plain sentence.
     *
     * @param  array<string, mixed>  $values
     */
    public function save(User $by, array $values): ?string
    {
        if (! $this->ready()) {
            return __('This box is not ready for these settings yet.');
        }
        if (! ($by->is_operator ?? false)) {
            return __('Only the owner of this box can change these settings.');
        }
        $clean = [];
        foreach (self::KEYS as $key) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key];
            if ($value === null || $value === '') {
                $clean[$key] = null;

                continue;
            }
            if (! is_numeric($value) || (int) $value != $value || (int) $value < 1 || (int) $value > self::MAX[$key]) {
                return __('Enter a whole number from 1 to :max, or leave the box empty.', ['max' => self::MAX[$key]]);
            }
            $clean[$key] = (int) $value;
        }
        $row = DB::table(self::TABLE)->orderBy('created_at')->first();
        if ($row === null) {
            DB::table(self::TABLE)->insert($clean + ['id' => (string) Str::uuid(), 'updated_by_user_id' => (string) $by->id, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table(self::TABLE)->where('id', $row->id)->update($clean + ['updated_by_user_id' => (string) $by->id, 'updated_at' => now()]);
        }

        return null;
    }

    private function value(string $key, int $default): int
    {
        $set = $this->stored()[$key];
        if ($set !== null) {
            return $set;
        }
        $config = (int) config('posts.copies.'.$key, $default);

        return $config > 0 ? $config : $default;
    }

    /** Bytes of a PHP size text such as 512M. -1 and an empty text answer -1. */
    private static function bytesOf(string $text): int
    {
        $text = trim($text);
        if ($text === '' || $text === '-1') {
            return -1;
        }
        $unit = strtolower(substr($text, -1));
        $number = (int) $text;

        return match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => (int) $text,
        };
    }
}
