<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Worker\MediaJobKind;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane media-worker (W-0633, W-0634). Makes a master from one recording of a project: one even,
 * widely playable video file (H.264 video and AAC sound in MP4).
 *
 * The work is cut into bounded steps:
 *   step 0        ffprobe reads the length of the recording. The number of pieces follows from it.
 *   step 1 .. n   ffmpeg makes piece i from its part of the recording, in the work folder.
 *   step n + 1    ffmpeg joins the pieces without coding them again, and the master moves into
 *                 the project folder. It becomes an item of the project.
 *
 * The piece length and the threads come from MediaWorkerSizing. A repeat of a step writes the
 * same piece again, so a step that was cut short is safe to run again.
 *
 * Input: ['item_id' => the id of a recording item of the job's project].
 */
class MasterJob implements MediaJobKind
{
    public function label(): string
    {
        return __('Make a master');
    }

    public function programs(): array
    {
        return ['ffmpeg', 'ffprobe'];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $itemId = (string) ($input['item_id'] ?? '');
        if ($projectId === null || ! Str::isUuid($itemId)) {
            return __('Choose a recording of the project first.');
        }
        $item = DB::table('media_project_items')->where('id', $itemId)->where('project_id', $projectId)->whereNull('deleted_at')->first(['id', 'kind']);
        if ($item === null) {
            return __('That recording is not in this project.');
        }
        if (! in_array($item->kind, ['recording', 'cut'], true)) {
            return __('A master is made from a recording.');
        }

        return ['item_id' => $itemId];
    }

    public function firstTotal(array $input): int
    {
        // The length is not known before step 0 reads it.
        return 2;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $ctx->item((string) ($ctx->input['item_id'] ?? ''));
        if ($item === null) {
            throw new MediaStepFailed(__('The recording was removed from the project.'));
        }
        $source = $ctx->file((string) $item->path);
        if ($source === null) {
            throw new MediaStepFailed(__('The recording file is no longer in the media folder.'));
        }

        if ($ctx->index === 0) {
            return $this->probe($ctx, $source);
        }
        $pieces = (int) ($ctx->resume['pieces'] ?? 0);
        if ($pieces < 1) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new job for this recording.'));
        }
        if ($ctx->index <= $pieces) {
            return $this->piece($ctx, $source, $ctx->index);
        }

        return $this->join($ctx, $item, $pieces);
    }

    /** Step 0: the length of the recording, and from it the number of pieces. */
    private function probe(MediaStepContext $ctx, string $source): MediaStepResult
    {
        $result = $ctx->runOk(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $source],
            __('The length of the recording could not be read. The file may not be a sound or video file.'));
        $seconds = (float) trim(strtok($result->output, "\n") ?: '');
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new MediaStepFailed(__('The length of the recording could not be read. The file may not be a sound or video file.'), $result->tail);
        }
        $piece = max(1, $ctx->segment);
        $pieces = max(1, (int) ceil($seconds / $piece));

        // Step 0, then one step for each piece, then the join.
        return new MediaStepResult(['seconds' => $seconds, 'piece' => $piece, 'pieces' => $pieces], $pieces + 2);
    }

    /** Step i: piece i of the recording, coded on its own. */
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
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '160k',
            '-threads', (string) max(1, $ctx->threads),
            '-f', 'mp4', $temp,
        ], __('A piece of the master could not be made.'));
        if (! is_file($temp)) {
            throw new MediaStepFailed(__('A piece of the master could not be made.'));
        }
        $final = $ctx->workFile($name);
        @unlink($final);
        if (! @rename($temp, $final)) {
            throw new MediaStepFailed(__('A piece of the master could not be saved.'));
        }

        return new MediaStepResult($ctx->resume);
    }

    /** The last step: the pieces joined into the master, which moves into the project folder. */
    private function join(MediaStepContext $ctx, object $item, int $pieces): MediaStepResult
    {
        $lines = [];
        for ($i = 1; $i <= $pieces; $i++) {
            $name = sprintf('piece-%05d.mp4', $i);
            if (! is_file($ctx->workFile($name))) {
                throw new MediaStepFailed(__('A piece of the master is missing. Start a new job for this recording.'));
            }
            $lines[] = "file '".$name."'";
        }
        $list = $ctx->workFile('pieces.txt');
        file_put_contents($list, implode("\n", $lines)."\n");
        $temp = $ctx->workFile('master.mp4.part');
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'concat', '-safe', '0', '-i', $list, '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $temp,
        ], __('The pieces of the master could not be joined.'));
        if (! is_file($temp)) {
            throw new MediaStepFailed(__('The pieces of the master could not be joined.'));
        }

        $folder = (string) (DB::table('media_projects')->where('id', $ctx->job->project_id)->value('folder') ?? '');
        $base = MediaOwnerFolder::safeName(pathinfo((string) $item->name, PATHINFO_FILENAME), 'recording');
        $rel = ($folder !== '' ? $folder : MediaOwnerFolder::PROJECTS.'/'.$ctx->job->project_id).'/Masters/'.$base.' master.mp4';
        $target = $ctx->target($rel);
        if ($target === null) {
            throw new MediaStepFailed(__('The master cannot be saved in the project folder.'));
        }
        @unlink($target);
        if (! @rename($temp, $target)) {
            throw new MediaStepFailed(__('The master could not be moved into the project folder.'));
        }

        return new MediaStepResult($ctx->resume, null, [[
            'kind' => 'master', 'name' => $base.' master.mp4', 'path' => (string) ($ctx->relative($target) ?? $rel),
            'source_item_id' => (string) $item->id, 'bytes' => (int) @filesize($target),
            'facts' => ['seconds' => $ctx->resume['seconds'] ?? null],
        ]], true);
    }
}
