<?php

namespace App\Services\Demo\Display;

use App\Support\DemoDisplayMode;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Decides what the community pages show of the display-only demo (W-0828).
 *
 * Only reads. A place page gets made-up data only while the demo is active and the place has no
 * real legislature. Real data always wins. The node home page gets a block for the node's own
 * place, or a note that the demo needs a place first.
 */
final class DemoDisplayPages
{
    /** The page that shows the node's geography and says when map data is missing. */
    public const LOAD_PLACE_HREF = '/setup/flow';

    private function __construct() {}

    /**
     * The `demo` prop of a place page. Null when the demo is not active or the place has a real
     * legislature.
     *
     * @param  array{id: string, name: string, population?: ?int, official_languages?: list<string>}  $place
     * @return array<string, mixed>|null
     */
    public static function forPlacePage(array $place, bool $hasRealLegislature): ?array
    {
        if ($hasRealLegislature || ! DemoDisplayMode::active()) {
            return null;
        }

        return DemoDisplay::forPlace($place, self::nodeSeed());
    }

    /**
     * The demo block of the node home page. Null when the demo is not active.
     * When the node has no place, `demo` and `place` are null and `load_href` names the page
     * that shows the geography.
     *
     * @return array{place: array{id: string, name: string, href: ?string}|null, demo: array<string, mixed>|null, load_href: string}|null
     */
    public static function forNodeHome(): ?array
    {
        if (! DemoDisplayMode::active()) {
            return null;
        }
        $place = DemoPlace::resolve();
        if ($place === null) {
            return ['place' => null, 'demo' => null, 'load_href' => self::LOAD_PLACE_HREF];
        }
        // A place with a real legislature shows its real page. The block then only links to it.
        $hasLegislature = self::hasLegislature($place['id']);

        return [
            'place' => ['id' => $place['id'], 'name' => $place['name'], 'href' => self::placeHref($place['id'])],
            'demo' => $hasLegislature ? null : DemoDisplay::forPlace($place, self::nodeSeed()),
            'load_href' => self::LOAD_PLACE_HREF,
        ];
    }

    /** The node's own server id, the seed that makes the demo the same on every read. */
    public static function nodeSeed(): string
    {
        try {
            return (string) (DB::table('instance_settings')->whereNull('deleted_at')->orderBy('created_at')->value('server_id') ?? '');
        } catch (Throwable) {
            return '';
        }
    }

    private static function hasLegislature(string $placeId): bool
    {
        try {
            return DB::table('legislatures')->where('jurisdiction_id', $placeId)->whereNull('deleted_at')->exists();
        } catch (Throwable) {
            // A missing table holds no rows.
            return false;
        }
    }

    private static function placeHref(string $placeId): ?string
    {
        try {
            $slug = DB::table('jurisdictions')->where('id', $placeId)->value('slug');
        } catch (Throwable) {
            return null;
        }

        return ($slug === null || $slug === '') ? null : '/jurisdictions/'.$slug;
    }
}
