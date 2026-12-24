<?php

namespace App\Services\Sites\Blocks;

use App\Services\Followers\FollowerCounts;
use App\Services\Sites\SiteContext;
use Illuminate\Support\Str;

/**
 * Lane follower-counts: the numbers of the chosen accounts of the owner, read at each visit from the
 * kept numbers. Only an account an officer (or the person who owns the site) lets a site show is in it.
 * When that is taken back, the number leaves the site at once.
 */
class FollowersBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'followers';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $chosen = array_filter((array) ($input['accounts'] ?? []), fn ($v) => is_string($v) && Str::isUuid($v));

        return ['title' => $this->line($input, 'title', 120), 'accounts' => array_slice(array_values(array_unique($chosen)), 0, 20)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $chosen = (array) ($data['accounts'] ?? []);
        $rows = array_values(array_filter(self::shown($ctx->ownerType, $ctx->ownerId), fn ($r) => $r['count'] !== null && in_array($r['id'], $chosen, true)));
        if ($rows === [] && ! $ctx->preview) {
            return null;
        }

        return ['title' => (string) ($data['title'] ?? ''), 'rows' => $rows];
    }

    /** The accounts of an owner that a site may show. @return list<array<string, mixed>> */
    public static function shown(string $ownerType, string $ownerId): array
    {
        if (! in_array($ownerType, ['user', 'organization'], true)) {
            return [];
        }

        return array_values(array_map(fn ($r) => ['id' => $r['id'], 'service_name' => $r['service_name'], 'name' => $r['name'], 'noun' => $r['noun'], 'count' => $r['count'], 'day' => $r['day']],
            array_filter(app(FollowerCounts::class)->of($ownerType, $ownerId)['rows'], fn ($r) => $r['on_site'])));
    }
}
