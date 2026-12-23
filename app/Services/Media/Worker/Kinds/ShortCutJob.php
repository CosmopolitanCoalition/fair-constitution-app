<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Cuts\CutRange;

/**
 * Lane cuts-formats (W-0636). A short: a clip of at most 60 seconds. A longer range is refused
 * with a plain sentence, both when the job is made and when it runs. The short is vertical
 * unless the input asks for "square" or "original" as its frame. See CutJob.
 */
class ShortCutJob extends CutJob
{
    public function label(): string
    {
        return __('Cut a short (60 seconds at most)');
    }

    protected function kindId(): string
    {
        return 'cut_short';
    }

    protected function word(): string
    {
        return 'short';
    }

    protected function maxSeconds(): ?float
    {
        return (float) CutRange::SHORT_MAX_SECONDS;
    }

    protected function shapeFor(array $input): string
    {
        $frame = strtolower(trim((string) ($input['frame'] ?? $input['shape'] ?? CutRange::VERTICAL)));
        if ($frame === '') {
            $frame = CutRange::VERTICAL;
        }

        return in_array($frame, CutRange::SHAPES, true) ? $frame : __('Choose vertical, square or original for the frame of the short.');
    }
}
