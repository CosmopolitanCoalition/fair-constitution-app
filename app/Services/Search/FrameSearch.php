<?php

namespace App\Services\Search;

use App\Services\Devices\NamedItems;
use App\Services\Devices\ScreenPages;
use App\Services\Node\NodeKits;
use App\Support\DisplaySession;
use Illuminate\Http\Request;

/**
 * Work row W-0930: the search of the frame. One field finds the pages of the page registry and
 * the items a person can read: bills, cases, organizations and places.
 *
 * Pages: the rows of the page registry (ScreenPages), by their name and their spoken names. A page
 * of a kit that is off on this box is left out, and a page for the operator of the box is given
 * to an operator only, as the menus do.
 *
 * Items: the public record of the places the person lives in (NamedItems::search). Each kind is
 * read by indexed keys with a small limit. No table is read from end to end, and nothing the
 * person typed is kept.
 */
class FrameSearch
{
    /** The fewest and the most characters of a search. */
    public const MIN = 2;

    public const MAX = 80;

    /** The most pages, and the most items of one kind, in one answer. */
    public const PAGES = 8;

    public const EACH = 4;

    /** The kinds of item, in the order the answer lists them. */
    public const KINDS = ['bill', 'case', 'organization', 'place'];

    public function __construct(private readonly NodeKits $kits) {}

    /** The words of a search as they are used: one line, no spaces at the ends, cut at the limit. */
    public static function words(mixed $q): string
    {
        return is_scalar($q) ? mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $q)), 0, self::MAX) : '';
    }

    /**
     * @return array{q: string, short: bool, pages: list<array{id: string, href: string, name: string}>, items: list<array{kind: string, name: string, href: string}>}
     */
    public function find(Request $request, mixed $q): array
    {
        $words = self::words($q);
        if (mb_strlen($words) < self::MIN) {
            return ['q' => $words, 'short' => true, 'pages' => [], 'items' => []];
        }
        $user = $request->user();
        $operator = $request->hasSession() && $user !== null && DisplaySession::operator($request);
        $pages = [];
        foreach (ScreenPages::matching($words, self::PAGES * 3) as $page) {
            if (($page['operator'] && ! $operator) || $this->kits->blocks($page['href']) !== null) {
                continue;
            }
            $pages[] = ['id' => $page['id'], 'href' => $page['href'], 'name' => $page['name']];
            if (count($pages) >= self::PAGES) {
                break;
            }
        }
        // The community kit holds the public record. With the kit off there is no item to find.
        $items = $user !== null && $this->kits->blocks('/bills') === null
            ? NamedItems::search($words, (string) $user->getAuthIdentifier(), self::EACH) : [];

        return ['q' => $words, 'short' => false, 'pages' => $pages, 'items' => $items];
    }
}
