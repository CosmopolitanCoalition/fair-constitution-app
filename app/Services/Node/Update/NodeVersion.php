<?php

namespace App\Services\Node\Update;

/**
 * W-0650, lane node-update - the version this node runs. The version name comes from RELEASE.json at
 * the top of the code (written by scripts/release/make_release.py for each release). The commit is
 * read from the git files of the code folder, without the git program: the container has the code
 * folder but may have no git. A copy of the code that is not a release has a commit and no version name.
 */
class NodeVersion
{
    private const VERSION = '/^[0-9][0-9A-Za-z.\-]{0,38}$/';

    private const HASH = '/^[0-9a-f]{40,64}$/';

    public function __construct(private readonly ?string $root = null) {}

    /** @return array{version: ?string, commit: ?string} */
    public function current(): array
    {
        $root = $this->root ?? base_path();
        $m = json_decode((string) @file_get_contents($root.'/RELEASE.json'), true);
        $v = is_array($m) && is_string($m['version'] ?? null) && preg_match(self::VERSION, $m['version']) === 1 ? $m['version'] : null;

        return ['version' => $v, 'commit' => $this->commit($root)];
    }

    /** The commit of HEAD: a detached commit, or the commit of the branch it names. */
    private function commit(string $root): ?string
    {
        $git = $root.'/.git';
        if (is_file($git)) {
            // A separate working copy: the file names the real git folder.
            $line = trim((string) @file_get_contents($git));
            if (! str_starts_with($line, 'gitdir:')) {
                return null;
            }
            $git = trim(substr($line, 7));
            if (! str_starts_with($git, '/') && preg_match('/^[A-Za-z]:/', $git) !== 1) {
                $git = $root.'/'.$git;
            }
        }
        $head = trim((string) @file_get_contents($git.'/HEAD'));
        if (preg_match(self::HASH, $head) === 1) {
            return $head;
        }
        if (preg_match('#^ref: (refs/[A-Za-z0-9._/\-]{1,200})$#', $head, $m) !== 1 || str_contains($m[1], '..')) {
            return null;
        }
        $common = $git;
        $dir = trim((string) @file_get_contents($git.'/commondir'));
        if ($dir !== '') {
            $common = str_starts_with($dir, '/') || preg_match('/^[A-Za-z]:/', $dir) === 1 ? $dir : $git.'/'.$dir;
        }
        foreach (array_unique([$git, $common]) as $folder) {
            $ref = trim((string) @file_get_contents($folder.'/'.$m[1]));
            if (preg_match(self::HASH, $ref) === 1) {
                return $ref;
            }
        }
        foreach (@file($common.'/packed-refs', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $parts = explode(' ', trim($line));
            if (count($parts) === 2 && $parts[1] === $m[1] && preg_match(self::HASH, $parts[0]) === 1) {
                return $parts[0];
            }
        }

        return null;
    }
}
