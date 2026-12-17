<?php

namespace App\Support\Clock;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Contracts\Cache\Factory as Cache;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Str;
use Throwable;

/**
 * "No second copy" for schedule entries, decided by process presence.
 *
 * Laravel's own guard is a cache lock that ends after N minutes. A command that lives longer
 * than N minutes then gets a second copy. A command that was killed never frees the lock and
 * blocks the next start for N minutes (routes/console.php tells that history: the pumps went
 * from 10 minutes to 2 for this reason). This guard asks the process table instead:
 *
 *   - An entry is held while its process is alive on this box. That is the process that took
 *     the guard (ID and start time), or any process that runs the same artisan command.
 *   - A holder that is not alive holds nothing. The next start goes ahead at once.
 *   - A holder on another box cannot be seen. Its guard ends at the expiry written on the
 *     entry, as before. So does every guard on a system with no /proc.
 *
 * The note of who holds an entry is a cache row of its own ("clock-holder:..."), so guards
 * left by the old lock are not read.
 */
class PresenceEventMutex implements EventMutex
{
    private ?string $box = null;

    public function __construct(
        private readonly Cache $cache,
        private readonly ProcessPresence $presence,
        private readonly ?string $store = null,
    ) {}

    public function create(Event $event)
    {
        $key = $this->key($event);
        $store = $this->cache->store($this->store);
        // Check, remove and write are three steps. Two starters that both saw "not held" could
        // both win. Where the store has locks, one short lock makes the three steps one. It is
        // held for the length of these lines only. Its expiry (10 seconds) frees it when its
        // holder was killed inside them. A starter that does not get it does not start.
        // A store whose lock cannot be used at all gives the three plain steps.
        $lock = null;
        try {
            $lock = $store->getStore() instanceof LockProvider ? $store->lock($key.':take', 10) : null;
            if ($lock !== null && ! $lock->get()) {
                return false;
            }
        } catch (Throwable) {
            $lock = null;
        }
        try {
            if ($this->held($event)) {
                return false;
            }
            // What is there now belongs to a holder that is gone.
            $store->forget($key);

            return (bool) $store->add($key, [
                'box' => $this->box(),
                'pid' => $this->presence->selfPid(),
                'start' => $this->presence->startOf($this->presence->selfPid()),
            ], max(60, (int) $event->expiresAt * 60));
        } finally {
            try {
                $lock?->release();
            } catch (Throwable) {
                // The lock ends by its expiry.
            }
        }
    }

    public function exists(Event $event)
    {
        return $this->held($event);
    }

    public function forget(Event $event)
    {
        $this->cache->store($this->store)->forget($this->key($event));
    }

    /** The artisan command line of the entry ("timers:fire"), or its event name for a callback. */
    public static function identity(Event $event): string
    {
        if (! $event instanceof CallbackEvent) {
            $identity = ProcessPresence::identityOfEventCommand($event->command);
            if ($identity !== null) {
                return $identity;
            }
        }

        return 'clock:event '.sha1($event->mutexName());
    }

    private function held(Event $event): bool
    {
        $holder = $this->cache->store($this->store)->get($this->key($event));
        $seen = $this->presence->available();
        $self = $this->presence->selfPid();

        if (is_array($holder)) {
            if (! $seen || ($holder['box'] ?? null) !== $this->box()) {
                return true;
            }
            if ($this->presence->alive((int) ($holder['pid'] ?? 0), $holder['start'] ?? null)) {
                return true;
            }
        } elseif ($holder !== null) {
            return true;
        }

        return $seen && $this->presence->running(self::identity($event), $self) !== [];
    }

    private function key(Event $event): string
    {
        return 'clock-holder:'.sha1($event->mutexName());
    }

    /**
     * The name of this box. A file in storage holds it, so it stays the same when the clock
     * container is made again, and two boxes that share a cache have two names.
     */
    private function box(): string
    {
        if ($this->box !== null) {
            return $this->box;
        }
        $file = storage_path('framework/clock-box-id');
        $id = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if ($id === '') {
            $id = Str::lower(Str::random(24));
            $tmp = $file.'.'.getmypid();
            if (@file_put_contents($tmp, $id) === false || ! @rename($tmp, $file)) {
                @unlink($tmp);
                $id = (string) gethostname();
            } else {
                $id = trim((string) @file_get_contents($file)) ?: $id;
            }
        }

        return $this->box = $id;
    }
}
