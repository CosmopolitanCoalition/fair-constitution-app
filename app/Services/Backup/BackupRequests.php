<?php

namespace App\Services\Backup;

use App\Jobs\CheckNewestBackupsJob;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The two backup requests of the owner, in one place (lane GF11):
 *
 *   make()   starts a backup of the rows of real people on the queue (`backup:people`, which also
 *            checks the backup it writes). The admin action "Run a backup now" (Admin\Actions\BackupNow)
 *            and the back-up-box guide call it.
 *   check()  starts a check of the newest backup of every kind (CheckNewestBackupsJob). The Backups
 *            page (Node\BackupsController::check) and the back-up-box guide call it.
 *
 * Both run in the background and return at once. Each returns null when it started, or one plain
 * sentence that says why it did not. Only the owner of the box asks for either.
 *
 * Lane P1: a backup has a state the Backups page shows. make() writes a `make` row in backup_events
 * (waiting); `backup:people` marks it running when it starts and done or failed when it ends
 * (running() and finished()). A backup the schedule starts writes its own row the same way. A
 * waiting row never blocks a new request: Back up now always asks again.
 */
final class BackupRequests
{
    public const NOT_OWNER_MAKE = 'Only the owner of this box starts a backup.';

    public const NOT_OWNER_CHECK = 'Only the owner of this box checks the backups.';

    public const NOT_OWNER_PLAN = 'Only the owner of this box sets when the backups run.';

    public const NOT_READY = 'This box cannot store a backup plan yet. Run the database update first.';

    /** $kind: people (the default), matrix, files or database. The scheduler starts the last three within a minute, because they can run for hours. */
    public function make(bool $owner, string $kind = 'people'): ?string
    {
        if (! $owner) {
            return __(self::NOT_OWNER_MAKE);
        }
        if ($kind !== 'people') {
            $plans = app(BackupPlans::class);
            if (! $plans->ready() || ! in_array($kind, BackupPlans::KINDS, true)) {
                return __(self::NOT_READY);
            }
            $plans->ask($kind);
            Schema::hasTable('backup_events') && DB::table('backup_events')->insert(['id' => (string) Str::uuid(), 'action' => 'make', 'kind' => $kind, 'backup' => '', 'status' => 'waiting',
                'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

            return null;
        }
        $id = null;
        if (Schema::hasTable('backup_events')) {
            $id = (string) Str::uuid();
            DB::table('backup_events')->insert(['id' => $id, 'action' => 'make', 'kind' => 'people', 'backup' => '', 'status' => 'waiting',
                'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        Artisan::queue('backup:people', $id !== null ? ['--request' => $id] : []);

        return null;
    }

    /** W-0513: the owner asks for a restore test of one kind, or of every kind that has a backup. */
    public function test(bool $owner, ?string $kind = null): ?string
    {
        if (! $owner) {
            return __(self::NOT_OWNER_CHECK);
        }
        $plans = app(BackupPlans::class);
        if (! $plans->ready()) {
            return __(self::NOT_READY);
        }
        $store = app(BackupStore::class);
        $kinds = array_filter($kind === null ? BackupPlans::KINDS : [$kind], fn ($k) => in_array($k, BackupPlans::KINDS, true) && $store->newest($k) !== null);
        if ($kinds === []) {
            return __('There is no backup to test yet. Make one first.');
        }
        array_map(fn ($k) => $plans->ask($k, 'test'), $kinds);

        return null;
    }

    /** W-0513: the owner sets how often one kind runs. */
    public function plan(bool $owner, string $kind, array $d, ?string $userId): ?string
    {
        if (! $owner) {
            return __(self::NOT_OWNER_PLAN);
        }
        $plans = app(BackupPlans::class);
        if (! $plans->ready()) {
            return __(self::NOT_READY);
        }
        $plans->save($kind, $d, $userId);

        return null;
    }

    /**
     * A backup of messages, files or the whole database starts. The request that waits for it turns to
     * running, or a new row is written. Returns the row id and whether the owner asked for it.
     *
     * @return array{0: ?string, 1: bool}
     */
    public function starts(string $kind): array
    {
        app(BackupPlans::class)->started($kind);
        if (! Schema::hasTable('backup_events')) {
            return [null, false];
        }
        $wish = DB::table('backup_events')->where(['action' => 'make', 'kind' => $kind, 'status' => 'waiting'])->orderByDesc('started_at')->value('id');
        // A run that was killed leaves its row running. The new run says how that one ended. With no request no
        // id is compared: an empty text is no uuid, and PostgreSQL refuses it (first start, 2026-12-26).
        DB::table('backup_events')->where(['action' => 'make', 'kind' => $kind])->whereIn('status', ['waiting', 'running'])->when($wish !== null, fn ($q) => $q->where('id', '!=', $wish))
            ->update(['status' => 'failed', 'detail' => __('It stopped before the end. The next run went on.'), 'finished_at' => now(), 'updated_at' => now()]);
        $id = (string) ($wish ?? Str::uuid());
        DB::table('backup_events')->updateOrInsert(['id' => $id], ['action' => 'make', 'kind' => $kind, 'backup' => '', 'status' => 'running', 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return [$id, $wish !== null];
    }

    /** This box has nothing of the kind, so a request that waits ends without a backup. */
    public function nothing(string $kind): void
    {
        app(BackupPlans::class)->started($kind);
        Schema::hasTable('backup_events') && DB::table('backup_events')->where(['action' => 'make', 'kind' => $kind, 'status' => 'waiting'])->delete();
    }

    /**
     * The backup starts: the row of the request turns to running, or a new row is written for a
     * backup nobody asked for on the page (the schedule). Returns the row id, or null when the box
     * has no backup_events table.
     */
    public function running(?string $requestId): ?string
    {
        if (! Schema::hasTable('backup_events')) {
            return null;
        }
        if ($requestId !== null && Str::isUuid($requestId)
            && DB::table('backup_events')->where('id', $requestId)->where('action', 'make')->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]) === 1) {
            return $requestId;
        }
        $id = (string) Str::uuid();
        DB::table('backup_events')->insert(['id' => $id, 'action' => 'make', 'kind' => 'people', 'backup' => '', 'status' => 'running',
            'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    /**
     * The backup ended. No problem: done, with the folder name and its size. A problem: failed,
     * with the first problems in words. The commands of the other kinds send their own alert.
     *
     * Work row W-0555: $asked is true for a backup the owner asked for on the page or by voice. When
     * it ends with no problem the owner reads that on every display (BackupAlerts::done). A backup
     * the schedule made says nothing when it is good.
     *
     * @param  list<string>  $problems
     */
    public function finished(?string $eventId, string $backup, int $bytes, array $problems, bool $asked = false, string $kind = 'people'): void
    {
        if ($eventId === null || ! Schema::hasTable('backup_events')) {
            return;
        }
        DB::table('backup_events')->where('id', $eventId)->update(['status' => $problems ? 'failed' : 'done', 'backup' => mb_substr($backup, 0, 40),
            'bytes_total' => max(0, $bytes), 'bytes_done' => max(0, $bytes),
            'detail' => $problems ? mb_substr(implode(' ', array_slice($problems, 0, 5)), 0, 1000) : null, 'finished_at' => now(), 'updated_at' => now()]);
        // Work row W-0920: a failed backup tells the owner.
        if ($problems && $kind === 'people') {
            BackupAlerts::report('make', 'people', $backup);
        } elseif (! $problems && $asked) {
            // Work row W-0555: the finished backup is a system event the display shows.
            rescue(fn () => app(BackupAlerts::class)->done($kind, $backup), null, false);
        }
    }

    public function check(bool $owner): ?string
    {
        if (! $owner) {
            return __(self::NOT_OWNER_CHECK);
        }
        CheckNewestBackupsJob::dispatch();

        return null;
    }
}
