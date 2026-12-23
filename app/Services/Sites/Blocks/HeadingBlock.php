<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;

/** Lane sites (W-0748): a heading of one line, large (level 2) or smaller (level 3). */
class HeadingBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'heading';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['text' => $this->line($input, 'text', 160, __('Write the heading.')), 'level' => ((int) ($input['level'] ?? 2)) === 3 ? 3 : 2];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $text = (string) ($data['text'] ?? '');

        return $text === '' ? null : ['text' => $text, 'level' => ((int) ($data['level'] ?? 2)) === 3 ? 3 : 2];
    }
}
