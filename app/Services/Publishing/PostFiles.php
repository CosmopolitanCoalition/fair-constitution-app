<?php

namespace App\Services\Publishing;

use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane post-queue (W-0642). The files of an outside post.
 *
 * A file comes from the owner's own media folder, or from an item of a content project of the same
 * owner. No file of another owner can be attached. The file stays where it is: a post keeps its
 * path, its name, its kind, its size and its length, and the sender reads the file at the moment
 * of sending through fullPath().
 */
class PostFiles
{
    /** The most files one post may carry, whatever the platform. */
    public const MOST = 40;

    public function __construct(private readonly MediaOwnerFolder $folder) {}

    /**
     * The files of a post from what the page sent. Each entry is
     * ['source' => 'project', 'item_id' => uuid] or ['source' => 'folder', 'path' => 'Videos/clip.mp4'].
     *
     * @param  list<mixed>  $input
     * @return array{files: list<array<string, mixed>>, problems: list<string>}
     */
    public function fromInput(string $ownerType, string $ownerId, array $input): array
    {
        $files = [];
        $problems = [];
        if (count($input) > self::MOST) {
            return ['files' => [], 'problems' => [trans_choice('{1} A post carries at most :most file.|[2,*] A post carries at most :most files.', self::MOST, ['most' => self::MOST])]];
        }
        foreach ($input as $entry) {
            if (! is_array($entry)) {
                $problems[] = __('One of the files was not understood.');

                continue;
            }
            $source = (string) ($entry['source'] ?? '');
            $file = match ($source) {
                'project' => $this->projectItem($ownerType, $ownerId, (string) ($entry['item_id'] ?? '')),
                'folder' => $this->folderFile($ownerType, $ownerId, (string) ($entry['path'] ?? '')),
                default => null,
            };
            if ($file === null) {
                $problems[] = $source === 'folder'
                    ? __('The file ":path" was not found in the media folder of the owner.', ['path' => mb_substr((string) ($entry['path'] ?? ''), 0, 200)])
                    : __('One of the files is not an item of a content project of the owner.');

                continue;
            }
            $files[] = $file;
        }

        return ['files' => $files, 'problems' => $problems];
    }

    /** The real path of one file of a post, or null when it is gone or leaves the owner's folder. */
    public function fullPath(string $ownerType, string $ownerId, array $file): ?string
    {
        $root = $this->folder->root(self::folderKind($ownerType), $ownerId);
        if ($root === null) {
            return null;
        }
        $full = $this->folder->resolve($root, (string) ($file['path'] ?? ''));

        return $full !== null && is_file($full) ? $full : null;
    }

    /** The kind of media folder of an owner type. */
    public static function folderKind(string $ownerType): string
    {
        return $ownerType === 'organization' ? MediaOwnerFolder::ORGANIZATION : MediaOwnerFolder::PERSON;
    }

    /** @return array<string, mixed>|null one item of a content project of this owner */
    private function projectItem(string $ownerType, string $ownerId, string $itemId): ?array
    {
        if (! Str::isUuid($itemId) || ! Schema::hasTable('media_project_items') || ! Schema::hasTable('media_projects')) {
            return null;
        }
        $row = DB::table('media_project_items as i')->join('media_projects as p', 'p.id', '=', 'i.project_id')
            ->where('i.id', $itemId)->whereNull('i.deleted_at')->whereNull('p.deleted_at')
            ->first(['i.id', 'i.project_id', 'i.name', 'i.path', 'i.bytes', 'i.facts', 'p.user_id', 'p.organization_id']);
        if ($row === null) {
            return null;
        }
        $owned = $ownerType === 'organization'
            ? $row->organization_id !== null && (string) $row->organization_id === $ownerId
            : $row->organization_id === null && (string) $row->user_id === $ownerId;
        if (! $owned) {
            return null;
        }
        $facts = json_decode((string) ($row->facts ?? ''), true);
        $name = (string) $row->name;
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION) ?: pathinfo((string) $row->path, PATHINFO_EXTENSION));

        return [
            'source' => 'project', 'path' => (string) $row->path, 'project_id' => (string) $row->project_id, 'item_id' => (string) $row->id,
            'name' => mb_substr($name, 0, 200), 'ext' => $ext, 'kind' => PlatformRules::kindOf($ext),
            'bytes' => $row->bytes !== null ? (int) $row->bytes : null,
            'seconds' => is_array($facts) && is_numeric($facts['seconds'] ?? null) ? (float) $facts['seconds'] : null,
        ];
    }

    /** @return array<string, mixed>|null one file inside the owner's media folder */
    private function folderFile(string $ownerType, string $ownerId, string $rel): ?array
    {
        $rel = trim(str_replace('\\', '/', $rel), '/');
        if ($rel === '' || mb_strlen($rel) > 1000) {
            return null;
        }
        $root = $this->folder->root(self::folderKind($ownerType), $ownerId);
        $full = $root !== null ? $this->folder->resolve($root, $rel) : null;
        if ($full === null || ! is_file($full)) {
            return null;
        }
        $name = basename($rel);
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        $bytes = @filesize($full);

        return [
            'source' => 'folder', 'path' => $rel, 'project_id' => null, 'item_id' => null,
            'name' => mb_substr($name, 0, 200), 'ext' => $ext, 'kind' => PlatformRules::kindOf($ext),
            'bytes' => $bytes !== false ? (int) $bytes : null, 'seconds' => null,
        ];
    }
}
