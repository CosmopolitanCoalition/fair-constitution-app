<?php

namespace App\Services\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The monthly restore test of every kind of backup (W-0511, W-0513).
 *
 * It takes the newest copy at the second place when this box can read it there (an attached drive or
 * a folder), else the newest backup of the box. People go into a scratch schema, messages and the
 * whole database into scratch databases, files into a scratch folder. Every row count and every file
 * hash is compared with the ones the backup names. Then the scratch place is removed. The live
 * tables and files are never written. Each result is one row the Backups page shows.
 *
 * A test needs room for the opened copy. With too little room it is not started and the result says
 * so: it is not a passed test, and the owner is told when no test passed for too long.
 */
class RestoreDrill
{
    /** Days between two tests. */
    private const DAYS = 30;

    /** Days after a test that did not pass, until it is tried again. */
    private const RETRY_DAYS = 7;

    public function __construct(private readonly BackupStore $store, private readonly BackupDelivery $delivery, private readonly BackupPlans $plans) {}

    /** @return list<string> the kinds with a test that is due now */
    public function due(): array
    {
        return array_values(array_filter(BackupPlans::KINDS, function (string $kind) {
            $plan = $this->plans->get($kind);
            if ($plan['test_asked']) {
                return true;
            }
            if (! $plan['enabled'] || ! $this->ready() || $this->store->newest($kind) === null) {
                return false;
            }
            $last = DB::table('backup_events')->where(['action' => 'restore', 'kind' => $kind])->orderByDesc('started_at')->first(['status', 'started_at']);
            $days = $last === null ? null : CarbonImmutable::parse($last->started_at)->diffInDays(now(), false);
            if ($days !== null && $days < ($last->status === 'done' ? self::DAYS : self::RETRY_DAYS)) {
                return false;
            }
            // The test runs at night. A box that is off at night runs it by day after three more days.
            if ($last === null) {
                $first = DB::table('backup_events')->where('kind', $kind)->min('started_at');
                $days = $first === null ? null : CarbonImmutable::parse($first)->diffInDays(now(), false);
            }
            $hour = now()->setTimezone($plan['timezone'])->hour;

            return ($hour >= 1 && $hour < 6) || ($days !== null && $days >= self::DAYS + 3);
        }));
    }

    /**
     * Tests one kind and records the result.
     *
     * @param  callable(string): void|null  $progress  one line of text
     * @return array{status: string, backup?: string, place?: string, detail?: ?string}  no_backup, done, failed or skipped
     */
    public function run(string $kind, ?callable $progress = null): array
    {
        $this->plans->started($kind, 'test');
        [$dir, $place] = $this->newestCopy($kind);
        if ($dir === null) {
            return ['status' => 'no_backup'];
        }
        $progress && $progress(__(':kind: testing :backup from :place.', ['kind' => $kind, 'backup' => basename($dir), 'place' => $place === 'second' ? __('the second place') : __('this box')]));
        $need = $this->need($kind, $dir);
        $free = (float) (@disk_free_space($this->store->root($kind)) ?: @disk_free_space(storage_path()) ?: 0);
        if ($free > 0 && $need > $free) {
            return $this->record($kind, $dir, $place, 'skipped', __('This box has too little free room for the test. It needs about :need GB.', ['need' => max(1, (int) ceil($need / 1073741824))]));
        }
        $id = $this->begin($kind, $dir);
        // Apart from the backups and from the files of people: the restore check refuses both.
        $into = storage_path('framework/restore-test-'.bin2hex(random_bytes(4)));
        [$command, $options] = match ($kind) {
            'people' => ['backup:restore-people', ['--into' => 'backup_restore_test', '--fresh' => true, '--drop' => true]],
            'matrix' => ['backup:restore-matrix', ['--into' => 'chat_restore_test', '--fresh' => true, '--drop' => true]],
            'files' => ['backup:restore-files', ['--into' => $into]],
            default => ['backup:restore-database', ['--into' => 'database_restore_test', '--fresh' => true, '--drop' => true]],
        };
        try {
            $code = Artisan::call($command, ['--from' => $dir, '--no-interaction' => true] + $options);
            $out = trim(Artisan::output());
        } catch (\Throwable $e) {
            [$code, $out] = [1, $e->getMessage()];
        } finally {
            $this->store->remove($into);
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out))));
        $progress && array_map(fn ($line) => $progress('  '.$line), array_slice($lines, -5));

        return $this->record($kind, $dir, $place, $code === 0 ? 'done' : 'failed', $code === 0 ? null : mb_substr(implode(' ', array_slice($lines, -5)), 0, 1000), $id);
    }

    /** The kinds with copies for longer than the limit and no passed test in that time. @return list<string> */
    public function late(): array
    {
        if (! $this->ready()) {
            return [];
        }

        return array_values(array_filter(BackupPlans::KINDS, function (string $kind) {
            if (! $this->plans->get($kind)['enabled']) {
                return false;
            }
            $events = DB::table('backup_events')->where('kind', $kind)->where('status', 'done');
            // With no passed test yet, the time counts from the first backup or copy of the kind. A box with no second place is told too.
            $since = (clone $events)->where('action', 'restore')->max('finished_at') ?? (clone $events)->whereIn('action', ['make', 'deliver'])->min('finished_at');

            return $since !== null && CarbonImmutable::parse($since)->lt(now()->subDays(max(1, (int) config('backup.database.test_days', 35))));
        }));
    }

    /** The newest copy that can be read, and where it is: "second" or "box". @return array{0: ?string, 1: string} */
    private function newestCopy(string $kind): array
    {
        $place = $this->delivery->readable();
        if ($place !== null) {
            $names = array_filter(@scandir("$place/$kind") ?: [], fn ($n) => BackupPlans::name($n) && is_file("$place/$kind/$n/manifest.json"));
            if ($names !== []) {
                return ["$place/$kind/".max($names), 'second'];
            }
        }

        return [$this->store->newest($kind), 'box'];
    }

    /** Bytes the opened copy takes, with a tenth more for the indexes and the work files. */
    private function need(string $kind, string $dir): float
    {
        $m = $this->store->manifest($dir) ?? [];
        $clear = $kind === 'database' ? array_sum(array_map(fn ($t) => ($t['mode'] ?? '') === 'people' ? 0 : (int) ($t['table_bytes'] ?? 0), (array) ($m['written'] ?? []))) : 0;

        $bytes = $this->store->bytes($dir);

        // The file test opens one archive at a time and removes it before the next one.
        return ($kind === 'files' ? min($bytes, 2 * $this->store->partBytes($dir)) : max($clear, $bytes * 3)) * 1.1;
    }

    private function begin(string $kind, string $dir): ?string
    {
        if (! $this->ready()) {
            return null;
        }
        $id = (string) Str::uuid();
        DB::table('backup_events')->insert(['id' => $id, 'action' => 'restore', 'kind' => $kind, 'backup' => mb_substr(basename($dir), 0, 40), 'status' => 'running',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function record(string $kind, string $dir, string $place, string $status, ?string $detail, ?string $id = null): array
    {
        $id ??= $this->begin($kind, $dir);
        $id && DB::table('backup_events')->where('id', $id)->update(['status' => $status, 'detail' => $detail, 'finished_at' => now(), 'updated_at' => now()]);
        $status === 'failed' && BackupAlerts::report('restore', $kind, basename($dir));

        return ['status' => $status, 'backup' => basename($dir), 'place' => $place, 'detail' => $detail];
    }

    private function ready(): bool
    {
        return Schema::hasTable('backup_events');
    }
}
