<?php

namespace App\Services\Media\Worker;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lane media-worker (W-0633). What a kind gets for one step.
 *
 *   job      the job row as it was when the step began
 *   input    the job's input
 *   index    the number of steps done before this one (0 for the first step)
 *   total    the number of steps the job has now
 *   resume   where this step starts
 *   root     the real path of the owner's media folder
 *   work     the real path of the job's work folder, inside root
 *   threads  the threads one job may use (MediaWorkerSizing)
 *   segment  the seconds of media one step handles (MediaWorkerSizing)
 *
 * The helpers run programs through the one runner with the work folder, the time limit and the
 * worker switch, and keep every path inside the owner's folder.
 */
final class MediaStepContext
{
    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $resume
     * @param  callable(): bool  $keepGoing
     */
    public function __construct(
        public readonly object $job,
        public readonly array $input,
        public readonly int $index,
        public readonly int $total,
        public readonly array $resume,
        public readonly string $root,
        public readonly string $work,
        public readonly int $threads,
        public readonly int $segment,
        private readonly int $seconds,
        private readonly MediaRunner $runner,
        private readonly MediaOwnerFolder $folder,
        private $keepGoing,
    ) {}

    /**
     * Runs one program in the work folder. A stop by the worker switch ends the step uncounted.
     *
     * @param  list<string>  $argv
     */
    public function run(array $argv): MediaRunResult
    {
        $result = $this->runner->run($argv, $this->work, $this->seconds, $this->keepGoing);
        if ($result->stopped) {
            throw new MediaStepStopped(__('The worker was switched off during this step.'));
        }

        return $result;
    }

    /**
     * Runs one program and fails the step with a plain sentence when it does not end well.
     *
     * @param  list<string>  $argv
     */
    public function runOk(array $argv, string $whenFailed): MediaRunResult
    {
        $result = $this->run($argv);
        if (! $result->started) {
            throw new MediaStepFailed(__('The program :argv is not on this box.', ['argv' => $argv[0] ?? '']).' '.$whenFailed, $result->tail);
        }
        if ($result->timedOut) {
            throw new MediaStepFailed(__('One step took longer than its time limit.').' '.$whenFailed, $result->tail);
        }
        if (! $result->ok()) {
            throw new MediaStepFailed($whenFailed, $result->tail);
        }

        return $result;
    }

    /** The real path of a file that exists inside the owner's folder, or null. */
    public function file(string $rel): ?string
    {
        $path = $this->folder->resolve($this->root, $rel);

        return $path !== null && is_file($path) ? $path : null;
    }

    /** A path for a new file inside the owner's folder, or null when the path is not allowed. */
    public function target(string $rel): ?string
    {
        return $this->folder->target($this->root, $rel);
    }

    /** The path of a file inside the owner's folder, relative to it. */
    public function relative(string $full): ?string
    {
        return $this->folder->relative($this->root, $full);
    }

    /** A path inside the work folder for a passing file. $name must be a plain name. */
    public function workFile(string $name): string
    {
        return $this->work.DIRECTORY_SEPARATOR.MediaOwnerFolder::safeName($name);
    }

    /** One item of the job's project, or null when the job has no project or the item is not in it. */
    public function item(string $itemId): ?object
    {
        $projectId = $this->job->project_id ?? null;
        if ($projectId === null || ! Str::isUuid($itemId)) {
            return null;
        }

        return DB::table('media_project_items')->where('id', $itemId)->where('project_id', $projectId)->whereNull('deleted_at')->first();
    }
}
