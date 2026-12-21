<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;

/** Lane sites (W-0748): the owner's public media: the pictures the owner put in the media list of the site. */
class MediaBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'media';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['title' => $this->line($input, 'title', 120)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $items = [];
        foreach ($ctx->media as $m) {
            if ($ctx->hasFile($m['id'] ?? null)) {
                $items[] = ['url' => $ctx->fileUrl((string) $m['id']), 'srcset' => $ctx->srcset((string) $m['id']), 'name' => (string) ($m['name'] ?? '')];
            }
        }

        return $items === [] ? null : ['title' => (string) ($data['title'] ?? ''), 'items' => $items];
    }
}
