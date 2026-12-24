<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each kind of backup runs and how many copies stay (W-0511, W-0513).
 *
 * The owner sets a plan on the Backups page, in the back-up-box guide or by voice. It is one row of
 * backup_plans. A kind with no row follows config/backup.php: people and messages each hour, files
 * each night, the whole database not at all or each week.
 *
 * The scheduler asks startsNow() each minute (routes/console.php). A kind is due when its newest backup
 * is older than the last time the plan names. A box that was off at that time makes the backup when
 * it is on again. A run that ended with no new backup is tried again after an hour, not each minute.
 */
class BackupPlans
{
    public const KINDS = ['people', 'matrix', 'files', 'database'];

    /** Each choice with the hours the newest backup may be old before it counts as missed. */
    public const EVERY = ['hourly' => 3, 'six_hours' => 9, 'daily' => 26, 'weekly' => 192, 'monthly' => 768];

    /** The minute of the hour each kind starts at, so two kinds do not start together. */
    private const MINUTE = ['people' => 0, 'matrix' => 10, 'files' => 40, 'database' => 20];

    /** Days a copy stays on the second place when the owner chose no number. An attached drive only. */
    public const DRIVE_DAYS = 90;

    private const RETRY_MINUTES = 55;

    public function __construct(private readonly BackupStore $store) {}

    public function ready(): bool
    {
        return Schema::hasTable('backup_plans');
    }

    /**
     * The plan of one kind.
     *
     * @return array{kind: string, enabled: bool, every: string, hour: int, weekday: int, keep: ?int, keep_days: ?int, timezone: string, chosen: bool, asked: bool, test_asked: bool}
     */
    public function get(string $kind): array
    {
        $row = $this->row($kind);
        $asked = ['asked' => ! empty($row->asked_at), 'test_asked' => ! empty($row->test_asked_at)];
        if ($row !== null && isset(self::EVERY[$row->every])) {
            return ['kind' => $kind, 'enabled' => $kind === 'people' || (bool) $row->enabled, 'every' => (string) $row->every, 'hour' => (int) $row->hour % 24, 'weekday' => (int) $row->weekday % 7,
                'keep' => $row->keep === null ? null : (int) $row->keep, 'keep_days' => $row->keep_days === null ? null : (int) $row->keep_days,
                'timezone' => self::zone((string) $row->timezone), 'chosen' => true] + $asked;
        }
        $weekly = trim((string) config('backup.database.plan')) === DatabasePlan::WEEKLY_DUMP;

        return ['kind' => $kind, 'enabled' => $kind !== 'database' || $weekly, 'every' => ['files' => 'daily', 'database' => 'weekly'][$kind] ?? 'hourly',
            'hour' => $kind === 'database' ? 3 : 2, 'weekday' => 0, 'keep' => null, 'keep_days' => null, 'timezone' => 'UTC', 'chosen' => false] + $asked;
    }

    /**
     * Stores the plan of one kind. Values the caller leaves out stay as they are.
     *
     * @param  array{enabled?: bool, every?: string, hour?: int, weekday?: int, keep?: ?int, keep_days?: ?int}  $d
     */
    public function save(string $kind, array $d, ?string $userId): array
    {
        if (! in_array($kind, self::KINDS, true) || ! isset(self::EVERY[$d['every'] ?? 'daily'])) {
            throw new \InvalidArgumentException('backup_plan_unknown');
        }
        $now = $this->get($kind);
        $zone = $userId !== null && Schema::hasColumn('users', 'timezone') ? DB::table('users')->where('id', $userId)->value('timezone') : null;
        $new = array_merge($now, array_intersect_key($d, array_flip(['enabled', 'every', 'hour', 'weekday', 'keep', 'keep_days'])));
        DB::table('backup_plans')->updateOrInsert(['kind' => $kind], [
            'enabled' => $kind === 'people' || $new['enabled'], 'every' => $new['every'], 'hour' => max(0, min(23, (int) $new['hour'])), 'weekday' => max(0, min(6, (int) $new['weekday'])),
            'keep' => $new['keep'] === null ? null : max(1, min(500, (int) $new['keep'])), 'keep_days' => $new['keep_days'] === null ? null : max(0, min(3650, (int) $new['keep_days'])),
            'timezone' => self::zone((string) ($zone ?: $now['timezone'])), 'set_by' => $userId, 'updated_at' => now(), 'created_at' => now(),
        ]);
        // A new plan starts with a clean record of tries.
        Cache::forget($this->tryKey($kind));

        return $this->get($kind);
    }

    /** The owner wants a backup of this kind, or a restore test ($what "test"), now. The scheduler starts it within a minute. */
    public function ask(string $kind, string $what = 'make'): void
    {
        $column = $what === 'test' ? 'test_asked_at' : 'asked_at';
        $p = $this->get($kind);
        // A kind with no row keeps the plan it follows now: the row carries the same values.
        DB::table('backup_plans')->insertOrIgnore(['kind' => $kind, 'enabled' => $p['enabled'], 'every' => $p['every'], 'hour' => $p['hour'], 'weekday' => $p['weekday'],
            'timezone' => $p['timezone'], 'created_at' => now(), 'updated_at' => now()]);
        DB::table('backup_plans')->where('kind', $kind)->update([$column => now()]);
    }

    /** The run the owner asked for has started. */
    public function started(string $kind, string $what = 'make'): void
    {
        $this->ready() && DB::table('backup_plans')->where('kind', $kind)->update([$what === 'test' ? 'test_asked_at' : 'asked_at' => null]);
    }

    /** True when a backup of this kind should have been made by now and is not there. */
    public function due(string $kind): bool
    {
        $p = $this->get($kind);
        if ($p['asked']) {
            return true;
        }
        if (! $p['enabled']) {
            return false;
        }
        $time = $this->lastTime($p);
        // A new plan starts at its next time, so a change made by day never starts a large copy by day.
        $since = $this->since($kind);
        if ($since !== null && $time->lt($since)) {
            return false;
        }
        $dir = $this->store->newest($kind);

        return $dir === null || $this->madeAt($dir)->lt($time);
    }

    /** When the owner set the plan of this kind, or null when the kind follows the settings of the box. */
    public function since(string $kind): ?CarbonImmutable
    {
        $at = $this->row($kind)?->updated_at;

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    /** due(), and no try in the last hour that gave no backup. The clock asks this more than once a minute, so it changes nothing. */
    public function startsNow(string $kind): bool
    {
        return $this->due($kind) && ($this->get($kind)['asked'] || ! Cache::has($this->tryKey($kind)));
    }

    /**
     * The scheduler starts the command now. The wish of the owner ("now") ends here: a command that stops
     * before its first step is not started again each minute. The row of the request stays, so the run
     * still knows the owner asked for it (BackupRequests::starts).
     */
    public function tried(string $kind): void
    {
        Cache::put($this->tryKey($kind), 1, now()->addMinutes(self::RETRY_MINUTES));
        $this->started($kind);
    }

    /** The plan as the pages of the box name it: hourly, "dailyAt 02:40", six_hours, weekly, monthly, or null when it is off. */
    public function word(string $kind): ?string
    {
        $p = $this->get($kind);

        return ! $p['enabled'] ? null : ($p['every'] === 'daily' ? sprintf('dailyAt %02d:%02d', $p['hour'], self::MINUTE[$kind]) : $p['every']);
    }

    /** The last time the plan names, at or before $at (now). */
    public function lastTime(array $plan, ?CarbonImmutable $at = null): CarbonImmutable
    {
        $at = ($at ?? CarbonImmutable::now())->setTimezone($plan['timezone']);
        $t = $at->setTime($at->hour, self::MINUTE[$plan['kind']] ?? 0);
        if ($plan['every'] === 'hourly') {
            return $t->gt($at) ? $t->subHour() : $t;
        }
        if ($plan['every'] === 'six_hours') {
            $t = $t->setTime($plan['hour'] % 6, $t->minute);
            for ($i = 0; $i < 4 && $t->addHours(6)->lte($at); $i++) {
                $t = $t->addHours(6);
            }

            return $t->gt($at) ? $t->subHours(6) : $t;
        }
        $t = $t->setTime($plan['hour'], $t->minute);
        if ($plan['every'] === 'daily') {
            return $t->gt($at) ? $t->subDay() : $t;
        }
        if ($plan['every'] === 'weekly') {
            $t = $t->subDays(($t->dayOfWeek - $plan['weekday'] + 7) % 7);

            return $t->gt($at) ? $t->subWeek() : $t;
        }
        $t = $t->setDay(1);

        return $t->gt($at) ? $t->subMonthNoOverflow() : $t;
    }

    /** The next time the plan names, or null when it is off. */
    public function nextTime(array $plan): ?CarbonImmutable
    {
        if (! $plan['enabled']) {
            return null;
        }
        $last = $this->lastTime($plan);

        return match ($plan['every']) {
            'hourly' => $last->addHour(),
            'six_hours' => $last->addHours(6),
            'daily' => $last->addDay(),
            'weekly' => $last->addWeek(),
            default => $last->addMonthNoOverflow(),
        };
    }

    /** Hours the newest backup may be old before the owner is told. Null: the plan is off. */
    public function limit(string $kind): ?int
    {
        $p = $this->get($kind);
        if (! $p['enabled']) {
            return null;
        }

        return $p['chosen'] ? self::EVERY[$p['every']] : (int) config("backup.missed_hours.$kind", self::EVERY[$p['every']]);
    }

    /** Copies to keep on this box, or null for the setting of the box. */
    public function keepHere(string $kind): ?int
    {
        return $this->get($kind)['keep'];
    }

    /** Days a copy stays on the second place. 0 keeps every copy. */
    public function keepDays(string $kind, string $target): int
    {
        return $this->get($kind)['keep_days'] ?? ($target === 'drive' ? self::DRIVE_DAYS : 0);
    }

    /**
     * Of the names of finished copies on the second place, those that may go. Every copy of the last
     * two days stays, then the last one of each day for $days days. The newest copy always stays.
     *
     * @param  list<string>  $names  folder names, which are UTC times
     * @return list<string>
     */
    public function outdated(array $names, int $days): array
    {
        $names = array_values(array_filter($names, fn ($n) => self::name($n)));
        rsort($names);
        if ($days <= 0 || count($names) < 2) {
            return [];
        }
        $keep = [$names[0] => true];
        $day = [];
        foreach ($names as $name) {
            $at = CarbonImmutable::createFromFormat('Ymd\THis\Z', $name, 'UTC');
            $age = $at->diffInHours(CarbonImmutable::now(), false);
            if ($age <= 48 || ($age <= $days * 24 && ! isset($day[$at->format('Ymd')]))) {
                $keep[$name] = true;
            }
            $day[$at->format('Ymd')] = true;
        }

        return array_values(array_filter($names, fn ($n) => ! isset($keep[$n])));
    }

    /** True for the name of a backup folder: a UTC time and nothing else. */
    public static function name(string $name): bool
    {
        return preg_match('/^\d{8}T\d{6}Z$/', $name) === 1;
    }

    private function madeAt(string $dir): CarbonImmutable
    {
        return self::name(basename($dir)) ? CarbonImmutable::createFromFormat('Ymd\THis\Z', basename($dir), 'UTC') : CarbonImmutable::createFromTimestamp((int) filemtime($dir));
    }

    private function row(string $kind): ?object
    {
        return $this->ready() ? DB::table('backup_plans')->where('kind', $kind)->first() : null;
    }

    private function tryKey(string $kind): string
    {
        return 'backup-plan-try:'.$kind;
    }

    private static function zone(string $zone): string
    {
        return in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
    }
}
