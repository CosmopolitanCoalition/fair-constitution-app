<?php

namespace App\Services\Timers;

use App\Jobs\Timers\RingTimersJob;
use App\Services\Notifications\AppNotificationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane timers (W-0623): the timers and alarms of one person.
 *
 * A timer and an alarm belong to one person. Each has a name and an end time stored on the node,
 * so it survives a reload and a restart. Every screen counts down from the stored end time. A
 * paused timer keeps the seconds that were left and has no end time.
 *
 * fireDue() is the one place that rings. It is called by a queued job that waits until the end
 * time, and by the scheduled command as a backstop. Each ring is claimed with a conditional
 * update, so two callers at the same moment ring once. A ringing timer rings again after the
 * person's repeat time until the person dismisses it or the ring limit is reached. Each ring sends
 * a web push to the person's own devices under their notification settings.
 *
 * Every change names the owner, so a person can change only their own timers.
 */
class Timers
{
    /** The states in which a timer is shown and counts. */
    public const ACTIVE = ['running', 'paused', 'ringing'];

    /** The states that end a timer. */
    public const ENDED = ['done', 'dismissed', 'cancelled'];

    public const KINDS = ['timer', 'alarm'];

    /** The most timers and alarms one person has at a time. */
    public const MAX_ACTIVE = 20;

    /** The longest timer, and the furthest ahead an alarm is set: one day. */
    public const MAX_SECONDS = 86400;

    public const DEFAULTS = ['repeat_seconds' => 30, 'ring_limit' => 10, 'push' => true];

    /** The bounds of the ring choices. */
    public const REPEAT_MIN = 10;

    public const REPEAT_MAX = 300;

    public const LIMIT_MIN = 1;

    public const LIMIT_MAX = 60;

    /** The most rows one pass of fireDue() reads of each kind. */
    private const BATCH = 200;

    /** Ended timers are kept this many days, then removed. */
    private const KEEP_DAYS = 2;

    private const TABLE = 'person_timers';

    public function __construct(private readonly AppNotificationService $outbox) {}

    /** True when this node has the timer tables. */
    public static function ready(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /**
     * Starts a timer for the person. Returns the timer, or a sentence when it cannot start.
     *
     * @return array<string, mixed>|string
     */
    public function start(string $uid, int $seconds, string $name = '', bool $showRoom = false): array|string
    {
        if ($seconds < 1) {
            return __('Say how long the timer is.');
        }
        if ($seconds > self::MAX_SECONDS) {
            return __('A timer can be at most one day long.');
        }

        return $this->make($uid, 'timer', $seconds, now()->utc()->addSeconds($seconds), $name, $showRoom);
    }

    /**
     * Sets an alarm for the person at a moment within the next day.
     *
     * @return array<string, mixed>|string
     */
    public function alarm(string $uid, Carbon $at, string $name = '', bool $showRoom = false): array|string
    {
        $at = $at->copy()->utc();
        $seconds = (int) now()->utc()->diffInSeconds($at, false);
        if ($seconds < 1) {
            return __('That time has passed. Say a time that is still to come.');
        }
        if ($seconds > self::MAX_SECONDS) {
            return __('An alarm can be set at most one day ahead.');
        }

        return $this->make($uid, 'alarm', $seconds, $at, $name, $showRoom);
    }

    /** @return array<string, mixed>|string */
    private function make(string $uid, string $kind, int $seconds, Carbon $endsAt, string $name, bool $showRoom): array|string
    {
        if (DB::table(self::TABLE)->where('user_id', $uid)->whereIn('status', self::ACTIVE)->count() >= self::MAX_ACTIVE) {
            return trans_choice('{1} You have :max_active timer and alarms already. Cancel one first.|[2,*] You have :max_active timers and alarms already. Cancel one first.', self::MAX_ACTIVE, ['max_active' => self::MAX_ACTIVE]);
        }
        $id = (string) Str::uuid();
        DB::table(self::TABLE)->insert([
            'id' => $id, 'user_id' => $uid, 'kind' => $kind, 'name' => self::cleanName($name),
            'duration_seconds' => $seconds, 'ends_at' => $endsAt, 'status' => 'running', 'show_room' => $showRoom,
            'ring_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->wake($endsAt);

        return $this->view($this->find($uid, $id));
    }

    /** Pauses a running timer. An alarm is not paused. Returns the timer, or a sentence. */
    public function pause(string $uid, string $id): array|string
    {
        $t = $this->find($uid, $id);
        if ($t === null) {
            return __('I found no such timer.');
        }
        if ($t->kind === 'alarm') {
            return __('An alarm cannot be paused. You can cancel it.');
        }
        if ($t->status !== 'running') {
            return $t->status === 'paused' ? __('That timer is paused already.') : __('That timer is not running.');
        }
        $left = max(1, $this->secondsLeft($t));
        DB::table(self::TABLE)->where('id', $t->id)->where('status', 'running')
            ->update(['status' => 'paused', 'ends_at' => null, 'remaining_seconds' => $left, 'updated_at' => now()]);

        return $this->view($this->find($uid, $id));
    }

    /** Starts a paused timer again from the seconds that were left. */
    public function resume(string $uid, string $id): array|string
    {
        $t = $this->find($uid, $id);
        if ($t === null) {
            return __('I found no such timer.');
        }
        if ($t->status !== 'paused') {
            return __('That timer is not paused.');
        }
        $ends = now()->utc()->addSeconds(max(1, (int) $t->remaining_seconds));
        DB::table(self::TABLE)->where('id', $t->id)->where('status', 'paused')
            ->update(['status' => 'running', 'ends_at' => $ends, 'remaining_seconds' => null, 'updated_at' => now()]);
        $this->wake($ends);

        return $this->view($this->find($uid, $id));
    }

    /**
     * Adds time to a timer. A paused timer keeps more seconds. A ringing or finished-ringing timer
     * starts again for the added time, so "add five minutes" after a ring is a snooze.
     */
    public function add(string $uid, string $id, int $seconds): array|string
    {
        $t = $this->find($uid, $id);
        if ($t === null) {
            return __('I found no such timer.');
        }
        if ($seconds < 1) {
            return __('Say how much time to add.');
        }
        // A timer the person cancelled or stopped is over. Only a timer that still counts, rings or rang to its limit takes more time.
        if (in_array($t->status, ['cancelled', 'dismissed'], true)) {
            return __('I found no such timer.');
        }
        if ($t->status === 'paused') {
            $left = min(self::MAX_SECONDS, (int) $t->remaining_seconds + $seconds);
            DB::table(self::TABLE)->where('id', $t->id)->update(['remaining_seconds' => $left, 'duration_seconds' => (int) $t->duration_seconds + $seconds, 'updated_at' => now()]);

            return $this->view($this->find($uid, $id));
        }
        $base = $t->status === 'running' ? max(0, $this->secondsLeft($t)) : 0;
        $ends = now()->utc()->addSeconds(min(self::MAX_SECONDS, $base + $seconds));
        DB::table(self::TABLE)->where('id', $t->id)->update([
            'status' => 'running', 'ends_at' => $ends, 'remaining_seconds' => null, 'ring_count' => 0, 'next_ring_at' => null,
            'finished_at' => null, 'duration_seconds' => (int) $t->duration_seconds + $seconds, 'updated_at' => now(),
        ]);
        $this->wake($ends);

        return $this->view($this->find($uid, $id));
    }

    /** Cancels a timer or alarm. A ringing one is dismissed. */
    public function cancel(string $uid, string $id): array|string
    {
        $t = $this->find($uid, $id);
        if ($t === null || ! in_array($t->status, self::ACTIVE, true)) {
            return __('I found no such timer.');
        }
        $status = $t->status === 'ringing' ? 'dismissed' : 'cancelled';
        DB::table(self::TABLE)->where('id', $t->id)->update(['status' => $status, 'next_ring_at' => null, 'finished_at' => now(), 'updated_at' => now()]);

        return $this->view($this->find($uid, $id));
    }

    /** Stops a ringing timer. It rings no more on any device. */
    public function dismiss(string $uid, string $id): array|string
    {
        $t = $this->find($uid, $id);
        if ($t === null || $t->status !== 'ringing') {
            return __('That timer is not ringing.');
        }

        return $this->cancel($uid, $id);
    }

    /** The owner lets the shared display of their household show this timer, or takes that back. */
    public function showRoom(string $uid, string $id, bool $show): array|string
    {
        $t = $this->find($uid, $id);
        if ($t === null) {
            return __('I found no such timer.');
        }
        DB::table(self::TABLE)->where('id', $t->id)->update(['show_room' => $show, 'updated_at' => now()]);

        return $this->view($this->find($uid, $id));
    }

    /** One timer of the person, or null. Another person's timer is never found. */
    public function find(string $uid, string $id): ?object
    {
        return Str::isUuid($id) ? DB::table(self::TABLE)->where('id', $id)->where('user_id', $uid)->first() : null;
    }

    /**
     * The active timers of the person, soonest end first. A paused timer comes after the running ones.
     *
     * @return list<object>
     */
    public function active(string $uid): array
    {
        return DB::table(self::TABLE)->where('user_id', $uid)->whereIn('status', self::ACTIVE)
            ->orderByRaw("case when status = 'ringing' then 0 when status = 'running' then 1 else 2 end")->orderBy('ends_at')->orderBy('created_at')
            ->limit(self::MAX_ACTIVE)->get()->all();
    }

    /**
     * The active timers that other members of a household chose to show to the room. The member
     * list comes from the shared display (at most 50 people), so no large table is read.
     *
     * @param  array<string, string>  $members  user id to the name shown on the picker
     * @return list<array<string, mixed>>
     */
    public function room(array $members, string $exceptUid): array
    {
        $ids = array_values(array_filter(array_keys($members), fn ($u) => $u !== $exceptUid && Str::isUuid($u)));
        if ($ids === []) {
            return [];
        }
        $rows = DB::table(self::TABLE)->whereIn('user_id', $ids)->whereIn('status', self::ACTIVE)->where('show_room', true)
            ->orderBy('ends_at')->limit(self::MAX_ACTIVE)->get();

        return $rows->map(fn ($t) => $this->view($t) + ['owner' => (string) ($members[(string) $t->user_id] ?? '')])->values()->all();
    }

    /**
     * Rings every timer whose end time came, and rings again every ringing timer whose repeat time
     * came. Removes ended timers older than KEEP_DAYS. Returns the number of rings made.
     */
    public function fireDue(): int
    {
        if (! self::ready()) {
            return 0;
        }
        $rings = 0;
        $now = now()->utc();
        $due = DB::table(self::TABLE)->where('status', 'running')->where('ends_at', '<=', $now)->orderBy('ends_at')->limit(self::BATCH)->get();
        foreach ($due as $t) {
            $s = $this->settings((string) $t->user_id);
            $next = $now->copy()->addSeconds($s['repeat_seconds']);
            $claimed = DB::table(self::TABLE)->where('id', $t->id)->where('status', 'running')->where('ends_at', '<=', $now)
                ->update(['status' => 'ringing', 'ring_count' => 1, 'rang_at' => $now, 'next_ring_at' => $next, 'updated_at' => now()]);
            if ($claimed === 1) {
                $rings++;
                $this->ring($t, 1, $s);
                $this->wake($next);
            }
        }
        $again = DB::table(self::TABLE)->where('status', 'ringing')->where('next_ring_at', '<=', $now)->orderBy('next_ring_at')->limit(self::BATCH)->get();
        foreach ($again as $t) {
            $s = $this->settings((string) $t->user_id);
            $count = (int) $t->ring_count;
            if ($count >= $s['ring_limit']) {
                // The ring limit is reached. The timer stops ringing and shows as done.
                DB::table(self::TABLE)->where('id', $t->id)->where('status', 'ringing')->where('ring_count', $count)
                    ->update(['status' => 'done', 'next_ring_at' => null, 'finished_at' => now(), 'updated_at' => now()]);

                continue;
            }
            $next = $now->copy()->addSeconds($s['repeat_seconds']);
            $claimed = DB::table(self::TABLE)->where('id', $t->id)->where('status', 'ringing')->where('ring_count', $count)
                ->update(['ring_count' => $count + 1, 'next_ring_at' => $next, 'updated_at' => now()]);
            if ($claimed === 1) {
                $rings++;
                $this->ring($t, $count + 1, $s);
                $this->wake($next);
            }
        }
        $old = DB::table(self::TABLE)->where('finished_at', '<', $now->copy()->subDays(self::KEEP_DAYS))->orderBy('finished_at')->limit(self::BATCH)->pluck('id');
        if ($old->isNotEmpty()) {
            DB::table(self::TABLE)->whereIn('id', $old)->delete();
        }

        return $rings;
    }

    /**
     * The next moment a timer ends or rings again, or null when nothing waits. Two indexed reads.
     */
    public function nextDue(): ?Carbon
    {
        if (! self::ready()) {
            return null;
        }
        $a = DB::table(self::TABLE)->where('status', 'running')->whereNotNull('ends_at')->orderBy('ends_at')->value('ends_at');
        $b = DB::table(self::TABLE)->where('status', 'ringing')->whereNotNull('next_ring_at')->orderBy('next_ring_at')->value('next_ring_at');
        $next = null;
        foreach ([$a, $b] as $v) {
            if ($v !== null) {
                $at = Carbon::parse((string) $v, 'UTC');
                $next = $next === null || $at->lessThan($next) ? $at : $next;
            }
        }

        return $next;
    }

    /**
     * One ring: a web push to every device of the owner, under the owner's notification settings.
     * The displays see the ring at their next read of the timers. A failed push never stops a ring.
     *
     * @param  array{repeat_seconds: int, ring_limit: int, push: bool}  $s
     */
    private function ring(object $t, int $count, array $s): void
    {
        // Lane notifier-join: the ring is a signal of the one notifier, which records it and sends the phone notice.
        // A box without the notifier tables keeps the old path below.
        try {
            if (app(\App\Services\Notifier\NoticeBridge::class)->timerRing($t, $count, $s)) {
                return;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        if (! $s['push'] || ! Schema::hasTable('web_push_subscriptions') || ! Schema::hasTable('web_push_deliveries')) {
            return;
        }
        try {
            // A ring that waits past the next ring is of no use, so it expires then. Quiet hours hold it past that, so it is not sent.
            // The moment is part of the key. A timer that rang, got more time and rings again has the same ring numbers, and the outbox keeps one row for each key.
            $this->outbox->toPerson((string) $t->user_id, 'reminders', 'timer:'.$t->id.':'.$count.':'.now()->getTimestamp(),
                ['timer_id' => (string) $t->id, 'ring' => $count], now()->addSeconds(max(60, $s['repeat_seconds'])));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Asks the queue to run fireDue() at a moment. A queue that does not wait runs it now, and that pass rings nothing early. */
    private function wake(Carbon $at): void
    {
        try {
            RingTimersJob::dispatch()->delay($at->copy()->addSecond());
        } catch (\Throwable $e) {
            // The scheduled command rings the timer when the queue is not there.
            report($e);
        }
    }

    /** @return array{repeat_seconds: int, ring_limit: int, push: bool} */
    public function settings(string $uid): array
    {
        $row = Schema::hasTable('timer_settings') ? DB::table('timer_settings')->where('user_id', $uid)->first() : null;
        if (! $row) {
            return self::DEFAULTS;
        }

        return [
            'repeat_seconds' => max(self::REPEAT_MIN, min(self::REPEAT_MAX, (int) $row->repeat_seconds)),
            'ring_limit' => max(self::LIMIT_MIN, min(self::LIMIT_MAX, (int) $row->ring_limit)),
            'push' => (bool) $row->push,
        ];
    }

    /** Saves the person's ring choices. Values outside the bounds are brought inside them. */
    public function saveSettings(string $uid, array $in): array
    {
        $s = $this->settings($uid);
        $set = [
            'repeat_seconds' => max(self::REPEAT_MIN, min(self::REPEAT_MAX, (int) ($in['repeat_seconds'] ?? $s['repeat_seconds']))),
            'ring_limit' => max(self::LIMIT_MIN, min(self::LIMIT_MAX, (int) ($in['ring_limit'] ?? $s['ring_limit']))),
            'push' => array_key_exists('push', $in) ? (bool) $in['push'] : $s['push'],
        ];
        DB::table('timer_settings')->where('user_id', $uid)->exists()
            ? DB::table('timer_settings')->where('user_id', $uid)->update($set + ['updated_at' => now()])
            : DB::table('timer_settings')->insert($set + ['user_id' => $uid, 'created_at' => now(), 'updated_at' => now()]);

        return $this->settings($uid);
    }

    /** Whole seconds left on a timer now. A paused timer gives its kept seconds. */
    public function secondsLeft(object $t): int
    {
        if ($t->status === 'paused') {
            return (int) $t->remaining_seconds;
        }
        if ($t->ends_at === null) {
            return 0;
        }

        return max(0, (int) ceil(now()->utc()->diffInSeconds(Carbon::parse((string) $t->ends_at, 'UTC'), false)));
    }

    /**
     * A timer as the pages read it. The end time is given as one instant with its zone, so each
     * screen counts down from the node's end time.
     *
     * @return array<string, mixed>
     */
    public function view(?object $t): array
    {
        if ($t === null) {
            return [];
        }

        return [
            'id' => (string) $t->id, 'kind' => (string) $t->kind, 'name' => (string) $t->name, 'status' => (string) $t->status,
            'ends_at' => $t->ends_at !== null ? Carbon::parse((string) $t->ends_at, 'UTC')->utc()->toIso8601String() : null,
            'remaining_seconds' => $this->secondsLeft($t), 'duration_seconds' => (int) $t->duration_seconds,
            'show_room' => (bool) $t->show_room, 'ring_count' => (int) $t->ring_count,
        ];
    }

    /** A name of at most 80 characters, with no marks that would read badly aloud. */
    public static function cleanName(string $name): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', strip_tags($name))), 0, 80);
    }
}
