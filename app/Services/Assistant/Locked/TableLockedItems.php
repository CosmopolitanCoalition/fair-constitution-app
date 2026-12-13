<?php

namespace App\Services\Assistant\Locked;

use App\Contracts\LockedItems;
use App\Support\DisplaySession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0608 - the default answer about locked items. It reads the table locked_items when the table
 * exists (columns user_id, kind, item_id). With no such table nothing is locked.
 *
 * Every read is by one person's id or by a short list of item ids, with a limit.
 */
class TableLockedItems implements LockedItems
{
    /** The most locked items of one person that are listed. Past it the list is "not known". */
    public const MOST = 1000;

    /** Whether the table exists. A yes is kept for the process. A no is asked again after a minute, so a table made later is found without a restart. */
    private static ?bool $table = null;

    /** When the table was last found missing, in seconds. */
    private static int $missingAt = 0;

    public function closed(string $userId, ?Request $request = null): bool
    {
        // The room voice loop and a queued job have no session. They are never the person's own unlocked device.
        if ($request === null || ! $request->hasSession()) {
            return true;
        }
        // A shared display is closed for everyone, whoever took it over.
        if (DisplaySession::isKiosk($request) || DisplaySession::mode($request) !== null) {
            return true;
        }
        $until = $request->session()->get(self::OPEN_UNTIL);

        return ! (is_numeric($until) && (int) $until > time());
    }

    public function hides(string $userId, string $kind, string $id, ?Request $request = null): bool
    {
        if (! $this->closed($userId, $request)) {
            return false;
        }
        $all = $this->all($userId);

        return $all === null || in_array(strtolower($id), $all[$kind] ?? [], true);
    }

    public function all(string $userId): ?array
    {
        if (! $this->hasTable()) {
            return [];
        }
        try {
            $rows = DB::table('locked_items')->where('user_id', $userId)->limit(self::MOST + 1)->get(['kind', 'item_id']);
        } catch (\Throwable) {
            return null;
        }
        if ($rows->count() > self::MOST) {
            return null;
        }
        $by = [];
        foreach ($rows as $row) {
            $by[(string) $row->kind][] = strtolower((string) $row->item_id);
        }

        return $by;
    }

    public function among(string $kind, array $ids): array
    {
        // Only an id in the form of the row ids is asked about. Another form matches no row, and a database with a typed id column refuses it.
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => strtolower((string) $id), array_slice($ids, 0, 200)), fn ($id) => Str::isUuid($id))));
        if ($ids === [] || ! $this->hasTable()) {
            return [];
        }
        try {
            return DB::table('locked_items')->where('kind', $kind)->whereIn('item_id', $ids)->limit(200)->pluck('item_id')
                ->map(fn ($id) => strtolower((string) $id))->unique()->values()->all();
        } catch (\Throwable) {
            // The lock cannot be read. Every item asked about is treated as locked.
            return $ids;
        }
    }

    private function hasTable(): bool
    {
        if (self::$table === true && ! app()->runningUnitTests()) {
            return true;
        }
        if (self::$table === null || app()->runningUnitTests() || time() - self::$missingAt >= 60) {
            self::$table = (bool) rescue(fn () => Schema::hasTable('locked_items'), false, false);
            self::$missingAt = time();
        }

        return self::$table;
    }
}
