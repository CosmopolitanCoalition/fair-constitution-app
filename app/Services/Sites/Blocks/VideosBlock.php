<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteRefused;
use App\Services\Sites\SiteVideos;

/**
 * W-1051: the video player block. It plays the video library of the owner of the site, by subject
 * (SiteVideos says what the library of each kind of owner is). With no subject chosen it shows
 * every subject.
 */
class VideosBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'videos';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $known = array_column(app(SiteVideos::class)->subjects($ctx->ownerType, $ctx->ownerId), 'id');
        if ($known === []) {
            throw new SiteRefused(__('The owner of this site has no video library yet. An organization adds a media library on its page.'));
        }
        $chosen = [];
        foreach (array_slice(is_array($input['subjects'] ?? null) ? array_values($input['subjects']) : [], 0, SiteVideos::MAX_SUBJECTS) as $s) {
            if (! is_string($s) || ! in_array($s, $known, true)) {
                throw new SiteRefused(__('Choose subjects of the video library of the owner of this site.'));
            }
            if (! in_array($s, $chosen, true)) {
                $chosen[] = $s;
            }
        }

        return ['title' => $this->line($input, 'title', 120), 'subjects' => $chosen];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $chosen = array_values(array_filter((array) ($data['subjects'] ?? []), 'is_string'));
        $groups = app(SiteVideos::class)->groups($ctx->ownerType, $ctx->ownerId, $chosen, $ctx->base);

        return $groups === [] ? null : ['title' => (string) ($data['title'] ?? ''), 'groups' => $groups, 'preview' => $ctx->preview];
    }
}
