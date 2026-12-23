<?php

namespace App\Services\Assistant\Locked;

use App\Contracts\LockedItems;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * W-0608 - the assistant never uses a locked item on a shared screen or in a room answer.
 *
 * Three things happen here.
 *  1. view() gives the permission check what a tool call may know about the locked area. The tool
 *     handlers leave locked rows out of their queries with it. So a locked item is not read, named,
 *     counted or summarized while the area is closed.
 *  2. seal() is the last check before an answer leaves. On a closed surface an answer that carries
 *     the title of a locked item is replaced by the plain sentence that the locked area is closed.
 *  3. used() says whether the turn read a locked item on the person's own unlocked device. Such a
 *     turn is stored as a fixed sentence, so no other screen can read it back.
 *
 * The sentence never names what is in the locked area.
 */
class LockedAnswers
{
    /** What the assistant says where the locked area is closed. */
    public const CLOSED = 'Your locked area is closed here. Open it on your own device to use what is in it.';

    /** What is stored in place of a turn that used a locked item. */
    public const STORED = 'This turn used your locked area. It is not kept in the conversation.';

    /** The table and the name column of each kind whose title the last check looks for. */
    private const TITLES = [
        'note' => ['personal_notes', 'title'], 'task' => ['personal_tasks', 'title'],
        'event' => ['personal_events', 'title'], 'contact' => ['crm_contacts', 'name'],
        'calendar' => ['personal_calendars', 'name'], 'task_list' => ['task_projects', 'name'],
    ];

    /** A title shorter than this is not looked for: it would match ordinary words. */
    private const SHORTEST = 4;

    public function __construct(private readonly LockedItems $items, private readonly LockedTurn $turn) {}

    /**
     * What one tool call knows about the locked area. $shared is true for a turn on a shared
     * display. A guest has no person: the view is closed and hides the rows anybody locked.
     */
    public function view(?string $userId, bool $shared = false): LockedView
    {
        $closed = $shared || $userId === null || (bool) rescue(fn () => $this->items->closed($userId, request()), true, false);

        return new LockedView($this->items, $userId, $closed, $this->turn);
    }

    /**
     * Leaves the person's locked rows of one kind out of a query, for a read that has no permit:
     * the spoken commands of the room and the line of facts the model is given. With $always the
     * rows are left out on every surface.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     */
    public function filter($query, string $userId, string $kind, string $column = 'id', bool $always = false): void
    {
        $this->view($userId, $always)->apply($query, $kind, $column);
    }

    /**
     * May the assistant use this one item for this request? No when it is locked and the area is
     * closed. When the area is open and the item is locked, the turn is marked as one that used it.
     */
    public function passes(string $userId, string $kind, string $id): bool
    {
        $view = $this->view($userId);
        if ($view->closed) {
            return ! $view->blind() && ! in_array(strtolower($id), $view->ids($kind), true);
        }
        $view->saw($kind, [$id]);

        return true;
    }

    /** Clears the mark when a new turn starts. */
    public function start(): void
    {
        $this->turn->start();
    }

    /** True when the turn being answered read a locked item on the person's own unlocked device. */
    public function used(): bool
    {
        return $this->turn->used();
    }

    /**
     * The last check before an answer leaves. On a surface where the locked area is closed, an
     * answer that carries the title of a locked item is replaced. The titles are read by their ids,
     * at most 200 of a kind.
     *
     * @param  array<string, mixed>  $reply
     * @return array<string, mixed>
     */
    public function seal(string $userId, array $reply): array
    {
        $text = (string) ($reply['text'] ?? '');
        if ($text === '' || ! rescue(fn () => $this->items->closed($userId, request()), true, false)) {
            return $reply;
        }
        if ($this->mentions($userId, $text)) {
            // An approval card could name the item too. It is taken off the answer.
            unset($reply['approval']);

            return ['text' => __(self::CLOSED), 'denied' => 'locked-closed'] + $reply;
        }

        return $reply;
    }

    /** True when the locked area of this person is open for this request: their own device after the unlock. */
    public function openHere(string $userId): bool
    {
        return ! rescue(fn () => $this->items->closed($userId, request()), true, false);
    }

    /**
     * True when the text carries the title of an item this person locked, as whole words and
     * without regard to case. The titles are read by their ids, at most 200 of a kind.
     * With no list of locked ids the answer is no: the tool handlers have then read nothing that could be locked.
     */
    public function mentions(string $userId, string $text): bool
    {
        if (trim($text) === '') {
            return false;
        }
        $all = rescue(fn () => $this->items->all($userId), null, false);
        if ($all === null || $all === []) {
            return false;
        }
        foreach (self::TITLES as $kind => [$table, $column]) {
            $ids = array_slice(array_values(array_filter($all[$kind] ?? [], fn ($id) => Str::isUuid($id))), 0, 200);
            if ($ids === []) {
                continue;
            }
            $titles = rescue(fn () => DB::table($table)->whereIn('id', $ids)->limit(200)->pluck($column)->all(), [], false);
            foreach ($titles as $title) {
                $title = trim((string) $title);
                // Whole words only: a locked calendar named "Work" does not match "network".
                if (mb_strlen($title) >= self::SHORTEST && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($title, '/').'(?![\p{L}\p{N}])/iu', $text) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
