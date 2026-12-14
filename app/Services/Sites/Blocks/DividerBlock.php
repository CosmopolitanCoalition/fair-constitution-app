<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;

/** Lane sites (W-0748): a line that divides one part of a page from the next. */
class DividerBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'divider';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return [];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        return [];
    }
}
