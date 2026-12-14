<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). THE JOB CONTRACT. One kind of media work, for example "master".
 *
 * A kind does its work in steps. The worker calls step() once for each step, in its own queued
 * run, and commits the result before the next step starts. So a step must be BOUNDED: it handles
 * one piece (one segment of a film, one block of captions), never the whole file. A kill or a
 * stop loses the step in progress and nothing else: the next run calls step() again with the same
 * index and the same resume point.
 *
 * A step must therefore be safe to repeat. It writes its files under names made from its index,
 * in the work folder of the job ($ctx->work), and moves a finished file into place only at the end.
 *
 * How a lane adds a kind:
 *   1. Write a class that implements this interface, in app/Services/Media/Worker/Kinds/.
 *   2. Add one line for it at the end of MediaJobKinds::KINDS, after a comment with the lane name.
 *   3. In its test, bind FakeMediaRunner and call MediaWorker::step() for each step.
 */
interface MediaJobKind
{
    /** A short plain name for the page, for example "Make a master". */
    public function label(): string;

    /**
     * The outside programs this kind runs, as bare names, for example ['ffmpeg', 'ffprobe'].
     * The worker page says plainly when one is missing. A job of this kind does not start then.
     *
     * @return list<string>
     */
    public function programs(): array;

    /**
     * Checks the input of a new job and returns the clean input, or one plain sentence that says
     * why the job cannot be made. The project items named in the input belong to $projectId.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|string
     */
    public function prepare(array $input, ?string $projectId): array|string;

    /** The number of steps before the first step runs. A step may change it (see MediaStepResult). */
    public function firstTotal(array $input): int;

    /**
     * Does one bounded step. Throws MediaStepFailed with a plain sentence when the work cannot go
     * on. Throws MediaStepStopped when the worker switch stopped the program, so the step is not
     * counted and runs again later.
     */
    public function step(MediaStepContext $ctx): MediaStepResult;
}
