<?php

namespace App\Services\Sites\Blocks;

use App\Services\Sites\SiteContext;
use App\Services\Sites\SiteEvents;
use App\Services\Sites\SiteRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * W-1048: the calendar block. It shows the next events of one calendar of the owner of the site,
 * read at each visit, by month. Each event links to its own page. An event for members is left out
 * for everyone else.
 */
class EventsBlock extends BaseBlock
{
    public function kind(): string
    {
        return 'events';
    }

    public function clean(array $input, SiteContext $ctx): array
    {
        $calendar = is_string($input['calendar'] ?? null) && Str::isUuid($input['calendar']) ? strtolower($input['calendar']) : '';
        if ($calendar === '' || ! app(SiteEvents::class)->owns($ctx->ownerType, $ctx->ownerId, $calendar)) {
            throw new SiteRefused(__('Choose a calendar of the owner of this site.'));
        }

        return ['title' => $this->line($input, 'title', 120), 'calendar' => $calendar, 'count' => $this->number($input, 'count', 1, SiteEvents::MAX, 10)];
    }

    public function present(array $data, SiteContext $ctx): ?array
    {
        $events = app(SiteEvents::class);
        $calendar = (string) ($data['calendar'] ?? '');
        if (! $events->owns($ctx->ownerType, $ctx->ownerId, $calendar)) {
            return null;
        }
        $site = (object) ['id' => $ctx->siteId, 'owner_type' => $ctx->ownerType, 'owner_id' => $ctx->ownerId];
        $zone = $events->zone($site);
        $count = max(1, min(SiteEvents::MAX, (int) ($data['count'] ?? 10)));
        // A few more rows are read, so events left out for this visitor do not shorten the list.
        $rows = $events->upcoming($calendar, $count * 2);
        $rules = $events->rules(array_map(fn ($r) => (string) $r->id, $rows));
        $months = [];
        $private = false;
        $shown = 0;
        foreach ($rows as $r) {
            $rule = $rules[(string) $r->id] ?? '';
            if (! $events->mayRead($site, $rule, $ctx->preview)) {
                continue;
            }
            if ($shown >= $count) {
                break;
            }
            $shown++;
            $private = $private || $rule !== '';
            $start = CarbonImmutable::parse((string) $r->starts_at, 'UTC')->setTimezone($zone);
            $months[$start->translatedFormat('F Y')][] = [
                'title' => (string) $r->title, 'when' => SiteEvents::when($r, $zone), 'date' => $start->toDateString(),
                'location' => (string) ($r->location ?? ''), 'members' => $rule !== '',
                'url' => $ctx->base.'/'.SiteEvents::EVENT_PATH.'/'.$r->id,
            ];
        }

        return ['title' => (string) ($data['title'] ?? ''), 'months' => $months, 'private' => $private];
    }
}
