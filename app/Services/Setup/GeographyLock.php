<?php

namespace App\Services\Setup;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The geography lock of the setup flow (W-0611).
 *
 * The node operator agrees the geography and locks it. After the lock the setup flow offers no
 * control that changes the geography, and it offers the start of district generation. An operator
 * can lift the lock with an explicit act. Each act is one row in geography_lock_events, with who
 * acted and when. The newest row (highest seq) is the current state.
 *
 * The lock is a fact of the setup flow only. The geodata engine and the districting engine do not
 * read it, and this class does not change them.
 */
class GeographyLock
{
    public const TABLE = 'geography_lock_events';

    public const LOCK = 'lock';

    public const LIFT = 'lift';

    /** True when the events table exists on this box. */
    public function available(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * The current state and the newest acts.
     *
     * @return array{locked: bool, locked_at: ?string, locked_by: ?string, note: ?string, snapshot: ?array, history: list<array<string,mixed>>}
     */
    public function state(int $historyLimit = 10): array
    {
        $empty = ['locked' => false, 'locked_at' => null, 'locked_by' => null, 'note' => null, 'snapshot' => null, 'history' => []];
        if (! $this->available()) {
            return $empty;
        }

        $rows = DB::table(self::TABLE)->orderByDesc('seq')->limit(max(1, $historyLimit))->get();
        if ($rows->isEmpty()) {
            return $empty;
        }

        $latest = $rows->first();
        $locked = $latest->action === self::LOCK;

        return [
            'locked' => $locked,
            'locked_at' => $locked ? $this->iso($latest->created_at) : null,
            'locked_by' => $locked ? $latest->actor_name : null,
            'note' => $locked ? $latest->note : null,
            'snapshot' => $locked ? $this->decode($latest->snapshot) : null,
            'history' => $rows->map(fn ($r) => [
                'action' => (string) $r->action,
                'by' => $r->actor_name,
                'at' => $this->iso($r->created_at),
                'note' => $r->note,
            ])->values()->all(),
        ];
    }

    public function isLocked(): bool
    {
        return $this->state(1)['locked'];
    }

    /**
     * Record a lock act. A second lock while locked records nothing and returns false.
     *
     * @param  array<string,mixed>  $snapshot  the cheap summary of the geography at this moment
     */
    public function lock(User $actor, ?string $note, array $snapshot): bool
    {
        return $this->record(self::LOCK, $actor, $note, $snapshot);
    }

    /** Record a lift act. A lift while open records nothing and returns false. */
    public function lift(User $actor, ?string $note): bool
    {
        return $this->record(self::LIFT, $actor, $note, null);
    }

    /**
     * Write one act when it changes the state. The new seq is one above the highest seq; the
     * unique index on seq refuses a second writer that read the same highest value.
     */
    private function record(string $action, User $actor, ?string $note, ?array $snapshot): bool
    {
        return DB::transaction(function () use ($action, $actor, $note, $snapshot) {
            $latest = DB::table(self::TABLE)->orderByDesc('seq')->first(['seq', 'action']);
            $lockedNow = $latest !== null && $latest->action === self::LOCK;
            if (($action === self::LOCK) === $lockedNow) {
                return false;
            }

            $note = $note !== null ? trim($note) : null;
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid(),
                'seq' => ($latest !== null ? (int) $latest->seq : 0) + 1,
                'action' => $action,
                'actor_user_id' => (string) $actor->getKey(),
                'actor_name' => (string) ($actor->display_name ?: $actor->name),
                'note' => $note === '' ? null : $note,
                'snapshot' => $snapshot !== null ? json_encode($snapshot) : null,
                'created_at' => now(),
            ]);

            return true;
        });
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return \Illuminate\Support\Carbon::parse((string) $value)->toIso8601String();
    }

    /** @return array<string,mixed>|null */
    private function decode(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value;
        }
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : null;
    }
}
