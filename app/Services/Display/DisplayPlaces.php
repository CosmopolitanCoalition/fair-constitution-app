<?php

namespace App\Services\Display;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * W-0538 - the place one person had on one display: the page in view and the tab group that was open.
 *
 * Each read and write names the person and the display. When a person takes the display again, the
 * display opens on their own place. Another person's place is never read. A guest keeps no place.
 */
class DisplayPlaces
{
    /** The page a display opens on when the person has no place there yet. */
    public const START = '/workspace';

    /** Where a person goes on this display when they take it, as a path on this node. */
    public function pathFor(string $userId, string $displayKey): string
    {
        $place = $this->get($userId, $displayKey);

        return $place['path'] ?? self::START;
    }

    /**
     * The person's place on this display, or null when they have none.
     *
     * @return array{path: string, group_id: ?string}|null
     */
    public function get(string $userId, string $displayKey): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $row = DB::table('display_places')->where('user_id', $userId)->where('display_key', $displayKey)->first(['path', 'group_id']);
        if (! $row || self::cleanPath((string) $row->path) === null) {
            return null;
        }

        return ['path' => (string) $row->path, 'group_id' => $row->group_id !== null ? (string) $row->group_id : null];
    }

    /**
     * Keeps the person's place on this display. A path that is not a page of this node is refused.
     * A group that is not one of the person's groups on this display is dropped. Returns false when
     * the path is refused.
     */
    public function put(string $userId, string $displayKey, string $path, ?string $groupId): bool
    {
        $clean = self::cleanPath($path);
        if ($clean === null || ! $this->ready()) {
            return false;
        }
        if ($groupId !== null && (! Schema::hasTable('display_tab_groups') || ! DB::table('display_tab_groups')->where('id', $groupId)->where('user_id', $userId)->where('display_key', $displayKey)->exists())) {
            $groupId = null;
        }
        $where = ['user_id' => $userId, 'display_key' => $displayKey];
        $row = ['path' => $clean, 'group_id' => $groupId, 'updated_at' => now()];
        DB::table('display_places')->where($where)->exists()
            ? DB::table('display_places')->where($where)->update($row)
            : DB::table('display_places')->insert($where + $row);

        return true;
    }

    /** Forgets the person's place on every display. */
    public function forget(string $userId): void
    {
        if ($this->ready()) {
            DB::table('display_places')->where('user_id', $userId)->delete();
        }
    }

    /**
     * A path on this node that a person may come back to, or null. Pages of the picker, of guest mode
     * and of sign-in are never a place: a person comes back to their own pages only.
     */
    public static function cleanPath(string $path): ?string
    {
        $path = trim($path);
        if (! preg_match('#^/(?!/)[A-Za-z0-9/_\-.~%?=&]{0,300}$#', $path)) {
            return null;
        }
        $bare = '/'.trim((string) strtok($path, '?'), '/');
        // A browser reads "/a/../display/guest" as "/display/guest" and "/a//b" in its own way. Neither is a place.
        if (str_contains($bare, '//') || in_array('..', explode('/', $bare), true) || in_array('.', explode('/', $bare), true)) {
            return null;
        }
        foreach (['/display', '/display/guest', '/kiosk', '/login', '/logout', '/auth', '/setup'] as $no) {
            if ($bare === $no || str_starts_with($bare, $no.'/')) {
                // The display home page is the one display page a person keeps.
                if ($bare === '/display/home') {
                    return $path;
                }

                return null;
            }
        }

        return $path;
    }

    private function ready(): bool
    {
        // A box that has not migrated yet has no table for places. The display opens on the start page.
        return Schema::hasTable('display_places');
    }
}
