<?php

namespace App\Support\Clock;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use WeakMap;

/**
 * The rules of the clock that hold for every schedule entry. routes/console.php calls
 * register() at its top and apply() at its end, so a new entry gets them with no extra text.
 *
 *   1. Every entry is guarded against a second copy by process presence (PresenceEventMutex).
 *   2. An entry runs in the small lane of the tick (clock:tick): a branch of the one tick
 *      process, with no new PHP start. This is the default.
 *   3. An entry marked ->ownProcess() is started by the tick as its own PHP process, before
 *      the small lane, and is never waited for. The engine pumps carry this mark: the lane law
 *      (CLAUDE.md, THE MULTI-LANE AUTOSCALING PARADIGM) binds them, and no check of the small
 *      lane can delay their start.
 *   4. An entry marked ->noWait() runs in the small lane and the tick does not wait for it.
 *      It is for an entry that lives for most of the minute by design (timers:fire).
 *
 * A plain "php artisan schedule:run" still works: it runs every entry the Laravel way, with
 * the same presence guard.
 */
final class ClockGuard
{
    /** @var WeakMap<Event, true>|null */
    private static ?WeakMap $own = null;

    /** @var WeakMap<Event, true>|null */
    private static ?WeakMap $noWait = null;

    public static function register(): void
    {
        self::$own ??= new WeakMap;
        self::$noWait ??= new WeakMap;

        if (! Event::hasMacro('ownProcess')) {
            Event::macro('ownProcess', function () {
                /** @var Event $this */
                ClockGuard::markOwn($this);

                return $this->runInBackground();
            });
        }
        if (! Event::hasMacro('noWait')) {
            Event::macro('noWait', function () {
                /** @var Event $this */
                ClockGuard::markNoWait($this);

                return $this;
            });
        }
    }

    public static function markOwn(Event $event): void
    {
        self::$own ??= new WeakMap;
        self::$own[$event] = true;
    }

    public static function markNoWait(Event $event): void
    {
        self::$noWait ??= new WeakMap;
        self::$noWait[$event] = true;
    }

    public static function isOwnProcess(Event $event): bool
    {
        return isset(self::$own[$event]);
    }

    public static function isNoWait(Event $event): bool
    {
        return isset(self::$noWait[$event]);
    }

    /** Gives every entry of the schedule the presence guard. Returns the number of entries. */
    public static function apply(Schedule $schedule, ?PresenceEventMutex $mutex = null): int
    {
        $mutex ??= app(PresenceEventMutex::class);
        $n = 0;
        foreach ($schedule->events() as $event) {
            $event->preventOverlapsUsing($mutex);
            // A callback needs a name to be guarded. Every callback of the schedule has one.
            if (! $event->withoutOverlapping && (! $event instanceof CallbackEvent || is_string($event->description))) {
                $event->withoutOverlapping();
            }
            $n++;
        }

        return $n;
    }
}
