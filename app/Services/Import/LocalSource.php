<?php

namespace App\Services\Import;

/**
 * Lane import-tools (W-0665). The one check of a source for the import commands.
 *
 * A source is a folder or a file on this box. A web address, an address with any scheme (for
 * example "ftp://" or "phar://") and a network share ("\\server\share" or "//server/share") are
 * refused before anything is read. A path that does not exist is refused.
 *
 * The walk lists the files under the source in name order. It skips hidden names (those that start
 * with a dot), it never enters a linked folder, and it takes a linked file only when the file it
 * points to is inside the source. So no link leads the import out of the folder. The walk reads at
 * most a bounded number of entries and a bounded depth.
 */
final class LocalSource
{
    /** How deep below the source the walk looks. */
    public const MAX_DEPTH = 16;

    /** The real path of the source, or the sentence that says why it is refused. */
    public static function check(string $given): array
    {
        $given = trim($given);
        if ($given === '' || str_contains($given, "\0")) {
            return ['ok' => false, 'error' => __('Give the path of a folder or a file on this box.')];
        }
        // Any address with a scheme: http, https, ftp, file, phar, data and the others.
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*://#', $given) || preg_match('#^(data|phar|php|glob|expect|zip|compress\.[a-z]+):#i', $given)) {
            return ['ok' => false, 'error' => __('That is an address, not a path on this box. The import reads only folders and files on this box.')];
        }
        // A network share.
        if (str_starts_with($given, '\\\\') || str_starts_with($given, '//')) {
            return ['ok' => false, 'error' => __('That is a network share. Copy the files to this box first, then import them from there.')];
        }
        $real = realpath($given);
        if ($real === false || (! is_dir($real) && ! is_file($real))) {
            return ['ok' => false, 'error' => __('No folder or file was found at that path on this box.')];
        }
        if (! is_readable($real)) {
            return ['ok' => false, 'error' => __('The import cannot read that path. Check who may read it.')];
        }

        return ['ok' => true, 'path' => $real, 'is_dir' => is_dir($real)];
    }

    /** True when $real is the root or sits inside it. Both are real paths. */
    public static function inside(string $root, string $real): bool
    {
        return $real === $root || str_starts_with($real, rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    }

    /**
     * The files under the root whose ending is in $endings (empty means every file), as paths
     * relative to the root with forward slashes, in name order. A root that is one file gives that
     * file. At most $max files are listed; $more tells when the walk stopped at that bound.
     *
     * @param  list<string>  $endings  lower case, without the dot
     * @return array{files: list<string>, more: bool}
     */
    public static function files(string $root, array $endings, int $max): array
    {
        if (is_file($root)) {
            $ok = $endings === [] || in_array(strtolower(pathinfo($root, PATHINFO_EXTENSION)), $endings, true);

            return ['files' => $ok ? [basename($root)] : [], 'more' => false];
        }
        $out = [];
        $more = false;
        self::walk($root, '', 0, $endings, $max, $out, $more);

        return ['files' => $out, 'more' => $more];
    }

    /** The real path of a listed file, or null when it no longer stays inside the root. */
    public static function resolve(string $root, string $rel): ?string
    {
        if (is_file($root)) {
            return $rel === basename($root) ? $root : null;
        }
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || str_contains($rel, "\0") || preg_match('#(^|/)\.\.(/|$)#', $rel)) {
            return null;
        }
        $real = realpath($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel));

        return $real !== false && is_file($real) && self::inside($root, $real) ? $real : null;
    }

    /**
     * The real path of a file a note names by a relative path, from the folder of the note. Null
     * for a web address, an absolute path, or a path that leads out of the root.
     */
    public static function attachment(string $root, string $noteRel, string $target): ?string
    {
        $target = trim(rawurldecode(trim($target)));
        // A NUL byte ("%00" in a link) would make realpath() throw; such a link is never a file.
        if ($target === '' || str_contains($target, "\0") || preg_match('#^[A-Za-z][A-Za-z0-9+.\-]*:#', $target) || str_starts_with($target, '/') || str_starts_with($target, '\\') || str_starts_with($target, '#')) {
            return null;
        }
        $target = preg_replace('/[?#].*$/', '', $target) ?? '';
        $dir = str_replace('\\', '/', dirname(str_replace('\\', '/', $noteRel)));
        $dir = $dir === '.' ? '' : trim($dir, '/');
        $full = $root.DIRECTORY_SEPARATOR.($dir === '' ? '' : str_replace('/', DIRECTORY_SEPARATOR, $dir).DIRECTORY_SEPARATOR).str_replace('/', DIRECTORY_SEPARATOR, $target);
        $real = realpath($full);

        return $real !== false && is_file($real) && self::inside($root, $real) ? $real : null;
    }

    /** Reads one file of at most $maxBytes. Null when it is larger or cannot be read. */
    public static function read(string $real, int $maxBytes): ?string
    {
        $size = @filesize($real);
        if ($size === false || $size > $maxBytes) {
            return null;
        }
        $text = @file_get_contents($real);

        return $text === false ? null : $text;
    }

    /** The source key of an item: SHA-256 of its relative path and its content. */
    public static function key(string $rel, string $content): string
    {
        return hash('sha256', $rel."\0".hash('sha256', $content));
    }

    /** The source key of a file read as a stream: SHA-256 of its relative path and of its content. Null when it cannot be read. */
    public static function fileKey(string $rel, string $real): ?string
    {
        $content = @hash_file('sha256', $real);

        return $content === false ? null : hash('sha256', $rel."\0".$content);
    }

    /**
     * @param  list<string>  $endings
     * @param  list<string>  $out
     */
    private static function walk(string $root, string $rel, int $depth, array $endings, int $max, array &$out, bool &$more): void
    {
        if ($depth > self::MAX_DEPTH || $more) {
            return;
        }
        $dir = $rel === '' ? $root : $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $names = @scandir($dir);
        if ($names === false) {
            return;
        }
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if ($name === '' || $name[0] === '.') {
                continue;
            }
            $childRel = $rel === '' ? $name : $rel.'/'.$name;
            $full = $dir.DIRECTORY_SEPARATOR.$name;
            if (is_link($full)) {
                // A linked folder is never entered. A linked file counts only when it points inside the root.
                $target = realpath($full);
                if ($target === false || is_dir($target) || ! self::inside($root, $target)) {
                    continue;
                }
            }
            if (is_dir($full)) {
                self::walk($root, $childRel, $depth + 1, $endings, $max, $out, $more);
                if ($more) {
                    return;
                }

                continue;
            }
            if (! is_file($full)) {
                continue;
            }
            if ($endings !== [] && ! in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $endings, true)) {
                continue;
            }
            if (count($out) >= $max) {
                $more = true;

                return;
            }
            $out[] = $childRel;
        }
    }
}
