<?php

namespace App\Contracts;

use Illuminate\Http\Request;

/**
 * W-0608 - what the assistant asks about a person's locked area.
 *
 * A person can lock items: a note, a task, an event, a contact, a calendar or a task list. The lock
 * itself is built by another part of the application. The assistant only asks these questions, so
 * the part that owns the lock binds its own answer to this interface.
 *
 * The kinds are the kinds of App\Services\Sharing\Audience (calendar, event, task_list, note,
 * contact) and also task and mail.
 */
interface LockedItems
{
    /**
     * The session value that says the person opened their locked area on this device. It holds the
     * time, in seconds, when the area closes again. The default answer reads it.
     */
    public const OPEN_UNTIL = 'locked_area.open_until';

    /**
     * True when the locked area of this person is closed for this request. It is closed on a shared
     * display, for a guest, for the room voice loop and for every request with no session. It is
     * open only on the person's own device after they unlocked it.
     */
    public function closed(string $userId, ?Request $request = null): bool;

    /** True when this one item is locked and the locked area is closed for this request. */
    public function hides(string $userId, string $kind, string $id, ?Request $request = null): bool;

    /**
     * The ids of every item this person locked, by kind. Null when they cannot be listed within
     * the size limit. The assistant then reads nothing that could be locked while the area is closed.
     *
     * @return array<string, list<string>>|null
     */
    public function all(string $userId): ?array;

    /**
     * Of these item ids of one kind, the ones that any person locked. A guest on a shared display
     * has no account, so the question is asked about the items and not about a person.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function among(string $kind, array $ids): array;
}
