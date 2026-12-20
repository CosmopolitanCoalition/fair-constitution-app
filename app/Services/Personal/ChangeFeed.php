<?php

namespace App\Services\Personal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The change feed of one person (W-0590).
 *
 * A save path of tasks, notes, calendar events or contacts writes one row here. Another screen of
 * the same person reads the rows after the last sequence number it saw and loads the changed items
 * again. A row holds a kind, an item id and an act. It never holds content. Only the kinds in
 * KINDS are accepted, so a password, a key, a token or a ballot cannot be written here.
 */
class ChangeFeed
{
    /** The only item kinds the feed accepts. */
    // Lane workout-mode (W-0628): "workout" is a person's live workout session, so the TV and the phone follow each other.
    public const KINDS = ['task', 'note', 'event', 'contact', 'workout',
        // Lane content-board (W-0639): "media_project" is a content project, so every open content board loads again.
        'media_project'];

    /** The only acts the feed accepts. "synced" means many items of one kind changed at once. */
    public const ACTS = ['added', 'changed', 'removed', 'synced'];

    /** The most rows kept for one person. Older rows are removed at each write. */
    public const KEEP = 300;

    /** The most rows one read returns. */
    public const PAGE = 100;

    private const TABLE = 'person_change_feed';

    /**
     * Writes one row for one person. Returns false when the kind, the act or the id is not
     * accepted, or when the write fails. A failed write never stops the save that called it.
     */
    public function record(?string $userId, string $kind, ?string $itemId, string $act): bool
    {
        if ($userId === null || ! Str::isUuid($userId) || ! in_array($kind, self::KINDS, true) || ! in_array($act, self::ACTS, true)) {
            return false;
        }
        if ($itemId !== null && ! Str::isUuid($itemId)) {
            return false;
        }
        try {
            // Inside a save that holds a transaction this is a savepoint, so a failed write here leaves that save whole.
            DB::transaction(function () use ($userId, $kind, $itemId, $act) {
                DB::table(self::TABLE)->insert(['user_id' => $userId, 'kind' => $kind, 'item_id' => $itemId, 'act' => $act, 'created_at' => now()]);
                $this->trim($userId);
            });
        } catch (\Throwable) {
            // The feed is a hint for other screens. The saved item is the record.
            return false;
        }

        return true;
    }

    /** Writes the same row for each person in the list, once per person. Empty entries are skipped. */
    public function recordFor(array $userIds, string $kind, ?string $itemId, string $act): void
    {
        foreach (array_unique(array_filter(array_map(fn ($u) => $u === null ? '' : (string) $u, $userIds))) as $userId) {
            $this->record($userId, $kind, $itemId, $act);
        }
    }

    /** The most household members one write reaches. */
    public const MEMBERS = 100;

    /**
     * The active members of a household, so an item the household owns (a note, a task list)
     * reaches the screens of every member, not only those of the actor and the owner. Empty for
     * no household or when the household tables are absent.
     *
     * @return list<string>
     */
    public function householdMembers(?string $householdId): array
    {
        if ($householdId === null || ! Str::isUuid($householdId)) {
            return [];
        }
        try {
            return DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')
                ->orderBy('user_id')->limit(self::MEMBERS)->pluck('user_id')->map(fn ($v) => (string) $v)->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /** Removes the rows of one person that are older than the newest KEEP rows. Returns the count removed. */
    public function trim(string $userId): int
    {
        $cut = DB::table(self::TABLE)->where('user_id', $userId)->orderByDesc('seq')->skip(self::KEEP)->take(1)->value('seq');
        if ($cut === null) {
            return 0;
        }

        return DB::table(self::TABLE)->where('user_id', $userId)->where('seq', '<=', $cut)->delete();
    }

    /** The newest sequence number of one person, or 0 when the person has no rows. */
    public function latest(string $userId): int
    {
        return (int) (DB::table(self::TABLE)->where('user_id', $userId)->orderByDesc('seq')->take(1)->value('seq') ?? 0);
    }

    /**
     * The rows of one person after a sequence number, oldest first, at most PAGE rows.
     *
     * With no sequence number the answer holds no rows and gives the newest number, so a screen
     * starts from now. "more" says that rows are left after this page. "reset" says that rows the
     * screen did not read were removed by the trim. In both cases the screen loads its whole list.
     *
     * @param  array<int, string>  $kinds  only these kinds; empty means every kind
     * @return array{latest: int, rows: array<int, array{seq: int, kind: string, id: ?string, act: string}>, more: bool, reset: bool}
     */
    public function since(string $userId, ?int $since, array $kinds = []): array
    {
        if ($since === null) {
            return ['latest' => $this->latest($userId), 'rows' => [], 'more' => false, 'reset' => false];
        }
        $kinds = array_values(array_intersect(self::KINDS, $kinds));
        $found = DB::table(self::TABLE)->where('user_id', $userId)->where('seq', '>', $since)
            ->when($kinds !== [], fn ($q) => $q->whereIn('kind', $kinds))
            ->orderBy('seq')->limit(self::PAGE + 1)->get(['seq', 'kind', 'item_id', 'act']);
        $more = $found->count() > self::PAGE;
        $rows = $found->take(self::PAGE)->map(fn ($r) => ['seq' => (int) $r->seq, 'kind' => (string) $r->kind, 'id' => $r->item_id !== null ? (string) $r->item_id : null, 'act' => (string) $r->act])->values()->all();
        // The next read starts after the last row of a full page, or after the newest row of the person.
        $latest = $more ? $rows[count($rows) - 1]['seq'] : max($since, $this->latest($userId));

        return ['latest' => $latest, 'rows' => $rows, 'more' => $more, 'reset' => $since > 0 && $this->trimmedPast($userId, $since)];
    }

    /**
     * True when the feed of the person is full and the row the screen last read is gone.
     * Rows after that one may have been removed by the trim. The count reads at most KEEP rows.
     */
    private function trimmedPast(string $userId, int $since): bool
    {
        return DB::table(self::TABLE)->where('user_id', $userId)->count() >= self::KEEP
            && ! DB::table(self::TABLE)->where('user_id', $userId)->where('seq', '<=', $since)->exists();
    }
}
