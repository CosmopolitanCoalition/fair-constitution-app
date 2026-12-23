<?php

namespace App\Services\I18n;

/**
 * W-0446 (lane language-pack). The strict check of an uploaded language
 * package, run before anything is unpacked.
 *
 * A zip is read from its table of contents only: no byte is unpacked here.
 * The package is refused as a whole when any one entry fails, with one plain
 * reason:
 *   - a name that leaves the folder (`..`, a leading slash, a drive letter,
 *     a NUL byte);
 *   - a name that is not a package file: README.txt, ui/<namespace>.json or
 *     php/<code>.json, each optionally under one top folder named for the
 *     language;
 *   - more entries than the file bound;
 *   - one entry, or all entries together, larger than the size bounds.
 * A single .json upload is checked for its name and its size.
 *
 * The bounds hold a full package with room to spare: the largest language
 * package of 2026-09-15 was 124 files, 2.2 MB unpacked, largest file 287 KB.
 * A test hands in smaller bounds through the constructor.
 */
class LanguagePackageUploadGuard
{
    /** The largest upload accepted, in bytes. */
    public const MAX_UPLOAD_BYTES = 32 * 1024 * 1024;

    /** The most entries one zip may hold. */
    public const MAX_FILES = 600;

    /** The most bytes all entries of one zip may unpack to. */
    public const MAX_UNPACKED_BYTES = 64 * 1024 * 1024;

    /** The most bytes one entry may unpack to. */
    public const MAX_ENTRY_BYTES = 8 * 1024 * 1024;

    /** One optional top folder named like a language code, for example "hi/" or "zh-Hans/". */
    private const TOP = '(?:[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*/)?';

    /** The file names a package may hold. */
    private const FILE_NAME = '#^' . self::TOP . '(?:README\.txt|ui/[A-Za-z0-9_-]{1,64}\.json|php/[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*\.json)$#';

    /** The folder entries a package may hold. */
    private const DIR_NAME = '#^' . self::TOP . '(?:ui/|php/)?$#';

    /** The name of a single uploaded .json file: a namespace or a language code. */
    private const SINGLE_JSON_NAME = '/^[A-Za-z0-9_-]{1,64}\.json$/';

    public function __construct(
        private readonly int $maxUploadBytes = self::MAX_UPLOAD_BYTES,
        private readonly int $maxFiles = self::MAX_FILES,
        private readonly int $maxUnpackedBytes = self::MAX_UNPACKED_BYTES,
        private readonly int $maxEntryBytes = self::MAX_ENTRY_BYTES,
    ) {
    }

    /** The upload size bound in kilobytes, for the request validation rule. */
    public function maxUploadKilobytes(): int
    {
        return max(1, intdiv($this->maxUploadBytes, 1024));
    }

    /**
     * The bounds, for the card's hint.
     *
     * @return array{upload_bytes:int, files:int, unpacked_bytes:int, entry_bytes:int}
     */
    public function bounds(): array
    {
        return [
            'upload_bytes' => $this->maxUploadBytes,
            'files' => $this->maxFiles,
            'unpacked_bytes' => $this->maxUnpackedBytes,
            'entry_bytes' => $this->maxEntryBytes,
        ];
    }

    /**
     * Check one uploaded file. $originalName is the name the browser sent;
     * it decides the kind (zip or json) and, for a json file, the namespace.
     *
     * @return array{ok:bool, reason:string|null, files:int, bytes:int}
     */
    public function inspect(string $path, string $originalName): array
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if ($ext === 'zip') {
            return $this->inspectZip($path);
        }
        if ($ext === 'json') {
            return $this->inspectJson($path, $originalName);
        }

        return $this->refuse(__('A language package is a .zip file or one .json file from it.'));
    }

    /**
     * Check a single .json upload: a plain file name and a size inside the bounds.
     *
     * @return array{ok:bool, reason:string|null, files:int, bytes:int}
     */
    public function inspectJson(string $path, string $originalName): array
    {
        if (preg_match(self::SINGLE_JSON_NAME, $originalName) !== 1) {
            return $this->refuse(__('The file name may hold only letters, digits, "-" and "_", then .json.'));
        }
        $size = is_file($path) ? (int) filesize($path) : -1;
        if ($size < 0) {
            return $this->refuse(__('The uploaded file could not be read.'));
        }
        if ($size > $this->maxUploadBytes || $size > $this->maxEntryBytes) {
            return $this->refuse(__('The file is larger than the size bound.'));
        }

        return ['ok' => true, 'reason' => null, 'files' => 1, 'bytes' => $size];
    }

    /**
     * Check a zip from its table of contents. Nothing is unpacked.
     *
     * @return array{ok:bool, reason:string|null, files:int, bytes:int}
     */
    public function inspectZip(string $path): array
    {
        if (! class_exists(\ZipArchive::class)) {
            return $this->refuse(__('This box cannot read zip files.'));
        }
        $size = is_file($path) ? (int) filesize($path) : -1;
        if ($size < 0) {
            return $this->refuse(__('The uploaded file could not be read.'));
        }
        if ($size > $this->maxUploadBytes) {
            return $this->refuse(__('The zip is larger than the size bound.'));
        }

        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return $this->refuse(__('The file is not a zip that can be read.'));
        }

        try {
            if ($zip->numFiles > $this->maxFiles) {
                return $this->refuse(__('The zip holds more files than the bound allows.'));
            }

            $files = 0;
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! is_array($stat)) {
                    return $this->refuse(__('An entry of the zip could not be read.'));
                }
                $raw = (string) $stat['name'];
                $name = str_replace('\\', '/', $raw);

                if ($this->leavesFolder($raw, $name)) {
                    return $this->refuse(__('A file in the zip has a path that leaves the package folder.'));
                }
                if (str_ends_with($name, '/')) {
                    if (preg_match(self::DIR_NAME, $name) !== 1) {
                        return $this->refuse(__('The zip holds a folder that is not part of a language package.'));
                    }

                    continue;
                }
                if (preg_match(self::FILE_NAME, $name) !== 1) {
                    return $this->refuse('The zip holds a file that is not part of a language package. Only README.txt, ui/<name>.json and php/<code>.json are accepted.');
                }

                $entryBytes = (int) ($stat['size'] ?? 0);
                if ($entryBytes > $this->maxEntryBytes) {
                    return $this->refuse(__('One file in the zip is larger than the size bound.'));
                }
                $total += $entryBytes;
                if ($total > $this->maxUnpackedBytes) {
                    return $this->refuse(__('The zip unpacks to more than the size bound.'));
                }
                $files++;
            }

            if ($files === 0) {
                return $this->refuse(__('The zip holds no package file.'));
            }

            return ['ok' => true, 'reason' => null, 'files' => $files, 'bytes' => $total];
        } finally {
            $zip->close();
        }
    }

    /** True when an entry name would write outside the folder it is unpacked into. */
    private function leavesFolder(string $raw, string $name): bool
    {
        return $name === ''
            || str_contains($raw, "\0")
            || str_starts_with($name, '/')
            || preg_match('#^[A-Za-z]:#', $name) === 1
            || preg_match('#(^|/)\.\.(/|$)#', $name) === 1;
    }

    /** @return array{ok:bool, reason:string, files:int, bytes:int} */
    private function refuse(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason, 'files' => 0, 'bytes' => 0];
    }
}
