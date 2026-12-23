<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\TextMarks;

/** Lane sites (W-0748): paragraphs of text with the small set of marks TextMarks reads. */
class TextBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'text';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $source = TextMarks::plain(is_string($input['source'] ?? null) ? $input['source'] : '', TextMarks::MAX);
        if (trim($source) === '') {
            throw new SiteRefused(__('Write some text.'));
        }

        return ['source' => $source, 'paras' => TextMarks::parse($source)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $paras = $ctx->runs((array) ($data['paras'] ?? []));

        return $paras === [] ? null : ['paras' => $paras];
    }
}
