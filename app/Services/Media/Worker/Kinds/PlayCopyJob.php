<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Play\PlayCopyCache;
use App\Services\Media\Worker\MediaJobKind;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane player-gaps (W-0745). Makes a browser-playable copy of one library file that the browser
 * cannot play as it is, for example an AVI file, a WMV file or a film with AC3 sound.
 * The copy is MP4 with H.264 video and AAC sound. It goes into the owner's play cache folder.
 *
 * The work is cut into bounded steps, like a master:
 *   step 0        ffprobe reads the length of the file. The number of pieces follows from it.
 *   step 1 .. n   ffmpeg makes piece i from its part of the file, in the work folder.
 *   step n + 1    ffmpeg joins the pieces without coding them again. The copy moves into the
 *                 play cache, the ledger row records it, and the cache is trimmed to its limit.
 *
 * A repeat of a step writes the same piece again, so a step that was cut short is safe to run again.
 *
 * Input: ['row_id' => the id of the media_play_files row of the file]. The row must belong to
 * the owner of the job.
 */
class PlayCopyJob implements MediaJobKind
{
    public function __construct(private readonly PlayCopyCache $cache) {}

    public function label(): string
    {
        return __('Make a copy the browser can play');
    }

    public function programs(): array
    {
        return ['ffmpeg', 'ffprobe'];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        // A copy is started by the player when a person opens a file, never from a content project.
        if ($projectId !== null) {
            return __('A copy for the player starts when you open the file in the media library.');
        }
        $rowId = (string) ($input['row_id'] ?? '');
        if (! Str::isUuid($rowId) || ! $this->cache->ready() || ! DB::table(PlayCopyCache::TABLE)->where('id', $rowId)->exists()) {
            return __('That file is not known in the library.');
        }

        return ['row_id' => $rowId];
    }

    public function firstTotal(array $input): int
    {
        // The length is not known before step 0 reads it.
        return 2;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $row = DB::table(PlayCopyCache::TABLE)->where('id', (string) ($ctx->input['row_id'] ?? ''))
            ->where('owner_kind', (string) $ctx->job->owner_kind)->where('owner_id', (string) $ctx->job->owner_id)->first();
        if ($row === null) {
            throw new MediaStepFailed(__('The file is no longer in the library.'));
        }
        $source = $ctx->file((string) $row->path);
        if ($source === null) {
            throw new MediaStepFailed(__('The file is no longer in the media folder.'));
        }

        if ($ctx->index === 0) {
            return $this->probe($ctx, $source);
        }
        $pieces = (int) ($ctx->resume['pieces'] ?? 0);
        if ($pieces < 1) {
            throw new MediaStepFailed(__('The job lost its plan. Open the file again to start a new copy.'));
        }
        if ($ctx->index <= $pieces) {
            return $this->piece($ctx, $source, $ctx->index);
        }

        return $this->join($ctx, $row, $pieces);
    }

    /** Step 0: the length of the file, and from it the number of pieces. */
    private function probe(MediaStepContext $ctx, string $source): MediaStepResult
    {
        $result = $ctx->runOk(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $source],
            __('The length of the file could not be read. The file may be damaged.'));
        $seconds = (float) trim(strtok($result->output, "\n") ?: '');
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new MediaStepFailed(__('The length of the file could not be read. The file may be damaged.'), $result->tail);
        }
        $piece = max(1, $ctx->segment);
        $pieces = max(1, (int) ceil($seconds / $piece));

        // Step 0, then one step for each piece, then the join.
        return new MediaStepResult(['seconds' => $seconds, 'piece' => $piece, 'pieces' => $pieces], $pieces + 2);
    }

    /** Step i: piece i of the file, coded on its own. */
    private function piece(MediaStepContext $ctx, string $source, int $i): MediaStepResult
    {
        $piece = (int) ($ctx->resume['piece'] ?? $ctx->segment);
        $start = ($i - 1) * $piece;
        $name = sprintf('piece-%05d.mp4', $i);
        $temp = $ctx->workFile($name.'.part');
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-ss', (string) $start, '-t', (string) $piece, '-i', $source,
            '-map', '0:v:0?', '-map', '0:a:0?',
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '22', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '160k', '-ac', '2',
            '-threads', (string) max(1, $ctx->threads),
            '-f', 'mp4', $temp,
        ], __('A piece of the copy could not be made.'));
        if (! is_file($temp)) {
            throw new MediaStepFailed(__('A piece of the copy could not be made.'));
        }
        $final = $ctx->workFile($name);
        @unlink($final);
        if (! @rename($temp, $final)) {
            throw new MediaStepFailed(__('A piece of the copy could not be saved.'));
        }

        return new MediaStepResult($ctx->resume);
    }

    /** The last step: the pieces joined into the copy, which moves into the play cache. */
    private function join(MediaStepContext $ctx, object $row, int $pieces): MediaStepResult
    {
        $lines = [];
        for ($i = 1; $i <= $pieces; $i++) {
            $name = sprintf('piece-%05d.mp4', $i);
            if (! is_file($ctx->workFile($name))) {
                throw new MediaStepFailed(__('A piece of the copy is missing. Open the file again to start a new copy.'));
            }
            $lines[] = "file '".$name."'";
        }
        $list = $ctx->workFile('pieces.txt');
        file_put_contents($list, implode("\n", $lines)."\n");
        $temp = $ctx->workFile('copy.mp4.part');
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'concat', '-safe', '0', '-i', $list, '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $temp,
        ], __('The pieces of the copy could not be joined.'));
        if (! is_file($temp)) {
            throw new MediaStepFailed(__('The pieces of the copy could not be joined.'));
        }

        $target = $ctx->target(PlayCopyCache::relPath((string) $row->id));
        if ($target === null) {
            throw new MediaStepFailed(__('The copy cannot be saved in the play cache folder.'));
        }
        @unlink($target);
        if (! @rename($temp, $target)) {
            throw new MediaStepFailed(__('The copy could not be moved into the play cache folder.'));
        }
        $now = now();
        DB::table(PlayCopyCache::TABLE)->where('id', $row->id)->update([
            'copy_bytes' => (int) @filesize($target), 'copy_ready_at' => $now, 'last_used_at' => $now, 'updated_at' => $now,
        ]);
        // The cache keeps to its limit. The copy just made stays.
        $this->cache->trim((string) $ctx->job->owner_kind, (string) $ctx->job->owner_id, $ctx->root, null, (string) $row->id);

        return new MediaStepResult($ctx->resume, null, [], true);
    }
}
