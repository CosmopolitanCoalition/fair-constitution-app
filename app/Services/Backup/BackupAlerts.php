<?php

namespace App\Services\Backup;

use Closure;
use App\Support\ReaderLanguage;
use App\Services\Display\DisplayAlerts;
use App\Services\Notifier\Notifier;
use App\Support\RealPeople;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Work row W-0920: a failed or missed backup tells the owner of the box.
 *
 *   failed()  a backup, its check or its copy to the second place failed: one P2 signal to the
 *             operator of the box. Called by the backup commands, the check and the delivery.
 *   missed()  the newest backup of a kind is older than its schedule allows (people and messages: hourly;
 *             files: nightly; the whole database: weekly, when chosen), or there is no people backup on a box that has run
 *             longer than that: one P2 signal. Called by the scheduler each hour (routes/console.php).
 *
 * Each problem raises one signal: the key names the action, the kind and the backup, and a second
 * call with the same key within two days sends nothing. The notifier applies the rules of the
 * operator (quiet hours, presence). The words name the backup and never its contents or a key.
 */
class BackupAlerts
{
    public const OPEN = '/node/backups';

    /** Work row W-0555: how long the banner of a finished backup stays in the queue. */
    private const DONE_MINUTES = 1440;

    /** The most operators one alert reaches. */
    private const OPERATORS = 20;

    private const KIND_WORDS = ['people' => 'the people backup', 'matrix' => 'the messages backup', 'files' => 'the files backup', 'database' => 'the database backup'];

    /** The same kinds without "the", for a sentence that says there is none. */
    private const KIND_BARE = ['people' => 'people backup', 'matrix' => 'messages backup', 'files' => 'files backup', 'database' => 'database backup'];

    private const ACTION_WORDS = ['make' => 'did not finish', 'check' => 'failed its check', 'deliver' => 'did not reach the second place', 'restore' => 'did not pass its restore test'];

    public function __construct(private readonly BackupStore $store) {}

    /** A backup, its check or its delivery failed. Returns the signal id, or null when nothing was sent. */
    public function failed(string $action, string $kind, string $backup = ''): ?string
    {
        $what = fn () => \App\Support\Words::word(self::KIND_WORDS[$kind] ?? 'a backup');
        $how = fn () => \App\Support\Words::word(self::ACTION_WORDS[$action] ?? 'failed');

        return $this->raise('backup:failed:'.$action.':'.$kind.':'.$backup, fn () => __('A backup failed'),
            fn () => __(':What :how. Open the Backups page to see why and to run it again.', ['What' => ucfirst($what()), 'how' => $how()]));
    }

    /**
     * Work row W-0555: a backup the owner asked for ended with no problem. The owner reads that as
     * one banner on every display they are signed in to (DisplayAlerts, level info). It makes no
     * sound and wakes no phone: good news waits on the screen. It leaves the queue after one day.
     * Returns how many people were told.
     */
    public function done(string $kind, string $backup = ''): int
    {
        if (! Schema::hasTable('display_alerts') || ($people = $this->operators()) === []) {
            return 0;
        }
        // One alert for each backup: a second call for the same backup in two days shows nothing.
        if (! Cache::add('backup-alert:'.sha1('backup:done:'.$kind.':'.$backup), 1, now()->addDays(2))) {
            return 0;
        }
        $what = fn () => \App\Support\Words::word(self::KIND_WORDS[$kind] ?? 'a backup');
        $alerts = app(DisplayAlerts::class);
        foreach ($people as $userId) {
            // Lane reader-language: each operator reads the banner in their own language.
            ReaderLanguage::as($userId, fn () => $alerts->toPerson($userId, __('The backup finished'),
                __(':What you asked for is complete and passed its check.', ['What' => ucfirst($what())]), 'info', 'banner', 'backup', self::DONE_MINUTES));
        }

        return count($people);
    }

    /**
     * The scheduled check: a kind whose newest backup is older than its limit raises one signal for
     * that backup. Returns the kinds that were reported.
     *
     * @return list<string>
     */
    public function missed(): array
    {
        $reported = [];
        foreach ($this->limits() as $kind => $hours) {
            $made = $this->madeAt($kind);
            if ($made !== null && $made->gt(now()->subHours($hours))) {
                continue;
            }
            // Every box has people, so a box with no people backup missed one. A box with no messages or files
            // backup has nothing of that kind to back up (the command ends with "Nothing to back up").
            if ($made === null && (! in_array($kind, ['people', 'database'], true) || ! $this->runningLongerThan($hours))) {
                continue;
            }
            $what = fn () => \App\Support\Words::word(self::KIND_WORDS[$kind]);
            $body = fn () => $made === null
                ? __('There is no :what yet. A backup should have run by now. Open the Backups page to run one.', ['what' => \App\Support\Words::word(self::KIND_BARE[$kind])])
                : __(':What is from :when UTC. A newer one should have run by now. Open the Backups page to run one.', ['What' => ucfirst($what()), 'when' => $made->utc()->format('Y-m-d H:i')]);
            if ($this->raise('backup:missed:'.$kind.':'.($made?->format('YmdHis') ?? 'none'), fn () => __('A backup did not run'), $body) !== null) {
                $reported[] = $kind;
            }
        }
        // W-0513: the monthly restore test of the whole-database backup is late.
        $plan = app(DatabasePlan::class);
        if ($plan->weekly() && $plan->testLate() && $this->raise('backup:missed:restore:'.($plan->lastTest()?->format('YmdHis') ?? 'none'), fn () => __('A restore test did not run'),
            fn () => __('No restore test of the database backup passed in the last :days days. Open the Backups page to see the last one.', ['days' => $plan->testDays()])) !== null) {
            $reported[] = 'restore';
        }

        return $reported;
    }

    /** @return array<string, int> the hours each kind may be old before it counts as missed */
    public function limits(): array
    {
        $limits = array_map('intval', (array) config('backup.missed_hours', ['people' => 3, 'matrix' => 3, 'files' => 26, 'database' => 192]));
        if (! app(DatabasePlan::class)->weekly()) {
            unset($limits['database']);
        }

        return $limits;
    }

    /** The time the newest backup of a kind was made: the manifest's time, else the folder name. */
    public function madeAt(string $kind): ?Carbon
    {
        $dir = $this->store->newest($kind);
        if ($dir === null) {
            return null;
        }
        $at = $this->store->manifest($dir)['made_at'] ?? null;

        return rescue(fn () => is_string($at) ? Carbon::parse($at) : Carbon::createFromFormat('Ymd\THis\Z', basename($dir), 'UTC'), null, false) ?: null;
    }

    /** The operators of this box: real people only, at most OPERATORS. */
    public function operators(): array
    {
        if (! Schema::hasColumn('users', 'is_operator')) {
            return [];
        }

        return RealPeople::query()->where('is_operator', true)->orderBy('id')->limit(self::OPERATORS)->pluck('id')->map(fn ($v) => (string) $v)->all();
    }

    /** True when the first operator account is older than the limit: the box has been running long enough to have a backup. */
    private function runningLongerThan(int $hours): bool
    {
        $first = Schema::hasColumn('users', 'is_operator') ? RealPeople::query()->where('is_operator', true)->min('created_at') : null;

        return $first !== null && Carbon::parse($first)->lt(now()->subHours($hours));
    }

    /** The title and the body are functions: the notifier makes them once for each language of the operators. */
    private function raise(string $key, Closure $title, Closure $body): ?string
    {
        if (! Notifier::ready() || ($people = $this->operators()) === []) {
            return null;
        }
        $key = mb_substr($key, 0, 120);
        // One signal for each problem: a second call with the same key in two days sends nothing.
        if (! Cache::add('backup-alert:'.sha1($key), 1, now()->addDays(2))) {
            return null;
        }

        return app(Notifier::class)->signal('backup', 'people', null, 2, $title, $body, $key, ['people' => $people, 'open' => self::OPEN]);
    }

    /** The hook a backup step calls. A fault of the alert never changes the result of the backup. */
    public static function report(string $action, string $kind, string $backup = ''): void
    {
        rescue(fn () => app(self::class)->failed($action, $kind, $backup), null, false);
    }
}
