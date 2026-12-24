<?php

namespace App\Services\Media\Worker\Kinds;

use App\Services\Media\Cuts\CutRange;

/**
 * Lane cuts-formats (W-0636). A square variant: a range of a master, 1 wide to 1 high.
 * The sides (or the top and the bottom) are cut away at the chosen crop position. Nothing is
 * stretched. See CutJob.
 */
class SquareCutJob extends CutJob
{
    public function label(): string
    {
        return __('Cut a square variant (1:1)');
    }

    protected function kindId(): string
    {
        return 'cut_square';
    }

    protected function word(): string
    {
        return 'square';
    }

    protected function shapeFor(array $input): string
    {
        return CutRange::SQUARE;
    }
}
