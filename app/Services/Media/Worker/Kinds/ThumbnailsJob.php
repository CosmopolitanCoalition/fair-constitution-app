<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;

/**
 * Lane raw-recording (W-0635). Still pictures (JPEG) taken at points spread over a recording.
 *
 *   step 0        ffprobe reads the length.
 *   step 1 .. n   ffmpeg takes picture i at the middle of part i of n equal parts, and the picture
 *                 moves into the project folder at once. Each picture is an item of the project.
 *
 * Input: ['item_id' => a recording, cut or master of the project, 'count' => 1 to 24, default 6,
 * 'prepare' => bool].
 */
class ThumbnailsJob extends RecordingKind
{
    public const KEY = 'rec_thumbs';

    public const DEFAULT_COUNT = 6;

    public const MAX_COUNT = 24;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Make thumbnails');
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
        $count = is_numeric($input['count'] ?? null) ? (int) $input['count'] : self::DEFAULT_COUNT;
        if ($count < 1 || $count > self::MAX_COUNT) {
            return trans_choice('{1} Choose from 1 to :max_count picture.|[2,*] Choose from 1 to :max_count pictures.', self::MAX_COUNT, ['max_count' => self::MAX_COUNT]);
        }

        return ['item_id' => (string) $item->id, 'count' => $count, 'prepare' => ! empty($input['prepare'])];
    }

    public function firstTotal(array $input): int
    {
        return 1 + max(1, (int) ($input['count'] ?? self::DEFAULT_COUNT));
    }

    /** The second of picture $i (from 1) of $count on a recording of $seconds seconds. */
    public static function at(int $i, int $count, float $seconds): float
    {
        return round($seconds * ($i - 0.5) / max(1, $count), 3);
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $this->needItem($ctx, 'item_id', __('The recording was removed from the project.'));
        $source = $this->needFile($ctx, $item);
        $count = max(1, (int) ($ctx->input['count'] ?? self::DEFAULT_COUNT));
        if ($ctx->index === 0) {
            return new MediaStepResult(['seconds' => $this->probe($ctx, $source)], $count + 1);
        }
        $seconds = (float) ($ctx->resume['seconds'] ?? 0);
        if ($seconds <= 0) {
            throw new MediaStepFailed(__('The job lost its plan. Start a new job for this recording.'));
        }
        $i = $ctx->index;
        $at = self::at($i, $count, $seconds);
        $temp = $ctx->workFile(sprintf('picture-%02d.jpg.part', $i));
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-ss', (string) $at, '-i', $source, '-map', '0:v:0', '-frames:v', '1',
            '-vf', 'scale=640:-2', '-q:v', '3', '-update', '1', '-f', 'image2', '-c:v', 'mjpeg',
            '-threads', (string) max(1, $ctx->threads), $temp,
        ], __('A picture could not be taken. The recording may have no picture.'));
        $name = self::base($item).sprintf(' %02d.jpg', $i);
        $rel = $this->place($ctx, $temp, 'Thumbnails', $name);

        return new MediaStepResult($ctx->resume, null, [[
            'kind' => 'thumbnail', 'name' => $name, 'path' => $rel, 'source_item_id' => (string) $item->id,
            'bytes' => (int) @filesize((string) $ctx->file($rel)), 'facts' => ['at' => $at],
        ]], $i >= $count);
    }
}
