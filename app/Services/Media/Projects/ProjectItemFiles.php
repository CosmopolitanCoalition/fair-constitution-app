<?php

namespace App\Services\Media\Projects;

use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Lane project-files. The file of one item of a content project, for the player and the pictures
 * on the project pages.
 *
 * A file is given only to a person who sees the project now (ContentProjects::sees, which asks
 * Audience). The path of the item is resolved inside the owner's media folder by MediaOwnerFolder.
 * A path that leaves that folder, a folder, a missing file and a file of an unknown type all get
 * the same 404, so the answer does not tell a stranger that a project exists.
 *
 * The response is a file response. The framework answers a Range request with the part asked
 * for (206), so a player can seek in a large file.
 */
class ProjectItemFiles
{
    /** The item kinds whose file is a sound, a video or a picture. */
    public const KINDS = ['recording', 'master', 'cut', 'audio', 'thumbnail'];

    /** The content type of each file type a page shows. Other types are not served. */
    public const TYPES = [
        'mp4' => 'video/mp4', 'm4v' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime', 'mkv' => 'video/x-matroska',
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg',
        'wav' => 'audio/wav', 'flac' => 'audio/flac',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
    ];

    public function __construct(private readonly ContentProjects $projects, private readonly MediaOwnerFolder $folder) {}

    /**
     * The item row and the real path of its file, when the person sees the project, the item
     * belongs to it, and the file is a plain file inside the owner's folder. Null otherwise.
     *
     * @param  list<string>|null  $kinds  the item kinds asked for; null means every kind with a file to show
     * @return array{0: object, 1: string}|null
     */
    public function locate(string $userId, string $projectId, string $itemId, ?array $kinds = null): ?array
    {
        if (! Str::isUuid($itemId)) {
            return null;
        }
        $project = $this->projects->find($projectId);
        if ($project === null || ! $this->projects->sees($userId, $project)) {
            return null;
        }
        $row = DB::table(ContentProjects::ITEMS)->where('id', $itemId)->where('project_id', $project->id)->whereNull('deleted_at')
            ->first(['id', 'kind', 'name', 'path']);
        if ($row === null || ! in_array((string) $row->kind, $kinds ?? self::KINDS, true)) {
            return null;
        }
        [$ownerKind, $ownerId] = ContentProjects::owner($project);
        $root = $this->folder->root($ownerKind, $ownerId);
        $full = $root !== null ? $this->folder->resolve($root, (string) $row->path) : null;
        if ($full === null || $full === $root || ! is_file($full)) {
            return null;
        }

        return [$row, $full];
    }

    /**
     * The content type of an item's file. The type is read from the path, and from the name when
     * the path has no type (a file of an organization is kept under its id). Null when unknown.
     */
    public static function contentType(string $path, string $name): ?string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === '' || ! isset(self::TYPES[$ext])) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        }

        return self::TYPES[$ext] ?? null;
    }

    /**
     * The file response for one item, or a 404 for every reason it cannot be given.
     *
     * @param  list<string>|null  $kinds
     */
    public function serve(string $userId, string $projectId, string $itemId, ?array $kinds = null): BinaryFileResponse
    {
        $found = $this->locate($userId, $projectId, $itemId, $kinds);
        abort_if($found === null, 404);
        [$row, $full] = $found;
        $type = self::contentType((string) $row->path, (string) $row->name);
        abort_if($type === null, 404);

        return response()->file($full, [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
