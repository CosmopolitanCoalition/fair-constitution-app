<?php

namespace App\Services\OutsideArchive\Readers;

use App\Services\OutsideArchive\ArchivedPost;
use App\Services\OutsideArchive\ExportSource;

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
    use PostValues;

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
}
