<?php

namespace App\Services\Media\Play;

use App\Services\Media\Worker\MediaOwnerFolder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane player-gaps (W-0745). The play cache of one owner: the browser-playable copies the media
 * worker made, in one folder inside the owner's media folder.
 *
 * The cache has a size limit. When it is past the limit, the copy played longest ago is removed
 * first, until the cache fits. The copy just made is never removed by its own trim.
 *
 * The limit is derived from the disk that holds the owner's folder: a share of its size.
 * Env overrides, read at the moment of the question:
 *   CGA_MEDIA_PLAY_CACHE_MB     the limit in MB. It wins over the share.
 *   CGA_MEDIA_PLAY_CACHE_SHARE  the share of the disk, from 0.01 to 0.9. Default 0.1.
 */
class PlayCopyCache
{
    public const TABLE = 'media_play_files';

    /** The cache folder, relative to the owner's media folder. The library page hides folders that start with a dot. */
    public const FOLDER = MediaOwnerFolder::WORK.'/play-copies';

    /** The most copies one trim reads. */
    private const LIMIT_ROWS = 2000;

    public function __construct(private readonly MediaOwnerFolder $folder) {}

    public function ready(): bool
    {
        try {
            return Schema::hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The path of the copy of one ledger row, relative to the owner's folder. */
    public static function relPath(string $rowId): string
    {
        return self::FOLDER.'/'.$rowId.'.mp4';
    }

    /** The real path of a copy that exists, or null. */
    public function file(string $root, string $rowId): ?string
    {
        if (! Str::isUuid($rowId)) {
            return null;
        }
        $path = $this->folder->resolve($root, self::relPath($rowId));

        return $path !== null && is_file($path) ? $path : null;
    }

    /** The size limit of the cache in bytes, for the disk that holds this folder. */
    public function limitBytes(string $root): int
    {
        $mb = \App\Services\Media\Worker\MediaWorkerEnv::get('CGA_MEDIA_PLAY_CACHE_MB');
        if (is_numeric($mb) && (int) $mb > 0) {
            return (int) $mb * 1048576;
        }
        $share = (float) (\App\Services\Media\Worker\MediaWorkerEnv::get('CGA_MEDIA_PLAY_CACHE_SHARE') ?: 0.1);
        $share = $share >= 0.01 && $share <= 0.9 ? $share : 0.1;
        $disk = @disk_total_space($root);

        return $disk === false ? 0 : (int) floor($disk * $share);
    }

    /**
     * Removes the copies played longest ago until the cache of the owner fits its limit.
     * Returns the ids of the rows whose copy was removed.
     *
     * @return list<string>
     */
    public function trim(string $ownerKind, string $ownerId, string $root, ?int $limit = null, ?string $keepId = null): array
    {
        if (! $this->ready()) {
            return [];
        }
        $limit ??= $this->limitBytes($root);
        $rows = DB::table(self::TABLE)->where('owner_kind', $ownerKind)->where('owner_id', $ownerId)->whereNotNull('copy_ready_at')
            ->orderBy('last_used_at')->orderBy('copy_ready_at')->limit(self::LIMIT_ROWS)->get(['id', 'copy_bytes']);
        $sizes = [];
        $total = 0;
        foreach ($rows as $row) {
            $file = $this->file($root, (string) $row->id);
            $sizes[(string) $row->id] = $file !== null ? (int) @filesize($file) : 0;
            $total += $sizes[(string) $row->id];
        }
        $removed = [];
        foreach ($rows as $row) {
            if ($total <= $limit) {
                break;
            }
            $id = (string) $row->id;
            if ($id === $keepId) {
                continue;
            }
            $this->drop($root, $id);
            $total -= $sizes[$id];
            $removed[] = $id;
        }

        return $removed;
    }

    /** Removes the copy of one row and clears the copy facts on the row. */
    public function drop(string $root, string $rowId): void
    {
        $file = $this->file($root, $rowId);
        if ($file !== null) {
            @unlink($file);
        }
        if ($this->ready()) {
            DB::table(self::TABLE)->where('id', $rowId)->update(['copy_bytes' => null, 'copy_ready_at' => null, 'updated_at' => now()]);
        }
    }
}
