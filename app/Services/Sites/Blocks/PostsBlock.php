<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SitePublicPosts;

/** Lane sites (W-0748): the newest public posts of the owner, read at each visit. */
class PostsBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'posts';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['title' => $this->line($input, 'title', 120), 'count' => $this->number($input, 'count', 1, SitePublicPosts::MAX, 5)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $count = max(1, min(SitePublicPosts::MAX, (int) ($data['count'] ?? 5)));

        return ['title' => (string) ($data['title'] ?? ''), 'posts' => app(SitePublicPosts::class)->forOwner($ctx->ownerType, $ctx->ownerId, $count)];
    }
}
