<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;

/**
 * Lane raw-recording (W-0635). An audio file (AAC in an .m4a file) from a recording or a master.
 *
 *   step 0        ffprobe reads the length. The number of pieces follows from it.
 *   step 1 .. n   ffmpeg takes the sound of piece i into the work folder.
 *   step n + 1    the pieces are joined and the audio file moves into the project folder.
 *
 * Input: ['item_id' => a recording, cut or master of the project, 'prepare' => bool].
 */
class AudioJob extends RecordingKind
{
    public const KEY = 'rec_audio';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Make an audio file');
    }

    public function programs(): array
    {
        return ['ffmpeg', 'ffprobe'];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $item = self::itemFor($projectId, $input['item_id'] ?? '', ['recording', 'cut', 'master'], __('Choose a recording or a master of the project first.'));
        if (is_string($item)) {
            return $item;
        }

        return ['item_id' => (string) $item->id, 'prepare' => ! empty($input['prepare'])];
    }

    public function firstTotal(array $input): int
    {
        return 2;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $this->needItem($ctx, 'item_id', __('The recording was removed from the project.'));
        $source = $this->needFile($ctx, $item);
        if ($ctx->index === 0) {
            $seconds = $this->probe($ctx, $source);
            $piece = max(1, $ctx->segment);
            $pieces = max(1, (int) ceil($seconds / $piece));

            return new MediaStepResult(['seconds' => $seconds, 'piece' => $piece, 'pieces' => $pieces], $pieces + 2);
        }
        $pieces = (int) ($ctx->resume['pieces'] ?? 0);
        if ($pieces < 1) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new job for this recording.'));
        }
        if ($ctx->index <= $pieces) {
            $piece = (int) ($ctx->resume['piece'] ?? $ctx->segment);
            $name = sprintf('sound-%05d.m4a', $ctx->index);
            $temp = $ctx->workFile($name.'.part');
            $ctx->runOk([
                'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-ss', (string) (($ctx->index - 1) * $piece), '-t', (string) $piece, '-i', $source,
                '-vn', '-map', '0:a:0', '-c:a', 'aac', '-b:a', '160k',
                '-threads', (string) max(1, $ctx->threads),
                '-f', 'mp4', $temp,
            ], __('The sound of the recording could not be read. The file may have no sound.'));
            $this->settle($temp, $ctx->workFile($name), __('A piece of the audio file could not be saved.'));

            return new MediaStepResult($ctx->resume);
        }

        $names = [];
        for ($i = 1; $i <= $pieces; $i++) {
            $names[] = sprintf('sound-%05d.m4a', $i);
        }
        $temp = $ctx->workFile('audio.m4a.part');
        $this->joinPieces($ctx, $names, $temp, __('The pieces of the audio file could not be joined.'));
        $name = self::base($item).' audio.m4a';
        $rel = $this->place($ctx, $temp, 'Audio', $name);

        return new MediaStepResult($ctx->resume, null, [[
            'kind' => 'audio', 'name' => $name, 'path' => $rel, 'source_item_id' => (string) $item->id,
            'bytes' => (int) @filesize((string) $ctx->file($rel)),
            'facts' => ['seconds' => $ctx->resume['seconds'] ?? null, 'prepare' => ! empty($ctx->input['prepare'])],
        ]], true);
    }
}
