<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Recording\LastTake;
use App\Services\Media\Recording\Transcript;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;

/**
 * Lane raw-recording (W-0635). Finds the lines said again in a transcript and proposes to keep
 * the last take of each (LastTake). Nothing is cut here. The proposal becomes an item of the
 * project. The owner reads it, accepts it or changes it, and only then a trimmed master is made.
 *
 * One step: it reads the transcript text and times, so it runs no program.
 *
 * Input: ['item_id' => a transcript of the project, 'window' => seconds after a line in which a
 * repeat is looked for, 'prepare' => true when the job is part of "Prepare this recording"].
 * The window comes from CGA_MEDIA_TAKE_WINDOW_SECONDS when the input has none (default 60).
 */
class TakesJob extends RecordingKind
{
    public const KEY = 'rec_takes';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Find repeated lines');
    }

    public function programs(): array
    {
        return [];
    }

    public static function defaultWindow(): float
    {
        $set = \App\Services\Media\Worker\MediaWorkerEnv::get('CGA_MEDIA_TAKE_WINDOW_SECONDS');

        return is_numeric($set) && (float) $set > 0 ? (float) $set : 60.0;
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $item = self::itemFor($projectId, $input['item_id'] ?? '', ['transcript'], __('Choose a transcript of the project first.'));
        if (is_string($item)) {
            return $item;
        }
        $window = is_numeric($input['window'] ?? null) ? (float) $input['window'] : self::defaultWindow();
        if ($window < 1 || $window > 3600) {
            return __('The time to look for a repeat is from 1 second to 1 hour.');
        }

        return ['item_id' => (string) $item->id, 'window' => $window, 'prepare' => ! empty($input['prepare'])];
    }

    public function firstTotal(array $input): int
    {
        return 1;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $item = $this->needItem($ctx, 'item_id', __('The transcript was removed from the project.'));
        $doc = Transcript::read($this->needFile($ctx, $item));
        if ($doc === null) {
            throw new MediaStepFailed(__('The transcript file cannot be read.'));
        }
        $window = (float) ($ctx->input['window'] ?? self::defaultWindow());
        $repeats = LastTake::propose($doc['segments'], $window);
        $lines = [];
        foreach ($doc['segments'] as $s) {
            $lines[] = $s + (isset($repeats[$s['i']]) ? ['repeat_of' => $repeats[$s['i']]] : []);
        }
        $proposed = array_map('intval', array_keys($repeats));
        $base = preg_replace('/ transcript$/', '', self::base($item, 'transcript'));
        $name = $base.' takes.json';
        [$full] = $this->projectTarget($ctx, 'Transcripts', $name);
        $doc = ['version' => 1, 'transcript_item_id' => (string) $item->id, 'window' => $window, 'proposed' => $proposed, 'segments' => $lines];
        if (! Transcript::write($full, (string) json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE))) {
            throw new MediaStepFailed(__('The list of repeated lines could not be saved in the project folder.'));
        }
        $facts = self::facts($item);

        return new MediaStepResult([], null, [[
            'kind' => 'takes', 'name' => $name, 'path' => (string) $ctx->relative($full), 'source_item_id' => (string) $item->id,
            'bytes' => (int) @filesize($full),
            'facts' => [
                'transcript_item_id' => (string) $item->id,
                'recording_item_id' => $facts['recording_item_id'] ?? ($item->source_item_id !== null ? (string) $item->source_item_id : null),
                'proposed' => $proposed, 'removals' => $proposed, 'accepted' => false,
                'prepare' => ! empty($ctx->input['prepare']),
            ],
        ]], true);
    }
}
