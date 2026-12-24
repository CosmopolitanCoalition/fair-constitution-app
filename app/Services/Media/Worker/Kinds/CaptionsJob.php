<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Recording\Transcript;
use App\Services\Media\Recording\TrimPlan;
use App\Services\Media\Recording\WebVtt;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use App\Services\Media\Worker\MediaStepResult;

/**
 * Lane raw-recording (W-0635). A caption file (WebVTT) from a transcript.
 *
 * With a trimmed master, the lines removed from the master are left out, and the times of the
 * other lines move to where they fall on the trimmed master (TrimPlan::cues). Without one, the
 * times stay as they are on the recording.
 *
 * One step: it reads text and times only, so it runs no program.
 *
 * Input: ['item_id' => a transcript of the project, 'master_item_id' => a trimmed master made
 * from that transcript or null, 'prepare' => bool].
 */
class CaptionsJob extends RecordingKind
{
    public const KEY = 'rec_captions';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return __('Make a caption file');
    }

    public function programs(): array
    {
        return [];
    }

    public function prepare(array $input, ?string $projectId): array|string
    {
        $item = self::itemFor($projectId, $input['item_id'] ?? '', ['transcript'], __('Choose a transcript of the project first.'));
        if (is_string($item)) {
            return $item;
        }
        $masterId = null;
        if (! empty($input['master_item_id'])) {
            $master = self::itemFor($projectId, $input['master_item_id'], ['master'], __('Choose a trimmed master of the project.'));
            if (is_string($master)) {
                return $master;
            }
            $facts = self::facts($master);
            if (empty($facts['trimmed']) || (string) ($facts['transcript_item_id'] ?? '') !== (string) $item->id) {
                return __('That master was not trimmed from this transcript.');
            }
            $masterId = (string) $master->id;
        }

        return ['item_id' => (string) $item->id, 'master_item_id' => $masterId, 'prepare' => ! empty($input['prepare'])];
    }

    public function firstTotal(array $input): int
    {
        return 1;
    }

    public function step(MediaStepContext $ctx): MediaStepResult
    {
        $transcript = $this->needItem($ctx, 'item_id', __('The transcript was removed from the project.'));
        $doc = Transcript::read($this->needFile($ctx, $transcript));
        if ($doc === null) {
            throw new MediaStepFailed(__('The transcript file cannot be read.'));
        }
        $master = null;
        $kept = null;
        $removals = [];
        if (! empty($ctx->input['master_item_id'])) {
            $master = $this->needItem($ctx, 'master_item_id', __('The trimmed master was removed from the project.'));
            $facts = self::facts($master);
            $kept = array_values(array_map(fn ($r) => [(float) $r[0], (float) $r[1]], (array) ($facts['kept'] ?? [])));
            $removals = array_values(array_map('intval', (array) ($facts['removals'] ?? [])));
        }
        $cues = TrimPlan::cues($doc['segments'], $removals, $kept);
        $from = $master ?? $ctx->item((string) ($transcript->source_item_id ?? '')) ?? $transcript;
        $lang = $doc['lang'] ?? ($transcript->lang !== null ? (string) $transcript->lang : null);
        $name = self::base($from).($lang !== null ? ' '.$lang : '').'.vtt';
        [$full] = $this->projectTarget($ctx, 'Captions', $name);
        if (! Transcript::write($full, WebVtt::build($cues))) {
            throw new MediaStepFailed(__('The caption file could not be saved in the project folder.'));
        }

        return new MediaStepResult([], null, [[
            'kind' => 'captions', 'name' => $name, 'path' => (string) $ctx->relative($full), 'lang' => $lang,
            'source_item_id' => (string) $from->id, 'bytes' => (int) @filesize($full),
            'facts' => ['cues' => count($cues), 'after_trim' => $master !== null, 'transcript_item_id' => (string) $transcript->id,
                'prepare' => ! empty($ctx->input['prepare'])],
        ]], true);
    }
}
