<?php

namespace App\Services\Media\Projects;

use App\Models\User;
use App\Services\Media\PersonalMediaFolder;
use App\Services\Media\VideoUploadRefused;
use App\Services\Media\VideoUploads;
use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane project-files. A large recording sent into a content project in pieces.
 *
 * This follows the piece pattern of VideoUploads. Each piece is one small request, so a large
 * recording never needs one large request. The size of a piece comes from VideoUploads::chunkBytes
 * (config, else the largest request PHP accepts on this box). The row in media_project_uploads
 * keeps the size the sender stated and the bytes that arrived. When a connection drops, the sender
 * asks for that count and sends the next piece from there.
 *
 * The bytes wait in <owner folder>/.statecraft-work/uploads/<id>.part, inside the owner's media
 * folder (MediaOwnerFolder), so no byte is written outside it. When the last piece arrives the
 * whole size is checked, the file moves to <project folder>/Recordings/<name>, and it becomes a
 * recording item of the project.
 *
 * Only a person who changes the project (the owner person, or an officer of the owning
 * organization) sends a recording, and only the person who started an upload continues it.
 * A refusal is a VideoUploadRefused with one plain sentence and an HTTP status.
 */
class ProjectUploads
{
    public const TABLE = 'media_project_uploads';

    /** The folder inside the work folder of the owner where pieces wait. */
    private const PARTS = 'uploads';

    /** The most stale uploads one start clears. */
    private const STALE_BATCH = 20;

    private ?bool $ready = null;

    public function __construct(
        private readonly ContentProjects $projects,
        private readonly MediaOwnerFolder $folder,
        private readonly VideoUploads $videoUploads,
    ) {}

    public function ready(): bool
    {
        return $this->ready ??= Schema::hasTable(self::TABLE) && $this->projects->ready();
    }

    /** The bytes in one piece. */
    public function chunkBytes(): int
    {
        return $this->videoUploads->chunkBytes();
    }

    /**
     * Starts an upload, or finds the one already on its way for the same file: the same person,
     * the same project, the same name and the same size. That row comes back with the bytes that
     * arrived, and the sender goes on from there.
     */
    public function start(User $user, string $projectId, string $filename, int $total): object
    {
        $p = $this->managed($user, $projectId);
        if ($p->status !== 'active') {
            throw new VideoUploadRefused('archived', __('Bring the project back from the archive first.'));
        }
        $name = MediaOwnerFolder::safeName($filename, 'recording');
        if (PersonalMediaFolder::kind($name) === null) {
            throw new VideoUploadRefused('bad_kind', __('Choose a sound or video file.'));
        }
        if ($total < 1) {
            throw new VideoUploadRefused('empty', __('This file is empty.'));
        }
        $root = $this->root($p);
        $me = (string) $user->getKey();

        $this->clearStale($p, $root);

        $mine = DB::table(self::TABLE)->where('project_id', $p->id)->where('created_by', $me)->where('status', 'open')
            ->where('name', mb_substr($name, 0, 200))->orderByDesc('updated_at')->limit(20)->get();
        $resume = null;
        foreach ($mine as $row) {
            if ($resume === null && (int) $row->total_bytes === $total) {
                $resume = $row;

                continue;
            }
            // A different file under the same name replaces the older try.
            $this->drop($row, $root);
        }
        if ($resume !== null) {
            return $this->settle($resume, $root);
        }

        $free = @disk_free_space($root);
        $pending = (int) DB::table(self::TABLE)->where('project_id', $p->id)->where('status', 'open')
            ->sum(DB::raw('total_bytes - received_bytes'));
        if ($free !== false && $total > (int) $free - $pending) {
            throw new VideoUploadRefused('no_room', __('The media folder has no room left for this file.'));
        }

        $id = (string) Str::uuid();
        $now = now();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'project_id' => $p->id, 'name' => mb_substr($name, 0, 200), 'total_bytes' => $total, 'received_bytes' => 0,
            'status' => 'open', 'created_by' => $me, 'created_at' => $now, 'updated_at' => $now,
        ]);

        return DB::table(self::TABLE)->where('id', $id)->first();
    }

    /** One upload of the person in this project, with its count made true to the bytes on disk. */
    public function find(User $user, string $projectId, string $uploadId): object
    {
        $p = $this->managed($user, $projectId);
        $row = $this->mine($user, $p, $uploadId);

        return $row->status === 'open' ? $this->settle($row, $this->root($p)) : $row;
    }

    /**
     * Adds one piece. $offset is the byte where the piece starts; it must be the byte the node
     * waits for. When the last piece arrives the size is checked and the recording becomes an item.
     *
     * @return array{upload: object, done: bool}
     */
    public function append(User $user, string $projectId, string $uploadId, string $chunkPath, int $offset): array
    {
        $p = $this->managed($user, $projectId);
        $row = $this->mine($user, $p, $uploadId);
        $size = is_file($chunkPath) ? (int) filesize($chunkPath) : 0;
        if ($size < 1) {
            throw new VideoUploadRefused('empty', __('This piece of the file is empty.'));
        }
        if ($size > $this->chunkBytes()) {
            throw new VideoUploadRefused('piece_too_big', __('This piece is larger than the box accepts.'), 413, ['chunk_bytes' => $this->chunkBytes()]);
        }
        if ($row->status !== 'open') {
            throw new VideoUploadRefused('closed', __('This upload is closed. Start it again.'), 409);
        }
        $root = $this->root($p);
        $part = $this->partPath($root, (string) $row->id);

        $handle = @fopen($part, 'c+b');
        if ($handle === false) {
            throw new VideoUploadRefused('disk', __('The box could not write the file.'), 500);
        }
        try {
            // One piece at a time for one file. The row is read again under the lock, so two
            // requests for the same byte cannot both write.
            flock($handle, LOCK_EX);
            $fresh = DB::table(self::TABLE)->where('id', $row->id)->first();
            if ($fresh === null || $fresh->status !== 'open') {
                throw new VideoUploadRefused('closed', __('This upload is closed. Start it again.'), 409);
            }
            $received = (int) $fresh->received_bytes;
            if ($offset !== $received) {
                throw new VideoUploadRefused('offset', __('The box waits for another part of the file.'), 409, ['received_bytes' => $received]);
            }
            if ($received + $size > (int) $fresh->total_bytes) {
                throw new VideoUploadRefused('too_long', __('The file is longer than its stated size.'), 422, ['received_bytes' => $received]);
            }
            // Cut the file back to the counted bytes, then add the piece. A piece that was half
            // written before a crash is dropped here.
            ftruncate($handle, $received);
            fseek($handle, $received);
            $source = fopen($chunkPath, 'rb');
            $copied = $source === false ? false : stream_copy_to_stream($source, $handle);
            if ($source !== false) {
                fclose($source);
            }
            fflush($handle);
            if ($copied !== $size) {
                ftruncate($handle, $received);
                throw new VideoUploadRefused('disk', __('The box could not write the file.'), 500);
            }
            $received += $size;
            DB::table(self::TABLE)->where('id', $fresh->id)->update(['received_bytes' => $received, 'updated_at' => now()]);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $fresh = DB::table(self::TABLE)->where('id', $row->id)->first();
        if ($received < (int) $fresh->total_bytes) {
            return ['upload' => $fresh, 'done' => false];
        }

        return ['upload' => $this->finish($user, $p, $fresh, $root), 'done' => true];
    }

    /** Stops an upload of the person and deletes the bytes that arrived. */
    public function stop(User $user, string $projectId, string $uploadId): void
    {
        $p = $this->managed($user, $projectId);
        $row = $this->mine($user, $p, $uploadId);
        $root = $this->folder->root(...ContentProjects::owner($p));
        $this->drop($row, $root);
    }

    /** @return array<string, mixed> one upload as the page reads it */
    public function view(object $row): array
    {
        return [
            'id' => (string) $row->id, 'name' => (string) $row->name, 'status' => (string) $row->status,
            'total_bytes' => (int) $row->total_bytes, 'received_bytes' => (int) $row->received_bytes,
            'item_id' => $row->item_id !== null ? (string) $row->item_id : null,
            'chunk_bytes' => $this->chunkBytes(),
        ];
    }

    // ── Inside ───────────────────────────────────────────────────────────────────────────────

    /** The project when the person changes it. A 404 refusal when the person does not see it. */
    private function managed(User $user, string $projectId): object
    {
        if (! $this->ready()) {
            throw new VideoUploadRefused('not_ready', __('This box needs a database update before that can be saved.'), 503);
        }
        $p = $this->projects->find($projectId);
        if ($p === null || ! $this->projects->sees((string) $user->getKey(), $p)) {
            throw new VideoUploadRefused('not_found', __('That project was not found.'), 404);
        }
        if (! $this->projects->manages($user, $p)) {
            throw new VideoUploadRefused('managers_only', __('Only the owner of the project changes it. For an organization that is an officer.'), 403);
        }

        return $p;
    }

    /** The upload row of this person in this project. A 404 refusal otherwise. */
    private function mine(User $user, object $p, string $uploadId): object
    {
        $row = Str::isUuid($uploadId) ? DB::table(self::TABLE)->where('id', $uploadId)->where('project_id', $p->id)
            ->where('created_by', (string) $user->getKey())->first() : null;
        if ($row === null) {
            throw new VideoUploadRefused('not_found', __('That upload was not found.'), 404);
        }

        return $row;
    }

    /** The owner's media folder of the project. A refusal when the owner has none. */
    private function root(object $p): string
    {
        [$ownerKind, $ownerId] = ContentProjects::owner($p);
        $root = $this->folder->root($ownerKind, $ownerId);
        if ($root === null) {
            throw new VideoUploadRefused('no_folder', $ownerKind === MediaOwnerFolder::PERSON
                ? __('Connect your media folder first. The files of a project are kept there.')
                : __('The files folder of the organization cannot be used on this box.'));
        }

        return $root;
    }

    /** The waiting file of one upload, inside the work folder of the owner. */
    private function partPath(string $root, string $uploadId): string
    {
        $path = $this->folder->target($root, MediaOwnerFolder::WORK.'/'.self::PARTS.'/'.$uploadId.'.part');
        if ($path === null) {
            throw new VideoUploadRefused('disk', __('The box could not write the file.'), 500);
        }

        return $path;
    }

    /** Makes the row agree with the bytes on disk. The smaller count wins, so no byte is counted that is not there. */
    private function settle(object $row, string $root): object
    {
        $part = $this->partPath($root, (string) $row->id);
        clearstatcache(true, $part);
        $onDisk = is_file($part) ? (int) filesize($part) : 0;
        $received = min((int) $row->received_bytes, $onDisk);
        if ($received !== (int) $row->received_bytes) {
            DB::table(self::TABLE)->where('id', $row->id)->update(['received_bytes' => $received, 'updated_at' => now()]);
        }

        return DB::table(self::TABLE)->where('id', $row->id)->first();
    }

    /** Marks an open upload stopped and deletes its waiting file. */
    private function drop(object $row, ?string $root): void
    {
        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'open')->update(['status' => 'stopped', 'updated_at' => now()]);
        if ($root === null) {
            return;
        }
        $part = $this->folder->resolve($root, MediaOwnerFolder::WORK.'/'.self::PARTS.'/'.$row->id.'.part');
        if ($part !== null && is_file($part)) {
            @unlink($part);
        }
    }

    /** Stops a few uploads of this project that got no new piece for a long time. */
    private function clearStale(object $p, string $root): void
    {
        $hours = max(1, (int) config('cga.media_local.upload.stale_hours', 48));
        $old = DB::table(self::TABLE)->where('project_id', $p->id)->where('status', 'open')
            ->where('updated_at', '<', now()->subHours($hours))->limit(self::STALE_BATCH)->get();
        foreach ($old as $row) {
            $this->drop($row, $root);
        }
    }

    /**
     * The last piece arrived. The whole size is checked, the file moves to the project folder and
     * becomes a recording item of the project.
     */
    private function finish(User $user, object $p, object $row, string $root): object
    {
        $part = $this->partPath($root, (string) $row->id);
        clearstatcache(true, $part);
        if (! is_file($part) || (int) filesize($part) !== (int) $row->total_bytes) {
            $this->drop($row, $root);

            throw new VideoUploadRefused('broken', __('The file did not arrive whole. Send it again.'), 409);
        }
        $name = (string) $row->name;
        $target = $this->folder->target($root, $p->folder.'/Recordings/'.$name);
        if ($target !== null && file_exists($target)) {
            $other = pathinfo($name, PATHINFO_FILENAME).' '.Str::lower(Str::random(4)).'.'.pathinfo($name, PATHINFO_EXTENSION);
            $target = $this->folder->target($root, $p->folder.'/Recordings/'.$other);
        }
        if ($target === null || file_exists($target) || ! $this->moveInto($part, $target)) {
            $this->drop($row, $root);

            throw new VideoUploadRefused('disk', __('The file cannot be saved in the project folder.'), 500);
        }
        $rel = $this->folder->relative($root, $target);
        if ($rel === null) {
            @unlink($target);
            $this->drop($row, $root);

            throw new VideoUploadRefused('disk', __('The file cannot be saved in the project folder.'), 500);
        }
        $problem = $this->projects->addUploadedRecording($user, $p, basename($target), $rel, (int) $row->total_bytes);
        if ($problem !== null) {
            throw new VideoUploadRefused('item', $problem);
        }
        $itemId = DB::table(ContentProjects::ITEMS)->where('project_id', $p->id)->where('path', $rel)->where('kind', 'recording')
            ->whereNull('deleted_at')->orderByDesc('created_at')->value('id');
        DB::table(self::TABLE)->where('id', $row->id)->update([
            'status' => 'done', 'item_id' => $itemId !== null ? (string) $itemId : null, 'received_bytes' => (int) $row->total_bytes, 'updated_at' => now(),
        ]);

        return DB::table(self::TABLE)->where('id', $row->id)->first();
    }

    /** Moves a finished file to its place. A copy is the fallback across disks. */
    private function moveInto(string $from, string $to): bool
    {
        if (@rename($from, $to)) {
            return true;
        }
        if (@copy($from, $to)) {
            @unlink($from);

            return true;
        }

        return false;
    }
}
