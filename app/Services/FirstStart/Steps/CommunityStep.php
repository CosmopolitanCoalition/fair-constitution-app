<?php

namespace App\Services\FirstStart\Steps;

use App\Services\FirstStart\FirstStart;
use App\Services\FirstStart\FirstStartContext;
use App\Services\FirstStart\FirstStartStep;
use App\Services\FirstStart\PersonPlaces;
use App\Services\Node\NodeKits;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/**
 * Lane S5, step "community" (Your community). Optional. Shows for community or trade answers.
 *
 * Shows the person's places (PersonPlaces::list, each with its chain from the neighbourhood up) with
 * the page of each place, and what is open on this box: the markets and work (/economy), and the
 * lessons (/learn). The box owner switches the community part on or off (NodeKits::set, the same
 * switch as the node page). Every node starts with every part (ruling 2026-12-13): off only hides it.
 * Names come from the map data; this step adds no place.
 */
class CommunityStep implements FirstStartStep
{
    public function data(FirstStartContext $ctx): array
    {
        $places = $ctx->user !== null ? app(PersonPlaces::class)->list($ctx->user) : [];
        $ids = [];
        foreach ($places as $p) {
            foreach ((array) ($p['chain'] ?? []) as $c) {
                $ids[] = (string) ($c['id'] ?? '');
            }
        }
        $slugs = [];
        $ids = array_values(array_filter(array_unique($ids)));
        if ($ids !== [] && Schema::hasTable('jurisdictions')) {
            $slugs = rescue(fn () => DB::table('jurisdictions')->whereIn('id', $ids)->pluck('slug', 'id')->all(), [], false);
        }
        foreach ($places as &$p) {
            $p['chain'] = array_map(fn ($c) => $c + ['href' => isset($slugs[(string) ($c['id'] ?? '')]) && $slugs[(string) $c['id']] ? '/jurisdictions/'.$slugs[(string) $c['id']] : null], (array) ($p['chain'] ?? []));
        }
        unset($p);

        $kits = app(NodeKits::class);
        $kits->forget();

        return [
            'places' => $places,
            'community_on' => $kits->on('community'),
            'may_switch' => $ctx->user !== null && FirstStart::isOwner($ctx->user),
            'open' => array_values(array_filter([
                Route::has('economy.market') ? ['id' => 'market', 'href' => '/economy/market'] : null,
                Route::has('economy.work') ? ['id' => 'work', 'href' => '/economy/work'] : null,
                Route::has('economy.home') ? ['id' => 'economy', 'href' => '/economy'] : null,
                Route::has('learn.home') ? ['id' => 'learn', 'href' => '/learn'] : null,
            ])),
        ];
    }

    public function rules(FirstStartContext $ctx): array
    {
        return ['community_on' => ['required', 'boolean']];
    }

    public function apply(FirstStartContext $ctx, array $values): array
    {
        $on = (bool) $values['community_on'];
        if ($ctx->user === null || ! FirstStart::isOwner($ctx->user)) {
            throw new HttpResponseException(response()->json(['message' => __('Only the owner of this box switches its parts.')], 403));
        }
        $kits = app(NodeKits::class);
        $kits->forget();
        if ($kits->on('community') !== $on) {
            $kits->set('community', $on, (string) $ctx->userId());
        }

        return ['community_on' => $on];
    }
}
