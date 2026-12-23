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

    public function make(bool $owner): ?string
    {
        if (! $owner) {
            return __(self::NOT_OWNER_MAKE);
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
     * with the first problems in words.
     *
     * Work row W-0555: $asked is true for a backup the owner asked for on the page or by voice. When
     * it ends with no problem the owner reads that on every display (BackupAlerts::done). A backup
     * the schedule made says nothing when it is good.
     *
     * @param  list<string>  $problems
     */
    public function finished(?string $eventId, string $backup, int $bytes, array $problems, bool $asked = false): void
    {
        if ($eventId === null || ! Schema::hasTable('backup_events')) {
            return;
        }
        DB::table('backup_events')->where('id', $eventId)->update(['status' => $problems ? 'failed' : 'done', 'backup' => mb_substr($backup, 0, 40),
            'bytes_total' => max(0, $bytes), 'bytes_done' => max(0, $bytes),
            'detail' => $problems ? mb_substr(implode(' ', array_slice($problems, 0, 5)), 0, 1000) : null, 'finished_at' => now(), 'updated_at' => now()]);
        // Work row W-0920: a failed backup tells the owner.
        if ($problems) {
            BackupAlerts::report('make', 'people', $backup);
        } elseif ($asked) {
            // Work row W-0555: the finished backup is a system event the display shows.
            rescue(fn () => app(BackupAlerts::class)->done('people', $backup), null, false);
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
