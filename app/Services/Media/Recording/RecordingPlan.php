<?php

namespace App\Services\Media\Recording;

use App\Services\Media\Worker\Kinds\AudioJob;
use App\Services\Media\Worker\Kinds\CaptionsJob;
use App\Services\Media\Worker\Kinds\TakesJob;
use App\Services\Media\Worker\Kinds\ThumbnailsJob;
use App\Services\Media\Worker\Kinds\TranscriptJob;
use App\Services\Media\Worker\Kinds\TrimJob;
use App\Services\Media\Worker\MediaWorker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Lane raw-recording (W-0635). The plan "Prepare this recording": the order of the jobs.
 *
 *   1. transcript       from the recording
 *   2. repeated lines   from the transcript. The plan waits here: the owner reads the proposed
 *                       removals and accepts them or changes them (RecordingProducts::accept).
 *   3. trimmed master   from the accepted list
 *   4. audio file       from the trimmed master
 *   5. caption file     from the transcript, with the times of the trimmed master
 *   6. thumbnails       from the trimmed master
 *
 * Each job is an ordinary job of the media worker, visible on the project page. When a job of the
 * plan is done, its kind calls next() and the next job is queued with the same owner and project.
 * A job that fails stops the plan there. Starting the failed job again goes on with the plan.
 */
class RecordingPlan
{
    public const ORDER = [TranscriptJob::KEY, TakesJob::KEY, TrimJob::KEY, AudioJob::KEY, CaptionsJob::KEY, ThumbnailsJob::KEY];

    public function __construct(private readonly MediaWorker $worker) {}

    /** Queues the job that follows a done job of the plan. $job is the row of the done job. */
    public function next(string $kind, object $job): void
    {
        if ($job->project_id === null) {
            return;
        }
        // An archived or removed project takes no new work, the same rule ContentProjects::queue keeps.
        $active = DB::table('media_projects')->where('id', $job->project_id)->whereNull('deleted_at')->where('status', 'active')->exists();
        if (! $active) {
            return;
        }
        $input = json_decode((string) ($job->input ?? ''), true) ?: [];
        $made = DB::table('media_project_items')->where('project_id', $job->project_id)->where('job_id', $job->id)->whereNull('deleted_at')
            ->orderBy('created_at')->limit(50)->get(['id', 'kind', 'facts']);
        $first = fn (string $k) => $made->firstWhere('kind', $k);

        $next = match ($kind) {
            TranscriptJob::KEY => ($t = $first('transcript')) ? [TakesJob::KEY, ['item_id' => (string) $t->id]] : null,
            TrimJob::KEY => ($m = $first('master')) ? [AudioJob::KEY, ['item_id' => (string) $m->id]] : null,
            AudioJob::KEY => $this->captionsAfter((string) ($input['item_id'] ?? '')),
            CaptionsJob::KEY => [ThumbnailsJob::KEY, ['item_id' => (string) ($input['master_item_id'] ?? $this->sourceOf((string) ($input['item_id'] ?? '')))]],
            // The list of repeated lines waits for the owner. The thumbnails end the plan.
            default => null,
        };
        if ($next === null || ($next[1]['item_id'] ?? '') === '') {
            return;
        }
        $out = $this->worker->enqueue($next[0], (string) $job->owner_kind, (string) $job->owner_id, (string) $job->project_id,
            $next[1] + ['prepare' => true], $job->created_by !== null ? (string) $job->created_by : null);
        if (isset($out['error'])) {
            Log::info('raw-recording: the next job of a plan was not queued', ['job' => (string) $job->id, 'next' => $next[0], 'why' => $out['error']]);
        }
    }

    /** The caption job after the audio of a trimmed master: the transcript and the master. */
    private function captionsAfter(string $masterId): ?array
    {
        $facts = json_decode((string) (DB::table('media_project_items')->where('id', $masterId)->value('facts') ?? ''), true) ?: [];
        $transcript = (string) ($facts['transcript_item_id'] ?? '');

        return $transcript === '' ? null : [CaptionsJob::KEY, ['item_id' => $transcript, 'master_item_id' => $masterId]];
    }

    /** The item a transcript was made from. */
    private function sourceOf(string $itemId): string
    {
        return (string) (DB::table('media_project_items')->where('id', $itemId)->value('source_item_id') ?? '');
    }
}
