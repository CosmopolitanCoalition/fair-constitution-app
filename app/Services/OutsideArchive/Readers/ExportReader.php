<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;
use Illuminate\Support\Carbon;

/**
 * W-1114. Reads the official export file of one platform. One small class for each platform.
 *
 * parts() names the files of the export that hold posts, always in the same order, so a run that
 * stopped finds its place again. read() turns one item of a part into posts. A reader writes
 * nothing and opens no network connection.
 *
 * The forms were written from the public descriptions of each export and from made-up samples. A
 * platform changes its export without notice: a file or a column that is not known is passed over.
 */
abstract class ExportReader
{
    /** The key of the platform, the same as in config/outside_posts.php. */
    abstract public function platform(): string;

    /**
     * The parts to read. 'needs' names what a part holds beside own posts: "messages" (private
     * messages) or "others" (written by other people). Such a part is read only when the owner asked.
     *
     * @return list<array{entry: string, format: 'json'|'js'|'csv', role: string, paths?: list<string>, needs?: ?string}>
     */
    abstract public function parts(ExportSource $source): array;

    /**
     * The posts of one item.
     *
     * @param  array<string, mixed>  $part
     * @param  array<mixed>  $item
     * @param  ?string  $key  the name of the item when the list names its items
     * @return list<ArchivedPost>
     */
    abstract public function read(array $part, array $item, ?string $key): array;

    /** Reads what the posts need from the small files of the export, for example the name of the owner. */
    public function prepare(ExportSource $source): void {}

    /** True when the files of the export show that it was asked for in a form this reader cannot read. */
    public function wrongForm(ExportSource $source): bool
    {
        return false;
    }

    /** The file of the export that belongs to a post, by its place or by the title it is named after. Null when it is not here. */
    public function locate(ExportSource $source, ?string $path, ?string $title): ?string
    {
        return $path !== null ? $source->find($path) : null;
    }

    /** @return array{entry: string, format: string, role: string, paths: list<string>, needs: ?string} */
    protected static function part(string $entry, string $role, array $paths = [''], ?string $needs = null, string $format = 'json'): array
    {
        return ['entry' => $entry, 'format' => $format, 'role' => $role, 'paths' => $paths, 'needs' => $needs];
    }

    /** A date: seconds or milliseconds since 1970, or a written date read as UTC. Null when it cannot be read. */
    protected static function date(mixed $value): ?Carbon
    {
        if (! is_scalar($value) || is_bool($value) || trim((string) $value) === '') {
            return null;
        }
        $text = trim((string) $value);
        try {
            if (preg_match('/^\d{9,14}$/', $text) === 1) {
                $n = (int) $text;
                $at = Carbon::createFromTimestampUTC($n > 99999999999 ? intdiv($n, 1000) : $n);
            } else {
                $at = Carbon::parse($text, 'UTC')->utc();
            }
        } catch (\Throwable) {
            return null;
        }

        return $at->isFuture() || $at->year < 1990 ? null : $at;
    }

    /** A text value without blanks at the ends, or an empty text. A NUL character goes: the database does not take it. */
    protected static function text(mixed $value): string
    {
        return is_scalar($value) && ! is_bool($value) ? trim(str_replace(["\0", "\r\n"], ['', "\n"], mb_scrub((string) $value))) : '';
    }

    /** A web address, or null. */
    protected static function link(mixed $value): ?string
    {
        $text = self::text($value);

        return preg_match('#^https?://[^\s]+$#i', $text) === 1 && strlen($text) <= 2000 ? $text : null;
    }

    /** What makes a post the same post when the export names no id: the date, the text and the name of the first file. */
    protected static function basis(string $role, ?Carbon $at, string $text, ?string $file = null): string
    {
        return implode("\0", [$role, (string) $at?->getTimestamp(), hash('sha256', $text), $file !== null ? strtolower(pathinfo($file, PATHINFO_FILENAME)) : '']);
    }

    /** @return array<mixed> $value when it is a list or an object, else an empty list */
    protected static function many(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
