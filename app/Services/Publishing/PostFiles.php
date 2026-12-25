<?php

namespace App\Services\Publishing;

use App\Services\Feed\PostMedia;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\OutsideArchive\OutsideArchive;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lane post-queue (W-0642). The files of an outside post.
 *
 * A file comes from the owner's own media folder, or from an item of a content project of the same
 * owner. A repost (W-1114, Reposts) takes the files of the owner's archive or of a feed post the
 * person wrote. No file of another owner can be attached. The file stays where it is: a post keeps its
 * path, its name, its kind, its size and its length, and the sender reads the file at the moment
 * of sending through fullPath().
 */
class PostFiles
{
    /** The most files one post may carry, whatever the platform. */
    public const MOST = 40;

    /** Files that stand in a post of this box: a post of the archive, or a post of the home feed. */
    public const OF_POSTS = ['archive', 'feed'];

    public function __construct(private readonly MediaOwnerFolder $folder) {}

    /**
     * The files of a post from what the page sent. Each entry is
     * ['source' => 'project', 'item_id' => uuid] or ['source' => 'folder', 'path' => 'Videos/clip.mp4'],
     * or ['source' => 'archive' or 'feed', 'item_id' => uuid] for a file of an archived post or a feed post.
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
                'archive', 'feed' => $this->postFile($ownerType, $ownerId, $source, (string) ($entry['item_id'] ?? ''))[0] ?? null,
                default => null,
            };
            if ($file === null) {
                $problems[] = $source === 'folder'
                    ? __('The file ":path" was not found in the media folder of the owner.', ['path' => mb_substr((string) ($entry['path'] ?? ''), 0, 200)])
                    : __(in_array($source, self::OF_POSTS, true) ? 'One of the files is no longer in the post it came from.' : 'One of the files is not an item of a content project of the owner.');

                continue;
            }
            $files[] = $file;
        }

        return ['files' => $files, 'problems' => $problems];
    }

    /** The real path of one file of a post, or null when it is gone or leaves the owner's folder. */
    public function fullPath(string $ownerType, string $ownerId, array $file): ?string
    {
        if (in_array($file['source'] ?? null, self::OF_POSTS, true)) {
            $full = $this->postFile($ownerType, $ownerId, (string) $file['source'], (string) ($file['item_id'] ?? ''))[1] ?? null;

            return $full !== null && is_file($full) ? $full : null;
        }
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

    /**
     * W-1114: one file of the owner's archive, or of a feed post the person wrote, with its place on the disk now.
     * A file of a private message or of another person's post is never given.
     *
     * @return array{0: array<string, mixed>, 1: string}|null
     */
    private function postFile(string $ownerType, string $ownerId, string $source, string $fileId): ?array
    {
        $archive = $source === 'archive';
        if (! Str::isUuid($fileId) || (! $archive && $ownerType !== 'user') || ! Schema::hasTable($archive ? OutsideArchive::MEDIA : 'feed_post_files')) {
            return null;
        }
        $row = $archive
            ? DB::table(OutsideArchive::MEDIA.' as m')->join(OutsideArchive::POSTS.' as p', 'p.id', '=', 'm.post_id')->where('m.id', $fileId)->where('m.state', 'kept')
                ->where('p.owner_type', $ownerType)->where('p.owner_id', $ownerId)->where('p.by_other', false)->where('p.kind', '!=', 'message')->first(['m.*'])
            : DB::table('feed_post_files as m')->join('feed_posts as p', 'p.id', '=', 'm.post_id')->where('m.id', $fileId)->whereNull('m.deleted_at')
                ->where('p.author_id', $ownerId)->whereNull('p.deleted_at')->whereNull('p.taken_down_at')->first(['m.*']);
        if ($row === null) {
            return null;
        }
        $name = (string) $row->name;
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));

        return [[
            'source' => $source, 'path' => null, 'project_id' => null, 'item_id' => $fileId,
            'name' => mb_substr($name, 0, 200), 'ext' => $ext, 'kind' => PlatformRules::kindOf($ext),
            'bytes' => $row->bytes !== null ? (int) $row->bytes : null, 'seconds' => ($row->duration_ms ?? null) !== null ? round($row->duration_ms / 1000, 1) : null,
        ], $archive ? OutsideArchive::full((string) $row->path) : Storage::disk(app(PostMedia::class)->disk())->path((string) $row->path)];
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
