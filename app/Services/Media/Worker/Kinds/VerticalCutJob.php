<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Cuts\CutRange;

/**
 * Lane cuts-formats (W-0636). A vertical variant: a range of a master, 9 wide to 16 high.
 * The sides are cut away at the chosen crop position. Nothing is stretched. See CutJob.
 */
class VerticalCutJob extends CutJob
{
    public function label(): string
    {
        return __('Cut a vertical variant (9:16)');
    }

    protected function kindId(): string
    {
        return 'cut_vertical';
    }

    protected function word(): string
    {
        return 'vertical';
    }

    protected function shapeFor(array $input): string
    {
        return CutRange::VERTICAL;
    }
}
