<?php

namespace App\Services\Assistant\Locked;

use App\Support\LockedArea;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0607 and W-0608 joined. The assistant's questions about locked items are answered from the
 * locked area a person sets on the settings page (table locked_areas, App\Support\LockedArea).
 * The answers of the default class (table locked_items, when it exists) are kept and added.
 *
 * The area is open for the assistant only when the person made the second unlock on their own
 * device in this session. A shared display, a guest, the room voice loop and a job stay closed.
 */
class AreaLockedItems extends TableLockedItems
{
    public function closed(string $userId, ?Request $request = null): bool
    {
        if (! parent::closed($userId, $request)) {
            return false;
        }
        if ($request === null || ! $request->hasSession() || ! LockedArea::ready()) {
            return true;
        }
        $viewer = $request->user();

        // Asking does not count as use: the idle time is not started again by the assistant.
        return ! ($viewer && (string) $viewer->id === $userId && LockedArea::isOpen($request, false));
    }

    public function all(string $userId): ?array
    {
        $by = parent::all($userId);
        if ($by === null || ! LockedArea::ready()) {
            return $by;
        }
        try {
            $rows = DB::table('locked_areas')->where('user_id', $userId)->limit(self::MOST + 1)->get(['kind', 'item_id']);
        } catch (\Throwable) {
            return null;
        }
        if ($rows->count() > self::MOST) {
            return null;
        }
        foreach ($rows as $row) {
            $id = strtolower((string) $row->item_id);
            if (! in_array($id, $by[(string) $row->kind] ?? [], true)) {
                $by[(string) $row->kind][] = $id;
            }
        }
        // W-0607: a note in a locked folder is a locked note. Its id joins the list, so every
        // read of the assistant leaves it out and the last check knows its title.
        $folders = $by['folder'] ?? [];
        if ($folders !== [] && LockedArea::foldersReady()) {
            try {
                $inside = DB::table('personal_notes')->where('user_id', $userId)->whereIn('grouping_id', $folders)->limit(self::MOST + 1)->pluck('id');
            } catch (\Throwable) {
                return null;
            }
            if ($inside->count() > self::MOST) {
                return null;
            }
            foreach ($inside as $id) {
                $id = strtolower((string) $id);
                if (! in_array($id, $by['note'] ?? [], true)) {
                    $by['note'][] = $id;
                }
            }
        }

        return $by;
    }

    public function among(string $kind, array $ids): array
    {
        $found = parent::among($kind, $ids);
        $ids = array_values(array_unique(array_filter(array_map(fn ($id) => strtolower((string) $id), array_slice($ids, 0, 200)), fn ($id) => Str::isUuid($id))));
        if ($ids === [] || ! LockedArea::ready()) {
            return $found;
        }
        try {
            $more = DB::table('locked_areas')->where('kind', $kind)->whereIn('item_id', $ids)->limit(200)->pluck('item_id')
                ->map(fn ($id) => strtolower((string) $id))->all();
            if ($kind === 'note' && LockedArea::foldersReady()) {
                // W-0607: a note in a folder that its owner locked.
                $inFolder = DB::table('personal_notes as n')->join('locked_areas as la', fn ($j) => $j->on('la.item_id', '=', 'n.grouping_id')->on('la.user_id', '=', 'n.user_id'))
                    ->where('la.kind', 'folder')->whereIn('n.id', $ids)->limit(200)->pluck('n.id')->map(fn ($id) => strtolower((string) $id))->all();
                $more = array_merge($more, $inFolder);
            }
        } catch (\Throwable) {
            // The lock cannot be read. Every item asked about is treated as locked.
            return $ids;
        }

        return array_values(array_unique(array_merge($found, $more)));
    }
}
