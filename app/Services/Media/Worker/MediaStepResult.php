<?php

namespace App\Services\Media\Worker;

/**
 * Lane media-worker (W-0633). What one step of a job gives back to the worker.
 *
 *   resume    where the next step starts. Kept on the job row after the step is committed.
 *   total     the new number of steps, when the step learned it (for example from the length of
 *             the recording). Null keeps the number.
 *   outputs   files this step finished, to be added to the project as items. Each entry is
 *             ['kind' => master|cut|captions|translated_captions|recording, 'name' => ...,
 *              'path' => relative to the owner's folder, 'lang' => ?string,
 *              'source_item_id' => ?string, 'facts' => ?array]
 *   finished  true when this was the last step
 */
final class MediaStepResult
{
    /**
     * @param  array<string, mixed>  $resume
     * @param  list<array<string, mixed>>  $outputs
     */
    public function __construct(
        public readonly array $resume = [],
        public readonly ?int $total = null,
        public readonly array $outputs = [],
        public readonly bool $finished = false,
    ) {}
}
