<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteToolkits;

/**
 * W-1050: the public toolkit map: how many toolkits were asked for in each place. It shows counts
 * by place only. No name, no address and no point of a person is on it, and a place with a small
 * count is left out (SiteToolkits::counts).
 */
class ToolkitMapBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'toolkitmap';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['title' => $this->line($input, 'title', 120), 'intro' => $this->line($input, 'intro', 300)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $counts = app(SiteToolkits::class)->counts($ctx->siteId);

        return ['title' => (string) ($data['title'] ?? ''), 'intro' => (string) ($data['intro'] ?? ''), 'min' => SiteToolkits::MIN_SHOWN,
            'dots' => array_values(array_filter($counts['places'], fn ($p) => $p['x'] !== null))] + $counts;
    }
}
