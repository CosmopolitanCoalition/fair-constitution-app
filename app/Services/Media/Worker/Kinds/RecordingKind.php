<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Recording\RecordingPlan;
use App\Services\Media\Worker\MediaJobFollowUp;
use App\Services\Media\Worker\MediaJobKind;
use App\Services\Media\Worker\MediaOwnerFolder;
use App\Services\Media\Worker\MediaStepContext;
use App\Services\Media\Worker\MediaStepFailed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane raw-recording (W-0635). What the kinds of the raw recording plan share: finding the items
 * of the project, reading the length of a recording, joining pieces and moving a finished file
 * into the project folder of the owner.
 *
 * A job with "prepare" in its input is part of the plan "Prepare this recording". When it is done
 * it queues the next job of the plan (RecordingPlan).
 */
abstract class RecordingKind implements MediaJobFollowUp, MediaJobKind
{
    /** The kind id in MediaJobKinds. */
    abstract public function key(): string;

    public function afterDone(object $job): void
    {
        $input = json_decode((string) ($job->input ?? ''), true) ?: [];
        if (! empty($input['prepare'])) {
            app(RecordingPlan::class)->next($this->key(), $job);
        }
    }

    /**
     * One item of the project, of one of these kinds, or one plain sentence.
     *
     * @param  list<string>  $kinds
     */
    protected static function itemFor(?string $projectId, mixed $id, array $kinds, string $missing): object|string
    {
        $id = (string) $id;
        if ($projectId === null || ! Str::isUuid($id)) {
            return $missing;
        }
        $item = DB::table('media_project_items')->where('id', $id)->where('project_id', $projectId)->whereNull('deleted_at')->first();
        if ($item === null) {
            return __('That item is not in this project.');
        }

        return in_array((string) $item->kind, $kinds, true) ? $item : $missing;
    }

    /** @return array<string, mixed> the facts of an item */
    protected static function facts(?object $item): array
    {
        $facts = $item?->facts ?? null;

        return is_string($facts) ? (json_decode($facts, true) ?: []) : (is_array($facts) ? $facts : []);
    }

    /** The plain name of an item without its extension, for the names of the files made from it. */
    protected static function base(object $item, string $fallback = 'recording'): string
    {
        return MediaOwnerFolder::safeName(pathinfo((string) $item->name, PATHINFO_FILENAME), $fallback);
    }

    /** An item of the job's project named in the input, or a failed step. */
    protected function needItem(MediaStepContext $ctx, string $key, ?string $gone = null): object
    {
        $item = $ctx->item((string) ($ctx->input[$key] ?? ''));
        if ($item === null) {
            throw new MediaStepFailed($gone ?? __('An item of this job was removed from the project.'));
        }

        return $item;
    }

    /** The real path of the file of an item, or a failed step. */
    protected function needFile(MediaStepContext $ctx, object $item): string
    {
        $file = $ctx->file((string) $item->path);
        if ($file === null) {
            throw new MediaStepFailed(__('A file of this job is no longer in the media folder.'));
        }

        return $file;
    }

    /** The length of a recording in seconds, read by ffprobe. */
    protected function probe(MediaStepContext $ctx, string $source): float
    {
        $message = __('The length of the recording could not be read. The file may not be a sound or video file.');
        $result = $ctx->runOk(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $source], $message);
        $seconds = (float) trim(strtok($result->output, "\n") ?: '');
        if (! is_finite($seconds) || $seconds <= 0) {
            throw new MediaStepFailed($message, $result->tail);
        }

        return $seconds;
    }

    /** Moves a passing file in place under its final name, or fails the step. */
    protected function settle(string $temp, string $final, string $message): void
    {
        if (! is_file($temp)) {
            throw new MediaStepFailed($message);
        }
        @unlink($final);
        if (! @rename($temp, $final)) {
            throw new MediaStepFailed($message);
        }
    }

    /**
     * Joins the pieces in the work folder into one file without coding them again.
     *
     * @param  list<string>  $names  plain names of files in the work folder, in order
     */
    protected function joinPieces(MediaStepContext $ctx, array $names, string $temp, string $message): void
    {
        $lines = [];
        foreach ($names as $name) {
            if (! is_file($ctx->workFile($name))) {
                throw new MediaStepFailed(__('A piece of this job is missing. Start a new job.'));
            }
            $lines[] = "file '".$name."'";
        }
        $list = $ctx->workFile('pieces.txt');
        file_put_contents($list, implode("\n", $lines)."\n");
        $ctx->runOk([
            'ffmpeg', '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-f', 'concat', '-safe', '0', '-i', $list, '-c', 'copy', '-movflags', '+faststart', '-f', 'mp4', $temp,
        ], $message);
        if (! is_file($temp)) {
            throw new MediaStepFailed($message);
        }
    }

    /**
     * The path of a new file in the project folder, inside the owner's media folder.
     *
     * @return array{0: string, 1: string} the full path and the path relative to the owner's folder
     */
    protected function projectTarget(MediaStepContext $ctx, string $sub, string $name): array
    {
        $folder = (string) (DB::table('media_projects')->where('id', $ctx->job->project_id)->value('folder') ?? '');
        $rel = ($folder !== '' ? $folder : MediaOwnerFolder::PROJECTS.'/'.$ctx->job->project_id).'/'.$sub.'/'.MediaOwnerFolder::safeName($name);
        $full = $ctx->target($rel);
        if ($full === null) {
            throw new MediaStepFailed(__('The file cannot be saved in the project folder.'));
        }

        return [$full, $rel];
    }

    /** Moves a finished file into the project folder. Returns its path relative to the owner's folder. */
    protected function place(MediaStepContext $ctx, string $temp, string $sub, string $name): string
    {
        [$full, $rel] = $this->projectTarget($ctx, $sub, $name);
        $this->settle($temp, $full, __('The file could not be moved into the project folder.'));

        return (string) ($ctx->relative($full) ?? $rel);
    }
}
