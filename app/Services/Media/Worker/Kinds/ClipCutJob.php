<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Cuts\CutRange;

/**
 * Lane cuts-formats (W-0636). A clip: a range of a master by its start and end time, in the
 * shape the master has. See CutJob for the steps.
 */
class ClipCutJob extends CutJob
{
    public function label(): string
    {
        return __('Cut a clip');
    }

    protected function kindId(): string
    {
        return 'cut_clip';
    }

    protected function word(): string
    {
        return 'clip';
    }

    protected function shapeFor(array $input): string
    {
        return CutRange::ORIGINAL;
    }
}
