<?php

namespace App\Services\Sites\Blocks;

use App\Services\Articles\Articles;
use App\Services\Sites\SiteContext;

/**
 * Lane long-posts (W-0749): the blog of the site's owner. It lists the owner's public articles,
 * newest first, one page at a time, read at each visit. The page number is the "blog" value in the
 * address of the site page (?blog=2), so paging works at /site/<name> and at the owner's own host.
 * A draft and an article for a smaller audience are never listed. A household and a community
 * write no articles yet, so their blog is empty.
 */
class BlogBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'blog';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        return ['title' => $this->line($input, 'title', 120), 'count' => $this->number($input, 'count', 1, Articles::MAX_PAGE, 10)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $count = max(1, min(Articles::MAX_PAGE, (int) ($data['count'] ?? 10)));
        $asked = request()->query('blog');
        $page = is_string($asked) && ctype_digit($asked) ? max(1, min(Articles::MAX_PAGES, (int) $asked)) : 1;
        $found = app(Articles::class)->blog($ctx->ownerType, $ctx->ownerId, $page, $count);
        // On the owner's own host the article pages are on this node's own address.
        $root = $ctx->base === '' ? rtrim((string) config('app.url'), '/') : '';

        return [
            'title' => (string) ($data['title'] ?? ''),
            'articles' => array_map(fn ($a) => [
                'title' => $a['title'], 'summary' => $a['summary'], 'date' => $a['date'], 'edited' => $a['edited'],
                'url' => $root.'/articles/'.$a['slug'],
            ], $found['articles']),
            'newer' => $page > 1 ? '?blog='.($page - 1) : null,
            'older' => $found['more'] && $page < Articles::MAX_PAGES ? '?blog='.($page + 1) : null,
        ];
    }
}
