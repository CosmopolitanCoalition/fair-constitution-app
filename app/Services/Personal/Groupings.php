<?php

namespace App\Services\Personal;

use App\Support\LockedArea;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Note folders, contact books and media libraries of one person (W-0605).
 *
 * A grouping is a name inside the person's own space. A note or a contact holds the id of its
 * grouping in the column grouping_id. A media item is a file on disk, so its grouping is a row
 * in media_library_items that names the path. No id and no row means the default grouping.
 *
 * Every read and every write names the owner in the query. A grouping of another person is
 * answered as not found.
 *
 * W-0607: a note folder or a media library that its owner locked is absent while the locked area
 * is closed for the request that runs now. Its name is not listed, it is answered as not found,
 * and the media files placed in it are left out of every listing.
 */
class Groupings
{
    /** The kinds, the table that holds the items of each, and the change feed kind of each. */
    public const KINDS = [
        'note_folder' => ['table' => 'personal_notes', 'feed' => 'note'],
        'contact_book' => ['table' => 'crm_contacts', 'feed' => 'contact'],
        'media_library' => ['table' => null, 'feed' => null],
    ];

    /** The most groupings one person keeps of one kind. */
    public const MAX_PER_KIND = 100;

    /** The most media paths one person places in libraries. */
    public const MAX_MEDIA_PLACES = 2000;

    /** The most characters in a name. */
    public const NAME_MAX = 80;

    private const TABLE = 'personal_groupings';

    private const PLACES = 'media_library_items';

    /**
     * The groupings of one person and one kind, by name.
     *
     * @return list<array{id: string, name: string}>
     */
    public function all(string $userId, string $kind): array
    {
        $hidden = $this->hidden($userId, $kind);

        return array_values(array_filter($this->every($userId, $kind), fn ($g) => ! in_array(strtolower($g['id']), $hidden, true)));
    }

    /**
     * Every grouping of one person and one kind, the locked ones too. For checks inside this class only.
     *
     * @return list<array{id: string, name: string}>
     */
    private function every(string $userId, string $kind): array
    {
        $this->kind($kind);

        return DB::table(self::TABLE)->where('user_id', $userId)->where('kind', $kind)->orderBy('name')->limit(self::MAX_PER_KIND)->get(['id', 'name'])
            ->map(fn ($g) => ['id' => (string) $g->id, 'name' => (string) $g->name])->all();
    }

    /**
     * The ids of the person's groupings of this kind that are locked and closed for the request that runs now (W-0607).
     *
     * @return list<string>
     */
    private function hidden(string $userId, string $kind, bool $use = false): array
    {
        $lockKind = array_search($kind, LockedArea::GROUPINGS, true);
        if ($lockKind === false) {
            return [];
        }
        $locked = LockedArea::lockedGroupings($userId, $lockKind);

        if ($locked === []) {
            return [];
        }

        return ($kind === 'media_library' ? LockedArea::librariesClosedNow($userId, $use) : LockedArea::closedNow($userId, $use)) ? $locked : [];
    }

    /**
     * True when this media path is in a library its owner locked and the locked area is closed
     * for the request that runs now (W-0607). A reader with no session always finds it closed.
     */
    public function mediaHidden(string $userId, string $path): bool
    {
        $hidden = $this->hidden($userId, 'media_library', true);
        if ($hidden === []) {
            return false;
        }
        $library = $this->libraryOf(trim($path, '/'), $this->mediaPlaces($userId));

        return $library !== null && in_array(strtolower($library), $hidden, true);
    }

    /**
     * Makes one grouping. The name must be new for this person and this kind.
     *
     * @return array{id: string, name: string}
     */
    public function create(string $userId, string $kind, string $name): array
    {
        $name = $this->name($name);
        $have = $this->every($userId, $kind);
        abort_if(count($have) >= self::MAX_PER_KIND, 422, __('You have the most that one list can hold. Delete one first.'));
        $this->refuseSameName($have, $name, null);
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert(['id' => $id, 'user_id' => $userId, 'kind' => $kind, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $id, 'name' => $name];
    }

    /**
     * Gives one grouping a new name.
     *
     * @return array{id: string, name: string}
     */
    public function rename(string $userId, string $kind, string $id, string $name): array
    {
        $g = $this->own($userId, $kind, $id);
        $name = $this->name($name);
        $this->refuseSameName($this->every($userId, $kind), $name, (string) $g->id);
        DB::table(self::TABLE)->where('id', $g->id)->where('user_id', $userId)->update(['name' => $name, 'updated_at' => now()]);

        return ['id' => (string) $g->id, 'name' => $name];
    }

    /** Deletes one grouping. A grouping that still holds an item is refused. */
    public function delete(string $userId, string $kind, string $id): void
    {
        $g = $this->own($userId, $kind, $id);
        abort_if($this->holdsItems($userId, $kind, (string) $g->id), 422, __('It is not empty. Move the items out first.'));
        $table = self::KINDS[$kind]['table'];
        if ($table !== null) {
            // Removed items can still name this grouping. They go back to the default one.
            DB::table($table)->where('user_id', $userId)->where('grouping_id', $g->id)->update(['grouping_id' => null]);
        }
        DB::table(self::TABLE)->where('id', $g->id)->where('user_id', $userId)->delete();
    }

    /**
     * Moves one item of the person to one of the person's groupings. A null grouping is the default one.
     * For a note or a contact the item is its id. For media the item is a path in the media folder.
     */
    public function move(string $userId, string $kind, string $item, ?string $groupingId): void
    {
        $this->kind($kind);
        if ($groupingId !== null) {
            $groupingId = (string) $this->own($userId, $kind, $groupingId)->id;
        }
        $table = self::KINDS[$kind]['table'];
        if ($table === null) {
            // W-0607: a path in a locked library is not moved out of it while the locked area is closed.
            abort_if($this->mediaHidden($userId, $item), 404, __('Item not found.'));
            $this->placeMedia($userId, $item, $groupingId);

            return;
        }
        abort_unless(Str::isUuid($item), 404, __('Item not found.'));
        // W-0607: a locked note, or a note in a locked folder, is not moved while the locked area is closed.
        abort_if($kind === 'note_folder' && LockedArea::isLocked($userId, 'note', $item) && LockedArea::closedNow($userId, true), 404, __('Item not found.'));
        // Only the owner of the item places it. A shared item stays where its owner put it.
        $mine = DB::table($table)->where('id', $item)->where('user_id', $userId)->whereNull('deleted_at');
        abort_unless((clone $mine)->exists(), 404, __('Item not found.'));
        $mine->update(['grouping_id' => $groupingId]);
        // Tell the person's other screens that the item changed (ids only, W-0590).
        app(ChangeFeed::class)->record($userId, self::KINDS[$kind]['feed'], $item, 'changed');
    }

    /**
     * Puts one file or folder into the person's private library, or back into the general one. The private library is the
     * first locked one. With none, a library named "Private" is used or made, and it is locked. Showing it again needs the
     * private media open for the request that runs now.
     */
    public function hideMedia(string $userId, string $path, bool $hide): void
    {
        abort_unless(LockedArea::ready(), 503, __('The locked area is not ready on this box.'));
        if (! $hide) {
            $this->move($userId, 'media_library', $path, null);
            // The folder around it decides for what is inside it.
            abort_if(in_array(strtolower((string) $this->libraryOf(trim($path, '/'), $this->mediaPlaces($userId))), LockedArea::lockedGroupings($userId, 'library'), true),
                422, __('The folder around it is private. Show that folder.'));

            return;
        }
        if ($this->mediaHidden($userId, $path)) {
            return;
        }
        $id = $this->privateLibrary($userId);
        if ($id === null) {
            $name = __('Private');
            $have = array_values(array_filter($this->every($userId, 'media_library'), fn ($g) => in_array(mb_strtolower($g['name']), ['private', mb_strtolower($name)], true)));
            $id = $have[0]['id'] ?? $this->create($userId, 'media_library', $name)['id'];
        }
        $this->placeMedia($userId, $path, $id);
        $problem = LockedArea::lock($userId, 'library', $id);
        abort_if($problem !== null, 422, (string) $problem);
    }

    /** The id of the person's private library: the first library they locked, or null. */
    public function privateLibrary(string $userId): ?string
    {
        $locked = LockedArea::lockedGroupings($userId, 'library');
        foreach ($locked === [] ? [] : $this->every($userId, 'media_library') as $g) {
            if (in_array(strtolower($g['id']), $locked, true)) {
                return $g['id'];
            }
        }

        return null;
    }

    /**
     * Narrows a list query of notes or contacts to one grouping.
     * No value or "all" changes nothing. "default" keeps the person's items with no grouping, the
     * items that name a grouping the person does not have, and the items other people shared. An id keeps the person's own items of that grouping.
     */
    public function scope(Builder $q, string $userId, string $kind, ?string $grouping): Builder
    {
        $this->kind($kind);
        if ($grouping === null || $grouping === '' || $grouping === 'all') {
            return $q;
        }
        if ($grouping === 'default') {
            // An item that names a grouping the person no longer has (a copy from another node, or a
            // grouping deleted at the same moment) counts as an item with no grouping, so no item is lost from every list.
            $have = array_column($this->every($userId, $kind), 'id');

            return $q->where(fn ($w) => $w->whereNull('grouping_id')->orWhereNotIn('grouping_id', $have)->orWhere('user_id', '!=', $userId));
        }
        $id = (string) $this->own($userId, $kind, $grouping)->id;

        return $q->where('user_id', $userId)->where('grouping_id', $id);
    }

    /**
     * Narrows one folder listing of the media page to one library, and writes the library id on each item.
     * No value changes nothing. An item with no row follows the nearest folder above it that has one.
     * A folder stays in the list of a library when something inside it is in that library.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public function mediaFilter(string $userId, ?string $grouping, array $items): array
    {
        // W-0607: the items of a locked library are left out while the locked area is closed.
        $hidden = $this->hidden($userId, 'media_library', true);
        if ($hidden !== []) {
            $placed = $this->mediaPlaces($userId);
            $items = array_values(array_filter($items, fn ($it) => ! in_array(strtolower((string) $this->libraryOf((string) ($it['path'] ?? ''), $placed)), $hidden, true)));
        }
        if ($grouping === null || $grouping === '') {
            return $items;
        }
        $want = null;
        if ($grouping !== 'all' && $grouping !== 'default') {
            $want = (string) $this->own($userId, 'media_library', $grouping)->id;
        }
        $places = $this->mediaPlaces($userId);
        $out = [];
        foreach ($items as $it) {
            $path = (string) ($it['path'] ?? '');
            $library = $this->libraryOf($path, $places);
            $it['library'] = $library;
            if ($grouping === 'all' || $library === $want) {
                $out[] = $it;
            } elseif ($want !== null && ! empty($it['dir']) && ! in_array(strtolower((string) $library), $hidden, true) && $this->folderHolds($path, $want, $places)) {
                $out[] = $it;
            }
        }

        return $out;
    }

    /**
     * One check for many media paths of one person (W-0607): true for a path in a locked library
     * while the locked area is closed for the request that runs now. The placed paths are read once.
     *
     * @return callable(string): bool
     */
    public function mediaHiddenCheck(string $userId): callable
    {
        $hidden = $this->hidden($userId, 'media_library', true);
        if ($hidden === []) {
            return fn (string $path): bool => false;
        }
        $places = $this->mediaPlaces($userId);

        return fn (string $path): bool => in_array(strtolower((string) $this->libraryOf(trim($path, '/'), $places)), $hidden, true);
    }

    /** The grouping of this id, kind and owner. Another person's grouping is answered as not found. */
    public function own(string $userId, string $kind, string $id): object
    {
        $this->kind($kind);
        abort_unless(Str::isUuid($id), 404, __('Not found.'));
        $g = DB::table(self::TABLE)->where('id', $id)->where('user_id', $userId)->where('kind', $kind)->first();
        abort_unless($g, 404, __('Not found.'));
        // W-0607: a locked folder or library is answered as not found while the locked area is closed.
        abort_if(in_array(strtolower((string) $g->id), $this->hidden($userId, $kind, true), true), 404, __('Not found.'));

        return $g;
    }

    /** A media path in the form the media page uses, or null when the path is not accepted. */
    public static function mediaPath(string $raw): ?string
    {
        $path = trim($raw, '/');
        if ($path === '' || strlen($path) > 1024 || str_contains($path, "\0") || str_contains($path, '\\') || preg_match('#(^|/)\.\.?(/|$)#', $path) || str_contains($path, '//')) {
            return null;
        }

        return $path;
    }

    private function kind(string $kind): void
    {
        abort_unless(isset(self::KINDS[$kind]), 404, __('Not found.'));
    }

    /** The name with outer spaces removed and inner spaces made single. An empty or long name is refused. */
    private function name(string $raw): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $raw));
        abort_if($name === '' || mb_strlen($name) > self::NAME_MAX, 422, trans_choice('{1} Give a name of 1 to :name_max character.|[2,*] Give a name of 1 to :name_max characters.', self::NAME_MAX, ['name_max' => self::NAME_MAX]));

        return $name;
    }

    /** Refuses a name another grouping of the same list has. Large and small letters count as the same. */
    private function refuseSameName(array $have, string $name, ?string $exceptId): void
    {
        foreach ($have as $g) {
            abort_if($g['id'] !== $exceptId && mb_strtolower($g['name']) === mb_strtolower($name), 422, __('You already have one with that name.'));
        }
    }

    private function holdsItems(string $userId, string $kind, string $id): bool
    {
        $table = self::KINDS[$kind]['table'];
        if ($table === null) {
            return DB::table(self::PLACES)->where('user_id', $userId)->where('grouping_id', $id)->exists();
        }

        return DB::table($table)->where('user_id', $userId)->where('grouping_id', $id)->whereNull('deleted_at')->exists();
    }

    /** Writes or removes the library row of one media path. */
    private function placeMedia(string $userId, string $item, ?string $groupingId): void
    {
        $path = self::mediaPath($item);
        abort_if($path === null, 422, __('That path is not accepted.'));
        $key = hash('sha256', $path);
        if ($groupingId === null) {
            DB::table(self::PLACES)->where('user_id', $userId)->where('path_key', $key)->delete();

            return;
        }
        $changed = DB::table(self::PLACES)->where('user_id', $userId)->where('path_key', $key)->update(['grouping_id' => $groupingId, 'updated_at' => now()]);
        if ($changed > 0) {
            return;
        }
        if (DB::table(self::PLACES)->where('user_id', $userId)->where('path_key', $key)->exists()) {
            return;
        }
        abort_if(DB::table(self::PLACES)->where('user_id', $userId)->count() >= self::MAX_MEDIA_PLACES, 422, __('Your libraries hold the most items they can. Place a whole folder in place of single files.'));
        DB::table(self::PLACES)->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'grouping_id' => $groupingId, 'path_key' => $key, 'path' => $path, 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * Every placed path of one person with its library id. One bounded read by the owner.
     *
     * @return array<string, string>
     */
    private function mediaPlaces(string $userId): array
    {
        $out = [];
        foreach (DB::table(self::PLACES)->where('user_id', $userId)->limit(self::MAX_MEDIA_PLACES)->get(['path', 'grouping_id']) as $row) {
            $out[(string) $row->path] = (string) $row->grouping_id;
        }

        return $out;
    }

    /** The library of a path: its own row, or the row of the nearest folder above it. Null is the default library. */
    private function libraryOf(string $path, array $places): ?string
    {
        while ($path !== '') {
            if (isset($places[$path])) {
                return $places[$path];
            }
            $cut = strrpos($path, '/');
            $path = $cut === false ? '' : substr($path, 0, $cut);
        }

        return null;
    }

    /** True when a path below this folder is placed in the wanted library. */
    private function folderHolds(string $folder, string $want, array $places): bool
    {
        foreach ($places as $path => $library) {
            if ($library === $want && str_starts_with((string) $path, $folder.'/')) {
                return true;
            }
        }

        return false;
    }
}
