<?php

namespace App\Services\Media\Worker;

use App\Services\Media\PersonalMediaFolder;
use App\Services\Organizations\OrgAssets;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane media-worker (W-0633, W-0634). The media folder of an owner, and the check that keeps every
 * path inside it.
 *
 *   a person        the folder the person connected as their media library (PersonalMediaFolder)
 *   an organization the folder of the organization's own files (OrgAssets), on the files disk
 *
 * Every path a project item or a job keeps is relative to this folder. A path that leaves the
 * folder, through "..", a link or an absolute path, is refused. A job writes its passing files in
 * a work folder inside the owner's folder, so no file of an owner is written anywhere else.
 */
class MediaOwnerFolder
{
    public const PERSON = 'person';

    public const ORGANIZATION = 'organization';

    public const OWNER_KINDS = [self::PERSON, self::ORGANIZATION];

    /** The folder inside the owner's folder where jobs keep their passing files. */
    public const WORK = '.statecraft-work';

    /** The folder inside the owner's folder where projects keep the files they make. */
    public const PROJECTS = 'Projects';

    public function __construct(private readonly PersonalMediaFolder $personal, private readonly OrgAssets $orgs) {}

    /** The real path of the owner's media folder, or null when the owner has none. */
    public function root(string $ownerKind, string $ownerId): ?string
    {
        if (! Str::isUuid($ownerId)) {
            return null;
        }
        if ($ownerKind === self::PERSON) {
            return $this->personal->root($ownerId);
        }
        if ($ownerKind !== self::ORGANIZATION) {
            return null;
        }
        try {
            $dir = Storage::disk($this->orgs->disk())->path('organizations/'.$ownerId);
        } catch (\Throwable) {
            return null;
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return null;
        }
        $real = realpath($dir);

        return $real !== false && is_dir($real) ? $real : null;
    }

    /** The real path of a file or folder that exists inside the root, or null when it leaves the root. */
    public function resolve(string $root, string $rel): ?string
    {
        return $this->personal->resolve($root, $rel);
    }

    /**
     * A path for a new file inside the root. The folders on the way are made. Each part of the
     * path must be a plain name. Null when the path is not plain or would leave the root.
     */
    public function target(string $root, string $rel): ?string
    {
        $parts = self::parts($rel);
        if ($parts === null) {
            return null;
        }
        $name = array_pop($parts);
        $dir = $root;
        foreach ($parts as $part) {
            $dir .= DIRECTORY_SEPARATOR.$part;
            if (is_link($dir)) {
                return null;
            }
            if (! is_dir($dir) && ! @mkdir($dir, 0775) && ! is_dir($dir)) {
                return null;
            }
        }
        $real = realpath($dir);
        if ($real === false || ($real !== $root && ! str_starts_with($real, $root.DIRECTORY_SEPARATOR))) {
            return null;
        }
        $full = $real.DIRECTORY_SEPARATOR.$name;

        return is_link($full) ? null : $full;
    }

    /** The path of a real path relative to the root, with forward slashes. Null when it is not inside. */
    public function relative(string $root, string $full): ?string
    {
        $real = realpath($full);
        if ($real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR)) {
            return null;
        }

        return str_replace('\\', '/', substr($real, strlen($root) + 1));
    }

    /** The work folder of one job inside the root. It is made when missing. Null when it cannot be made. */
    public function workFolder(string $root, string $jobId): ?string
    {
        if (! Str::isUuid($jobId)) {
            return null;
        }
        $marker = $this->target($root, self::WORK.'/'.$jobId.'/.keep');
        if ($marker === null) {
            return null;
        }

        return dirname($marker);
    }

    /** Removes the work folder of one job, with the files in it. Folders inside it are not expected. */
    public function dropWork(string $root, string $jobId): void
    {
        $dir = $this->resolve($root, self::WORK.'/'.$jobId);
        if ($dir === null || ! is_dir($dir)) {
            return;
        }
        foreach (array_slice(scandir($dir) ?: [], 0, 20000) as $name) {
            $path = $dir.DIRECTORY_SEPARATOR.$name;
            if ($name !== '.' && $name !== '..' && (is_file($path) || is_link($path))) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** A plain file name made from any text: no folder marks, no leading dot, at most 120 characters. */
    public static function safeName(string $name, string $fallback = 'file'): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{N} ._()\-,&+]+/u', '_', basename(str_replace('\\', '/', $name)));
        $name = trim(ltrim($name, '.'), ' _');
        $name = mb_substr($name, 0, 120);

        return $name === '' ? $fallback : $name;
    }

    /**
     * The parts of a relative path, or null when one part is not plain. Only the work folder of
     * this class may start with a dot.
     *
     * @return list<string>|null
     */
    private static function parts(string $rel): ?array
    {
        $rel = str_replace('\\', '/', $rel);
        if ($rel === '' || str_contains($rel, "\0") || str_starts_with($rel, '/') || preg_match('/^[A-Za-z]:/', $rel)) {
            return null;
        }
        $parts = explode('/', $rel);
        foreach ($parts as $i => $part) {
            if ($part === '' || $part === '.' || $part === '..' || mb_strlen($part) > 160) {
                return null;
            }
            $hidden = str_starts_with($part, '.');
            if ($hidden && ! ($i === 0 && $part === self::WORK) && $part !== '.keep') {
                return null;
            }
            if (! preg_match('/^[\p{L}\p{N} ._()\-,&+]+$/u', $part)) {
                return null;
            }
        }

        return $parts;
    }
}
