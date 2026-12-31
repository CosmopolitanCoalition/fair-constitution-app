<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The locked area of a person (W-0607). This class is the one server-side check.
 *
 * A person marks a thing locked: a container (a folder, a library, a project, a label, an album)
 * or one single note. A locked thing is read only by the person who locked it, and only in a
 * session where that person made a second unlock. The second unlock is a passkey, an authenticator
 * code or the locked-area PIN. It lasts a short idle time and then closes.
 *
 * Rules every reader can rely on:
 *   - A shared display, a guest and a request with no session (an API key) never have the area open.
 *   - A lock counts only when the owner of the item made it.
 *   - While the area is closed a reader gives no title and no content, only that a locked area exists.
 *
 * How another reader uses it:
 *   LockedArea::isLocked($ownerId, $kind, $id)   is this one thing locked by its owner
 *   LockedArea::isOpen($request)                 did the signed-in person unlock in this session
 *   LockedArea::hides($request, $viewerId, $ownerId, $kind, $id)   must this read leave the thing out
 *   LockedArea::exclude($query, $request, $viewerId, $kind, $idColumn, $ownerColumn)   the same, inside a list query
 */
class LockedArea
{
    /** The kinds of thing a person can lock. A container kind covers every item kept in it. */
    public const KINDS = ['note', 'folder', 'library', 'project', 'label', 'album'];

    /** The unlock methods, in the order the page offers them. */
    public const METHODS = ['passkey', 'code', 'pin'];

    /** Kinds this class can check the owner of: the table, and whether its rows are soft-deleted. */
    private const OWNED = ['note' => ['personal_notes', true]];

    /**
     * Container kinds that are a grouping of the person (W-0605): the kind of the row in
     * personal_groupings. A locked note folder covers every note in it. A locked media library
     * covers every file and folder placed in it.
     */
    public const GROUPINGS = ['folder' => 'note_folder', 'library' => 'media_library'];

    private const GROUPING_TABLE = 'personal_groupings';

    private const SESSION = 'locked_area';

    /**
     * Private media (operator, 2026-12-31): the locked libraries have their own open mark. It opens with the PIN when
     * the person has one, else at once, and also on a display where that person is signed in: the television is where
     * media plays. A display in guest mode or locked never opens it. Notes and folders keep the stricter rule above.
     */
    private const LIBRARIES = 'private_media';

    /** Wrong PIN tries before the PIN is refused for a time, and the length of that time. */
    private const PIN_TRIES = 5;

    private const PIN_BLOCK_MINUTES = 15;

    /** The most locks one person keeps. */
    public const MAX_LOCKS = 500;

    // ── The questions ────────────────────────────────────────────────────────────────────────

    /** True when the tables of the locked area are on this node. Asked once for each request. */
    public static function ready(): bool
    {
        // Only "yes" is kept. A worker that started before the migration asks again, so it never
        // goes on reading locked items after the tables arrive.
        $app = app();
        if ($app->bound('locked_area.ready')) {
            return true;
        }
        if (! Schema::hasTable('locked_areas') || ! Schema::hasTable('locked_area_pins')) {
            return false;
        }
        $app->instance('locked_area.ready', true);

        return true;
    }

    /** The idle time in seconds after which an open area closes. Read from one config value. */
    public static function idleSeconds(): int
    {
        return max(30, min(3600, (int) config('cga.locked_area_idle_seconds', 300)));
    }

    /**
     * True when this request comes from a screen other people can see or from no screen at all:
     * a shared display, a paired display, a guest, a locked display, an API key.
     */
    public static function shared(Request $request): bool
    {
        return ! $request->hasSession() || $request->bearerToken() !== null
            || DisplaySession::isKiosk($request) || DisplaySession::mode($request) !== null;
    }

    /** True when the owner of this thing locked it. A lock made by another person does not count. */
    public static function isLocked(string $ownerId, string $kind, string $id): bool
    {
        if ($ownerId === '' || ! Str::isUuid($id) || ! in_array($kind, self::KINDS, true) || ! self::ready()) {
            return false;
        }

        if (DB::table('locked_areas')->where('user_id', $ownerId)->where('kind', $kind)->where('item_id', $id)->exists()) {
            return true;
        }

        // A note in a locked folder of its owner is locked too.
        return $kind === 'note' && self::foldersReady()
            && DB::table('locked_areas')->where('user_id', $ownerId)->where('kind', 'folder')
                ->whereIn('item_id', fn ($note) => $note->select('grouping_id')->from('personal_notes')->where('id', $id)->where('user_id', $ownerId)->whereNotNull('grouping_id'))
                ->exists();
    }

    /**
     * True when notes can name a folder on this node (the column personal_notes.grouping_id and
     * the table of groupings exist). Only "yes" is kept, so a node that gets the tables later
     * starts to check folders without a restart.
     */
    public static function foldersReady(): bool
    {
        $app = app();
        if ($app->bound('locked_area.folders')) {
            return true;
        }
        if (! Schema::hasTable(self::GROUPING_TABLE) || ! Schema::hasColumn('personal_notes', 'grouping_id')) {
            return false;
        }
        $app->instance('locked_area.folders', true);

        return true;
    }

    /**
     * True when the area is closed for the request that runs now. Code with no request of its own
     * (a service, a job, the assistant) asks this: with no session the area is always closed.
     */
    public static function closedNow(string $userId, bool $use = false): bool
    {
        $request = request();
        $viewer = $request->user();

        return ! ($viewer && (string) $viewer->id === $userId && self::isOpen($request, $use));
    }

    /** The same question for the locked media libraries. */
    public static function librariesClosedNow(string $userId, bool $use = false): bool
    {
        $request = request();
        $viewer = $request->user();

        return ! ($viewer && (string) $viewer->id === $userId && self::librariesOpen($request, $use));
    }

    /**
     * The ids of the groupings of one kind (folder or library) this person locked. At most MAX_LOCKS.
     *
     * @return list<string>
     */
    public static function lockedGroupings(string $userId, string $kind): array
    {
        if ($userId === '' || ! isset(self::GROUPINGS[$kind]) || ! self::ready()) {
            return [];
        }

        return DB::table('locked_areas')->where('user_id', $userId)->where('kind', $kind)->limit(self::MAX_LOCKS)->pluck('item_id')
            ->map(fn ($id) => strtolower((string) $id))->all();
    }

    /**
     * True when the signed-in person made the second unlock in this session and the idle time has
     * not passed. A read of locked items counts as use and starts the idle time again. Pass
     * $use = false to ask without that effect.
     */
    public static function isOpen(Request $request, bool $use = true): bool
    {
        if (self::shared($request)) {
            return false;
        }
        $user = $request->user();
        $state = $request->session()->get(self::SESSION);
        if (! $user || ! is_array($state) || ($state['user'] ?? null) !== (string) $user->id) {
            return false;
        }
        $now = now()->timestamp;
        if ($now - (int) ($state['at'] ?? 0) > self::idleSeconds()) {
            $request->session()->forget(self::SESSION);

            return false;
        }
        if ($use) {
            $request->session()->put(self::SESSION.'.at', $now);
        }

        return true;
    }

    /**
     * True when a read must leave this thing out: it is locked by its owner, and the reader is
     * another person or has the area closed. A null request is a reader with no screen of its own
     * (the assistant, a background job): for it a locked thing is always left out.
     */
    public static function hides(?Request $request, string $viewerId, string $ownerId, string $kind, string $id): bool
    {
        if (! self::isLocked($ownerId, $kind, $id)) {
            return false;
        }

        return $viewerId !== $ownerId || $request === null || ! self::isOpen($request);
    }

    /**
     * Leaves locked things out of a list query, in the query itself. $idColumn and $ownerColumn
     * are the full names of the id column and the owner column of the list's table, for example
     * "personal_notes.id" and "personal_notes.user_id". With the area open the reader's own locked
     * things stay in the list. Things other people locked are always left out.
     *
     * @param  \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder  $query
     * @return \Illuminate\Database\Query\Builder|\Illuminate\Database\Eloquent\Builder
     */
    public static function exclude($query, ?Request $request, string $viewerId, string $kind, string $idColumn, string $ownerColumn)
    {
        if (! self::ready()) {
            return $query;
        }
        $open = $request !== null && self::isOpen($request);

        $query->whereNotExists(function ($lock) use ($open, $viewerId, $kind, $idColumn, $ownerColumn) {
            $lock->select(DB::raw('1'))->from('locked_areas')
                ->where('locked_areas.kind', $kind)
                ->whereColumn('locked_areas.item_id', $idColumn)
                ->whereColumn('locked_areas.user_id', $ownerColumn);
            if ($open) {
                $lock->where('locked_areas.user_id', '!=', $viewerId);
            }
        });
        if ($kind !== 'note' || ! self::foldersReady()) {
            return $query;
        }
        // A note in a locked folder of its owner is left out the same way. The folder column is
        // read from the same table as the id column.
        $folderColumn = (str_contains($idColumn, '.') ? substr($idColumn, 0, (int) strrpos($idColumn, '.') + 1) : '').'grouping_id';

        return $query->whereNotExists(function ($lock) use ($open, $viewerId, $folderColumn, $ownerColumn) {
            $lock->select(DB::raw('1'))->from('locked_areas as locked_folders')
                ->where('locked_folders.kind', 'folder')
                ->whereColumn('locked_folders.item_id', $folderColumn)
                ->whereColumn('locked_folders.user_id', $ownerColumn);
            if ($open) {
                $lock->where('locked_folders.user_id', '!=', $viewerId);
            }
        });
    }

    /** True when this person locked at least one thing. */
    public static function exists(string $userId): bool
    {
        return self::ready() && DB::table('locked_areas')->where('user_id', $userId)->exists();
    }

    // ── Private media ────────────────────────────────────────────────────────────────────────

    /** True when this screen may show private media at all: a person is signed in on it, and it is not a guest's and not locked. */
    public static function librariesMay(Request $request): bool
    {
        return $request->hasSession() && $request->bearerToken() === null && $request->user() !== null && DisplaySession::mode($request) === null;
    }

    /** True while the signed-in person shows their private media in this session. The same idle rule as isOpen(), with a longer time. */
    public static function librariesOpen(Request $request, bool $use = true): bool
    {
        if (! self::librariesMay($request)) {
            return false;
        }
        $state = $request->session()->get(self::LIBRARIES);
        if (! is_array($state) || ($state['user'] ?? null) !== (string) $request->user()->id) {
            return self::isOpen($request, $use);
        }
        $now = now()->timestamp;
        if ($now - (int) ($state['at'] ?? 0) > max(60, min(14400, (int) config('cga.private_media_idle_seconds', 1800)))) {
            $request->session()->forget(self::LIBRARIES);

            return self::isOpen($request, $use);
        }
        if ($use) {
            $request->session()->put(self::LIBRARIES.'.at', $now);
        }

        return true;
    }

    /** What the person must give before private media shows: 'pin', 'other' (a passkey or a code, on the page of the locked area), or null for nothing. */
    public static function librariesNeed(string $userId): ?string
    {
        $have = self::methods($userId);

        return $have['pin'] ? 'pin' : ($have['passkey'] || $have['code'] ? 'other' : null);
    }

    public static function openLibraries(Request $request): bool
    {
        if (! self::librariesMay($request)) {
            return false;
        }
        $request->session()->put(self::LIBRARIES, ['user' => (string) $request->user()->id, 'at' => now()->timestamp]);

        return true;
    }

    /** The first PIN needs no password: nothing stands behind a second unlock yet. After that a change needs the PIN, the open area or the password. */
    public static function firstPinIsFree(string $userId): bool
    {
        return self::ready() && ! in_array(true, self::methods($userId), true)
            && ! DB::table('locked_areas')->where('user_id', $userId)->where('kind', '!=', 'library')->exists();
    }

    // ── Open and close ───────────────────────────────────────────────────────────────────────

    /** Opens the area for the signed-in person in this session. A shared screen never opens. */
    public static function open(Request $request, string $method): bool
    {
        $user = $request->user();
        if (self::shared($request) || ! $user || ! in_array($method, self::METHODS, true)) {
            return false;
        }
        $request->session()->put(self::SESSION, ['user' => (string) $user->id, 'at' => now()->timestamp, 'by' => $method]);

        return true;
    }

    public static function close(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget([self::SESSION, self::LIBRARIES]);
        }
    }

    // ── Locks ────────────────────────────────────────────────────────────────────────────────

    /**
     * Marks one thing locked for this person. Returns null when it is done, or one plain sentence
     * that says why not. A note is checked: only the person who wrote it locks it.
     */
    public static function lock(string $userId, string $kind, string $id): ?string
    {
        if (! self::ready() || ! in_array($kind, self::KINDS, true) || ! Str::isUuid($id)) {
            return __('That cannot be locked.');
        }
        if (isset(self::OWNED[$kind])) {
            [$table, $soft] = self::OWNED[$kind];
            $mine = Schema::hasTable($table) && DB::table($table)->where('id', $id)->where('user_id', $userId)
                ->when($soft, fn ($q) => $q->whereNull('deleted_at'))->exists();
            if (! $mine) {
                return __('You can lock only your own items.');
            }
        }
        if (isset(self::GROUPINGS[$kind])) {
            // A folder or a library is one of the person's own groupings (W-0605).
            $mine = Schema::hasTable(self::GROUPING_TABLE) && DB::table(self::GROUPING_TABLE)->where('id', $id)->where('user_id', $userId)
                ->where('kind', self::GROUPINGS[$kind])->exists();
            if (! $mine) {
                return __('You can lock only your own items.');
            }
        }
        if (DB::table('locked_areas')->where('user_id', $userId)->where('kind', $kind)->where('item_id', $id)->exists()) {
            return null;
        }
        if (DB::table('locked_areas')->where('user_id', $userId)->count() >= self::MAX_LOCKS) {
            return __('You have the most locked items one person can keep.');
        }
        DB::table('locked_areas')->insert(['id' => (string) Str::uuid(), 'user_id' => $userId, 'kind' => $kind, 'item_id' => $id, 'created_at' => now()]);

        return null;
    }

    /** Takes the lock off one thing. True when a lock was there. */
    public static function unlock(string $userId, string $kind, string $id): bool
    {
        return self::ready() && Str::isUuid($id)
            && DB::table('locked_areas')->where('user_id', $userId)->where('kind', $kind)->where('item_id', $id)->delete() > 0;
    }

    /**
     * The things this person locked, newest first, with the title of each note. Call it only for
     * a request where isOpen() is true: the titles are content.
     *
     * @return list<array{kind: string, id: string, title: ?string}>
     */
    public static function items(string $userId): array
    {
        if (! self::ready()) {
            return [];
        }
        $rows = DB::table('locked_areas')->where('user_id', $userId)->orderByDesc('created_at')->limit(self::MAX_LOCKS)->get(['kind', 'item_id']);
        $noteIds = $rows->where('kind', 'note')->pluck('item_id')->all();
        $titles = $noteIds === [] || ! Schema::hasTable('personal_notes') ? collect()
            : DB::table('personal_notes')->where('user_id', $userId)->whereIn('id', $noteIds)->get(['id', 'title', 'body'])->keyBy('id');

        $groupIds = $rows->whereIn('kind', array_keys(self::GROUPINGS))->pluck('item_id')->all();
        $names = $groupIds === [] || ! Schema::hasTable(self::GROUPING_TABLE) ? collect()
            : DB::table(self::GROUPING_TABLE)->where('user_id', $userId)->whereIn('id', $groupIds)->pluck('name', 'id');

        return $rows->map(function ($row) use ($titles, $names) {
            $note = $row->kind === 'note' ? $titles->get($row->item_id) : null;
            $title = $note ? (trim((string) $note->title) !== '' ? (string) $note->title : Str::limit((string) $note->body, 60)) : null;
            if (isset(self::GROUPINGS[$row->kind]) && $names->has($row->item_id)) {
                $title = (string) $names->get($row->item_id);
            }

            return ['kind' => (string) $row->kind, 'id' => (string) $row->item_id, 'title' => $title];
        })->values()->all();
    }

    // ── Unlock methods ───────────────────────────────────────────────────────────────────────

    /**
     * The unlock methods this person has set up.
     *
     * @return array{passkey: bool, code: bool, pin: bool}
     */
    public static function methods(string $userId): array
    {
        return [
            'passkey' => Schema::hasTable('user_passkeys') && DB::table('user_passkeys')->where('user_id', $userId)->exists(),
            'code' => Schema::hasTable('user_two_factor') && DB::table('user_two_factor')->where('user_id', $userId)->whereNotNull('confirmed_at')->exists(),
            'pin' => self::hasPin($userId),
        ];
    }

    public static function hasPin(string $userId): bool
    {
        return self::ready() && DB::table('locked_area_pins')->where('user_id', $userId)->exists();
    }

    /** One plain sentence when a PIN is too weak, or null when it is good. */
    public static function pinProblem(string $pin): ?string
    {
        if (! preg_match('/^\d{6,12}$/', $pin)) {
            return __('The PIN is 6 to 12 digits.');
        }
        if (count(array_unique(str_split($pin))) === 1 || str_contains('0123456789012', $pin) || str_contains('9876543210987', $pin)) {
            return __('That PIN is too easy to guess. Pick another one.');
        }

        return null;
    }

    /** Saves the PIN as a strong hash. The PIN itself is never kept. */
    public static function setPin(string $userId, string $pin): void
    {
        $row = ['pin_hash' => Hash::make($pin), 'failed' => 0, 'blocked_until' => null, 'updated_at' => now()];
        DB::table('locked_area_pins')->where('user_id', $userId)->exists()
            ? DB::table('locked_area_pins')->where('user_id', $userId)->update($row)
            : DB::table('locked_area_pins')->insert($row + ['user_id' => $userId, 'created_at' => now()]);
    }

    public static function clearPin(string $userId): void
    {
        if (self::ready()) {
            DB::table('locked_area_pins')->where('user_id', $userId)->delete();
        }
    }

    /** True while the PIN is refused after too many wrong tries. */
    public static function pinBlocked(string $userId): bool
    {
        $until = self::ready() ? DB::table('locked_area_pins')->where('user_id', $userId)->value('blocked_until') : null;

        return $until !== null && Carbon::parse($until)->isFuture();
    }

    /** Checks the PIN. Wrong tries are counted, and after a few the PIN is refused for a time. */
    public static function checkPin(string $userId, string $pin): bool
    {
        $row = self::ready() ? DB::table('locked_area_pins')->where('user_id', $userId)->first() : null;
        if (! $row || ($row->blocked_until !== null && Carbon::parse($row->blocked_until)->isFuture())) {
            return false;
        }
        if (preg_match('/^\d{6,12}$/', $pin) && Hash::check($pin, (string) $row->pin_hash)) {
            DB::table('locked_area_pins')->where('user_id', $userId)->update(['failed' => 0, 'blocked_until' => null, 'updated_at' => now()]);

            return true;
        }
        $failed = (int) $row->failed + 1;
        $block = $failed >= self::PIN_TRIES;
        DB::table('locked_area_pins')->where('user_id', $userId)->update([
            'failed' => $block ? 0 : $failed, 'blocked_until' => $block ? now()->addMinutes(self::PIN_BLOCK_MINUTES) : null, 'updated_at' => now(),
        ]);

        return false;
    }
}
