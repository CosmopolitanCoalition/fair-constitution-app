<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Recording\Transcript;
use App\Services\Media\Recording\TrimPlan;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;

/**
 * Lane raw-recording (W-0635). A trimmed master: the recording without the lines the owner
 * accepted for removal (TrimPlan), as one H.264 and AAC file in MP4.
 *
 *   step 0        reads the accepted removals, the transcript and the length of the recording,
 *                 and cuts the kept parts into pieces of the worker's piece length.
 *   step 1 .. n   ffmpeg makes piece i in the work folder.
 *   step n + 1    the pieces are joined and the master moves into the project folder. It becomes
 *                 an item of the project. Its facts keep the kept parts, so the captions can move
 *                 their times to match.
 *
 * The removals are read once, at step 0, so a change to them during the job does not change it.
 *
 * Input: ['item_id' => the accepted list of repeated lines (a "takes" item), 'prepare' => bool].
 */
class TrimJob extends RecordingKind
{
    public const KEY = 'rec_trim';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Make a trimmed master');
    }

    public function programs(): array
    {
        return ['ffmpeg', 'ffprobe'];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $item = self::itemFor($projectId, $input['item_id'] ?? '', ['takes'], __('Find the repeated lines of a transcript first.'));
        if (is_string($item)) {
            return $item;
        }
        $facts = self::facts($item);
        if (empty($facts['accepted'])) {
            return __('Accept the lines to remove first.');
        }
        $recording = self::itemFor($projectId, $facts['recording_item_id'] ?? '', ['recording', 'cut', 'master'], __('The recording of this transcript is no longer in the project.'));
        if (is_string($recording)) {
            return $recording;
        }

        return ['item_id' => (string) $item->id, 'prepare' => ! empty($input['prepare'])];
    }

    public function firstTotal(array $input): int
    {
        return 2;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $takes = $this->needItem($ctx, 'item_id', __('The list of repeated lines was removed from the project.'));
        $facts = self::facts($takes);
        $recording = $ctx->item((string) ($facts['recording_item_id'] ?? ''));
        if ($recording === null) {
            throw new MediaStepFailed(__('The recording was removed from the project.'));
        }
        $source = $this->needFile($ctx, $recording);
        if ($ctx->index === 0) {
            return $this->plan($ctx, $source, $facts);
        }
        $pieces = $ctx->resume['pieces'] ?? [];
        if (! is_array($pieces) || $pieces === []) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new job.'));
        }
        if ($ctx->index <= count($pieces)) {
            [$start, $length] = $pieces[$ctx->index - 1];
            $name = sprintf('piece-%05d.mp4', $ctx->index);
            $temp = $ctx->workFile($name.'.part');
            $ctx->runOk([
                'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-ss', (string) $start, '-t', (string) $length, '-i', $source,
                '-map', '0:v:0?', '-map', '0:a:0?',
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '20', '-pix_fmt', 'yuv420p',
                '-c:a', 'aac', '-b:a', '160k',
                '-threads', (string) max(1, $ctx->threads),
                '-f', 'mp4', $temp,
            ], __('A piece of the trimmed master could not be made.'));
            $this->settle($temp, $ctx->workFile($name), __('A piece of the trimmed master could not be saved.'));

            return new MediaStepResult($ctx->resume);
        }

        $names = [];
        for ($i = 1; $i <= count($pieces); $i++) {
            $names[] = sprintf('piece-%05d.mp4', $i);
        }
        $temp = $ctx->workFile('trimmed.mp4.part');
        $this->joinPieces($ctx, $names, $temp, __('The pieces of the trimmed master could not be joined.'));
        $name = self::base($recording).' trimmed master.mp4';
        $rel = $this->place($ctx, $temp, 'Masters', $name);
        $kept = $ctx->resume['kept'] ?? [];
        $seconds = 0.0;
        foreach ($kept as [$a, $b]) {
            $seconds += (float) $b - (float) $a;
        }

        return new MediaStepResult($ctx->resume, null, [[
            'kind' => 'master', 'name' => $name, 'path' => $rel, 'source_item_id' => (string) $recording->id,
            'bytes' => (int) @filesize((string) $ctx->file($rel)),
            'facts' => [
                'trimmed' => true, 'seconds' => round($seconds, 3), 'kept' => $kept, 'removals' => $ctx->resume['removals'] ?? [],
                'takes_item_id' => (string) $takes->id, 'transcript_item_id' => $facts['transcript_item_id'] ?? null,
                'recording_item_id' => (string) $recording->id, 'prepare' => ! empty($ctx->input['prepare']),
            ],
        ]], true);
    }

    /** Step 0: the kept parts of the recording, and the pieces that make them. */
    private function plan(MediaStepContext $ctx, string $source, array $facts): MediaStepResult
    {
        $transcript = $ctx->item((string) ($facts['transcript_item_id'] ?? ''));
        $path = $transcript !== null ? $ctx->file((string) $transcript->path) : null;
        $doc = $path !== null ? Transcript::read($path) : null;
        if ($doc === null) {
            throw new MediaStepFailed(__('The transcript of this recording cannot be read.'));
        }
        $removals = array_values(array_map('intval', (array) ($facts['removals'] ?? [])));
        $seconds = $this->probe($ctx, $source);
        $kept = TrimPlan::keptRanges($doc['segments'], $removals, $seconds);
        $pieces = TrimPlan::pieces($kept, $ctx->segment);
        if ($pieces === []) {
            throw new MediaStepFailed(__('Nothing of the recording is left after these cuts.'));
        }

        // Step 0, one step for each piece, then the join.
        return new MediaStepResult(['seconds' => $seconds, 'kept' => $kept, 'pieces' => $pieces, 'removals' => $removals], count($pieces) + 2);
    }
}
