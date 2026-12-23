<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0555 - the tab groups a person keeps on one display.
 *
 * A group has a name and a short list of tabs. A tab is a label and a path on this node.
 * Every read and write names the person and the display, so one person's groups on the
 * living room screen are not their groups on the kitchen screen, and nobody reads another
 * person's groups.
 */
class TabGroups
{
    /** The most groups one person keeps on one display. */
    public const MAX_GROUPS = 12;

    /** The most tabs in one group. */
    public const MAX_TABS = 12;

    /**
     * The person's groups on this display, in their order.
     *
     * @return list<array{id: string, name: string, tabs: list<array{label: string, href: string}>}>
     */
    public function list(string $userId, string $displayKey): array
    {
        $out = [];
        // A box that has not migrated yet has no table for the groups. The bar then shows none.
        $rows = rescue(fn () => DB::table('display_tab_groups')->where('user_id', $userId)->where('display_key', $displayKey)
            ->orderBy('position')->orderBy('created_at')->limit(self::MAX_GROUPS)->get(['id', 'name', 'tabs'])->all(), [], false);
        foreach ($rows as $row) {
            $out[] = ['id' => (string) $row->id, 'name' => (string) $row->name, 'tabs' => self::cleanTabs(json_decode((string) $row->tabs, true))];
        }

        return $out;
    }

    /** Makes a group at the end of the list. Returns a sentence when it cannot be done, else null. */
    public function create(string $userId, string $displayKey, string $name, mixed $tabs = []): ?string
    {
        $name = self::cleanName($name);
        if ($name === '') {
            return __('Give the group a name.');
        }
        $count = DB::table('display_tab_groups')->where('user_id', $userId)->where('display_key', $displayKey)->count();
        if ($count >= self::MAX_GROUPS) {
            return __('This display has the most groups it can keep. Close one first.');
        }
        $last = (int) DB::table('display_tab_groups')->where('user_id', $userId)->where('display_key', $displayKey)->max('position');
        DB::table('display_tab_groups')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'display_key' => $displayKey, 'name' => $name,
            'position' => $count === 0 ? 0 : $last + 1, 'tabs' => json_encode(self::cleanTabs($tabs)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return null;
    }

    /**
     * Changes the name, the tabs or both of one group. A null value is left as it is.
     * Returns false when the person has no such group on this display.
     */
    public function update(string $userId, string $displayKey, string $groupId, ?string $name, mixed $tabs = null): bool
    {
        $set = ['updated_at' => now()];
        if ($name !== null && self::cleanName($name) !== '') {
            $set['name'] = self::cleanName($name);
        }
        if ($tabs !== null) {
            $set['tabs'] = json_encode(self::cleanTabs($tabs));
        }

        return DB::table('display_tab_groups')->where('id', $groupId)->where('user_id', $userId)->where('display_key', $displayKey)->update($set) > 0;
    }

    /**
     * Puts the groups in the given order. Ids that are not the person's groups on this display are
     * left out. Groups the list does not name keep their place after the named ones.
     *
     * @param  list<string>  $ids
     */
    public function reorder(string $userId, string $displayKey, array $ids): void
    {
        $mine = array_column($this->list($userId, $displayKey), 'id');
        $order = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && in_array($id, $mine, true))));
        foreach ($mine as $id) {
            if (! in_array($id, $order, true)) {
                $order[] = $id;
            }
        }
        foreach ($order as $position => $id) {
            DB::table('display_tab_groups')->where('id', $id)->where('user_id', $userId)->where('display_key', $displayKey)->update(['position' => $position, 'updated_at' => now()]);
        }
    }

    /** Closes one group. Returns false when the person has no such group on this display. */
    public function close(string $userId, string $displayKey, string $groupId): bool
    {
        return DB::table('display_tab_groups')->where('id', $groupId)->where('user_id', $userId)->where('display_key', $displayKey)->delete() > 0;
    }

    private static function cleanName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 60);
    }

    /**
     * Keeps only real tabs: a path on this node and a short label. A link to another site is dropped.
     *
     * @return list<array{label: string, href: string}>
     */
    public static function cleanTabs(mixed $tabs): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($tabs) ? $tabs : [] as $tab) {
            $href = is_array($tab) && is_string($tab['href'] ?? null) ? trim($tab['href']) : '';
            // One leading slash and plain path characters: a path on this node, never "//other.site".
            if (! preg_match('#^/(?!/)[A-Za-z0-9/_\-.~%?=&]{0,300}$#', $href) || isset($seen[$href])) {
                continue;
            }
            $seen[$href] = true;
            $label = mb_substr(trim(is_string($tab['label'] ?? null) ? $tab['label'] : ''), 0, 60);
            $out[] = ['label' => $label !== '' ? $label : $href, 'href' => $href];
            if (count($out) >= self::MAX_TABS) {
                break;
            }
        }

        return $out;
    }
}
