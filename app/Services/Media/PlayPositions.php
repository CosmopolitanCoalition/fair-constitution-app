<?php

namespace App\Services\Media;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * W-0594 - how far one person got in a film or a sound file, kept on the node.
 *
 * The player saves the position while it plays, and once on pause, stop and page leave. Another
 * device of the same person asks for the position and offers to resume. An item the person
 * finished is marked finished and is not offered again.
 *
 * Every row belongs to one person and every read and write is by that person's id. A row holds
 * the path, the name, the kind and numbers. It never holds anything else the browser sends.
 * A shared display with no person signed in does not reach this class: the player keeps the
 * position on that device only.
 */
class PlayPositions
{
    /** The kinds of item the player keeps a position for. */
    public const KINDS = ['video', 'audio'];

    /** The events the player sends. "tick" is the save while it plays. The others are final saves. */
    public const EVENTS = ['tick', 'pause', 'stop', 'leave', 'ended'];

    /** While an item plays, one save in this many seconds is kept. A final save is always kept. */
    public const TICK_SECONDS = 15;

    /** An item shorter than this is not kept: nobody resumes a short song. */
    public const MIN_LENGTH = 300;

    /** A position before this many seconds is not offered: the person only just began. */
    public const MIN_OFFER = 10;

    /** An item is finished when this share of it has played. */
    public const FINISHED_SHARE = 0.95;

    /** The most rows one person has. The oldest rows leave first. */
    public const MAX_ROWS = 200;

    /** The most items one read of the continue list returns. */
    public const MAX_LIST = 24;

    /** Whether the table exists. A "yes" is remembered. */
    private ?bool $ready = null;

    /**
     * Saves the position of one item for one person.
     * Returns "kept" true when the row was written, and "finished" when the item is now finished.
     *
     * @param  array{path: string, kind: string, name?: ?string}  $item
     * @return array{kept: bool, finished: bool, reason: ?string}
     */
    public function save(string $userId, array $item, int $position, ?int $length, string $event = 'tick'): array
    {
        $path = self::cleanPath((string) ($item['path'] ?? ''));
        $kind = (string) ($item['kind'] ?? '');
        if (! $this->ready() || $path === null || ! in_array($kind, self::KINDS, true) || ! in_array($event, self::EVENTS, true)) {
            return ['kept' => false, 'finished' => false, 'reason' => 'refused'];
        }
        $length = $length !== null && $length > 0 ? $length : null;
        if ($length !== null && $length < self::MIN_LENGTH) {
            return ['kept' => false, 'finished' => false, 'reason' => 'short'];
        }
        $position = max(0, $length !== null ? min($position, $length) : $position);
        $hash = hash('sha256', $path);
        $row = DB::table('play_positions')->where('user_id', $userId)->where('item_hash', $hash)->first(['id', 'length_seconds', 'updated_at']);

        // While the item plays, a save that comes too soon after the last one is not written.
        if ($event === 'tick' && $row !== null && Carbon::parse((string) $row->updated_at)->greaterThan(now()->subSeconds(self::TICK_SECONDS))) {
            return ['kept' => false, 'finished' => false, 'reason' => 'too_soon'];
        }
        $length ??= $row !== null && $row->length_seconds !== null ? (int) $row->length_seconds : null;
        $finished = $event === 'ended' || ($length !== null && $position >= (int) floor($length * self::FINISHED_SHARE));
        $name = mb_substr(trim((string) ($item['name'] ?? '')), 0, 255);
        $values = [
            'kind' => $kind, 'path' => $path, 'name' => $name !== '' ? $name : basename($path),
            // A finished item starts from the beginning the next time.
            'position_seconds' => $finished ? 0 : $position, 'length_seconds' => $length,
            'finished' => $finished, 'updated_at' => now(),
        ];
        if ($row !== null) {
            DB::table('play_positions')->where('id', $row->id)->where('user_id', $userId)->update($values);
        } else {
            // Two devices can send the first save of one item at the same moment. The second one adds nothing.
            DB::table('play_positions')->insertOrIgnore($values + ['id' => (string) Str::uuid(), 'user_id' => $userId, 'item_hash' => $hash, 'created_at' => now()]);
            $this->trim($userId);
        }

        return ['kept' => true, 'finished' => $finished, 'reason' => null];
    }

    /**
     * The position to offer for one item, or null when there is nothing to resume: no row, a
     * finished item, or a position at the very beginning.
     *
     * @return array{position: int, length: ?int, at: string}|null
     */
    public function offer(string $userId, string $path): ?array
    {
        $path = self::cleanPath($path);
        if (! $this->ready() || $path === null || self::closedCheck($userId)($path)) {
            return null;
        }
        $row = DB::table('play_positions')->where('user_id', $userId)->where('item_hash', hash('sha256', $path))
            ->first(['position_seconds', 'length_seconds', 'finished', 'updated_at']);
        if ($row === null || (bool) $row->finished || (int) $row->position_seconds < self::MIN_OFFER) {
            return null;
        }

        return [
            'position' => (int) $row->position_seconds,
            'length' => $row->length_seconds === null ? null : (int) $row->length_seconds,
            'at' => Carbon::parse((string) $row->updated_at)->toIso8601String(),
        ];
    }

    /**
     * The items the person began and did not finish, the latest first. For the home page.
     *
     * @return list<array{path: string, kind: string, name: string, position: int, length: ?int, at: string}>
     */
    public function continueList(string $userId, int $limit = 12): array
    {
        if (! $this->ready()) {
            return [];
        }
        $rows = DB::table('play_positions')->where('user_id', $userId)->where('finished', false)
            ->where('position_seconds', '>=', self::MIN_OFFER)->orderByDesc('updated_at')->orderBy('id')
            ->get(['path', 'kind', 'name', 'position_seconds', 'length_seconds', 'updated_at']);
        // A file of a locked library shows no title here while the locked area is closed.
        $closed = self::closedCheck($userId);
        $rows = $rows->reject(fn ($r) => $closed((string) $r->path))->take(max(1, min(self::MAX_LIST, $limit)))->values();

        return $rows->map(fn ($r) => [
            'path' => (string) $r->path, 'kind' => (string) $r->kind, 'name' => (string) $r->name,
            'position' => (int) $r->position_seconds,
            'length' => $r->length_seconds === null ? null : (int) $r->length_seconds,
            'at' => Carbon::parse((string) $r->updated_at)->toIso8601String(),
        ])->all();
    }

    /**
     * True for a path in a library its owner locked, while the locked area is closed (W-0607). When the check cannot run, every path counts as closed.
     *
     * @return callable(string): bool
     */
    private static function closedCheck(string $userId): callable
    {
        return rescue(fn () => app(\App\Services\Personal\Groupings::class)->mediaHiddenCheck($userId), fn () => fn (string $path): bool => true, false);
    }

    /** The person starts one item again, or takes it off the continue list. Returns whether a row left. */
    public function forget(string $userId, string $path): bool
    {
        $path = self::cleanPath($path);
        if (! $this->ready() || $path === null) {
            return false;
        }

        return DB::table('play_positions')->where('user_id', $userId)->where('item_hash', hash('sha256', $path))->delete() > 0;
    }

    /** Every position of one person leaves. The code that deletes an account calls this. Returns the number of rows. */
    public function forgetPerson(string $userId): int
    {
        return $this->ready() ? DB::table('play_positions')->where('user_id', $userId)->delete() : 0;
    }

    /** Keeps the latest MAX_ROWS rows of one person. Both reads use the index on the person. */
    private function trim(string $userId): void
    {
        $extra = DB::table('play_positions')->where('user_id', $userId)->orderByDesc('updated_at')->orderBy('id')
            ->offset(self::MAX_ROWS)->limit(50)->pluck('id');
        if ($extra->isNotEmpty()) {
            DB::table('play_positions')->where('user_id', $userId)->whereIn('id', $extra->all())->delete();
        }
    }

    /**
     * The path as the media folder names it: forward slashes, no slash at either end.
     * Null for an empty path, a path that is too long, a path with a control character, or a path that climbs out with "..".
     */
    private static function cleanPath(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '' || mb_strlen($path) > 1000 || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '..') {
                return null;
            }
        }

        return $path;
    }

    /** A node before its database update has no table. Nothing is kept there. */
    private function ready(): bool
    {
        if ($this->ready !== true) {
            $this->ready = (bool) rescue(fn () => Schema::hasTable('play_positions'), false, false);
        }

        return $this->ready;
    }
}
