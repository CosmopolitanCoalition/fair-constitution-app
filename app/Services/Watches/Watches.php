<?php

namespace App\Services\Watches;

use App\Services\Credentials\ServiceUses;
use App\Services\Notifier\Notifier;
use App\Services\Timers\TimerWords;
use App\Support\SpokenCodes;
use App\Support\SpokenTime;
use App\Support\ReaderLanguage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Lane watches (W-0737): the watches of each person, and the pass that checks them.
 *
 * A watch belongs to one person. The node evaluates it itself:
 *
 *   - by observe(), when code that receives a state event for a source hands the new value in, and
 *   - by pollDue(), the scheduler line, which reads the due watches in bounded batches. Each kind of
 *     source has its own interval (config watches.poll_seconds).
 *
 * When the condition is met the watch raises one signal through the notifier and ends. A watch made
 * with "every time" stays and arms again when the condition stops being met. A watch whose source
 * went away raises one signal that says so and ends. A watch past its end time ends quietly.
 */
class Watches
{
    public const TABLE = 'person_watches';

    public const ACTIVE = 'active';

    /** @var array<string, bool> */
    private static array $ready = [];

    public function __construct(private readonly WatchSources $sources) {}

    /** True when the watch table exists. A yes is kept for each process and connection; a no is read again. */
    public static function ready(): bool
    {
        return (self::$ready[DB::getDefaultConnection()] ?? false) ?: (self::$ready[DB::getDefaultConnection()] = Schema::hasTable(self::TABLE));
    }

    /** Forgets what was read about the table. Tests that build the table call this. */
    public static function reset(): void
    {
        self::$ready = [];
    }

    /**
     * Makes one watch from the words read by WatchWords and the source found by WatchSources.
     * Returns the new row, or a sentence when the person has too many watches.
     */
    public function create(string $uid, array $spec, array $source): object|string
    {
        $max = max(1, (int) config('watches.max_active', 25));
        if (DB::table(self::TABLE)->where('user_id', $uid)->where('status', self::ACTIVE)->count() >= $max) {
            return __('You have :max watches. Cancel one first.', ['max' => $max]);
        }
        $kind = (string) $source['kind'];
        $condition = (string) $spec['condition'];
        $unit = $spec['unit'] ?? null;
        $sourceUnit = (string) ($source['unit'] ?? '');
        $states = $spec['states'] ?? null;
        if ($condition === 'changes') {
            $states = $source['value'] !== null ? [strtolower((string) $source['value'])] : null;
        }
        $oneShot = in_array($kind, ['timer', 'calendar'], true);
        $row = [
            'id' => (string) Str::uuid(), 'user_id' => $uid, 'name' => mb_substr(ucfirst((string) $source['name']), 0, 120),
            'source_kind' => $kind, 'source_provider' => $source['provider'] ?? null, 'source_ref' => mb_substr((string) $source['ref'], 0, 200),
            'condition' => $condition, 'threshold' => $spec['threshold'] ?? null,
            'unit' => $unit ?? ($sourceUnit !== '' ? mb_substr($sourceUnit, 0, 16) : null),
            'scale' => $unit !== null ? WatchWords::scale($sourceUnit, $unit) : 1.0,
            'states' => $states !== null ? json_encode(array_values($states)) : null, 'state_word' => $spec['state_word'] ?? null,
            'hold_seconds' => max(0, (int) ($spec['hold_seconds'] ?? 0)), 'lead_seconds' => max(0, (int) ($spec['lead_seconds'] ?? 0)),
            'every_time' => ! $oneShot && ! empty($spec['every_time']), 'armed' => true, 'priority' => in_array((int) ($spec['priority'] ?? 2), [1, 2, 3], true) ? (int) $spec['priority'] : 2,
            'ends_at' => $spec['ends_at'] ?? null, 'status' => self::ACTIVE,
            'last_value' => $source['value'] !== null ? mb_substr((string) $source['value'], 0, 120) : null,
            'fired_count' => 0, 'created_at' => now(), 'updated_at' => now(),
        ];
        // A condition that is already met when the watch is made waits for the next time it happens.
        $w = (object) $row;
        if ($source['value'] !== null && $condition !== 'changes' && $this->met($w, (string) $source['value']) === true && ! in_array($kind, ['timer', 'calendar'], true)) {
            $row['armed'] = false;
        }
        $row['next_check_at'] = $this->nextCheck((object) $row, $source['value'] !== null ? (string) $source['value'] : null);
        DB::table(self::TABLE)->insert($row);

        return (object) $row;
    }

    /** @return list<object> the person's active watches, oldest first */
    public function active(string $uid): array
    {
        return DB::table(self::TABLE)->where('user_id', $uid)->where('status', self::ACTIVE)->orderBy('created_at')->orderBy('id')
            ->limit(max(1, (int) config('watches.max_active', 25)))->get()->all();
    }

    /** @return list<object> the person's newest watches that ended, for the page */
    public function ended(string $uid, int $limit = 20): array
    {
        return DB::table(self::TABLE)->where('user_id', $uid)->where('status', '!=', self::ACTIVE)->orderByDesc('ended_at')->limit(max(1, min(50, $limit)))->get()->all();
    }

    /** Cancels watches of the person by id. Returns how many were cancelled. */
    public function cancel(string $uid, array $ids): int
    {
        $ids = array_values(array_filter($ids, fn ($id) => Str::isUuid((string) $id)));
        if ($ids === []) {
            return 0;
        }

        return DB::table(self::TABLE)->where('user_id', $uid)->whereIn('id', $ids)->where('status', self::ACTIVE)
            ->update(['status' => 'cancelled', 'ended_reason' => __('Cancelled by you.'), 'ended_at' => now(), 'next_check_at' => null, 'updated_at' => now()]);
    }

    /** One watch as one sentence. */
    public function describe(object $w, string $tz = 'UTC'): string
    {
        $what = match ((string) $w->condition) {
            'above' => __('I tell you if it goes above :threshold', ['threshold' => WatchWords::sayValue((float) $w->threshold, $w->unit)]),
            'below' => __('I tell you if it goes below :threshold', ['threshold' => WatchWords::sayValue((float) $w->threshold, $w->unit)]),
            'becomes' => __('I tell you when it is :value', ['value' => self::stateWords($w)]),
            'changes' => __('I tell you when it changes'),
            'ends' => __('I tell you when it ends'),
            'starts' => (int) $w->lead_seconds > 0 ? __('I tell you :length before it starts', ['length' => TimerWords::say((int) $w->lead_seconds)]) : __('I tell you when it starts'),
            default => __('I watch it'),
        };
        // Each line below puts the words so far into a new sentence, so a language places them where it needs them.
        if ((int) $w->hold_seconds > 0) {
            $what = __(':said and stays that way for :length', ['said' => $what, 'length' => TimerWords::say((int) $w->hold_seconds)]);
        }
        if ($w->every_time) {
            $what = __(':said, every time', ['said' => $what]);
        }
        if ($w->ends_at !== null) {
            $what = __(':said, until :time', ['said' => $what, 'time' => SpokenTime::time(Carbon::parse((string) $w->ends_at)->setTimezone($tz))]);
        }
        if ((int) $w->priority === 1) {
            $what = __(':said, as urgent', ['said' => $what]);
        } elseif ((int) $w->priority === 3) {
            $what = __(':said, in your digest', ['said' => $what]);
        }

        return __(':name: :said.', ['name' => $w->name, 'said' => $what]);
    }

    /**
     * The scheduler pass: reads the watches that are due, a bounded batch. Returns how many it read.
     */
    public function pollDue(): int
    {
        if (! self::ready()) {
            return 0;
        }
        $due = DB::table(self::TABLE)->where('status', self::ACTIVE)->where('next_check_at', '<=', now())
            ->orderBy('next_check_at')->limit(max(1, (int) config('watches.batch', 100)))->get();
        // A connection that did not answer in this pass is not called again in this pass. Its other
        // watches wait for the retry, so one unreachable service does not hold the scheduler for a
        // full timeout per watch.
        $down = [];
        foreach ($due as $w) {
            $key = $w->source_provider !== null ? $w->user_id.'|'.$w->source_provider : null;
            if ($key !== null && isset($down[$key])) {
                $this->later($w, ['next_check_at' => now()->addSeconds(max(5, (int) config('watches.retry_seconds', 120)))]);

                continue;
            }
            if ($this->check($w) === false && $key !== null) {
                $down[$key] = true;
            }
        }
        $this->prune();

        return $due->count();
    }

    /**
     * A state event for one source of one person, from code that receives such events. Every active
     * watch of that person on that source is checked with the new value at once. The person is
     * required: an entity id such as binary_sensor.front_door is the same in every person's Home
     * Assistant, so one person's event must never check another person's watch.
     * Returns how many watches were checked.
     */
    public function observe(string $userId, string $kind, string $ref, string $value): int
    {
        if (! self::ready() || ! Str::isUuid($userId)) {
            return 0;
        }
        $rows = DB::table(self::TABLE)->where('user_id', $userId)->where('source_kind', $kind)->where('source_ref', $ref)->where('status', self::ACTIVE)
            ->limit(max(1, (int) config('watches.batch', 100)))->get();
        foreach ($rows as $w) {
            $this->check($w, ['value' => $value, 'gone' => null, 'error' => false]);
        }

        return $rows->count();
    }

    /**
     * Checks one watch. The reading is taken from the source unless one is given.
     * Returns false when the service behind the source did not answer, true otherwise.
     */
    public function check(object $w, ?array $read = null): bool
    {
        // Lane reader-language: the clock checks a watch. The reason a watch ended is kept in the language of its owner.
        return ReaderLanguage::as((string) $w->user_id, fn () => $this->checkIn($w, $read));
    }

    private function checkIn(object $w, ?array $read): bool
    {
        if ($w->ends_at !== null && now()->greaterThanOrEqualTo(Carbon::parse((string) $w->ends_at))) {
            $this->end($w, 'expired', __('Its end time passed.'));

            return true;
        }
        $read ??= ServiceUses::within(ServiceUses::ASSISTANT_TOOLS, fn () => $this->sources->read($w));
        if ($read['gone'] !== null) {
            // The source went away: the watch ends, and one signal says so.
            // Lane notifier-join: the end is claimed first. Only the check that ended it raises the signal.
            if ($this->end($w, 'gone', (string) $read['gone']) === 1) {
                $this->signal($w, __('The :name watch ended', ['name' => $w->name]), (string) $read['gone']);
            }

            return true;
        }
        if ($read['error'] || $read['value'] === null) {
            $this->later($w, ['next_check_at' => now()->addSeconds(max(5, (int) config('watches.retry_seconds', 120)))]);

            // "down" means the service itself did not answer. A device that reads "unavailable" is not that.
            return empty($read['down']);
        }
        $value = (string) $read['value'];
        $set = ['last_value' => mb_substr($value, 0, 120), 'last_checked_at' => now()];
        if ($w->condition === 'changes' && $w->states === null) {
            // The first reading of a "changes" watch is its baseline.
            $w->states = json_encode([strtolower($value)]);
            $this->later($w, $set + ['states' => $w->states, 'next_check_at' => $this->nextCheck($w, $value)]);

            return true;
        }
        $met = $this->met($w, $value);
        if ($met === null) {
            $this->later($w, $set + ['next_check_at' => now()->addSeconds(max(5, (int) config('watches.retry_seconds', 120)))]);

            return true;
        }
        if (! $met) {
            // The condition stopped: the watch arms again for the next time.
            $this->later($w, $set + ['armed' => true, 'met_since' => null, 'next_check_at' => $this->nextCheck($w, $value)]);

            return true;
        }
        if (! $w->armed) {
            $this->later($w, $set + ['next_check_at' => $this->nextCheck($w, $value)]);

            return true;
        }
        if ((int) $w->hold_seconds > 0) {
            $since = $w->met_since !== null ? Carbon::parse((string) $w->met_since) : now();
            $due = $since->copy()->addSeconds((int) $w->hold_seconds);
            if (now()->lessThan($due)) {
                $next = $this->nextCheck($w, $value);
                $this->later($w, $set + ['met_since' => $since, 'next_check_at' => $next->lessThan($due) ? $next : $due]);

                return true;
            }
        }
        $this->fire($w, $value, $set);

        return true;
    }

    /**
     * The condition met, so the watch ends or waits for the next time, and one signal goes.
     *
     * Lane notifier-join: the watch is claimed with a guarded update BEFORE the signal. A poll and an
     * event check that meet on the same watch both reach this point. Only the one whose update
     * changed the row raises the signal: a one-shot watch must still be active, a watch that tells
     * every time must still be armed.
     */
    private function fire(object $w, string $value, array $set): void
    {
        // Lane reader-language: the words are made in the language of the owner of the watch, not of the check that runs.
        [$title, $body] = [fn () => $this->words($w, $value)[0], fn () => $this->words($w, $value)[1]];
        if ($w->every_time) {
            $claimed = DB::table(self::TABLE)->where('id', $w->id)->where('status', self::ACTIVE)->where('armed', true)->update($set + [
                'armed' => false, 'met_since' => null, 'fired_count' => (int) $w->fired_count + 1, 'fired_at' => now(),
                'next_check_at' => $this->nextCheck($w, $value), 'last_checked_at' => now(), 'updated_at' => now(),
            ]);
        } else {
            $claimed = DB::table(self::TABLE)->where('id', $w->id)->where('status', self::ACTIVE)->update($set + [
                'status' => 'done', 'fired_count' => (int) $w->fired_count + 1, 'fired_at' => now(), 'ended_reason' => __('Told you.'), 'ended_at' => now(),
                'next_check_at' => null, 'updated_at' => now(),
            ]);
        }
        if ($claimed === 1) {
            $this->signal($w, $title, $body);
        }
    }

    /**
     * Is the condition met by this reading? Null when the reading cannot be judged, for example a
     * word where a number was expected.
     */
    public function met(object $w, string $value): ?bool
    {
        $v = strtolower(trim($value));
        switch ((string) $w->condition) {
            case 'above':
            case 'below':
                if (! is_numeric($v)) {
                    return null;
                }
                $reading = (float) $v * (float) ($w->scale ?: 1);

                return $w->condition === 'above' ? $reading > (float) $w->threshold : $reading < (float) $w->threshold;
            case 'becomes':
                return in_array($v, self::states($w), true);
            case 'changes':
                return ! in_array($v, self::states($w), true);
            case 'ends':
                return $v === 'ended';
            case 'starts':
                try {
                    return now()->greaterThanOrEqualTo(Carbon::parse($value)->subSeconds((int) $w->lead_seconds));
                } catch (\Throwable) {
                    return null;
                }
            default:
                return null;
        }
    }

    /** The title and body of the signal for a met condition. */
    private function words(object $w, string $value): array
    {
        $name = (string) $w->name;
        $held = (int) $w->hold_seconds > 0 ? ' '.__('It stayed that way for :hold_seconds.', ['hold_seconds' => TimerWords::say((int) $w->hold_seconds)]) : '';
        $reading = is_numeric($value) ? (float) $value * (float) ($w->scale ?: 1) : null;

        return match ((string) $w->condition) {
            'above' => [__(':name is above :value', ['name' => $name, 'value' => WatchWords::sayValue((float) $w->threshold, $w->unit)]), __('It reads :reading.', ['reading' => WatchWords::sayValue((float) $reading, $w->unit)]).$held],
            'below' => [__(':name is below :value', ['name' => $name, 'value' => WatchWords::sayValue((float) $w->threshold, $w->unit)]), __('It reads :reading.', ['reading' => WatchWords::sayValue((float) $reading, $w->unit)]).$held],
            'becomes' => [__(':name is :state', ['name' => $name, 'state' => self::stateWords($w)]), trim($held)],
            'changes' => [__(':name changed', ['name' => $name]), __('It is :value now.', ['value' => $value])],
            'ends' => [__(':name ended', ['name' => $name]), ''],
            'starts' => [(int) $w->lead_seconds > 0 ? __(':name starts in :length', ['name' => $name, 'length' => TimerWords::say((int) $w->lead_seconds)]) : __(':name starts now', ['name' => $name]), ''],
            default => [$name, ''],
        };
    }

    /** Raises one signal to the watch's owner through the one notifier. */
    private function signal(object $w, string|\Closure $title, string|\Closure $body): void
    {
        rescue(fn () => app(Notifier::class)->toPerson((string) $w->user_id, 'watch', (int) $w->priority ?: 2, $title, $body, 'watch:'.$w->id), null, true);
    }

    /** Ends the watch while it is still active. Returns 1 when this call ended it, 0 when another did. */
    private function end(object $w, string $status, string $why): int
    {
        return DB::table(self::TABLE)->where('id', $w->id)->where('status', self::ACTIVE)->update([
            'status' => $status, 'ended_reason' => mb_substr($why, 0, 160), 'ended_at' => now(), 'next_check_at' => null, 'updated_at' => now(),
        ]);
    }

    private function later(object $w, array $set): void
    {
        DB::table(self::TABLE)->where('id', $w->id)->where('status', self::ACTIVE)->update($set + ['last_checked_at' => now(), 'updated_at' => now()]);
    }

    /** When the watch is read next: its source interval, or the moment an event's signal is due when that comes sooner. */
    private function nextCheck(object $w, ?string $value): Carbon
    {
        $next = now()->addSeconds(max(5, (int) config('watches.poll_seconds.'.$w->source_kind, 60)));
        if ($w->condition === 'starts' && $value !== null) {
            try {
                $due = Carbon::parse($value)->subSeconds((int) $w->lead_seconds);
                if ($due->greaterThan(now()) && $due->lessThan($next)) {
                    return $due;
                }
            } catch (\Throwable) {
                // An unreadable time waits for the next interval.
            }
        }

        return $next;
    }

    /** Ended watches go after the keep_days setting, a bounded batch each pass. */
    private function prune(): void
    {
        $ids = DB::table(self::TABLE)->where('status', '!=', self::ACTIVE)->where('ended_at', '<', now()->subDays(max(1, (int) config('watches.keep_days', 7))))
            ->orderBy('ended_at')->limit(500)->pluck('id');
        if ($ids->isNotEmpty()) {
            DB::table(self::TABLE)->whereIn('id', $ids)->delete();
        }
    }

    /** @return list<string> */
    private static function states(object $w): array
    {
        $s = json_decode((string) ($w->states ?? '[]'), true);

        return is_array($s) ? array_map(fn ($x) => strtolower((string) $x), $s) : [];
    }

    /** The state a "becomes" watch waits for, in words. */
    private static function stateWords(object $w): string
    {
        return (string) $w->state_word === '' ? __('in that state') : SpokenCodes::word('watch_state', (string) $w->state_word);
    }
}
